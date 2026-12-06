<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\SmsResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

abstract class BaseSmsDriver implements SmsDriver
{
    protected function http(): PendingRequest
    {
        return Http::timeout((int) config('comms.sms.timeout', 12))->connectTimeout(6)->acceptJson();
    }

    /** يحوّل رد HTTP فاشل لنتيجة فشل (5xx/429/408 = مؤقت يتعاد). */
    protected function failFromResponse(Response $r, string $fallbackCode, ?string $message = null): SmsResult
    {
        $status = $r->status();
        $retry = $status >= 500 || in_array($status, [408, 425, 429], true);

        return SmsResult::fail($fallbackCode . '_' . $status, $message ?: ('Provider returned HTTP ' . $status), $retry);
    }

    protected function failFromException(\Throwable $e): SmsResult
    {
        // أي استثناء شبكة (timeout / DNS) مؤقت. باقي الاستثناءات (مثلًا إعداد ناقص) مش بيتعاد.
        return SmsResult::fail($e instanceof ConnectionException ? 'network' : 'driver_error', $e->getMessage(), $e instanceof ConnectionException);
    }

    protected static function cred(array $cfg, string $key): string
    {
        return trim((string) ($cfg['credentials'][$key] ?? ''));
    }
}
