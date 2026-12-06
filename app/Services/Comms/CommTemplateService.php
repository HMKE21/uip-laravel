<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * UIPE Communication Gateway — البند 4: قوالب الرسايل (عربي/إنجليزي لكل حدث) مع override لكل جامعة.
 *
 * ترتيب اختيار القالب (أول واحد مفعّل وفيه نص):
 *   قالب الجامعة للحدث → قالب الجامعة للحدث الاحتياطي → القالب العام للحدث → القالب العام للحدث الاحتياطي → الافتراضي في الكتالوج.
 * الحدث الاحتياطي بيستخدم في الإشعارات (notify.exams ← notify.generic).
 *
 * smsFor()/emailFor() مبيرموش استثناء: لو أي حاجة وقعت (جدول مش موجود مثلًا) بنرجع للنص الافتراضي، ولو حتى ده فشل بنرجع null
 * والمُستدعي بيكمّل بالنص القديم بتاعه.
 */
class CommTemplateService
{
    private const CACHE_TTL = 60;
    private const MAX_SMS_CHARS = 480;
    private const MAX_SUBJECT_CHARS = 200;
    private const MAX_EMAIL_BODY_CHARS = 4000;

    public function __construct(private CommTenantService $tenants)
    {
    }

    // ───────────────────────── الصيغة (render) ─────────────────────────

