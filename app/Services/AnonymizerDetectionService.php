<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * كشف الاتصال المُخفي (VPN / Proxy / Tor / سيرفر) لعنوان IP.
 *
 * المصادر (بالترتيب):
 *   1) قائمة Tor exit nodes الرسمية (check.torproject.org/torbulkexitlist) — بتتخزّن في الكاش وبتتحدّث كل فترة.
 *   2) أعلام GeoIpService اللي بتتجمّع من المزوّدين: `proxy` (VPN/Proxy/Tor حسب المزوّد) و `hosting` (IP تابع لداتا سنتر،
 *      وده شكل معظم سيرفرات الـ VPN التجارية). النتيجة مخزّنة أصلًا في ip_geo_cache فمفيش lookup مكرر لنفس الـ IP.
 *
 * النتيجة ليها كاش قصير (anonymizer.cache_minutes) عشان كل ريكوست مايعملش lookup، و Cache::lock بيمنع تزاحم الـ lookups
 * لنفس الـ IP لما الصفحة تطلق كذا ريكوست مع بعض. لو كل المزوّدين وقعوا => الافتراضي دلوقتي fail-closed (ANONYMIZER_FAIL_OPEN=false): ماقدرناش نتأكد = بنحظر، مش بنسمح.
 * ممكن ترجّعه fail-open بـ ANONYMIZER_FAIL_OPEN=true لو عايز المنصة تفضل شغّالة وقت وقوع كل مزوّدين الـ GeoIP.
 *
 * مفيش طريقة بتكشف 100% من الـ VPN (سيرفرات VPN خاصة على IP سكني مثلًا مش بتتكشف). ده كشف "بأفضل جهد".
 * قابل للتعطيل بالكامل: ANONYMIZER_BLOCK_ENABLED=false.
 */
class AnonymizerDetectionService
{
    public const REASON_TOR = 'tor';
    public const REASON_VPN = 'vpn';
    public const REASON_DATACENTER = 'datacenter';
    public const REASON_UNVERIFIED = 'unverified';

    /**
     * أرقام ASN لشبكات داتا سنتر / سحابة / CDN / VPN معروفة (أغلب سيرفرات الـ VPN والأدوات والسكانرز بتطلع منها).
     * بتتطابق مع ASN اللي GeoIP بيرجّعه، فبتمسك العنوان حتى لو المزوّدين ماحطّوش عليه علم hosting/proxy.
     * تقدر تزوّد من .env: ANONYMIZER_EXTRA_ASNS، وتستثني: ANONYMIZER_ALLOW_ASNS.
     *
     * @var array<int,int>
     */
    public const HOSTING_ASNS = [
        // Microsoft / Azure
        8075, 8068, 8069, 12076, 3598,
        // Amazon / AWS
        16509, 14618, 8987, 7224, 38895,
        // Google Cloud
        15169, 396982, 19527,
        // Oracle / Alibaba / Tencent / IBM
        31898, 792, 45102, 37963, 45090, 132203, 36351,
        // DigitalOcean / Linode(Akamai) / Vultr / Hetzner / OVH / Contabo / Scaleway / Hostinger
        14061, 393406, 63949, 20473, 24940, 212317, 16276, 51167, 40021, 12876, 47583,
        // Leaseweb / WorldStream / Clouvider / Zenlayer / Equinix / Rackspace / Psychz / ColoCrossing / QuadraNet / Sharktech
        60781, 28753, 30633, 59253, 49981, 62240, 21859, 54825, 19994, 40676, 36352, 8100, 46844,
        // استضافة عامة
        53667, 54290, 26496, 398101, 8560, 6724, 31034, 197540, 20738, 19318, 22612, 203020, 202425, 44477, 200019, 50673, 30823,
        // CDN / Relay (Cloudflare WARP, iCloud Private Relay egress)
        13335, 54113, 20940, 16625, 36183,
        // شبكات VPN معروفة: M247 / Datacamp(CDN77) / Nord (Tefincom, PacketHub) / Proton / Mullvad
        9009, 60068, 212238, 207137, 136787, 209103, 39351,
    ];

    /** اسم شركة داتا سنتر / استضافة (فوق الـ regex الموجود في GeoIpService::consensus). */
    private const HOSTING_ORG_PATTERN = '/(amazon|\baws\b|google (cloud|llc)|microsoft|azure|digitalocean|\bovh|hetzner|linode|akamai|vultr|choopa|cloudflare|contabo|leaseweb|m247|oracle|alibaba|tencent|scaleway|hostinger|godaddy|namecheap|rackspace|softlayer|ionos|colocrossing|quadranet|datacamp|cdn77|worldstream|clouvider|hosting|datacenter|data center|\bvps\b|dedicated server|cloud)/i';

