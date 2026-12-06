<?php

namespace App\Services\Comms;

use App\Models\Notification;
use App\Repositories\SettingRepository;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UIPE Communication Gateway — البند 3: الطبقة اللي كل المرسلين القدام بيعدّوا عليها (إشعارات، أمان، رسوم، امتحانات، قفل حساب).
 *
 * القرار «إيميل / SMS / الاتنين» هنا مش في كل خدمة:
 *   • وضع الأدمن للغرض (settings: comms_mode_{purpose} ← config comms.default_modes) — الافتراضي إيميل بس.
 *   • تفضيلات المستخدم (CommUserPreferences): مفعّل SMS؟ لأي فئات؟ من أي أولوية؟ ساعات هدوء.
 *   • SMS بيتبعت فقط لرقم متوثّق (phone_verified_*) ولو فيه مزوّد SMS متظبط — غير كده بنرجع للإيميل ومفيش حاجة بتفشل.
 *   • SMS يتبعت لو: وضع الأدمن فيه sms (إجباري للغرض ده) أو المستخدم مفعّله للفئة/الأولوية دي.
 *
 * كل إرسال (إيميل أو SMS) بيعدّي على Gateway::send فبيتسجّل في comm_messages بنفس حدود الأمان (الدول، حد الرقم…).
 * مفيش دالة هنا بترمي استثناء.
 */
class CommNotifier
{
    private const MODES = ['email', 'sms', 'both', 'email_then_sms', 'sms_then_email'];

    public function __construct(
        private Gateway $gateway,
        private CommConfigService $config,
        private CommUserPreferences $prefs,
        private SettingRepository $settings,
    ) {
    }

    // ───────────────────────── سياسة القناة ─────────────────────────

    /** وضع الأدمن للغرض (email | sms | both | email_then_sms | sms_then_email). */
    public function adminMode(string $purpose, ?int $universityId = null): string
    {
        // البند 4: override الجامعة للغرض ده الأول، وبعدين الإعداد العام.
        if ($own = app(CommTenantService::class)->modeFor($universityId, $purpose)) {
            return $own;
        }
        $v = (string) $this->settings->get('comms_mode_' . $purpose, 'global', null, '');
        if (in_array($v, self::MODES, true)) {
            return $v;
        }
        $d = (string) (config('comms.default_modes.' . $purpose) ?? config('comms.default_modes.default', 'email'));

        return in_array($d, self::MODES, true) ? $d : 'email';
    }

    public static function modeHasSms(string $mode): bool
    {
        return $mode !== 'email';
    }

    public static function isCritical(string $purpose): bool
    {
        return in_array($purpose, (array) config('comms.notify.critical_purposes', ['security', 'account_lock']), true);
    }

    /** فئة الـ SMS لإشعار (type + category من NotificationService) — null = مش مؤهّل للـ SMS. */
    public static function smsCategoryFor(string $type, ?string $category): ?string
    {
        $t = strtolower($type);
        if (str_contains($t, 'exam')) {
            return 'exams';
        }
        if (preg_match('/(^|_)fees?(_|$)/', $t) === 1 || str_contains($t, 'payment')) { // مش feed/feedback
            return 'fees';
        }
        if (in_array($category, ['security'], true) || str_contains($t, 'security') || str_contains($t, 'login') || str_contains($t, 'password')) {
            return 'security';
        }
        if (str_starts_with($t, 'project_') || in_array($t, ['review_note', 'team_added'], true) || $category === 'projects') {
            return 'projects';
        }
        if ($category === 'university') {
            return 'university';
        }
        if ($category === 'system') {
            return 'system';
        }

        return null;
    }

    /** الغرض (مفتاح وضع الأدمن) لفئة SMS. */
    public static function purposeFor(string $smsCategory): string
    {
        return match ($smsCategory) {
            'security' => 'security',
            'exams' => 'exams',
            'fees' => 'fees',
            default => 'notify',
        };
    }