    /**
     * يملّى القالب بالمتغيرات. {var} بيتبدّل مرة واحدة (قيمة المتغير مبتتعالجش تاني)، و[[ ... ]] بيتشال لو أي متغير جواه فاضي.
     *
     * @param array<string,scalar|null> $vars
     */
    public static function render(string $template, array $vars): string
    {
        $clean = [];
        foreach ($vars as $k => $v) {
            $s = trim((string) $v);
            $clean[(string) $k] = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $s) ?? $s);
        }

        $out = preg_replace_callback('/\[\[(.*?)\]\]/us', function (array $m) use ($clean) {
            if (preg_match_all('/\{([a-z_][a-z0-9_]*)\}/', $m[1], $names)) {
                foreach ($names[1] as $n) {
                    if (($clean[$n] ?? '') === '') {
                        return '';
                    }
                }
            }

            return $m[1];
        }, $template) ?? $template;

        $out = preg_replace_callback('/\{([a-z_][a-z0-9_]*)\}/', fn (array $m) => $clean[$m[1]] ?? '', $out) ?? $out;
        $out = preg_replace('/[ \t]{2,}/u', ' ', $out) ?? $out;

        return trim($out);
    }

    /** @return string[] أسماء المتغيرات المستخدمة في نص. */
    public static function usedVars(string $text): array
    {
        preg_match_all('/\{([a-z_][a-z0-9_]*)\}/', $text, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    // ───────────────────────── التحقق ─────────────────────────

    /**
     * @return array{errors:array<int,array{code:string,detail:string}>,warnings:array<int,array{code:string,detail:string}>}
     */
    public function validate(string $eventKey, ?string $sms, ?string $subject, ?string $body, string $locale = 'ar'): array
    {
        $errors = [];
        $warnings = [];
        $event = CommTemplateCatalog::get($eventKey);
        if (!$event) {
            return ['errors' => [['code' => 'unknown_event', 'detail' => $eventKey]], 'warnings' => []];
        }
        $allowed = array_keys(CommTemplateCatalog::varsFor($eventKey));

        $texts = ['sms_body' => [$sms, self::MAX_SMS_CHARS], 'email_subject' => [$subject, self::MAX_SUBJECT_CHARS], 'email_body' => [$body, self::MAX_EMAIL_BODY_CHARS]];
        foreach ($texts as $field => [$text, $max]) {
            if ($text === null || $text === '') {
                continue;
            }
            if (in_array($field, ['email_subject', 'email_body'], true) && empty($event['email'])) {
                $errors[] = ['code' => 'email_not_supported', 'detail' => $field];

                continue;
            }
            if (mb_strlen($text) > $max) {
                $errors[] = ['code' => 'too_long', 'detail' => "{$field} (max {$max})"];
            }
            if (!self::balanced($text)) {
                $errors[] = ['code' => 'bad_optional_block', 'detail' => $field];
            }
            $unknown = array_values(array_diff(self::usedVars($text), $allowed));
            if ($unknown) {
                $errors[] = ['code' => 'unknown_variable', 'detail' => $field . ': ' . implode(', ', array_map(fn ($v) => '{' . $v . '}', $unknown))];
            }
            $stripped = preg_replace('/\{[a-z_][a-z0-9_]*\}|\[\[|\]\]/', '', $text) ?? $text;
            if (str_contains($stripped, '{') || str_contains($stripped, '}')) {
                $errors[] = ['code' => 'stray_brace', 'detail' => $field];
            }
        }

        if ($sms !== null && $sms !== '') {
            foreach ((array) $event['required'] as $req) {
                if (!in_array($req, self::usedVars($sms), true)) {
                    $errors[] = ['code' => 'missing_required_variable', 'detail' => '{' . $req . '}'];
                }
            }
            if (!$errors) {
                $m = SmsText::measure(self::render($sms, CommTemplateCatalog::sample($eventKey)));
                $maxSeg = (int) config('comms.sms.max_segments', 4);
                if ($m['segments'] > $maxSeg) {
                    $errors[] = ['code' => 'too_many_segments', 'detail' => "{$m['segments']} segments (max {$maxSeg})"];
                } elseif ($m['segments'] > 1) {
                    $warnings[] = ['code' => 'multi_segment', 'detail' => "{$m['segments']} segments ({$m['encoding']})"];
                }
                if (!empty($event['secret']) && preg_match('~https?://~i', $sms) === 1) {
                    $warnings[] = ['code' => 'link_in_otp', 'detail' => 'Links in verification-code messages are a phishing risk.'];
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** [[ ]] متوازنة ومن غير تداخل. */
    private static function balanced(string $t): bool
    {
        $depth = 0;
        foreach (preg_split('/(\[\[|\]\])/', $t, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $tok) {
            if ($tok === '[[') {
                $depth++;
                if ($depth > 1) {
                    return false;
                }
            } elseif ($tok === ']]') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    // ───────────────────────── اختيار القالب ─────────────────────────

    /** صف قالب مخصّص (مفعّل أو لا) لنطاق واحد، مع كاش قصير. @return array<string,mixed>|null */
    private function row(?int $uni, string $event, string $locale): ?array
    {
        try {
            $raw = Cache::remember(self::cacheKey($uni, $event, $locale), self::CACHE_TTL, function () use ($uni, $event, $locale) {
                $r = DB::table('comm_templates')->where('event_key', $event)->where('locale', $locale)
                    ->when($uni, fn ($q) => $q->where('university_id', $uni), fn ($q) => $q->whereNull('university_id'))->first();

                return $r ? (array) $r : [];
            });
        } catch (Throwable) {
            return null;
        }

        return $raw ?: null;
    }

    private static function cacheKey(?int $uni, string $event, string $locale): string
    {
        return 'comm_tpl:v1:' . ($uni ?: 0) . ':' . $event . ':' . $locale;
    }

    /**
     * صفوف القوالب المخصّصة المفعّلة بترتيب الأولوية.
     *
     * @return array<int,array<string,mixed>>
     */
    private function chain(?int $uni, string $event, string $locale, ?string $fallback): array
    {
        $scopes = $uni ? [$uni, null] : [null];
        $events = $fallback && $fallback !== $event ? [$event, $fallback] : [$event];
        $rows = [];
        foreach ($scopes as $s) {
            foreach ($events as $e) {
                $r = $this->row($s, $e, $locale);
                if ($r && !empty($r['enabled'])) {
                    $rows[] = $r;
                }
            }
        }

        return $rows;
    }

    /**
     * نص الـ SMS الجاهز (بعد التعبئة). null = معرفناش نبنيه → المُستدعي يستخدم نصه القديم.
     *
     * @param array<string,scalar|null> $vars
     */
    public function smsFor(string $event, string $locale, array $vars, ?int $uni = null, ?string $fallbackEvent = null): ?string
    {
        try {
            $locale = $locale === 'en' ? 'en' : 'ar';
            if (!CommTemplateCatalog::has($event)) {
                return null;
            }
            $vars += ['brand' => $this->tenants->brand($uni, $locale)];

            foreach ($this->chain($uni, $event, $locale, $fallbackEvent) as $r) {
                if (trim((string) ($r['sms_body'] ?? '')) !== '') {
                    $out = self::render((string) $r['sms_body'], $vars);
                    if ($out !== '') {
                        return $out;
                    }
                }
            }
            $def = CommTemplateCatalog::defaults($event, $locale)['sms'] ?? null;
            $out = $def ? self::render($def, $vars) : '';

            return $out !== '' ? $out : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * عنوان/نص الإيميل لو فيه قالب مخصّص (غير الافتراضي) — غير كده null والإيميل يمشي بعنوانه ونصه الأصليين.
     *
     * @param array<string,scalar|null> $vars
     * @return array{subject:?string,body:?string}|null
     */
    public function emailFor(string $event, string $locale, array $vars, ?int $uni = null, ?string $fallbackEvent = null): ?array
    {
        try {
            $locale = $locale === 'en' ? 'en' : 'ar';
            $meta = CommTemplateCatalog::get($event);
            if (!$meta || empty($meta['email'])) {
                return null;
            }
            $vars += ['brand' => $this->tenants->brand($uni, $locale)];
            $subject = $body = null;
            foreach ($this->chain($uni, $event, $locale, $fallbackEvent) as $r) {
                if ($subject === null && trim((string) ($r['email_subject'] ?? '')) !== '') {
                    $subject = self::render((string) $r['email_subject'], $vars);
                }
                if ($body === null && trim((string) ($r['email_body'] ?? '')) !== '') {
                    $body = self::render((string) $r['email_body'], $vars);
                }
            }
            $subject = $subject === '' ? null : $subject;
            $body = $body === '' ? null : $body;

            return ($subject === null && $body === null) ? null : ['subject' => $subject, 'body' => $body];
        } catch (Throwable) {
            return null;
        }
    }

    // ───────────────────────── الإدارة (API) ─────────────────────────

    /**
     * كل القوالب الفعّالة لنطاق (عام أو جامعة) — لكل حدث ولغة: النص الفعّال ومصدره + المخصّص + الافتراضي + معاينة بقيم عيّنة.
     *
     * @return array<int,array<string,mixed>>
     */
    public function listEffective(?int $uni, ?string $group = null): array
    {
        $own = [];
        $global = [];
        try {
            $q = DB::table('comm_templates');
            $rows = $uni
                ? $q->where(fn ($w) => $w->where('university_id', $uni)->orWhereNull('university_id'))->get()
                : $q->whereNull('university_id')->get();
            foreach ($rows as $r) {
                $k = $r->event_key . '|' . $r->locale;
                if ($uni && (int) $r->university_id === $uni) {
                    $own[$k] = $r;
                } elseif ($r->university_id === null) {
                    $global[$k] = $r;
                }
            }
        } catch (Throwable) {
            // الجدول لسه مش موجود → كله افتراضي.
        }
        // للنطاق العام: "own" هو صف العام نفسه.
        if (!$uni) {
            $own = $global;
            $global = [];
        }

        $out = [];
        foreach (CommTemplateCatalog::all() as $key => $ev) {
            if ($group && $ev['group'] !== $group) {
                continue;
            }
            foreach (CommTemplateCatalog::LOCALES as $loc) {
                $k = $key . '|' . $loc;
                $o = $own[$k] ?? null;
                $g = $global[$k] ?? null;
                $def = CommTemplateCatalog::defaults($key, $loc);

                $pick = function (string $field, string $defField) use ($o, $g, $def) {
                    foreach ([$o, $g] as $r) {
                        if ($r && $r->enabled && trim((string) ($r->{$field} ?? '')) !== '') {
                            return [(string) $r->{$field}, $r === $o ? 'custom' : 'global'];
                        }
                    }

                    return [$def[$defField], 'default'];
                };
                [$sms, $smsSrc] = $pick('sms_body', 'sms');
                [$subject] = $pick('email_subject', 'email_subject');
                [$body] = $pick('email_body', 'email_body');

                $sample = CommTemplateCatalog::sample($key);
                $sample['brand'] = $this->tenants->brand($uni, $loc);
                $rendered = $sms ? self::render($sms, $sample) : '';

                $out[] = [
                    'event_key' => $key,
                    'group' => $ev['group'],
                    'label' => $ev['label'],
                    'locale' => $loc,
                    'secret' => (bool) $ev['secret'],
                    'email_supported' => (bool) $ev['email'],
                    'required' => $ev['required'],
                    'source' => $smsSrc,
                    'sms_body' => $sms,
                    'email_subject' => !empty($ev['email']) ? $subject : null,
                    'email_body' => !empty($ev['email']) ? $body : null,
                    'custom' => $o ? [
                        'sms_body' => $o->sms_body, 'email_subject' => $o->email_subject, 'email_body' => $o->email_body,
                        'enabled' => (bool) $o->enabled, 'updated_at' => $o->updated_at,
                    ] : null,
                    'default' => ['sms_body' => $def['sms'], 'email_subject' => $def['email_subject'], 'email_body' => $def['email_body']],
                    'preview' => ['sms' => $rendered] + ($rendered !== '' ? SmsText::measure($rendered) : ['encoding' => 'gsm7', 'length' => 0, 'segments' => 0]),
                ];
            }
        }

        return $out;
    }

    /** وصف الأحداث ومتغيراتها (للمحرّر في الواجهة). */
    public function catalog(): array
    {
        $events = [];
        foreach (CommTemplateCatalog::all() as $key => $ev) {
            $vars = [];
            foreach (CommTemplateCatalog::varsFor($key) as $name => $meta) {
                $vars[] = ['name' => $name, 'label' => ['ar' => $meta['ar'], 'en' => $meta['en']], 'sample' => $meta['sample']];
            }
            $events[] = [
                'event_key' => $key, 'group' => $ev['group'], 'label' => $ev['label'], 'secret' => (bool) $ev['secret'],
                'email_supported' => (bool) $ev['email'], 'required' => $ev['required'], 'variables' => $vars,
            ];
        }

        return [
            'events' => $events,
            'groups' => CommTemplateCatalog::groups(),
            'locales' => CommTemplateCatalog::LOCALES,
            'syntax' => ['variable' => '{name}', 'optional_block' => '[[ text with {name} ]]'],
            'limits' => ['sms_chars' => self::MAX_SMS_CHARS, 'max_segments' => (int) config('comms.sms.max_segments', 4)],
        ];
    }

    /**
     * معاينة من غير حفظ: بيستخدم المسودة (لو اتبعتت) أو النص الفعّال الحالي، مع قيم عيّنة (ويتغطّى بـ vars اللي الواجهة تبعتها).
     *
     * @param array{sms_body?:?string,email_subject?:?string,email_body?:?string} $draft
     * @param array<string,scalar|null> $vars
     * @return array<string,mixed>
     */
    public function preview(string $event, string $locale, ?int $uni, array $draft, array $vars = []): array
    {
        $locale = $locale === 'en' ? 'en' : 'ar';
        if (!CommTemplateCatalog::has($event)) {
            return ['ok' => false, 'errors' => [['code' => 'unknown_event', 'detail' => $event]], 'warnings' => []];
        }
        $effective = null;
        foreach ($this->listEffective($uni) as $e) {
            if ($e['event_key'] === $event && $e['locale'] === $locale) {
                $effective = $e;
                break;
            }
        }
        $sms = array_key_exists('sms_body', $draft) ? $draft['sms_body'] : ($effective['sms_body'] ?? null);
        $subject = array_key_exists('email_subject', $draft) ? $draft['email_subject'] : ($effective['email_subject'] ?? null);
        $body = array_key_exists('email_body', $draft) ? $draft['email_body'] : ($effective['email_body'] ?? null);

        $sample = CommTemplateCatalog::sample($event);
        $sample['brand'] = $this->tenants->brand($uni, $locale);
        foreach ($vars as $k => $v) {
            if (array_key_exists((string) $k, $sample) && is_scalar($v)) {
                $sample[(string) $k] = mb_substr((string) $v, 0, 200);
            }
        }

        $check = $this->validate($event, $sms, $subject, $body, $locale);
        $smsOut = ($sms !== null && $sms !== '') ? self::render($sms, $sample) : null;

        return [
            'ok' => !$check['errors'],
            'errors' => $check['errors'],
            'warnings' => $check['warnings'],
            'sms' => $smsOut,
            'sms_info' => $smsOut !== null ? SmsText::measure($smsOut) : null,
            'email_subject' => ($subject !== null && $subject !== '') ? self::render($subject, $sample) : null,
            'email_body' => ($body !== null && $body !== '') ? self::render($body, $sample) : null,
            'variables_used' => $sample,
        ];
    }

    /**
     * يحفظ قالب مخصّص (upsert). الحقول اللي مش في $in بتفضل زي ما هي؛ null/فاضي = يشيل التخصيص للحقل ده.
     *
     * @param array<string,mixed> $in sms_body, email_subject, email_body, enabled
     * @return array{ok:bool,error:?string,errors?:array,warnings?:array}
     */
    public function save(?int $uni, string $event, string $locale, array $in, ?int $byUserId): array
    {
        if (!in_array($locale, CommTemplateCatalog::LOCALES, true)) {
            return ['ok' => false, 'error' => 'Locale must be ar or en.'];
        }
        if (!CommTemplateCatalog::has($event)) {
            return ['ok' => false, 'error' => 'Unknown template event.'];
        }
        $existing = DB::table('comm_templates')->where('event_key', $event)->where('locale', $locale)
            ->when($uni, fn ($q) => $q->where('university_id', $uni), fn ($q) => $q->whereNull('university_id'))->first();

        $norm = fn ($v) => ($v === null || trim((string) $v) === '') ? null : trim(strip_tags((string) $v));
        $sms = array_key_exists('sms_body', $in) ? $norm($in['sms_body']) : ($existing->sms_body ?? null);
        $subject = array_key_exists('email_subject', $in) ? $norm($in['email_subject']) : ($existing->email_subject ?? null);
        $body = array_key_exists('email_body', $in) ? $norm($in['email_body']) : ($existing->email_body ?? null);

        $check = $this->validate($event, $sms, $subject, $body, $locale);
        if ($check['errors']) {
            $first = $check['errors'][0];

            return ['ok' => false, 'error' => "Invalid template: {$first['code']} ({$first['detail']}).", 'errors' => $check['errors'], 'warnings' => $check['warnings']];
        }
        if ($sms === null && $subject === null && $body === null) {
            return ['ok' => false, 'error' => 'Nothing to save — all fields are empty (use DELETE to revert to the default).'];
        }

        $row = [
            'sms_body' => $sms, 'email_subject' => $subject, 'email_body' => $body,
            'enabled' => array_key_exists('enabled', $in) ? filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN) : ($existing ? (bool) $existing->enabled : true),
            'updated_by_user_id' => $byUserId, 'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('comm_templates')->where('id', $existing->id)->update($row);
        } else {
            DB::table('comm_templates')->insert($row + ['university_id' => $uni, 'event_key' => $event, 'locale' => $locale, 'created_at' => now()]);
        }
        Cache::forget(self::cacheKey($uni, $event, $locale));

        return ['ok' => true, 'error' => null, 'warnings' => $check['warnings']];
    }

    /** يمسح التخصيص (بيرجع للقالب الأعلى: العام ثم الافتراضي). */
    public function remove(?int $uni, string $event, string $locale): bool
    {
        $n = DB::table('comm_templates')->where('event_key', $event)->where('locale', $locale)
            ->when($uni, fn ($q) => $q->where('university_id', $uni), fn ($q) => $q->whereNull('university_id'))->delete();
        Cache::forget(self::cacheKey($uni, $event, $locale));

        return $n > 0;
    }
}
