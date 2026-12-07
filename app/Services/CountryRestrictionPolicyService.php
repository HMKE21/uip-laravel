<?php

namespace App\Services;

use App\Repositories\SecurityPolicyRepository;

/**
 * سياسة الدول (Security > Policies > Network access > Country restrictions) — بتتطبّق على كل ريكوست من
 * UipNetworkRestrictionMiddleware (مسارات /api/*) و UipGlobalNetworkGuardMiddleware (باقي المسارات).
 *
 * مصدر الدولة (بالترتيب):
 *   1) دولة Vercel edge الموقّعة (UipTrustedClientIpMiddleware => request attribute `uip_edge_country`): من غير أي API خارجي،
 *      فمابتقعش ومابتتأخرش. بتتستخدم بس لو COUNTRY_TRUST_EDGE=true وجاية بتوقيع HMAC صحيح.
 *   2) GeoIpService (مزوّدين خارجيين + كاش). ممكن يفشل (rate limit / timeout) => "دولة غير معروفة".
 *
 * دولة غير معروفة (الإصلاح الأمني):
 *   - وضع "سماح فقط" (allowlist): ارفض دايمًا (security.country.allowlist_fail_closed = true افتراضيًا) حتى لو "فتح آمن" شغّال.
 *     قبل كده "فتح آمن" كان بيخلّي أي حد برّه البلد المسموحة يعدّي لما الـ GeoIP يفشل — وده بالظبط ثغرة "أي IP برّه مصر بيدخل".
 *   - وضع "حظر" (denylist): بيتبع زرار "فتح آمن" بالظبط (الافتراضي دلوقتي: مقفول = ارفض).
 */
class CountryRestrictionPolicyService
{
    private const POLICY_KEY = 'country_restriction.policy';

    private const DEFAULTS = [
        'mode'              => 'disabled',
        'allowed_countries' => [],
        'blocked_countries' => [],
        'fail_open'         => false,
    ];

    /** أكواد مش دول حقيقية بترجّعها بعض الـ CDNs (غير معروف / Tor). */
    private const NON_COUNTRY_CODES = ['XX', 'T1', 'ZZ', 'A1', 'A2', 'O1'];

    public function __construct(
        private SecurityPolicyRepository $policies,
        private GeoIpService $geoIp,
        private AuditLogService $auditLog
    ) {
    }

    /** @return array{mode:string,allowed_countries:string[],blocked_countries:string[],fail_open:bool} */
    public function getPolicy(): array
    {
        $row = $this->policies->findByKey(self::POLICY_KEY);
        $stored = [];
        if ($row) {
            $decoded = json_decode((string) $row->value, true);
            if (is_array($decoded)) {
                $stored = $decoded;
            }
        }
        $policy = array_merge(self::DEFAULTS, $stored);
        if (!in_array($policy['mode'], ['disabled', 'allowlist', 'denylist'], true)) {
            // قيمة مخزّنة تالفة: مانفتحش المنصة بالغلط ولا نقفلها على الكل — نرجع لـ disabled زي ما اتعرّف.
            $policy['mode'] = 'disabled';
        }
        $policy['allowed_countries'] = self::upperList((array) $policy['allowed_countries']);
        $policy['blocked_countries'] = self::upperList((array) $policy['blocked_countries']);
        $policy['fail_open'] = (bool) $policy['fail_open'];

        return $policy;
    }

    /** @throws \InvalidArgumentException on bad input */
    public function updatePolicy(array $input, $adminUserId, ?string $ip = null): array
    {
        $before = $this->getPolicy();

        $mode = (string) ($input['mode'] ?? 'disabled');
        if (!in_array($mode, ['disabled', 'allowlist', 'denylist'], true)) {
            throw new \InvalidArgumentException('Invalid country restriction mode.');
        }

        $allowed = $this->parseCodes((string) $this->listInput($input['allowed_countries'] ?? ''));
        $blocked = $this->parseCodes((string) $this->listInput($input['blocked_countries'] ?? ''));

        if ($mode === 'allowlist' && !$allowed) {
            throw new \InvalidArgumentException('Add at least one country code before enabling allowlist mode.');
        }
        if ($mode === 'denylist' && !$blocked) {
            throw new \InvalidArgumentException('Add at least one country code before enabling denylist mode.');
        }

        $failOpen = !empty($input['fail_open']);
        if ($mode === 'allowlist' && self::allowlistFailClosed()) {
            // في "سماح فقط" الدولة المجهولة مرفوضة دايمًا — منخزّنش قيمة بتقول عكس اللي بيتنفّذ فعلًا.
            $failOpen = false;
        }

        $policy = [
            'mode'              => $mode,
            'allowed_countries' => $allowed,
            'blocked_countries' => $blocked,
            'fail_open'         => $failOpen,
        ];

        // حماية الأدمن من قفل نفسه: بلده الحالية لازم تفضل مسموحة بالسياسة الجديدة.
        if ($ip && !$this->evaluateWith($policy, $ip, $this->requestEdgeCountry($ip))['allowed']) {
            throw new \InvalidArgumentException(
                'This policy would block the country you are connecting from right now (or it cannot be determined and unresolved countries are rejected) and you would lose access.'
            );
        }

        $saved = $this->policies->updateValue(self::POLICY_KEY, json_encode($policy, JSON_UNESCAPED_UNICODE), $adminUserId);
        if (!$saved) {
            throw new \RuntimeException('Could not save the country restriction policy.');
        }

        $this->auditLog->record($adminUserId, 'security_policy.country_restriction_updated', 'SecurityPolicy', null, $before, $policy, $ip);

        return $policy;
    }