    public function userRow(int $userId): ?object
    {
        try {
            return DB::table('users')->where('id', $userId)->whereNull('deleted_at')->where('status', 'active')
                ->first(['id', 'full_name', 'email', 'phone', 'phone_verified_at', 'phone_verified_hash', 'preferred_language']) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /** هل نقدر ونحب نبعت SMS للمستخدم ده في الغرض/الفئة/الأولوية دي؟ (من غير ما نبعت). */
    public function canSms(object $user, string $smsCategory, string $purpose, string $priority = 'normal'): bool
    {
        if (OtpDelivery::verifiedPhone($user) === null) {
            return false;
        }
        $uni = OtpDelivery::universityIdFor((int) $user->id);
        if (!app(CommTenantService::class)->smsEnabled($uni)) {
            return false; // البند 4: الأدمن وقف الـ SMS للجامعة دي
        }
        if ($this->config->resolve($uni) === null) {
            return false; // مفيش مزوّد SMS متظبط
        }

        return self::modeHasSms($this->adminMode($purpose, $uni)) || $this->prefs->wants((int) $user->id, $smsCategory, $priority);
    }

    /** القناة الفعّالة للإرسال لمستخدم (smsOk محسوبة من canSms). */
    public function effectiveMode(string $purpose, bool $smsOk, bool $hasEmail, ?int $universityId = null): string
    {
        if (!$smsOk) {
            return 'email'; // مفيش SMS ممكن → الإيميل بس (الرسالة متضيعش)
        }
        if (!$hasEmail) {
            return 'sms';
        }

        return match ($this->adminMode($purpose, $universityId)) {
            'sms' => 'sms',
            'sms_then_email' => 'sms_then_email',
            'email_then_sms' => 'email_then_sms',
            default => 'both', // إيميل افتراضي + المستخدم مفعّل SMS → الاتنين
        };
    }

    // ───────────────────────── ساعات الهدوء ─────────────────────────

    /** لو الوقت جوه ساعات الهدوء للمستخدم يرجّع نهايتها وإلا نفس الوقت. */
    public function quietUntil(int $userId, Carbon $at): Carbon
    {
        $q = $this->prefs->quietHours($userId);
        if (!$q['start'] || !$q['end']) {
            return $at;
        }
        [$sh, $sm] = array_map('intval', explode(':', $q['start']));
        [$eh, $em] = array_map('intval', explode(':', $q['end']));
        $start = $at->copy()->setTime($sh, $sm);
        $end = $at->copy()->setTime($eh, $em);
        if ($start <= $end) {
            return ($at >= $start && $at < $end) ? $end : $at;
        }
        if ($at >= $start) {
            return $end->copy()->addDay();
        }

        return $at < $end ? $end : $at;
    }

    private function bypassQuiet(string $purpose, string $priority): bool
    {
        return self::isCritical($purpose) || $priority === 'urgent';
    }

    // ───────────────────────── نص الـ SMS ─────────────────────────

    public static function smsTextFor(string $title, ?string $body, string $locale = 'ar', ?int $universityId = null, ?string $category = null): string
    {
        $max = max(60, (int) config('comms.notify.sms_max_chars', 200));
        $t = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        $b = trim(preg_replace('/\s+/u', ' ', (string) $body) ?? '');
        // البند 4: قالب notify.{فئة} ← notify.generic (جامعة ← عام ← افتراضي). الافتراضي = نفس النص القديم.
        $event = $category && CommTemplateCatalog::has('notify.' . $category) ? 'notify.' . $category : 'notify.generic';
        $text = app(CommTemplateService::class)->smsFor($event, $locale, ['title' => $t, 'body' => $b], $universityId, 'notify.generic')
            ?? ('UIPE: ' . $t . ($b !== '' ? ' - ' . $b : ''));

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }

    // ───────────────────────── 1) إشعار داخلي ← SMS في الطابور ─────────────────────────

    /** بيتنادى من NotificationService::notify بعد إنشاء الإشعار. بيحط SMS في الطابور لو المستخدم/الأدمن عايزين. مبيرميش استثناء. */
    public function queueSmsForNotification(Notification $n): void
    {
        try {
            $smsCat = self::smsCategoryFor((string) $n->type, (string) $n->category);
            if ($smsCat === null) {
                return;
            }
            $user = $this->userRow((int) $n->user_id);
            if (!$user) {
                return;
            }
            $priority = in_array((string) $n->priority, CommUserPreferences::PRIORITIES, true) ? (string) $n->priority : 'normal';
            $purpose = self::purposeFor($smsCat);
            if (!$this->canSms($user, $smsCat, $purpose, $priority)) {
                return;
            }
            $locale = ($user->preferred_language ?? 'ar') === 'en' ? 'en' : 'ar';
            $due = $this->bypassQuiet($purpose, $priority) ? now() : $this->quietUntil((int) $user->id, now());
            $uni = OtpDelivery::universityIdFor((int) $user->id);

            DB::table('notification_sms_queue')->insertOrIgnore([
                'user_id' => $user->id,
                'notification_id' => $n->id,
                'purpose' => $purpose,
                'sms_category' => $smsCat,
                'priority' => $priority,
                'body' => self::smsTextFor((string) $n->title, $n->body, $locale, $uni, $smsCat),
                'locale' => $locale,
                'university_id' => $uni,
                'status' => 'pending',
                'attempts' => 0,
                'max_attempts' => (int) config('comms.notify.sms_max_attempts', 3),
                'next_attempt_at' => $due,
                'expires_at' => now()->addHours(max(1, (int) config('comms.notify.sms_expire_hours', 12))),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('CommNotifier::queueSmsForNotification failed', ['error' => $e->getMessage(), 'notification_id' => $n->id ?? null]);
        }
    }

    /**
     * يعالج طابور الـ SMS المستحق (comms:send-sms-queue كل دقيقة).
     *
     * @return array{sent:int,failed:int,retried:int,expired:int,skipped:int}
     */
    public function processQueue(int $limit = 100, bool $dryRun = false): array
    {
        $r = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'expired' => 0, 'skipped' => 0];
        $now = now();

        if (!$dryRun) {
            $r['expired'] = DB::table('notification_sms_queue')->where('status', 'pending')->whereNotNull('expires_at')->where('expires_at', '<', $now)
                ->update(['status' => 'expired', 'last_error' => 'expired']);
        }

        $rows = DB::table('notification_sms_queue')->where('status', 'pending')->where('next_attempt_at', '<=', $now)->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            if ($dryRun) {
                $r['sent']++;
                continue;
            }
            // claim ذري: لو الـ scheduler اتكرر مفيش إرسال مرتين.
            if (DB::table('notification_sms_queue')->where('id', $row->id)->where('status', 'pending')->update(['status' => 'sending']) !== 1) {
                continue;
            }
            $this->processRow($row, $r);
        }

        return $r;
    }

    /** @param array<string,int> $r */
    private function processRow(object $row, array &$r): void
    {
        $user = $this->userRow((int) $row->user_id);
        $phone = $user ? OtpDelivery::verifiedPhone($user) : null;
        if (!$user || $phone === null) {
            // الرقم اتشال/اتغيّر بعد الجدولة → منبعتش لرقم مش متوثّق.
            DB::table('notification_sms_queue')->where('id', $row->id)->update(['status' => 'failed', 'last_error' => 'phone_not_verified']);
            $r['skipped']++;

            return;
        }

        $startedAt = now();
        $res = $this->gateway->send(new CommRequest(
            purpose: 'notify.' . ($row->sms_category ?: $row->purpose),
            mode: 'sms',
            userId: (int) $user->id,
            phone: $phone,
            name: (string) ($user->full_name ?? ''),
            locale: $row->locale === 'en' ? 'en' : 'ar',
            universityId: $row->university_id ? (int) $row->university_id : null,
            smsText: (string) $row->body,
            templateKey: 'notify.' . ($row->sms_category ?: 'generic'),
        ));

        if ($res->ok) {
            DB::table('notification_sms_queue')->where('id', $row->id)->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $row->attempts + 1, 'last_error' => null]);
            $r['sent']++;

            return;
        }

        $a = $res->attempts[0] ?? [];
        $code = (string) ($a['error_code'] ?? 'send_failed');
        $attempts = (int) $row->attempts + 1;
        $this->settleStaleGatewayRows((int) $user->id, $startedAt);

        // مفيش مزوّد متظبط: مش خطأ في الرسالة — نأجّله ونرجع نحاول بعدين من غير ما نحرق محاولاته.
        if ($code === 'not_configured') {
            DB::table('notification_sms_queue')->where('id', $row->id)->update(['status' => 'pending', 'next_attempt_at' => now()->addMinutes(15), 'last_error' => $code]);
            $r['retried']++;

            return;
        }
        $retryable = ($a['status'] ?? '') === 'retry' || $code === 'driver_error';
        if ($retryable && $attempts < (int) $row->max_attempts) {
            DB::table('notification_sms_queue')->where('id', $row->id)->update([
                'status' => 'pending', 'attempts' => $attempts, 'last_error' => mb_substr($code, 0, 120),
                'next_attempt_at' => now()->addMinutes(min(30, 2 ** $attempts)),
            ]);
            $r['retried']++;

            return;
        }
        DB::table('notification_sms_queue')->where('id', $row->id)->update(['status' => 'failed', 'attempts' => $attempts, 'last_error' => mb_substr($code . ': ' . (string) ($a['error'] ?? ''), 0, 480)]);
        $r['failed']++;
    }

