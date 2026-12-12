<?php

namespace App\Services;

use App\Repositories\SettingRepository;
use App\Support\PlatformPolicy;

/**
 * تحكم المستخدم + سياسة الأدمن في الدخول بـ QR (شوف QrLoginService / QrLoginController).
 *
 *  مستخدم (جدول settings، scope=user):
 *    qr_login_enabled          'قفل/فتح الدخول بالـ QR لحسابي' — الافتراضي مفتوح.
 *    qr_close_linked_on_logout 'اقفل الأجهزة المربوطة لما الجهاز الأساسي يخرج' — الافتراضي مقفول.
 *  أدمن (PlatformPolicy):
 *    qr_login_enabled (تفعيل/تعطيل للمنصة كلها)، qr_close_linked_on_logout (إجباري للكل)،
 *    qr_require_2fa، qr_session_max_hours (عمر أقصر للأجهزة المربوطة)، qr_user_rate_per_minute.
 *
 * كل قراءة بتقع بأمان: لو الـ DB وقعت بنرجّع الافتراضي (مفتوح) عشان مفيش حد يتقفل بسبب عطل.
 */
class QrLoginSettingsService
{
    public const KEY_ENABLED = 'qr_login_enabled';
    public const KEY_CLOSE_LINKED = 'qr_close_linked_on_logout';

    public function __construct(private SettingRepository $settings)
    {
    }

    private function bool(int $userId, string $key, bool $default): bool
    {
        try {
            $v = $this->settings->get($key, 'user', $userId);
            return $v === null ? $default : in_array((string) $v, ['1', 'true', 'on'], true);
        } catch (\Throwable) {
            return $default;
        }
    }

    public function platformEnabled(): bool
    {
        return PlatformPolicy::flag('qr_login_enabled');
    }

    /** اختيار صاحب الحساب لوحده (من غير سياسة المنصة). */
    public function userEnabled(int $userId): bool
    {
        return $this->bool($userId, self::KEY_ENABLED, true);
    }

    /** الدخول بـ QR مسموح لحساب ده؟ (المنصة + اختيار صاحب الحساب) */
    public function allowedFor(int $userId): bool
    {
        return $this->platformEnabled() && $this->userEnabled($userId);
    }

    /** سبب المنع: 'platform' | 'user' | null (مسموح). */
    public function denialFor(int $userId): ?string
    {
        if (!$this->platformEnabled()) {
            return 'platform';
        }
        return $this->userEnabled($userId) ? null : 'user';
    }

    public function userCloseLinked(int $userId): bool
    {
        return $this->bool($userId, self::KEY_CLOSE_LINKED, false);
    }

    /** الأجهزة المربوطة بتتقفل لما الأساسي يخرج؟ (أدمن بيفرضها للكل، أو اختيار صاحب الحساب). */
    public function closeLinkedFor(int $userId): bool
    {
        return PlatformPolicy::flag('qr_close_linked_on_logout') || $this->userCloseLinked($userId);
    }

    /** أقصى عمر (ثواني) لجلسة جهاز مربوط بـ QR، 0 = زي أي جلسة. */
    public function linkedSessionMaxSeconds(): int
    {
        try {
            return max(0, (int) PlatformPolicy::value('qr_session_max_hours')) * 3600;
        } catch (\Throwable) {
            return 0;
        }
    }

    public function ratePerMinute(): int
    {
        try {
            return max(1, (int) PlatformPolicy::value('qr_user_rate_per_minute'));
        } catch (\Throwable) {
            return 10;
        }
    }

    /** @return array<string,mixed> اللي شاشة الإعدادات محتاجاه. */
    public function forUser(int $userId): array
    {
        return [
            'enabled'              => $this->userEnabled($userId),
            'close_linked'         => $this->userCloseLinked($userId),
            'platform_enabled'     => $this->platformEnabled(),
            'close_linked_forced'  => PlatformPolicy::flag('qr_close_linked_on_logout'),
            'session_max_hours'    => (int) PlatformPolicy::value('qr_session_max_hours'),
            'require_2fa'          => PlatformPolicy::flag('qr_require_2fa'),
        ];
    }

    /** @param array<string,mixed> $input enabled? close_linked? — اللي مش موجود مبيتغيّرش. */
    public function save(int $userId, array $input): array
    {
        foreach ([self::KEY_ENABLED => 'enabled', self::KEY_CLOSE_LINKED => 'close_linked'] as $key => $field) {
            if (array_key_exists($field, $input)) {
                $this->settings->set($key, filter_var($input[$field], FILTER_VALIDATE_BOOLEAN) ? '1' : '0', 'user', $userId);
            }
        }
        return $this->forUser($userId);
    }
}
