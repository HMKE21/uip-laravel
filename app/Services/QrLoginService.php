<?php

namespace App\Services;

use App\Helpers\UserAgentParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * الدخول بـ QR من جهاز مسجّل دخول (زي واتساب ويب) — بس بطبقات أمان زيادة.
 *
 * الفكرة: الجهاز الجديد بيعرض QR. الجهاز الأساسي (مسجّل دخول) بيمسحه، بيشوف بيانات الجهاز الطالب
 * (المتصفح / النظام / المكان / الـ IP) ويوافق صراحةً، وساعتها بيظهر له كود OTP يكتبه في الجهاز الجديد.
 *
 *  - qr_id       : معرّف عام (جوّه الـ QR). لوحده ميدخّلش حد.
 *  - scan_token  : سرّ جوّه الـ QR، بيثبت إن الماسح "شاف" الـ QR فعلًا (بيتخزّن هاش بس).
 *  - poll_secret : سرّ مبيطلعش من الجهاز الجديد (مش في الـ QR). من غيره مفيش status ولا verify — يعني
 *                  اللي يصوّر الـ QR أو يسرق الـ OTP مش هيقدر يدخل على جهازه هو.
 *  - OTP         : 6 أرقام، بيتولّد بعد موافقة الجهاز الأساسي بس، HMAC في الكاش، صالح 90 ثانية، 3 محاولات بس
 *                  وبعدها الطلب كله بيتحرق.
 *  - بيتربط بالـ User-Agent بتاع الجهاز الطالب: الـ verify من متصفح تاني بيترفض.
 *  - كل حالة بتتغيّر تحت قفل (Cache::lock) عشان مفيش سباق (استخدام مرتين / موافقة + رفض).
 *
 * الاتجاه العكسي (offer / claim): الجهاز المسجّل دخول هو اللي بيعرض الـ QR (من الإعدادات)، والجهاز الجديد بيفتح الكاميرا ويمسحه.
 * بعد ما الجديد يعمل claim بيبقى الطلب 'scanned' بالظبط زي الاتجاه الأصلي (نفس الموافقة بالباسورد + الـ OTP + نفس verify)،
 * والفرق الوحيد إن الـ qr_id/الـ scan_token اتعملوا من الجهاز الأساسي، و poll_secret بيتولّد وقت الـ claim ومبيوصلش غير للجهاز الجديد.
 *
 * الحالة كلها في الـ cache بـ TTL قصير (مفيش جداول ولا migration): QR منتهي = اختفى.
 */
class QrLoginService
{
    public const PREFIX = 'uipqr1';          // نسخة صيغة الـ QR
    public const QR_TTL = 120;               // ثواني: عمر الـ QR قبل ما يتمسح
    public const HARD_TTL = 240;             // سقف عمر الطلب كله (مسح + موافقة + كتابة الكود)
    public const OTP_TTL = 90;               // صلاحية الكود بعد الموافقة
    public const OTP_LENGTH = 6;
    public const MAX_ATTEMPTS = 3;

    public const S_OFFERED = 'offered';      // الجهاز الأساسي عرض QR ولسه محدش مسحه
    public const S_PENDING = 'pending';
    public const S_SCANNED = 'scanned';
    public const S_APPROVED = 'approved';
    public const S_DENIED = 'denied';
    public const S_BURNED = 'burned';        // اتحرق بسبب محاولات غلط
    public const S_CONSUMED = 'consumed';    // اتستخدم خلاص