    /**
     * @param string|null $edgeCountry دولة Vercel الموقّعة (لو متاحة). لو null بنقراها من الريكوست الحالي لو الـ IP هو نفسه.
     * @return array{allowed:bool,reason:string,country_code:?string,source:?string} reason
     *         واحدة من 'disabled', 'resolved', 'unresolved_fail_open', 'unresolved_fail_closed'.
     */
    public function evaluate(string $ip, ?string $edgeCountry = null): array
    {
        return $this->evaluateWith($this->getPolicy(), $ip, $edgeCountry ?? $this->requestEdgeCountry($ip));
    }

    private function evaluateWith(array $policy, string $ip, ?string $edgeCountry = null): array
    {
        if ($policy['mode'] === 'disabled') {
            return ['allowed' => true, 'reason' => 'disabled', 'country_code' => null, 'source' => null];
        }

        [$code, $source] = $this->resolveCountry($ip, $edgeCountry);

        if ($code === null) {
            $failOpen = (bool) $policy['fail_open'];
            if ($policy['mode'] === 'allowlist' && self::allowlistFailClosed()) {
                $failOpen = false;
            }

            return [
                'allowed'      => $failOpen,
                'reason'       => $failOpen ? 'unresolved_fail_open' : 'unresolved_fail_closed',
                'country_code' => null,
                'source'       => null,
            ];
        }

        $allowed = $policy['mode'] === 'allowlist'
            ? in_array($code, $policy['allowed_countries'], true)
            : !in_array($code, $policy['blocked_countries'], true);

        return ['allowed' => $allowed, 'reason' => 'resolved', 'country_code' => $code, 'source' => $source];
    }

    /** @return array{0:?string,1:?string} [كود الدولة, المصدر edge|geoip] */
    private function resolveCountry(string $ip, ?string $edgeCountry): array
    {
        if ($edgeCountry !== null && (bool) config('security.country.trust_edge_country', true)) {
            $edge = strtoupper(trim($edgeCountry));
            if (preg_match('/^[A-Z]{2}$/', $edge) === 1 && !in_array($edge, self::NON_COUNTRY_CODES, true)) {
                return [$edge, 'edge'];
            }
        }

        if ($ip === '') {
            return [null, null];
        }

        try {
            $lookup = $this->geoIp->resolve($ip);
        } catch (\Throwable $e) {
            return [null, null];
        }

        $code = strtoupper(trim((string) ($lookup['code'] ?? '')));
        if (($lookup['status'] ?? '') !== 'ok' || preg_match('/^[A-Z]{2}$/', $code) !== 1 || in_array($code, self::NON_COUNTRY_CODES, true)) {
            return [null, null];
        }

        return [$code, 'geoip'];
    }

    /** الدولة الموقّعة من Vercel للريكوست الحالي، بس لو الـ IP المسؤول عنه هو نفس IP الريكوست. */
    private function requestEdgeCountry(string $ip): ?string
    {
        try {
            $request = request();
            if ($request === null || (string) $request->ip() !== $ip) {
                return null;
            }
            $c = $request->attributes->get('uip_edge_country');

            return is_string($c) && $c !== '' ? $c : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function allowlistFailClosed(): bool
    {
        return (bool) config('security.country.allowlist_fail_closed', true);
    }

    /** @param array<int,mixed> $list @return string[] */
    private static function upperList(array $list): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($c) => strtoupper(trim((string) $c)),
            $list
        ), static fn ($c) => $c !== '')));
    }

    /** الفرونت بيبعت نص بفواصل، بس قبول مصفوفة كمان. */
    private function listInput(mixed $v): string
    {
        return is_array($v) ? implode(',', array_map('strval', $v)) : (string) $v;
    }

    /** @return string[] */
    private function parseCodes(string $raw): array
    {
        $codes = array_map(
            static fn ($c) => strtoupper(trim($c)),
            preg_split('/[,\n\r;\s]+/u', $raw) ?: []
        );
        $codes = array_values(array_unique(array_filter($codes, static fn ($c) => $c !== '')));

        foreach ($codes as $code) {
            if (!preg_match('/^[A-Z]{2}$/', $code)) {
                throw new \InvalidArgumentException("\"{$code}\" is not a valid 2-letter country code.");
            }
        }

        return $codes;
    }
}