    /** اسم شركة VPN / Proxy معروفة. */
    private const VPN_ORG_PATTERN = '/(\bvpn\b|nordvpn|nordlayer|tefincom|packethub|expressvpn|proton ?(vpn|ag)|mullvad|surfshark|cyberghost|private internet access|windscribe|ipvanish|hide\.?me|tunnelbear|hotspot shield|purevpn|vyprvpn|torguard|ivacy|hidemyass|zenmate|psiphon|anonymi[sz]|\bproxy\b|proxies|residential proxy)/i';

    private const TOR_LIST_URL = 'https://check.torproject.org/torbulkexitlist';
    private const TOR_CACHE_KEY = 'anon:tor:exit-list:v1';
    private const TOR_STALE_KEY = 'anon:tor:exit-list:stale:v1';
    private const TOR_FETCH_GUARD = 'anon:tor:fetching';

    /** @var array<string,array{blocked:bool,reasons:array<int,string>,checked:bool}> ذاكرة داخل الريكوست الواحد */
    private array $memo = [];

    public function __construct(private GeoIpService $geo, private NetworkControlService $network)
    {
    }

    public function enabled(): bool
    {
        return (bool) config('security.anonymizer.enabled', true);
    }

    /** مسارات ماتتفحصش (سيرفر-لسيرفر أو لازمة لعرض صفحة الحظر نفسها). */
    public function isExemptPath(\Illuminate\Http\Request $request): bool
    {
        if ($request->isMethod('OPTIONS')) {
            return true;
        }
        $paths = (array) config('security.anonymizer.exempt_paths', []);

        return $paths !== [] && $request->is(...$paths);
    }

    /**
     * @return array{blocked:bool,reasons:array<int,string>,checked:bool}
     *         reasons: tor | vpn | datacenter | unverified. checked=false يعني ماقدرناش نتأكد (المزوّدين واقعين).
     */
    public function check(string $ip): array
    {
        $allowed = ['blocked' => false, 'reasons' => [], 'checked' => true];

        if (!$this->enabled() || $ip === '') {
            return $allowed;
        }
        // عناوين خاصة/محلية (تطوير محلي، شبكة داخلية): مفيش حاجة نفحصها.
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $allowed;
        }
        if (isset($this->memo[$ip])) {
            return $this->memo[$ip];
        }
        if ($this->isAllowListed($ip)) {
            return $this->memo[$ip] = $allowed;
        }

        $key = 'anon:verdict:v2:' . sha1($ip);
        $cached = $this->safeGet($key);
        if (is_array($cached) && isset($cached['blocked'], $cached['reasons'])) {
            return $this->memo[$ip] = $cached + ['checked' => true];
        }

        $verdict = $this->lockedCompute($ip, $key);

