<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\SettingRepository;
use App\Repositories\UniversityRepository;
use App\Services\AuditLogService;
use App\Services\Comms\CommConfigService;
use App\Services\Comms\CommRequest;
use App\Services\Comms\CommTemplateCatalog;
use App\Services\Comms\CommTemplateService;
use App\Services\Comms\Gateway;
use App\Services\Comms\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * /api/v1/comms — إدارة بوابة الاتصالات (SMS): إعدادات المزوّد، إرسال تجريبي، السجل، وأوضاع القنوات لكل غرض.
 *
 * النطاق: أدمن المنصة = الإعداد العام (أو جامعة معيّنة بـ ?university_id=)، والجامعة = الـ override بتاعها بس.
 * الأسرار مبترجعش أبدًا (CommConfigService::present بيرجّع «موجود/مش موجود»).
 */
class CommsApiController extends Controller
{
    public function __construct(
        private CommConfigService $config,
        private Gateway $gateway,
        private UniversityRepository $universities,
        private SettingRepository $settings,
        private AuditLogService $audit,
    ) {
    }

    /** @return array{0:?int,1:string}|null [universityId|null للعام, role] أو null لو مش مسموح */
    private function scope(Request $r): ?array
    {
        $role = (string) $r->attributes->get('uip_role');
        $uid = (int) $r->attributes->get('uip_user_id');
        if ($role === 'admin') {
            $u = (int) $r->input('university_id', $r->query('university_id', 0));

            return [$u > 0 ? $u : null, $role];
        }
        if ($role === 'university') {
            $user = User::find($uid);

            return [(int) $this->universities->getOrCreate($uid, (string) ($user->full_name ?? ''))->id, $role];
        }

        return null;
    }

    private function denied()
    {
        return $this->apiError('Not allowed.', null, 403);
    }

    public function catalog(Request $r)
    {
        return $this->scope($r) ? $this->apiSuccess([
            'drivers' => $this->config->catalog(),
            'default_country' => config('comms.default_country'),
            'allowed_countries' => config('comms.allowed_countries'),
            'limits' => config('comms.limits'),
            'brand' => config('comms.brand'),
        ]) : $this->denied();
    }

    public function show(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $data = $this->config->present($s[0]);
        // الجامعة لو معندهاش override بتشوف هل في إعداد عام شغال (من غير تفاصيله).
        if ($s[0]) {
            $data['inherits_global'] = !$data['exists'] && (bool) $this->config->resolve(null);
        }

        return $this->apiSuccess($data);
    }

