<?php

namespace Tests\Unit;

use App\Services\MeetingSignalingService;
use App\Services\Realtime\RealtimeCredentials as C;
use App\Services\Realtime\RealtimeSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * خطة Pusher الاحتياطي — بند 12: توقيع القنوات (بند 4) ببروتوكول Pusher لكل مزوّد.
 *
 * أهم حاجة هنا: التوقيع لازم يتعمل بمفاتيح المزوّد اللي المتصفح متوصل بيه. لو اتوقّع بمفاتيح Reverb
 * والمتصفح على Pusher، Pusher هيرفض الـ auth وكل القنوات الخاصة (رسايل، اجتماعات) هتقع.
 * مفيش جدول realtime_settings هنا: RealtimeSettings بيرجع للـ config من غير أي خطأ (وده جزء من الاختبار).
 */
class RealtimeCredentialsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'realtime.settings_ttl' => 0,
            'broadcasting.connections.reverb' => [
                'driver'  => 'reverb',
                'key'     => 'reverb-key',
                'secret'  => 'reverb-secret',
                'app_id'  => 'reverb-app',
                'options' => ['host' => 'ws.example.test', 'port' => 8080, 'scheme' => 'http'],
            ],
            'broadcasting.connections.pusher' => [
                'driver'  => 'pusher',
                'key'     => 'pusher-key',
                'secret'  => 'pusher-secret',
                'app_id'  => 'pusher-app',
                'options' => ['cluster' => 'eu', 'host' => 'api-eu.pusher.com', 'port' => 443, 'scheme' => 'https', 'useTLS' => true],
            ],
        ]);
        RealtimeSettings::reset();
    }

    protected function tearDown(): void
    {
        RealtimeSettings::reset();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ sign()

    #[Test]
    public function a_private_channel_is_signed_with_the_pusher_protocol(): void
    {
        $r = C::sign('reverb', '123.456', 'private-App.Models.User.1');

        $this->assertSame('reverb-key:' . hash_hmac('sha256', '123.456:private-App.Models.User.1', 'reverb-secret'), $r['auth']);
        $this->assertArrayNotHasKey('channel_data', $r);
    }

    #[Test]
    public function each_provider_signs_with_its_own_keys(): void
    {
        $reverb = C::sign('reverb', '1.2', 'private-x')['auth'];
        $pusher = C::sign('pusher', '1.2', 'private-x')['auth'];

        $this->assertSame('reverb-key:' . hash_hmac('sha256', '1.2:private-x', 'reverb-secret'), $reverb);
        $this->assertSame('pusher-key:' . hash_hmac('sha256', '1.2:private-x', 'pusher-secret'), $pusher);
        $this->assertNotSame($reverb, $pusher);
    }

    #[Test]
    public function a_presence_channel_signs_the_exact_channel_data_it_returns(): void
    {
        $data = ['user_id' => 42, 'user_info' => ['id' => 42, 'name' => 'Sara', 'role' => 'host', 'is_guest' => false]];

        $r = C::sign('pusher', '9.9', 'presence-meeting.abc', $data);

        $this->assertSame(json_encode($data, JSON_UNESCAPED_SLASHES), $r['channel_data']);
        $this->assertSame('pusher-key:' . hash_hmac('sha256', '9.9:presence-meeting.abc:' . $r['channel_data'], 'pusher-secret'), $r['auth']);
    }

    #[Test]
    public function oversized_presence_data_is_trimmed_for_pusher_only(): void
    {
        $data = ['user_id' => 7, 'user_info' => ['id' => 7, 'name' => str_repeat('م', 900), 'role' => 'guest', 'is_guest' => true]];

        $pusher = C::sign('pusher', '1.1', 'presence-meeting.abc', $data);
        $reverb = C::sign('reverb', '1.1', 'presence-meeting.abc', $data);

        $this->assertLessThanOrEqual(1024, strlen($pusher['channel_data']));
        $trimmed = json_decode($pusher['channel_data'], true);
        // الهوية ما بتتغيّرش، والاسم بس هو اللي بيتقصّ.
        $this->assertSame(7, $trimmed['user_id']);
        $this->assertSame(7, $trimmed['user_info']['id']);
        $this->assertSame('guest', $trimmed['user_info']['role']);
        $this->assertTrue($trimmed['user_info']['is_guest']);
        $this->assertLessThan(900, mb_strlen($trimmed['user_info']['name']));
        // Reverb ماعندوش الحد ده: البيانات زي ما هي.
        $this->assertSame(json_encode($data, JSON_UNESCAPED_SLASHES), $reverb['channel_data']);
        // والتوقيع على اللي اتبعت فعلاً مش على الأصل.
        $this->assertSame('pusher-key:' . hash_hmac('sha256', '1.1:presence-meeting.abc:' . $pusher['channel_data'], 'pusher-secret'), $pusher['auth']);
    }

    #[Test]
    public function the_meeting_signaling_service_signs_through_the_same_code_and_provider(): void
    {
        $svc = (new \ReflectionClass(MeetingSignalingService::class))->newInstanceWithoutConstructor();

        // من غير provider = reverb (الفرونت القديم).
        $this->assertSame(C::sign('reverb', 's.1', 'private-a')['auth'], $svc->signChannel('s.1', 'private-a')['auth']);
        $this->assertSame(C::sign('pusher', 's.1', 'private-a')['auth'], $svc->signChannel('s.1', 'private-a', null, 'pusher')['auth']);
    }

    // ------------------------------------------------------------------ signingProvider()

    #[Test]
    public function a_missing_provider_means_reverb_like_the_old_frontend(): void
    {
        $this->assertSame('reverb', C::signingProvider(null));
        $this->assertSame('reverb', C::signingProvider(''));
        $this->assertSame('reverb', C::signingProvider('   '));
    }

    #[Test]
    public function the_requested_provider_is_accepted_when_it_is_configured(): void
    {
        $this->assertSame('pusher', C::signingProvider('pusher'));
        $this->assertSame('pusher', C::signingProvider('  PuShEr '));
        $this->assertSame('reverb', C::signingProvider('reverb'));
    }

    #[Test]
    public function an_unknown_provider_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        C::signingProvider('ably');
    }

    #[Test]
    public function a_provider_without_complete_keys_is_rejected(): void
    {
        config(['broadcasting.connections.pusher.secret' => '']);
        RealtimeSettings::reset();

        $this->expectException(InvalidArgumentException::class);
        C::signingProvider('pusher');
    }

    // ------------------------------------------------------------------ publicConfig()

    #[Test]
    public function the_public_config_never_contains_a_secret_or_an_app_id(): void
    {
        foreach (['reverb', 'pusher'] as $p) {
            $json = json_encode(C::publicConfig($p));

            $this->assertStringNotContainsString('reverb-secret', $json);
            $this->assertStringNotContainsString('pusher-secret', $json);
            $this->assertStringNotContainsString('reverb-app', $json);
            $this->assertStringNotContainsString('pusher-app', $json);
        }
    }

    #[Test]
    public function reverb_public_config_comes_from_its_options(): void
    {
        $this->assertSame(
            ['name' => 'reverb', 'key' => 'reverb-key', 'host' => 'ws.example.test', 'port' => 8080, 'scheme' => 'http'],
            C::publicConfig('reverb')
        );
    }

    #[Test]
    public function pusher_public_config_points_the_browser_at_the_websocket_host_not_the_rest_api(): void
    {
        $c = C::publicConfig('pusher');

        $this->assertSame('ws-eu.pusher.com', $c['host']); // api-eu.* هو REST للسيرفر بس
        $this->assertSame(443, $c['port']);
        $this->assertSame('https', $c['scheme']);
        $this->assertSame('eu', $c['cluster']);
        $this->assertSame('pusher-key', $c['key']);
    }

    #[Test]
    public function a_self_hosted_pusher_compatible_host_is_kept(): void
    {
        config(['broadcasting.connections.pusher.options' => ['cluster' => 'eu', 'host' => 'https://soketi.example.test/path', 'port' => 6001, 'scheme' => 'http']]);
        RealtimeSettings::reset();

        $c = C::publicConfig('pusher');

        $this->assertSame('soketi.example.test', $c['host']);
        $this->assertSame(6001, $c['port']);
        $this->assertSame('http', $c['scheme']);
    }

    #[Test]
    public function a_provider_without_a_key_has_no_public_config(): void
    {
        config(['broadcasting.connections.reverb.key' => '']);

        $this->assertNull(C::publicConfig('reverb'));
    }
}
