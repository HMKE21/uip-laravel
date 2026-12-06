<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\UniversityRepository;
use App\Services\AuditLogService;
use App\Services\Comms\CommTemplateCatalog;
use App\Services\Comms\CommTemplateService;
use Illuminate\Http\Request;

/**
 * /api/v1/comms/templates — قوالب الرسايل (عربي/إنجليزي لكل حدث).
 *
 * النطاق:
 *   أدمن المنصة  = القوالب العامة (أو قوالب جامعة معيّنة بـ ?university_id=).
 *   الجامعة      = قوالبها هي بس (override فوق العام/الافتراضي).
 * ترتيب الاختيار وقت الإرسال: قالب الجامعة ← القالب العام ← الافتراضي في الكتالوج.
 */
class CommsTemplatesApiController extends Controller
{
    public function __construct(
        private CommTemplateService $templates,
        private UniversityRepository $universities,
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

    /** وصف الأحداث + متغيراتها + الصيغة (للمحرّر). */
    public function catalog(Request $r)
    {
        return $this->scope($r) ? $this->apiSuccess($this->templates->catalog()) : $this->denied();
    }

    /** كل القوالب الفعّالة للنطاق. فلتر اختياري: group. */
    public function index(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $group = trim((string) $r->query('group', ''));
        if ($group !== '' && !array_key_exists($group, CommTemplateCatalog::groups())) {
            return $this->apiError('Unknown group.', null, 422);
        }

        return $this->apiSuccess([
            'scope' => $s[0] ? 'university' : 'global',
            'university_id' => $s[0],
            'templates' => $this->templates->listEffective($s[0], $group !== '' ? $group : null),
        ]);
    }

    /** معاينة من غير حفظ (مسودة + قيم عيّنة اختيارية). */
    public function preview(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $event = (string) $r->input('event_key');
        if (!CommTemplateCatalog::has($event)) {
            return $this->apiError('Unknown template event.', null, 422);
        }
        $draft = [];
        foreach (['sms_body', 'email_subject', 'email_body'] as $f) {
            if ($r->has($f)) {
                $v = $r->input($f);
                $draft[$f] = is_scalar($v) ? mb_substr(trim((string) $v), 0, 5000) : null;
            }
        }
        $res = $this->templates->preview($event, (string) $r->input('locale', 'ar'), $s[0], $draft, (array) $r->input('vars', []));

        return $this->apiSuccess($res);
    }

    public function save(Request $r, string $event, string $locale)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $in = [];
        foreach (['sms_body', 'email_subject', 'email_body'] as $f) {
            if ($r->has($f)) {
                $v = $r->input($f);
                if ($v !== null && !is_scalar($v)) {
                    return $this->apiError("{$f} must be text.", null, 422);
                }
                $in[$f] = $v;
            }
        }
        if ($r->has('enabled')) {
            $in['enabled'] = $r->boolean('enabled');
        }
        $uid = (int) $r->attributes->get('uip_user_id');
        $res = $this->templates->save($s[0], $event, $locale, $in, $uid);
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], ['errors' => $res['errors'] ?? [], 'warnings' => $res['warnings'] ?? []], 422);
        }
        $this->audit->record($uid, 'comms.template.save', 'comm_template', $s[0] ?: 0, null, ['event' => $event, 'locale' => $locale, 'scope' => $s[0] ? 'university' : 'global'], $r->ip());

        return $this->apiSuccess(['warnings' => $res['warnings'] ?? [], 'template' => $this->one($s[0], $event, $locale)], 'Saved.');
    }

    /** يمسح التخصيص → يرجع للقالب الأعلى (العام ثم الافتراضي). */
    public function destroy(Request $r, string $event, string $locale)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        if (!CommTemplateCatalog::has($event) || !in_array($locale, CommTemplateCatalog::LOCALES, true)) {
            return $this->apiError('Unknown template event or locale.', null, 422);
        }
        $removed = $this->templates->remove($s[0], $event, $locale);
        $this->audit->record((int) $r->attributes->get('uip_user_id'), 'comms.template.remove', 'comm_template', $s[0] ?: 0, null, ['event' => $event, 'locale' => $locale], $r->ip());

        return $this->apiSuccess(['removed' => $removed, 'template' => $this->one($s[0], $event, $locale)], $removed ? 'Reverted to default.' : 'Nothing to remove.');
    }

    /** @return array<string,mixed>|null */
    private function one(?int $uni, string $event, string $locale): ?array
    {
        foreach ($this->templates->listEffective($uni) as $t) {
            if ($t['event_key'] === $event && $t['locale'] === $locale) {
                return $t;
            }
        }

        return null;
    }
}