    public function save(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $res = $this->config->save($s[0], [
            'driver' => $r->input('driver'),
            'sender_id' => $r->input('sender_id'),
            'enabled' => $r->has('enabled') ? $r->boolean('enabled') : true,
            'credentials' => (array) $r->input('credentials', []),
        ], (int) $r->attributes->get('uip_user_id'));
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], null, 422);
        }
        $this->audit->record((int) $r->attributes->get('uip_user_id'), 'comms.sms_config.save', 'comm_provider_config', $s[0] ?: 0, null, ['driver' => $r->input('driver'), 'scope' => $s[0] ? 'university' : 'global'], $r->ip());

        return $this->apiSuccess($this->config->present($s[0]), 'Saved.');
    }

    public function destroy(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $this->config->remove($s[0]);
        $this->audit->record((int) $r->attributes->get('uip_user_id'), 'comms.sms_config.remove', 'comm_provider_config', $s[0] ?: 0, null, null, $r->ip());

        return $this->apiSuccess($this->config->present($s[0]), 'Removed.');
    }

    /**
     * إرسال تجريبي SMS بس (من غير إيميل) للرقم المدخل، بنفس مسار الإرسال الحقيقي (حدود/دول/حصة/سواق/Sender ID).
     * البند 4: النص من قالب «test.sms» (جامعة ← عام ← افتراضي) أو من أي قالب تاني بـ event_key (بقيم عيّنة، تقدر تغطّيها بـ vars)
     * — عشان الجامعة تجرّب قالبها ومزوّدها والـ Sender ID على موبايلها قبل ما يتفعّل.
     */
    public function test(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $phone = PhoneNumber::normalize((string) $r->input('phone'));
        if (!$phone) {
            return $this->apiError('Enter a valid mobile number.', null, 422);
        }
        $locale = $r->input('locale') === 'en' ? 'en' : 'ar';
        $event = trim((string) $r->input('event_key', 'test.sms')) ?: 'test.sms';
        if (!CommTemplateCatalog::has($event)) {
            return $this->apiError('Unknown template event.', null, 422);
        }
        $vars = CommTemplateCatalog::sample($event);
        foreach ((array) $r->input('vars', []) as $k => $v) {
            if (array_key_exists((string) $k, $vars) && is_scalar($v)) {
                $vars[(string) $k] = mb_substr((string) $v, 0, 200);
            }
        }
        $text = app(CommTemplateService::class)->smsFor($event, $locale, $vars, $s[0]);
        if ($text === null) {
            $text = $locale === 'ar'
                ? 'UIPE: رسالة تجريبية من بوابة الاتصالات. لو وصلتك يبقى الإعداد شغال.'
                : 'UIPE: test message from the communication gateway. If you got this, setup works.';
        }
        $res = $this->gateway->send(new CommRequest(
            purpose: 'test', mode: 'sms', userId: (int) $r->attributes->get('uip_user_id'), phone: $phone, locale: $locale,
            universityId: $s[0], smsText: $text, templateKey: $event,
        ));
        $a = $res->attempts[0] ?? null;

        return $this->apiSuccess([
            'ok' => $res->ok,
            'status' => $a['status'] ?? 'failed',
            'error_code' => $a['error_code'] ?? null,
            'error' => $a['error'] ?? null,
            'event_key' => $event,
            'text' => $text,
            'sms_info' => \App\Services\Comms\SmsText::measure($text),
        ], $res->ok ? 'Test message sent.' : 'Test message failed.', $res->ok ? 200 : 422);
    }

    /** سجل الرسايل (مقنّع، من غير نصوص OTP). فلاتر: status, channel, purpose, per_page, page. */
    public function messages(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $q = DB::table('comm_messages');
        // الجامعة تشوف بتاعتها بس؛ الأدمن: كله، أو جامعة معيّنة لو حدد university_id.
        if ($s[1] === 'university' || $s[0]) {
            $q->where('university_id', $s[0]);
        }
        foreach (['status', 'channel', 'purpose'] as $f) {
            if ($v = trim((string) $r->query($f, ''))) {
                $q->where($f, $v);
            }
        }
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $cols = ['id', 'uuid', 'university_id', 'user_id', 'channel', 'purpose', 'driver', 'to_masked', 'status', 'error_code', 'error', 'segments', 'attempts', 'sent_at', 'created_at'];
        // البند 4: أعمدة template_key/credits_charged بتيجي مع migration البند 4.
        // البند 5: التسليم (dlr_*) والتكلفة والدولة وتأكيد الكود — بتيجي مع migration البند 5.
        foreach (['template_key', 'credits_charged', 'dlr_status', 'dlr_code', 'dlr_at', 'country', 'cost_micro', 'cost_currency', 'verified_at', 'delivered_at'] as $extra) {
            if (Schema::hasColumn('comm_messages', $extra)) {
                $cols[] = $extra;
            }
        }
        $tk = trim((string) $r->query('template_key', ''));
        if ($tk !== '' && in_array('template_key', $cols, true)) {
            $q->where('template_key', $tk);
        }
        $page = $q->orderByDesc('id')->paginate($per, $cols);

        return $this->apiSuccess($page->items(), 'OK', 200, ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $per]);
    }

    /** أوضاع القنوات لكل غرض (أدمن بس): GET بيرجّع الفعّال، PUT بيحفظ comms_mode_{purpose}. */
    public function modes(Request $r)
    {
        if ($r->attributes->get('uip_role') !== 'admin') {
            return $this->denied();
        }
        $out = [];
        foreach (self::PURPOSES as $p) {
            $stored = (string) $this->settings->get('comms_mode_' . $p, 'global', null, '');
            $out[$p] = in_array($stored, self::MODES, true) ? $stored : (string) (config('comms.default_modes.' . $p) ?? config('comms.default_modes.default', 'email'));
        }

        return $this->apiSuccess(['modes' => $out, 'allowed' => self::MODES]);
    }

    public function saveModes(Request $r)
    {
        if ($r->attributes->get('uip_role') !== 'admin') {
            return $this->denied();
        }
        $in = (array) $r->input('modes', []);
        foreach ($in as $purpose => $mode) {
            if (!in_array($purpose, self::PURPOSES, true) || !in_array($mode, self::MODES, true)) {
                return $this->apiError("Invalid purpose or mode: {$purpose}.", null, 422);
            }
        }
        foreach ($in as $purpose => $mode) {
            $this->settings->set('comms_mode_' . $purpose, $mode);
        }
        $this->audit->record((int) $r->attributes->get('uip_user_id'), 'comms.modes.save', 'settings', 0, null, $in, $r->ip());

        return $this->modes($r);
    }

    private const MODES = ['email', 'sms', 'both', 'email_then_sms', 'sms_then_email'];

    /** الأغراض المعروفة. notify/security/account_lock/fees/exams/escalation = البند 3 (المرسلين القدام). */
    private const PURPOSES = [
        'otp', 'otp_email_verify', 'otp_password_reset', 'otp_login', 'otp_desktop_lock', 'otp_session_takeover', 'otp_account_recovery', 'otp_self_delete',
        'default', 'notify', 'security', 'account_lock', 'fees', 'exams', 'escalation',
    ];
}