    /** إعادة المحاولة بتعمل صف جديد في comm_messages؛ فاللي لسه queued من المحاولة الفاشلة دي نقفله عشان ميفضلش معلّق في السجل. */
    private function settleStaleGatewayRows(int $userId, Carbon $since): void
    {
        try {
            $q = DB::table('comm_messages')->where('user_id', $userId)->where('channel', 'sms')->where('status', 'queued')
                ->where('created_at', '>=', $since->copy()->subSecond());
            $ids = (clone $q)->pluck('id')->all();
            $q->update(['status' => 'failed', 'error_code' => 'retry_rescheduled', 'updated_at' => now()]);
            // البند 4: المحاولة الجاية هتتخصم لوحدها → نسترد شرايح المحاولة المقفولة (مفيش خصم مزدوج).
            app(CommQuotaService::class)->refundMany($ids);
        } catch (Throwable) {
            // مش مهم.
        }
    }

    // ───────────────────────── 2) إرسال مباشر لمستخدم (رسوم، قفل حساب، …) ─────────────────────────

    /**
     * يبعت لمستخدم عبر البوابة: إيميل (بالقالب القائم عبر $emailSender) + SMS لو الوضع/تفضيلاته بتسمح.
     * ساعات الهدوء: لو الـ SMS مؤهّل بس الوقت جوه ساعات الهدوء (والغرض مش حرج) → الإيميل يمشي دلوقتي والـ SMS يتأجّل في الطابور.
     *
     * @param Closure|null $emailSender يرجّع bool — لو null بنبعت إيميل إشعار عام (emailTitle/emailBody/emailLink)
     */
    public function toUser(
        int $userId,
        string $purpose,
        string $smsCategory,
        string $locale,
        ?string $smsText,
        ?Closure $emailSender = null,
        string $priority = 'normal',
        ?string $email = null,
        ?string $name = null,
        ?string $emailTitle = null,
        ?string $emailBody = null,
        ?string $emailLink = null,
        ?string $templateKey = null,
    ): CommResult {
        $user = $this->userRow($userId);
        $email = $email ?: ($user->email ?? null);
        $hasEmail = $email && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        $smsOk = $user && $smsText && $this->canSms($user, $smsCategory, $purpose, $priority);
        $deferSms = false;

        if ($smsOk && !$this->bypassQuiet($purpose, $priority) && $this->quietUntil($userId, now())->gt(now())) {
            $smsOk = false;
            $deferSms = true;
        }
        $uniId = OtpDelivery::universityIdFor($userId);
        $mode = $this->effectiveMode($purpose, $smsOk, (bool) $hasEmail, $uniId);

        $res = $this->gateway->send(new CommRequest(
            purpose: $purpose,
            mode: $mode,
            userId: $userId,
            email: $hasEmail ? $email : null,
            phone: $smsOk ? OtpDelivery::verifiedPhone($user) : null,
            name: $name ?? (string) ($user->full_name ?? ''),
            locale: $locale === 'en' ? 'en' : 'ar',
            universityId: $uniId,
            smsText: $smsText,
            emailTitle: $emailTitle,
            emailBody: $emailBody,
            emailLink: $emailLink,
            emailSender: $emailSender,
            templateKey: $templateKey,
        ));

        if ($deferSms && $user && $smsText) {
            $this->enqueueRaw((int) $user->id, $purpose, $smsCategory, $priority, $smsText, $locale, $uniId);
        }

        return $res;
    }

