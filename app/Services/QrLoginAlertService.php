<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * إشعارات وتنبيهات أمان الدخول بـ QR (شوف QrLoginService). كل دالة بتبلع أي خطأ: الإشعار مبيكسرش الدخول أبدًا.
 *
 *  - approved()  : الجهاز الأساسي وافق وطلع كود → إشعار على الحساب كله (الجرس + أي جهاز تاني مفتوح)، عشان لو
 *                  الجلسة دي اتسرقت صاحب الحساب الحقيقي يشوف ويقفلها فورًا.
 *  - signedIn()  : جهاز جديد دخل فعلًا بالـ QR → إشعار عالي الأهمية بتفاصيل الجهاز (دايمًا، مش مرتبط بإعداد "تنبيه جهاز جديد").
 *  - burned()    : 3 أكواد غلط بعد موافقة → تنبيه أمني (security_alerts) + إشعار.
 *  - declined()  : الموافقة اتسحبت (رفض بعد ما الكود طلع).
 * النصوص "English / العربي" زي باقي إشعارات الأمان في المنصة.
 */
class QrLoginAlertService
{
    public function __construct(
        private NotificationService $notifications,
        private SecurityAlertService $alerts
    ) {
    }

    private function what(array $r, ?string $name): string
    {
        $bits = array_filter([
            $name,
            trim(($r['browser'] ?? '') . (isset($r['os']) ? ' / ' . $r['os'] : ''), ' /'),
            $r['location'] ?? null,
            isset($r['ip']) ? 'IP ' . QrLoginService::maskIp((string) $r['ip']) : null,
        ]);

        return implode(' — ', $bits);
    }

    private function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::warning('QR login alert failed: ' . $e->getMessage());
        }
    }

    public function approved(int $userId, array $requester, ?string $deviceName, array $risk = []): void
    {
        $this->safe(function () use ($userId, $requester, $deviceName, $risk) {
            $warn = !empty($risk['country_mismatch']);
            $this->notifications->notify(
                $userId,
                'security_qr_linking',
                'A device is being linked with a QR code / جهاز بيتم ربطه بـ QR',
                $this->what($requester, $deviceName) . '. ' . ($warn ? 'It is in a different country than the device that approved it. / الجهاز في دولة مختلفة عن الجهاز اللي وافق. ' : '')
                    . 'If this was not you, sign out of all devices from Settings > Security. / لو مش أنت، سجّل الخروج من كل الأجهزة من الإعدادات > الأمان.',
                null,
                $warn ? 'high' : 'normal'
            );
        });
    }

    public function signedIn(int $userId, array $requester, ?string $deviceName, array $risk = []): void
    {
        $this->safe(function () use ($userId, $requester, $deviceName, $risk) {
            $this->notifications->notify(
                $userId,
                'security_qr_signin',
                'New device signed in with a QR code / دخول جهاز جديد بـ QR',
                $this->what($requester, $deviceName) . '. If this was not you, sign it out now from Settings > Security & devices. / لو مش أنت، سجّل خروجه فورًا من الإعدادات > الأمان والأجهزة.',
                null,
                'high'
            );
            if (!empty($risk['country_mismatch'])) {
                $this->alerts->raise(
                    'qr_login_country_mismatch',
                    'medium',
                    'QR sign-in from a different country than the approving device',
                    $this->what($requester, $deviceName),
                    $requester['ip'] ?? null,
                    $userId,
                    ['country' => $requester['country'] ?? null],
                    60
                );
            }
        });
    }

    public function burned(int $userId, array $requester): void
    {
        $this->safe(function () use ($userId, $requester) {
            $this->alerts->raise(
                'qr_login_wrong_codes',
                'high',
                'QR sign-in cancelled after 3 wrong codes',
                $this->what($requester, null),
                $requester['ip'] ?? null,
                $userId,
                [],
                30
            );
            $this->notifications->notify(
                $userId,
                'security_qr_failed',
                'A QR sign-in was cancelled / تم إلغاء محاولة دخول بـ QR',
                'Someone entered a wrong code 3 times (' . $this->what($requester, null) . '). Nothing was signed in. / حد دخل كود غلط 3 مرات. محدش دخل.',
                null,
                'high'
            );
        });
    }

    public function declined(int $userId, array $requester): void
    {
        $this->safe(function () use ($userId, $requester) {
            $this->notifications->notify(
                $userId,
                'security_qr_declined',
                'QR sign-in request declined / تم رفض طلب دخول بـ QR',
                $this->what($requester, null),
                null,
                'normal'
            );
        });
    }
}