    private function key(string $id): string
    {
        return 'qrl:' . $id;
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9]{32}$/', $id);
    }

    public static function validSecret(string $s): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{32,128}$/', $s);
    }

    private function sig(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose . ':' . $value, (string) config('app.key'));
    }

    private function uaHash(Request $r): string
    {
        return hash('sha256', (string) $r->userAgent());
    }

    /** صيغة الـ QR: uipqr1.<qr_id>.<scan_token> */
    public static function parsePayload(string $payload): ?array
    {
        $parts = explode('.', trim($payload));
        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return null;
        }
        if (!self::validId($parts[1]) || !preg_match('/^[a-f0-9]{48}$/', $parts[2])) {
            return null;
        }
        return ['id' => $parts[1], 'scan_token' => $parts[2]];
    }

    /** بيانات الجهاز الطالب (بتتعرض للجهاز الأساسي قبل الموافقة). */
    private function describe(Request $r): array
    {
        $ua = UserAgentParser::parse($r->userAgent());
        $ip = (string) $r->ip();
        $location = null;
        $country = null;
        try {
            $g = app(GeoIpService::class)->resolve($ip);
            if (($g['status'] ?? '') === 'ok') {
                $location = trim(implode(', ', array_filter([$g['city'] ?? null, ($g['name'] ?? null) ?: ($g['code'] ?? null)])));
                $country = $g['code'] ?? null;
            } elseif (($g['status'] ?? '') === 'local') {
                $location = 'Local network';
            }
        } catch (\Throwable) {
        }

        return [
            'device'   => $ua['device'],
            'browser'  => $ua['browser'],
            'os'       => $ua['os'],
            'ip'       => $ip,
            'location' => $location !== '' ? $location : null,
            'country'  => $country,
        ];
    }

    /** اسم الجهاز المربوط: نص عادي بس (من غير HTML ولا رموز تحكم)، لحد 40 حرف. null = مفيش اسم. */
    public static function cleanDeviceName(?string $name): ?string
    {
        $n = trim((string) $name);
        $n = preg_replace('/[\p{C}<>]+/u', '', $n) ?? '';
        $n = trim(preg_replace('/\s+/u', ' ', $n) ?? '');
        $n = mb_substr($n, 0, 40);
        return $n !== '' ? $n : null;
    }

    /** IP مخفي جزئيًا للعرض (آخر جزء بس يتشاف). */
    public static function maskIp(string $ip): string
    {
        if (str_contains($ip, ':')) {
            $p = explode(':', $ip);
            return implode(':', array_slice($p, 0, 2)) . ':****';
        }
        $p = explode('.', $ip);
        return count($p) === 4 ? "{$p[0]}.{$p[1]}.*.{$p[3]}" : '***';
    }

    /** الجهاز الجديد: بيفتح طلب QR جديد. @return array{qr_id,payload,poll_secret,expires_in} */
    public function start(Request $request): array
    {
        $id = bin2hex(random_bytes(16));
        $scanToken = bin2hex(random_bytes(24));
        $pollSecret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        Cache::put($this->key($id), [
            'status'      => self::S_PENDING,
            'scan_sig'    => $this->sig('scan', $scanToken),
            'secret_sig'  => $this->sig('poll', $pollSecret),
            'ua_hash'     => $this->uaHash($request),
            'requester'   => $this->describe($request),
            'created_at'  => time(),
            'user_id'     => null,
            'role'        => null,
            'attempts'    => 0,
            'otp_sig'     => null,
            'otp_enc'     => null,
            'otp_until'   => null,
        ], self::HARD_TTL);

        return [
            'qr_id'       => $id,
            'payload'     => self::PREFIX . '.' . $id . '.' . $scanToken,
            'poll_secret' => $pollSecret,
            'expires_in'  => self::QR_TTL,
        ];
    }

    /**
     * الاتجاه العكسي — الجهاز المسجّل دخول: بيعرض QR. @return array{qr_id:string,payload:string,expires_in:int}
     */
    public function offer(int $userId, string $role, ?string $ownerIp = null, ?int $primarySid = null): array
    {
        // QR واحد حي لكل حساب: الجديد بيلغي اللي قبله (لو لسه محدش مسحه) — عشان محدش يكدّس QRs مفتوحة على حسابك.
        $prev = Cache::get('qrl:offer:' . $userId);
        if (is_string($prev) && self::validId($prev)) {
            $this->locked($prev, function () use ($prev, $userId) {
                $p = $this->load($prev);
                if ($p && (int) $p['user_id'] === $userId && $p['status'] === self::S_OFFERED) {
                    $p['status'] = self::S_DENIED;
                    $this->save($prev, $p);
                }
                return null;
            });
        }
        $id = bin2hex(random_bytes(16));
        $scanToken = bin2hex(random_bytes(24));

        Cache::put($this->key($id), [
            'status'      => self::S_OFFERED,
            'scan_sig'    => $this->sig('scan', $scanToken),
            'secret_sig'  => '', // بيتحدد وقت الـ claim (سترينج فاضي عشان hash_equals ميرميش TypeError)
            'ua_hash'     => '',
            'requester'   => null,
            'scanner'     => $this->scannerInfo($ownerIp), // دولة الجهاز الأساسي للمقارنة مع الجهاز الجديد
            'primary_sid' => $primarySid ?: null,           // جلسة الجهاز الأساسي (لخيار "اقفل الأجهزة المربوطة لما الأساسي يخرج")
            'created_at'  => time(),
            'user_id'     => $userId,
            'role'        => $role,
            'attempts'    => 0,
            'otp_sig'     => null,
            'otp_enc'     => null,
            'otp_until'   => null,
        ], self::HARD_TTL);
        Cache::put('qrl:offer:' . $userId, $id, self::HARD_TTL);

        return [
            'qr_id'      => $id,
            'payload'    => self::PREFIX . '.' . $id . '.' . $scanToken,
            'expires_in' => self::QR_TTL,
        ];
    }

    /**
     * الاتجاه العكسي — الجهاز الجديد: مسح QR معروض على جهاز أساسي. أول واحد يمسح بيكسب الطلب (والباقي 'used').
     * بيولّد poll_secret ويربط الطلب بالـ User-Agent بتاع الجهاز الجديد، وبعدها الطلب 'scanned' زي الاتجاه الأصلي.
     * @return array{ok:bool, code?:string, qr_id?:string, poll_secret?:string, user_id?:int, requester?:array, expires_in?:int}
     */
    public function claim(Request $request, string $payload): array
    {
        $p = self::parsePayload($payload);
        if (!$p) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        return $this->locked($p['id'], function () use ($request, $p) {
            $s = $this->load($p['id']);
            if (!$s || $this->hardExpired($s)) {
                return ['ok' => false, 'code' => 'expired'];
            }
            if (!hash_equals((string) $s['scan_sig'], $this->sig('scan', $p['scan_token']))) {
                return ['ok' => false, 'code' => 'invalid'];
            }
            if ($s['status'] !== self::S_OFFERED) {
                return ['ok' => false, 'code' => 'used'];
            }
            if ($this->qrExpired($s)) {
                return ['ok' => false, 'code' => 'expired'];
            }
            $pollSecret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $s['status'] = self::S_SCANNED;
            $s['secret_sig'] = $this->sig('poll', $pollSecret);
            $s['ua_hash'] = $this->uaHash($request);
            $s['requester'] = $this->describe($request);
            $s['scanned_at'] = time();
            $s['created_at'] = time(); // مهلة الموافقة + كتابة الكود بتبدأ من وقت المسح (مش من وقت عرض الـ QR)
            $this->save($p['id'], $s);

            return [
                'ok'          => true,
                'qr_id'       => $p['id'],
                'poll_secret' => $pollSecret,
                'user_id'     => (int) $s['user_id'],
                'requester'   => $this->publicRequester($s),
                'expires_in'  => $this->secondsLeft($s),
            ];
        });
    }

    /**
     * الاتجاه العكسي — الجهاز الأساسي: polling على الـ QR اللي عارضه (لازم يكون صاحبه).
     * لما الجهاز الجديد يمسح بترجع بيانات الطالب (متصفح / نظام / مكان / IP مخفي) عشان صاحب الحساب يوافق أو يرفض.
     * @return array{ok:bool, code?:string, status?:string, requester?:array, expires_in?:int}
     */
    public function offerStatus(int $userId, string $id): array
    {
        if (!self::validId($id)) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        $s = $this->load($id);
        if (!$s || $this->hardExpired($s)) {
            return ['ok' => true, 'status' => 'expired'];
        }
        if ((int) $s['user_id'] !== $userId) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        $st = $s['status'];
        if ($st === self::S_OFFERED && $this->qrExpired($s)) {
            return ['ok' => true, 'status' => 'expired'];
        }
        if ($st === self::S_APPROVED && time() > (int) $s['otp_until']) {
            return ['ok' => true, 'status' => 'expired'];
        }
        $out = ['ok' => true, 'status' => $st, 'expires_in' => $this->secondsLeft($s)];
        if (in_array($st, [self::S_SCANNED, self::S_APPROVED], true) && is_array($s['requester'] ?? null)) {
            $out['requester'] = $this->publicRequester($s);
        }
        return $out;
    }

    /** شغل تحت قفل على الطلب. */
    private function locked(string $id, callable $fn)
    {
        $lock = Cache::lock('qrl:lock:' . $id, 5);
        try {
            if (!$lock->block(3)) {
                return ['error' => 'busy'];
            }
            return $fn();
        } catch (\Throwable $e) {
            if ($e instanceof \Illuminate\Contracts\Cache\LockTimeoutException) {
                return ['error' => 'busy'];
            }
            throw $e;
        } finally {
            optional($lock)->release();
        }
    }

    private function load(string $id): ?array
    {
        $s = Cache::get($this->key($id));
        return is_array($s) ? $s : null;
    }

    private function save(string $id, array $s): void
    {
        $left = max(5, self::HARD_TTL - (time() - (int) $s['created_at']));
        Cache::put($this->key($id), $s, $left);
    }

    /** الـ QR نفسه انتهى (غير مفحوص بعد الموافقة): بعد QR_TTL مينفعش يتمسح. */
    private function qrExpired(array $s): bool
    {
        return (time() - (int) $s['created_at']) > self::QR_TTL;
    }

    private function hardExpired(array $s): bool
    {
        return (time() - (int) $s['created_at']) > self::HARD_TTL;
    }

    /**
     * الجهاز الأساسي: مسح الـ QR. بيربط الطلب بالحساب لكن لسه مفيش كود.
     * @return array{ok:bool, code?:string, requester?:array, expires_in?:int}
     */
    public function scan(int $userId, string $role, string $payload, ?string $scannerIp = null, ?int $primarySid = null): array
    {
        $p = self::parsePayload($payload);
        if (!$p) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        return $this->locked($p['id'], function () use ($p, $userId, $role, $scannerIp, $primarySid) {
            $s = $this->load($p['id']);
            if (!$s || $this->hardExpired($s)) {
                return ['ok' => false, 'code' => 'expired'];
            }
            if (!hash_equals($s['scan_sig'], $this->sig('scan', $p['scan_token']))) {
                return ['ok' => false, 'code' => 'invalid'];
            }
            if (in_array($s['status'], [self::S_SCANNED, self::S_APPROVED], true) && (int) $s['user_id'] === $userId) {
                // نفس الحساب مسح تاني (إعادة فتح شاشة التأكيد، أو الرد على الموافقة ضاع): مسموح بدون تغيير.
                // لو كان وافق قبل كده، approve() بيرجّع نفس الكود (لسه صالح) بدل ما الطلب يفضل عالق.
                return ['ok' => true, 'requester' => $this->publicRequester($s), 'expires_in' => $this->secondsLeft($s)];
            }
            if ($s['status'] !== self::S_PENDING) {
                return ['ok' => false, 'code' => 'used'];
            }
            if ($this->qrExpired($s)) {
                return ['ok' => false, 'code' => 'expired'];
            }
            $s['status'] = self::S_SCANNED;
            $s['user_id'] = $userId;
            $s['role'] = $role;
            $s['scanned_at'] = time();
            $s['scanner'] = $this->scannerInfo($scannerIp);
            $s['primary_sid'] = $primarySid ?: null;
            $this->save($p['id'], $s);

            return ['ok' => true, 'requester' => $this->publicRequester($s), 'expires_in' => $this->secondsLeft($s)];
        });
    }

    private function secondsLeft(array $s): int
    {
        return max(0, self::HARD_TTL - (time() - (int) $s['created_at']));
    }

    /** @return array{ip:?string,country:?string} مكان الجهاز الأساسي وقت المسح (للمقارنة بس، مبيتعرضش). */
    private function scannerInfo(?string $ip): array
    {
        $country = null;
        if ($ip) {
            try {
                $g = app(GeoIpService::class)->resolve($ip);
                $country = ($g['status'] ?? '') === 'ok' ? ($g['code'] ?? null) : null;
            } catch (\Throwable) {
            }
        }
        return ['ip' => $ip, 'country' => $country];
    }

    /** مؤشرات خطر بسيطة بتتعرض على الجهاز الأساسي قبل الموافقة. */
    private function risk(array $s): array
    {
        $r = $s['requester'];
        $sc = $s['scanner'] ?? ['ip' => null, 'country' => null];
        $sameNetwork = !empty($sc['ip']) && $sc['ip'] === ($r['ip'] ?? null);
        $mismatch = !empty($sc['country']) && !empty($r['country']) && strcasecmp((string) $sc['country'], (string) $r['country']) !== 0;
        return ['same_network' => $sameNetwork, 'country_mismatch' => $mismatch];
    }

    private function publicRequester(array $s): array
    {
        $r = $s['requester'];
        return $this->risk($s) + [
            'device'     => $r['device'],
            'browser'    => $r['browser'],
            'os'         => $r['os'],
            'ip'         => self::maskIp((string) $r['ip']),
            'location'   => $r['location'],
            'country'    => $r['country'],
            'created_at' => date('c', (int) $s['created_at']),
        ];
    }

    /**
     * الجهاز الأساسي: موافقة صريحة => بنولّد الـ OTP ونرجّعه للجهاز الأساسي بس.
     * @return array{ok:bool, code?:string, otp?:string, expires_in?:int}
     */
    public function approve(int $userId, string $id, ?string $deviceName = null): array
    {
        if (!self::validId($id)) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        return $this->locked($id, function () use ($userId, $id, $deviceName) {
            $s = $this->load($id);
            if (!$s || $this->hardExpired($s)) {
                return ['ok' => false, 'code' => 'expired'];
            }
            if ((int) $s['user_id'] !== $userId) {
                return ['ok' => false, 'code' => 'invalid']; // مش صاحب المسح
            }
            if ($s['status'] === self::S_APPROVED) {
                // الجهاز الأساسي وافق بس الرد ضاع (نت قطع / refresh): نرجّع نفس الكود طول ما هو صالح (نسخة مشفّرة بمفتاح التطبيق في الكاش،
                // ومتتسلّمش غير لنفس الحساب اللي مسح + بعد باسورد الحساب). الإشعار الأمني مبيتكررش.
                $left = (int) ($s['otp_until'] ?? 0) - time();
                $plain = null;
                try {
                    $plain = !empty($s['otp_enc']) ? \Illuminate\Support\Facades\Crypt::decryptString((string) $s['otp_enc']) : null;
                } catch (\Throwable) {
                    $plain = null;
                }
                if ($left <= 0 || !$plain || !hash_equals((string) $s['otp_sig'], $this->sig('otp:' . $id, $plain))) {
                    return ['ok' => false, 'code' => 'expired'];
                }

                return ['ok' => true, 'otp' => $plain, 'expires_in' => $left, 'requester' => $s['requester'], 'device_name' => $s['device_name'] ?? null, 'resent' => true];
            }
            if ($s['status'] !== self::S_SCANNED) {
                return ['ok' => false, 'code' => 'used'];
            }
            $otp = str_pad((string) random_int(0, 10 ** self::OTP_LENGTH - 1), self::OTP_LENGTH, '0', STR_PAD_LEFT);
            $s['status'] = self::S_APPROVED;
            $s['otp_sig'] = $this->sig('otp:' . $id, $otp);
            $s['otp_enc'] = \Illuminate\Support\Facades\Crypt::encryptString($otp); // عشان نقدر نعرضه تاني لو الرد ضاع (يتمسح بعد الاستخدام / الحرق)
            $s['otp_until'] = time() + self::OTP_TTL;
            $s['approved_at'] = time();
            $s['device_name'] = self::cleanDeviceName($deviceName);
            $this->save($id, $s);

            return ['ok' => true, 'otp' => $otp, 'expires_in' => self::OTP_TTL, 'requester' => $s['requester'], 'device_name' => $s['device_name']];
        });
    }

    /** الجهاز الأساسي: رفض ("مش أنا"). الطلب بيتحرق ومينفعش يتعاد. */
    public function deny(int $userId, string $id): array
    {
        if (!self::validId($id)) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        return $this->locked($id, function () use ($userId, $id) {
            $s = $this->load($id);
            if (!$s || (int) $s['user_id'] !== $userId || in_array($s['status'], [self::S_CONSUMED], true)) {
                return ['ok' => false, 'code' => 'invalid'];
            }
            $wasApproved = $s['status'] === self::S_APPROVED;
            $s['status'] = self::S_DENIED;
            $s['otp_enc'] = null;
            $s['otp_sig'] = null;
            $this->save($id, $s);
            return ['ok' => true, 'was_approved' => $wasApproved, 'requester' => $s['requester']];
        });
    }

    /**
     * الجهاز الجديد: polling. محتاج poll_secret.
     * @return array{ok:bool, code?:string, status?:string, account?:array, expires_in?:int}
     */
    public function status(Request $request, string $id, string $secret): array
    {
        if (!self::validId($id) || !self::validSecret($secret)) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        $s = $this->load($id);
        if (!$s || $this->hardExpired($s)) {
            return ['ok' => true, 'status' => 'expired'];
        }
        if (!hash_equals($s['secret_sig'], $this->sig('poll', $secret)) || !hash_equals($s['ua_hash'], $this->uaHash($request))) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        $st = $s['status'];
        if ($st === self::S_PENDING && $this->qrExpired($s)) {
            return ['ok' => true, 'status' => 'expired'];
        }
        if ($st === self::S_APPROVED && time() > (int) $s['otp_until']) {
            return ['ok' => true, 'status' => 'expired'];
        }
        $out = ['ok' => true, 'status' => $st, 'expires_in' => $this->secondsLeft($s)];
        if (in_array($st, [self::S_SCANNED, self::S_APPROVED], true)) {
            $out['account'] = $this->accountHint((int) $s['user_id']);
        }
        if ($st === self::S_APPROVED) {
            $out['otp_length'] = self::OTP_LENGTH;
            $out['attempts_left'] = max(0, self::MAX_ATTEMPTS - (int) $s['attempts']);
            $out['otp_expires_in'] = max(0, (int) $s['otp_until'] - time());
        }
        return $out;
    }

    /** اسم مختصر للحساب اللي مسح — الجهاز الجديد يتأكد إنه حسابه (بدون إيميل كامل). */
    private function accountHint(int $userId): array
    {
        // جدول users عموده full_name (مفيش عمود name): الاستعلام بـ name كان بيرمي SQL error ويطلّع 500 للجهاز الجديد بعد المسح.
        $name = '';
        $email = '';
        try {
            $u = \Illuminate\Support\Facades\DB::table('users')->where('id', $userId)->first(['full_name', 'email']);
            $name = trim((string) ($u->full_name ?? ''));
            $email = (string) ($u->email ?? '');
        } catch (\Throwable) {
            // الاسم للعرض بس: غيابه مينفعش يوقّف الدخول
        }
        $maskedEmail = '';
        if (str_contains($email, '@')) {
            [$local, $domain] = explode('@', $email, 2);
            $maskedEmail = mb_substr($local, 0, 2) . str_repeat('*', max(2, mb_strlen($local) - 2)) . '@' . $domain;
        }
        return ['name' => $name !== '' ? $name : null, 'email' => $maskedEmail];
    }

    /**
     * الجهاز الجديد: التحقق من الـ OTP. نجاح = بيرجّع user_id + role مرة واحدة بس (الطلب بيتحرق).
     * @return array{ok:bool, code?:string, attempts_left?:int, user_id?:int, role?:string}
     */
    public function verify(Request $request, string $id, string $secret, string $otp): array
    {
        if (!self::validId($id) || !self::validSecret($secret) || !preg_match('/^\d{' . self::OTP_LENGTH . '}$/', $otp)) {
            return ['ok' => false, 'code' => 'invalid'];
        }
        return $this->locked($id, function () use ($request, $id, $secret, $otp) {
            $s = $this->load($id);
            if (!$s || $this->hardExpired($s)) {
                return ['ok' => false, 'code' => 'expired'];
            }
            if (!hash_equals($s['secret_sig'], $this->sig('poll', $secret)) || !hash_equals($s['ua_hash'], $this->uaHash($request))) {
                return ['ok' => false, 'code' => 'invalid'];
            }
            if ($s['status'] !== self::S_APPROVED) {
                return ['ok' => false, 'code' => in_array($s['status'], [self::S_DENIED, self::S_BURNED, self::S_CONSUMED], true) ? $s['status'] : 'not_approved'];
            }
            if (time() > (int) $s['otp_until']) {
                return ['ok' => false, 'code' => 'expired'];
            }
            if (!hash_equals((string) $s['otp_sig'], $this->sig('otp:' . $id, $otp))) {
                $s['attempts'] = (int) $s['attempts'] + 1;
                if ($s['attempts'] >= self::MAX_ATTEMPTS) {
                    $s['status'] = self::S_BURNED;
                    $s['otp_enc'] = null;
                    $this->save($id, $s);
                    return ['ok' => false, 'code' => 'burned', 'user_id' => (int) $s['user_id'], 'requester' => $s['requester']];
                }
                $this->save($id, $s);
                return ['ok' => false, 'code' => 'wrong', 'attempts_left' => self::MAX_ATTEMPTS - $s['attempts']];
            }
            $s['status'] = self::S_CONSUMED;
            $s['otp_sig'] = null;
            $s['otp_enc'] = null;
            $this->save($id, $s);

            return [
                'ok'          => true,
                'user_id'     => (int) $s['user_id'],
                'role'        => (string) $s['role'],
                'device_name' => $s['device_name'] ?? null,
                'requester'   => $s['requester'],
                'risk'        => $this->risk($s),
                'primary_sid' => (int) ($s['primary_sid'] ?? 0),
            ];
        });
    }

    /** الجهاز الجديد لغى الطلب (قفل الشاشة / زرار إلغاء). */
    public function cancel(Request $request, string $id, string $secret): void
    {
        if (!self::validId($id) || !self::validSecret($secret)) {
            return;
        }
        $this->locked($id, function () use ($request, $id, $secret) {
            $s = $this->load($id);
            if ($s && hash_equals($s['secret_sig'], $this->sig('poll', $secret)) && $s['status'] !== self::S_CONSUMED) {
                $s['status'] = self::S_DENIED;
                $this->save($id, $s);
            }
            return null;
        });
    }
}