    /** إشعار إيميل عام (title/body/link) عبر البوابة — بديل مباشر لـ MailService::sendNotificationEmail. بيرجّع نجح ولا لأ، ومبيرميش استثناء. */
    public function notice(string $purpose, string $toEmail, string $name, string $title, ?string $body, ?string $link, string $locale = 'ar', ?int $userId = null, ?string $smsCategory = null, string $priority = 'normal'): bool
    {
        try {
            $uni = $userId ? OtpDelivery::universityIdFor($userId) : null;
            $smsText = self::smsTextFor($title, $body, $locale, $uni, $smsCategory);
            // البند 4: قالب إيميل مخصّص (عنوان/نص) للإشعار لو الجامعة أو الأدمن عملوه — غير كده الإيميل زي ما هو.
            $tpl = app(CommTemplateService::class)->emailFor('notify.' . ($smsCategory ?: 'generic'), $locale, ['title' => $title, 'body' => (string) $body, 'name' => $name], $uni, 'notify.generic');
            if ($tpl) {
                $title = $tpl['subject'] ?? $title;
                $body = $tpl['body'] ?? $body;
            }
            if ($userId && $smsCategory) {
                return $this->toUser($userId, $purpose, $smsCategory, $locale, $smsText, null, $priority, $toEmail, $name, $title, $body, $link, 'notify.' . $smsCategory)->ok;
            }

            return $this->gateway->send(new CommRequest(
                purpose: $purpose, mode: 'email', userId: $userId, email: $toEmail, name: $name, locale: $locale === 'en' ? 'en' : 'ar',
                emailTitle: $title, emailBody: $body, emailLink: $link, templateKey: 'notify.generic',
            ))->ok;
        } catch (Throwable $e) {
            Log::warning('CommNotifier::notice failed', ['purpose' => $purpose, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * إيميل بقالب مخصوص لعنوان (مش بالضرورة مستخدم) عبر البوابة — للطوابير والتصعيد الأمني وأمثالهم.
     * لو البوابة نفسها وقعت قبل ما تستدعي المرسل (مثلًا جدول السجل مش موجود) بنبعت مباشرة بدل ما الإيميل يضيع.
     */
    public function emailVia(string $purpose, string $toEmail, Closure $emailSender, string $locale = 'en', ?int $userId = null): bool
    {
        $called = false;
        $wrapped = function () use ($emailSender, &$called) {
            $called = true;

            return $emailSender();
        };
        try {
            $ok = $this->gateway->send(new CommRequest(
                purpose: $purpose, mode: 'email', userId: $userId, email: $toEmail, locale: $locale === 'en' ? 'en' : 'ar', emailSender: $wrapped,
            ))->ok;
        } catch (Throwable $e) {
            Log::warning('CommNotifier::emailVia gateway failed', ['purpose' => $purpose, 'error' => $e->getMessage()]);
            $ok = false;
        }
        if (!$called) {
            try {
                return (bool) $emailSender();
            } catch (Throwable $e) {
                Log::warning('CommNotifier::emailVia direct send failed', ['purpose' => $purpose, 'error' => $e->getMessage()]);

                return false;
            }
        }

        return $ok;
    }

    /** SMS لرقم خام (مناوب/أدمن بيحدّده بنفسه) عبر البوابة. */
    public function smsVia(string $purpose, string $phone, string $text, string $locale = 'en', ?int $universityId = null, ?string $templateKey = null): CommResult
    {
        return $this->gateway->send(new CommRequest(
            purpose: $purpose, mode: 'sms', phone: $phone, locale: $locale === 'en' ? 'en' : 'ar', universityId: $universityId, smsText: $text, templateKey: $templateKey,
        ));
    }

    private function enqueueRaw(int $userId, string $purpose, string $smsCategory, string $priority, string $text, string $locale, ?int $uniId): void
    {
        try {
            DB::table('notification_sms_queue')->insert([
                'user_id' => $userId, 'notification_id' => null, 'purpose' => $purpose, 'sms_category' => $smsCategory, 'priority' => $priority,
                'body' => $text, 'locale' => $locale === 'en' ? 'en' : 'ar', 'university_id' => $uniId, 'status' => 'pending', 'attempts' => 0,
                'max_attempts' => (int) config('comms.notify.sms_max_attempts', 3),
                'next_attempt_at' => $this->quietUntil($userId, now()),
                'expires_at' => now()->addHours(max(1, (int) config('comms.notify.sms_expire_hours', 12))),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('CommNotifier::enqueueRaw failed', ['error' => $e->getMessage()]);
        }
    }
}