        return $this->memo[$ip] = $verdict;
    }

    /**
     * القرار نفسه من غير أي I/O (عشان يتختبر): الإدخال أعلام الكشف، والخرج الأسباب.
     *
     * @param array<string,mixed>|null $geo نتيجة GeoIpService::resolve (أو null لو مفيش)
     * @return array{blocked:bool,reasons:array<int,string>,checked:bool}
     */
    public static function decide(bool $isTor, ?array $geo, array $opts = []): array
    {
        $blockTor = (bool) ($opts['block_tor'] ?? true);
        $blockProxy = (bool) ($opts['block_proxy'] ?? true);
        $blockHosting = (bool) ($opts['block_hosting'] ?? true);
        $failOpen = (bool) ($opts['fail_open'] ?? true);

        $reasons = [];
        if ($isTor && $blockTor) {
            $reasons[] = self::REASON_TOR;
        }

        // 'unknown' = المزوّدين ردّوا بس مفيش أي بيانات عن العنوان (غالبًا نطاق VPN/استضافة جديد). في الوضع الصارم (fail_open=false)
        // ده مش "نضيف" — بنعتبره غير متحقَّق منه ونحظره، بدل ما يعدّي.
        $geoStatuses = $failOpen ? ['ok', 'unknown', 'local'] : ['ok', 'local'];
        $geoOk = $geo !== null && in_array($geo['status'] ?? '', $geoStatuses, true);
        if ($geoOk) {
            if (!empty($geo['proxy']) && $blockProxy) {
                $reasons[] = self::REASON_VPN;
            }
            if (!empty($geo['hosting']) && $blockHosting) {
                $reasons[] = self::REASON_DATACENTER;
            }

            // طبقة ASN / اسم المزوّد: بتمسك اللي أعلام المزوّدين فاتتها (IP داتا سنتر أو VPN من غير علم).
            if ((bool) ($opts['asn_layer'] ?? true)) {
                $asn = self::asnNumber($geo['asn'] ?? null);
                $allowAsns = array_map('intval', (array) ($opts['allow_asns'] ?? []));
                if ($asn === null || !in_array($asn, $allowAsns, true)) {
                    $hostAsns = array_merge(self::HOSTING_ASNS, array_map('intval', (array) ($opts['extra_asns'] ?? [])));
                    $orgText = trim((string) ($geo['isp'] ?? '') . ' ' . (string) ($geo['org'] ?? ''));

                    if ($blockHosting && !in_array(self::REASON_DATACENTER, $reasons, true)
                        && (($asn !== null && in_array($asn, $hostAsns, true))
                            || ($orgText !== '' && preg_match(self::HOSTING_ORG_PATTERN, $orgText) === 1))) {
                        $reasons[] = self::REASON_DATACENTER;
                    }
                    if ($blockProxy && !in_array(self::REASON_VPN, $reasons, true)
                        && $orgText !== '' && preg_match(self::VPN_ORG_PATTERN, $orgText) === 1) {
                        $reasons[] = self::REASON_VPN;
                    }
                }
            }
        }

        // Tor اتأكد منه لوحده؛ باقي الفحص محتاج GeoIP. لو GeoIP وقع ومفيش سبب لسه:
        $checked = $geoOk || $reasons !== [];
        if (!$checked && !$failOpen) {
            $reasons[] = self::REASON_UNVERIFIED;
        }

        return ['blocked' => $reasons !== [], 'reasons' => array_values(array_unique($reasons)), 'checked' => $checked];
    }

    // ------------------------------------------------------------------ compute

    /** @return array{blocked:bool,reasons:array<int,string>,checked:bool} */
    private function lockedCompute(string $ip, string $key): array
    {
        try {
            return Cache::lock('anon:lock:' . sha1($ip), 10)->block(6, function () use ($ip, $key) {
                $cached = $this->safeGet($key);
                if (is_array($cached) && isset($cached['blocked'], $cached['reasons'])) {
                    return $cached + ['checked' => true];
                }

                return $this->compute($ip, $key);
            });
        } catch (\Throwable $e) {
            // مفيش دعم lock في الكاش الحالي / انتهت المهلة: نحسب مباشرة (أسوأ حالة: lookup زيادة).
            return $this->compute($ip, $key);
        }
    }

    /** @return array{blocked:bool,reasons:array<int,string>,checked:bool} */
    private function compute(string $ip, string $key): array
    {
        $isTor = false;
        try {
            $isTor = $this->isTorExit($ip);
        } catch (\Throwable $e) {
            Log::warning('Anonymizer: tor list check failed', ['error' => $e->getMessage()]);
        }

        $geo = null;
        try {
            $geo = $this->geo->resolve($ip, true);
        } catch (\Throwable $e) {
            Log::warning('Anonymizer: geoip lookup failed', ['ip' => $ip, 'error' => $e->getMessage()]);
        }

        $verdict = self::decide($isTor, $geo, [
            'block_tor'     => config('security.anonymizer.block_tor', true),
            'block_proxy'   => config('security.anonymizer.block_proxy', true),
            'block_hosting' => config('security.anonymizer.block_hosting', true),
            'fail_open'     => config('security.anonymizer.fail_open', false),
            'asn_layer'     => config('security.anonymizer.asn_layer', true),
            'extra_asns'    => config('security.anonymizer.extra_asns', []),
            'allow_asns'    => config('security.anonymizer.allow_asns', []),
        ]);

        // نتيجة مش متأكدة (المزوّدين واقعين) متتخزّنش كتير — نعيد المحاولة بعد دقيقة.
        // المحظور بيتكاشّى cache_minutes (360 افتراضيًا). "المسموح" بيتكاشّى أقل (allowed_cache_minutes، 60 افتراضيًا): IP كان نضيف
        // ممكن يتحط عليه VPN/Proxy بعد كده، فنعيد الفحص بدري بدل ما نثق في قرار قديم 6 ساعات.
        $blockedTtl = max(1, (int) config('security.anonymizer.cache_minutes', 360)) * 60;
        $allowedTtl = max(1, (int) config('security.anonymizer.allowed_cache_minutes', 60)) * 60;
        $ttl = !$verdict['checked'] ? 60 : ($verdict['blocked'] ? $blockedTtl : min($blockedTtl, $allowedTtl));
        $this->safePut($key, $verdict, $ttl);

        return $verdict;
    }

    // ------------------------------------------------------------------ tor

    public function isTorExit(string $ip): bool
    {
        if (!config('security.anonymizer.block_tor', true)) {
            return false;
        }
        $norm = self::normalizeIp($ip);

        return $norm !== null && isset($this->torExitIps()[$norm]);
    }

    /** @return array<string,bool> مفتاح = IP مُطبّع */
    public function torExitIps(): array
    {
        $list = $this->safeGet(self::TOR_CACHE_KEY);
        if (is_array($list)) {
            return $list;
        }

        return $this->refreshTorList();
    }

    /**
     * يجيب قائمة الـ exit nodes من Tor Project ويخزّنها. بيتنادى من الأمر `anonymizer:refresh-tor` (مجدول) ومن أول ريكوست لو الكاش فاضي.
     * لو الجلب فشل: بنستخدم آخر نسخة ناجحة (stale) وبنعيد المحاولة بعد 10 دقايق.
     *
     * @return array<string,bool>
     */
    public function refreshTorList(): array
    {
        $stale = $this->safeGet(self::TOR_STALE_KEY);
        $stale = is_array($stale) ? $stale : [];

        // ريكوست واحد بس يجلب في نفس الوقت؛ الباقي يكمّل بآخر نسخة.
        if (!$this->safeAdd(self::TOR_FETCH_GUARD, 1, 20)) {
            return $stale;
        }

        try {
            $res = Http::timeout(6)->connectTimeout(3)
                ->withHeaders(['User-Agent' => 'UIP-Anonymizer/1.0', 'Accept' => 'text/plain'])
                ->get(self::TOR_LIST_URL);

            if ($res->successful()) {
                $map = self::parseTorList((string) $res->body());
                // قائمة أقل من 50 عنوان غالبًا رد معطوب — منستبدلش بيها نسخة سليمة.
                if (count($map) >= 50) {
                    $hours = max(1, (int) config('security.anonymizer.tor_refresh_hours', 6));
                    $this->safePut(self::TOR_CACHE_KEY, $map, $hours * 3600);
                    $this->safePut(self::TOR_STALE_KEY, $map, 7 * 86400);

                    return $map;
                }
            }
            Log::warning('Anonymizer: Tor exit list fetch returned an unusable answer', ['status' => $res->status()]);
        } catch (\Throwable $e) {
            Log::warning('Anonymizer: Tor exit list fetch failed', ['error' => $e->getMessage()]);
        } finally {
            Cache::forget(self::TOR_FETCH_GUARD);
        }

        $this->safePut(self::TOR_CACHE_KEY, $stale, 600);

        return $stale;
    }

    /** @return array<string,bool> */
    public static function parseTorList(string $body): array
    {
        $map = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $norm = self::normalizeIp(trim($line));
            if ($norm !== null) {
                $map[$norm] = true;
            }
        }

        return $map;
    }

    /** 'AS8075' | '8075' | 'AS8075 Microsoft Corporation' => 8075 (أو null). */
    public static function asnNumber(mixed $asn): ?int
    {
        if (is_int($asn)) {
            return $asn > 0 ? $asn : null;
        }
        if (is_string($asn) && preg_match('/(?:^|\bAS)\s*(\d{1,10})\b/i', trim($asn), $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    public static function normalizeIp(string $ip): ?string
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bin = @inet_pton($ip);

        return $bin === false ? null : (string) inet_ntop($bin);
    }

    // ------------------------------------------------------------------ allow list

    /** ANONYMIZER_ALLOW_IPS (IP/CIDR مفصولين بفاصلة) + قائمة الموثوقين بتاعة Security > Network control. */
    private function isAllowListed(string $ip): bool
    {
        foreach ((array) config('security.anonymizer.allow_ips', []) as $entry) {
            if (NetworkControlService::matches($ip, (string) $entry)) {
                return true;
            }
        }
        try {
            return $this->network->isTrusted($ip);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------ cache helpers (الكاش واقع ≠ المنصة تقع)

    private function safeGet(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function safePut(string $key, mixed $value, int $seconds): void
    {
        try {
            Cache::put($key, $value, $seconds);
        } catch (\Throwable $e) {
            // نكمّل من غير كاش
        }
    }

    private function safeAdd(string $key, mixed $value, int $seconds): bool
    {
        try {
            return (bool) Cache::add($key, $value, $seconds);
        } catch (\Throwable $e) {
            return true;
        }
    }
}
