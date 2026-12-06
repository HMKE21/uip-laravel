<?php

namespace App\Services\Comms;

use App\Services\OtpService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * توثيق رقم الموبايل بـ OTP على SMS (غرض phone_verify). الرقم الجديد بيتحفظ مؤقتًا (10 دقايق) لحد ما الكود يتأكد،
 * وبعدها بيتكتب في users.phone مع phone_verified_at + hash. رقم متوثّق واحد لكل حساب (مفيش حسابين بنفس الرقم المتوثّق).
 */
class PhoneVerificationService
{
    public const PURPOSE = 'phone_verify';

    public function __construct(private OtpService $otp, private OtpDelivery $delivery)
    {
    }

    private function pendingKey(int $userId): string
    {
        return "phone_verify_pending:{$userId}";
    }

    public function status(object $user): array
    {
        $e164 = OtpDelivery::verifiedPhone($user);

        return [
            'phone' => $user->phone ? PhoneNumber::mask((string) (PhoneNumber::normalize((string) $user->phone) ?? $user->phone)) : null,
            'verified' => $e164 !== null,
            'verified_at' => $e164 !== null ? $user->phone_verified_at : null,
        ];
    }

    /** @return array{ok:bool,status:int,code:?string,error:?string,data?:array} */
    public function start(object $user, string $rawPhone, string $locale): array
    {
        $e164 = PhoneNumber::normalize($rawPhone);
        if (!$e164) {
            return $this->no('invalid_phone', 'Enter a valid mobile number.', 422);
        }
        $hash = PhoneNumber::hash($e164);
        $taken = DB::table('users')->where('phone_verified_hash', $hash)->where('id', '!=', $user->id)->exists();
        if ($taken) {
            return $this->no('phone_taken', 'This number is already verified on another account.', 409);
        }
        if (OtpDelivery::verifiedPhone($user) === $e164) {
            return $this->no('already_verified', 'This number is already verified.', 409);
        }

        $uid = (int) $user->id;
        if (($wait = $this->otp->secondsUntilResend(self::PURPOSE, $uid)) > 0) {
            return ['ok' => false, 'status' => 429, 'code' => 'otp_wait', 'error' => "Wait {$wait}s before requesting another code.", 'data' => ['retry_after' => $wait]];
        }
        $code = $this->otp->issue(self::PURPOSE, $uid);
        if ($code === '') {
            return $this->no('otp_blocked', 'Too many attempts. Try again later.', 429);
        }
        Cache::put($this->pendingKey($uid), $e164, now()->addMinutes(OtpService::TTL_MINUTES));

        $res = $this->delivery->sendToPhone($user, $e164, self::PURPOSE, $code, OtpService::TTL_MINUTES, $locale);
        if (!$res->ok) {
            $this->otp->forget(self::PURPOSE, $uid);
            Cache::forget($this->pendingKey($uid));
            $err = $res->attempts[0]['error_code'] ?? 'send_failed';

            return $this->no($err === 'not_configured' ? 'sms_not_configured' : 'send_failed', 'Could not send the SMS right now.', $err === 'not_configured' ? 503 : 502);
        }

        return ['ok' => true, 'status' => 200, 'code' => null, 'error' => null, 'data' => [
            'phone' => PhoneNumber::mask($e164), 'expires_in_minutes' => OtpService::TTL_MINUTES, 'retry_after' => OtpService::RESEND_AFTER_SECONDS,
        ]];
    }

    /** @return array{ok:bool,status:int,code:?string,error:?string,data?:array} */
    public function confirm(object $user, string $code): array
    {
        $uid = (int) $user->id;
        $e164 = (string) Cache::get($this->pendingKey($uid), '');
        if ($e164 === '') {
            return $this->no('expired', 'The code expired or was not requested.', 422);
        }
        $res = $this->otp->check(self::PURPOSE, $uid, $code);
        if ($res !== OtpService::OK) {
            return $this->no($res, OtpService::errorMessage($res, false), $res === OtpService::LOCKED ? 429 : 422);
        }
        $hash = PhoneNumber::hash($e164);
        // سباق: حد تاني وثّق نفس الرقم بين start و confirm.
        if (DB::table('users')->where('phone_verified_hash', $hash)->where('id', '!=', $uid)->exists()) {
            $this->otp->forget(self::PURPOSE, $uid);
            Cache::forget($this->pendingKey($uid));

            return $this->no('phone_taken', 'This number is already verified on another account.', 409);
        }
        DB::table('users')->where('id', $uid)->update(['phone' => $e164, 'phone_verified_at' => now(), 'phone_verified_hash' => $hash, 'updated_at' => now()]);
        $this->otp->forget(self::PURPOSE, $uid);
        Cache::forget($this->pendingKey($uid));

        return ['ok' => true, 'status' => 200, 'code' => null, 'error' => null, 'data' => ['phone' => PhoneNumber::mask($e164), 'verified' => true]];
    }

    /** يشيل التوثيق (والرقم بيفضل مسجّل). */
    public function unverify(int $userId): void
    {
        DB::table('users')->where('id', $userId)->update(['phone_verified_at' => null, 'phone_verified_hash' => null, 'updated_at' => now()]);
    }

    private function no(string $code, string $msg, int $status): array
    {
        return ['ok' => false, 'status' => $status, 'code' => $code, 'error' => $msg];
    }
}
