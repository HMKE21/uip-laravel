<?php

namespace App\Services;

use App\Repositories\SecurityPolicyRepository;

/**
 * سياسة IP (Security > Policies > Network access > IP restrictions): disabled | allowlist | denylist، عناوين مفردة أو CIDR
 * (IPv4 و IPv6 بمطابقة بايت ببايت عبر NetworkControlService، و ::ffff:1.2.3.4 بيتحوّل لـ IPv4).
 *
 * بتتطبّق على كل ريكوست من NetworkAccessService (اللي بينادي عليه UipNetworkRestrictionMiddleware لمسارات /api/* و
 * UipGlobalNetworkGuardMiddleware لباقي المسارات) — مش بس اللوجين. IP فاضي أو مش مفهوم تحت سياسة شغّالة = مرفوض.
 * قائمة الموثوقين (Security > Network control) بتتخطّى السياسة دي بالكامل (قرار صريح من الأدمن).
 */
class IpRestrictionPolicyService
{
    private const POLICY_KEY = 'ip_restriction.policy';

    private const DEFAULTS = [
        'mode'      => 'disabled',
        'allowlist' => [],
        'denylist'  => [],
    ];

    public function __construct(
        private SecurityPolicyRepository $policies,
        private AuditLogService $auditLog
    ) {
    }

    /** @return array{mode:string,allowlist:string[],denylist:string[]} */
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
        $policy['allowlist'] = array_values(array_filter((array) $policy['allowlist']));
        $policy['denylist'] = array_values(array_filter((array) $policy['denylist']));
        return $policy;
    }

    /** @throws \InvalidArgumentException on bad input */
    public function updatePolicy(array $input, $adminUserId, ?string $ip = null): array
    {
        $before = $this->getPolicy();

        $mode = (string) ($input['mode'] ?? 'disabled');
        if (!in_array($mode, ['disabled', 'allowlist', 'denylist'], true)) {
            throw new \InvalidArgumentException('Invalid IP restriction mode.');
        }

        $allowlist = $this->parseEntries((string) ($input['allowlist'] ?? ''));
        $denylist = $this->parseEntries((string) ($input['denylist'] ?? ''));

        if ($mode === 'allowlist' && !$allowlist) {
            throw new \InvalidArgumentException('Add at least one IP/CIDR range before enabling allowlist mode.');
        }
        if ($mode === 'denylist' && !$denylist) {
            throw new \InvalidArgumentException('Add at least one IP/CIDR range before enabling denylist mode.');
        }

        $policy = ['mode' => $mode, 'allowlist' => $allowlist, 'denylist' => $denylist];

        // حماية الأدمن من قفل نفسه: عنوانه الحالي لازم يفضل مسموح بالسياسة الجديدة.
        if ($ip && !$this->allowsWith($policy, self::normalizeIp($ip) ?? $ip)) {
            throw new \InvalidArgumentException(
                "This policy would block your current IP address ({$ip}) and you would lose access. Add your address to the allowlist (or remove it from the denylist) first."
            );
        }

        $saved = $this->policies->updateValue(self::POLICY_KEY, json_encode($policy, JSON_UNESCAPED_UNICODE), $adminUserId);
        if (!$saved) {
            throw new \RuntimeException('Could not save the IP restriction policy.');
        }

        $this->auditLog->record($adminUserId, 'security_policy.ip_restriction_updated', 'SecurityPolicy', null, $before, $policy, $ip);

        return $policy;
    }

    /**
     * True = هذا العنوان مسموح له يكمل، حسب السياسة الحالية.
     * عنوان فاضي أو مش مفهوم تحت سياسة شغّالة = مرفوض (قبل كده كان بيعدّي، وده ثغرة تخطّي).
     */
    public function isAllowed(string $ip): bool
    {
        $policy = $this->getPolicy();
        if ($policy['mode'] === 'disabled') {
            return true;
        }
        $norm = self::normalizeIp($ip);
        if ($norm === null) {
            return false;
        }

        return $this->allowsWith($policy, $norm);
    }

    /** IP موحّد الشكل: IPv6 مختصر وصغير، و ::ffff:1.2.3.4 بيتحوّل لـ IPv4. null لو مش IP. */
    public static function normalizeIp(string $ip): ?string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return null;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
            $bin = substr($bin, 12);
        }

        return (string) inet_ntop($bin);
    }

    private function allowsWith(array $policy, string $ip): bool
    {
        if ($policy['mode'] === 'allowlist') {
            return $this->matchesAny($ip, $policy['allowlist']);
        }
        if ($policy['mode'] === 'denylist') {
            return !$this->matchesAny($ip, $policy['denylist']);
        }

        return true;
    }

    /** @param string[] $entries */
    private function matchesAny(string $ip, array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($this->matches($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    /** IPv4 و IPv6، عنوان مفرد أو CIDR (نفس مطابقة قائمة الموثوقين: بايت ببايت، من غير مقارنة نصوص). */
    private function matches(string $ip, string $entry): bool
    {
        $entry = trim($entry);
        if ($entry === '' || $ip === '') {
            return false;
        }
        $entry = NetworkControlService::normalizeEntry($entry);
        if (!NetworkControlService::validEntry($entry)) {
            return false;
        }

        return NetworkControlService::matches($ip, $entry);
    }

    /** @return string[] */
    private function parseEntries(string $raw): array
    {
        $entries = array_map('trim', preg_split('/[,\n\r;\s]+/u', $raw) ?: []);
        $entries = array_values(array_unique(array_filter($entries, static fn ($e) => $e !== '')));

        foreach ($entries as $entry) {
            if (!NetworkControlService::validEntry($entry)) {
                throw new \InvalidArgumentException("\"{$entry}\" is not a valid IP address or CIDR range.");
            }
        }

        return array_values(array_unique(array_map([NetworkControlService::class, 'normalizeEntry'], $entries)));
    }
}
