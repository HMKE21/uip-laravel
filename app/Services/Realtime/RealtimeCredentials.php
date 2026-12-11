<?php

namespace App\Services\Realtime;

use InvalidArgumentException;

/**
 * خطة Pusher الاحتياطي — بند 4: مكان واحد للتوقيع ولبيانات الاتصال العامة لكل مزوّد.
 *
 * التوقيع لازم يتعمل بمفاتيح المزوّد اللي المتصفح متوصل بيه، فالفرونت بيبعت 'provider'
 * مع طلب الـ auth. لو مابعتوش (فرونت قديم) = reverb، زي السلوك القديم بالظبط.
 */
final class RealtimeCredentials
{
    /**
     * المزوّد اللي هنوقّع بيه.
     *
     * @throws InvalidArgumentException اسم غلط أو مزوّد مفاتيحه ناقصة.
     */
    public static function signingProvider(?string $requested): string
    {
        $requested = strtolower(trim((string) $requested));
        if ($requested === '') {
            return RealtimeManager::REVERB;
        }
        if (!in_array($requested, RealtimeManager::PROVIDERS, true) || !RealtimeManager::isConfigured($requested)) {
            throw new InvalidArgumentException('Unknown or unconfigured realtime provider.');
        }

        return $requested;
    }

    /**
     * توقيع بروتوكول Pusher (Reverb متوافق معاه).
     *
     * @param array<string,mixed>|null $channelData لقنوات presence بس.
     * @return array{auth:string, channel_data?:string}
     */
    public static function sign(string $provider, string $socketId, string $channelName, ?array $channelData = null): array
    {
        if ($provider === RealtimeManager::PUSHER) {
            RealtimeSettings::apply(); // مفاتيح DB فوق ENV
        }

        $key = (string) config('broadcasting.connections.' . $provider . '.key');
        $secret = (string) config('broadcasting.connections.' . $provider . '.secret');
        $toSign = $socketId . ':' . $channelName;
        $encoded = null;

        if ($channelData !== null) {
            if ($provider === RealtimeManager::PUSHER) {
                $channelData = PusherLimits::fitPresenceData($channelData); // بند 11: حد 1KB لبيانات الـ presence على Pusher
            }
            $encoded = json_encode($channelData, JSON_UNESCAPED_SLASHES);
            $toSign .= ':' . $encoded;
        }

        $result = ['auth' => $key . ':' . hash_hmac('sha256', $toSign, $secret)];
        if ($encoded !== null) {
            $result['channel_data'] = $encoded;
        }

        return $result;
    }

    /**
     * بيانات الاتصال العامة للمتصفح — من غير secret ولا app_id أبداً.
     *
     * @return array{name:string,key:string,host:string,port:int,scheme:string,cluster?:string}|null null = مش جاهز.
     */
    public static function publicConfig(string $provider): ?array
    {
        if ($provider === RealtimeManager::PUSHER) {
            RealtimeSettings::apply();
        }

        $key = (string) config('broadcasting.connections.' . $provider . '.key');
        $options = (array) config('broadcasting.connections.' . $provider . '.options', []);

        $host = trim((string) ($options['host'] ?? ''));
        $host = (string) preg_replace('#^https?://#i', '', $host);
        $host = rtrim((string) preg_replace('#[/:].*$#', '', $host));
        $scheme = strtolower((string) ($options['scheme'] ?? 'https')) === 'http' ? 'http' : 'https';
        $port = (int) ($options['port'] ?? 0);
        $cluster = null;

        if ($provider === RealtimeManager::PUSHER) {
            $cluster = (string) ($options['cluster'] ?? 'mt1');
            // api-{cluster}.pusher.com ده عنوان الـ REST للسيرفر. المتصفح بيتوصل على ws-{cluster}.pusher.com.
            if ($host === '' || preg_match('/^api(-[a-z0-9-]+)?\.pusher\.com$/i', $host)) {
                $host = 'ws-' . $cluster . '.pusher.com';
                $scheme = 'https';
                $port = 443;
            }
        }

        if ($key === '' || $host === '') {
            return null;
        }

        $out = [
            'name'   => $provider,
            'key'    => $key,
            'host'   => $host,
            'port'   => $port ?: ($scheme === 'https' ? 443 : 80),
            'scheme' => $scheme,
        ];
        if ($cluster !== null) {
            $out['cluster'] = $cluster;
        }

        return $out;
    }
}
