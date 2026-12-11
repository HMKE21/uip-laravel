<?php

namespace Tests\Feature;

use App\Models\RealtimeSetting;
use App\Services\Realtime\PublishBreaker;
use App\Services\Realtime\RealtimeManager;
use App\Services\Realtime\RealtimeSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * خطة Pusher الاحتياطي — بند 12: إعدادات اللوحة (RealtimeSettings) فوق الـ ENV.
 *
 * بنبني جدول realtime_settings لوحده على sqlite :memory: (من غير ما نشغّل كل الـ migrations) ونتأكد إن:
 *   - الـ ENV (config) هو الافتراضي، وصف الـ DB بيغلبه، ومسحه بيرجّع الـ ENV.
 *   - إعدادات الحماية (publish.* / breaker.*) اللي بند 10 ربطها باللوحة بتوصل فعلاً لـ PublishBreaker.
 *   - الحفظ ذرّي (غلطة واحدة = مفيش حاجة بتتحفظ) والـ secret مشفّر ومابيرجعش أبداً.
 */
class RealtimeSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        // phpunit.xml بيشغّل الاختبارات على sqlite :memory:. من غير الـ extension بنعمل skip واضح بدل 24 خطأ "could not find driver".
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not installed (e.g. apt install php-sqlite3).');
        }

        parent::setUp();

        config([
            'app.key'                  => 'base64:' . base64_encode(str_repeat('k', 32)),
            'app.cipher'               => 'AES-256-CBC',
            'realtime.settings_ttl'    => 0, // من غير memo: أي تعديل يبان فوراً
            'realtime.thresholds.failover_latency_ms' => 2000,
            'realtime.publish.retries'        => 1,
            'realtime.publish.retry_delay_ms' => 150,
            'realtime.breaker.enabled'           => true,
            'realtime.breaker.failure_threshold' => 5,
            'realtime.breaker.cooldown_seconds'  => 15,
            'broadcasting.connections.pusher'    => [
                'driver'  => 'pusher',
                'key'     => 'env-key',
                'secret'  => 'env-secret',
                'app_id'  => 'env-app',
                'options' => ['cluster' => 'mt1', 'host' => 'api-mt1.pusher.com', 'port' => 443, 'scheme' => 'https', 'useTLS' => true],
            ],
        ]);

        Schema::dropIfExists('realtime_settings');
        Schema::create('realtime_settings', function ($t) {
            $t->id();
            $t->string('key', 100)->unique();
            $t->text('value')->nullable();
            $t->boolean('is_secret')->default(false);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        RealtimeSettings::reset();
    }

    protected function tearDown(): void
    {
        RealtimeSettings::reset();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ ENV vs DB

    #[Test]
    public function env_is_the_default_until_the_panel_saves_a_value(): void
    {
        $this->assertSame(2000, RealtimeSettings::threshold('failover_latency_ms'));
        $this->assertSame('env', RealtimeSettings::snapshot()['threshold.failover_latency_ms']['source']);

        RealtimeSettings::set(['threshold.failover_latency_ms' => '3500'], 7);

        $this->assertSame(3500, RealtimeSettings::threshold('failover_latency_ms'));
        $snap = RealtimeSettings::snapshot()['threshold.failover_latency_ms'];
        $this->assertSame('db', $snap['source']);
        $this->assertSame('3500', $snap['value']);
        $this->assertSame(7, (int) RealtimeSetting::query()->where('key', 'threshold.failover_latency_ms')->value('updated_by'));
    }

    #[Test]
    public function clearing_a_value_goes_back_to_env(): void
    {
        RealtimeSettings::set(['threshold.failover_latency_ms' => '3500']);
        $changed = RealtimeSettings::set(['threshold.failover_latency_ms' => null]);

        $this->assertSame(['threshold.failover_latency_ms'], $changed);
        $this->assertSame(2000, RealtimeSettings::threshold('failover_latency_ms'));
        $this->assertSame(0, RealtimeSetting::query()->count());
    }

    #[Test]
    public function mode_aliases_are_normalised_and_win_over_env(): void
    {
        config(['realtime.mode' => 'reverb']);
        $this->assertSame('reverb', RealtimeManager::settings()['mode']);

        RealtimeSettings::set(['mode' => 'Auto-Failover']);

        $this->assertSame('auto', RealtimeSettings::get('mode'));
        $this->assertSame('auto', RealtimeManager::settings()['mode']);
    }

    // ------------------------------------------------------------------ بند 11 من اللوحة

    #[Test]
    public function int_prefers_the_db_value_then_the_default(): void
    {
        $this->assertSame(1, RealtimeSettings::int('publish.retries', 1));

        RealtimeSettings::set(['publish.retries' => '3']);
        $this->assertSame(3, RealtimeSettings::int('publish.retries', 1));

        // قيمة تالفة جوه الجدول (تعديل يدوي) بتتجاهل ونرجع للـ default بدل ما نتحوّل لصفر.
        DB::table('realtime_settings')->where('key', 'publish.retries')->update(['value' => 'abc']);
        RealtimeSettings::flush();
        $this->assertSame(1, RealtimeSettings::int('publish.retries', 1));
    }

    #[Test]
    public function breaker_settings_follow_env_until_the_panel_overrides_them(): void
    {
        $cfg = PublishBreaker::config();
        $this->assertTrue($cfg['enabled']);
        $this->assertSame(5, $cfg['failure_threshold']);
        $this->assertSame(15, $cfg['cooldown_seconds']);
        $this->assertSame('on', RealtimeSettings::snapshot()['breaker.enabled']['value']);

        RealtimeSettings::set(['breaker.failure_threshold' => '2', 'breaker.cooldown_seconds' => '30']);
        $cfg = PublishBreaker::config();
        $this->assertSame(2, $cfg['failure_threshold']);
        $this->assertSame(30, $cfg['cooldown_seconds']);
        $this->assertTrue($cfg['enabled']);
    }

    #[Test]
    public function breaker_can_be_switched_off_and_on_from_the_panel(): void
    {
        RealtimeSettings::set(['breaker.enabled' => 'off']);
        $this->assertFalse(PublishBreaker::config()['enabled']);
        $this->assertSame('db', RealtimeSettings::snapshot()['breaker.enabled']['source']);
        // مقفول = الإرسال دايماً مسموح مهما كانت حالة الدايرة.
        $this->assertSame(PublishBreaker::GO, PublishBreaker::attempt('reverb'));

        RealtimeSettings::set(['breaker.enabled' => 'on']);
        $this->assertTrue(PublishBreaker::config()['enabled']);

        // ENV بيقول off والـ DB فاضي: اللوحة بتعرض off من الـ ENV.
        RealtimeSettings::set(['breaker.enabled' => null]);
        config(['realtime.breaker.enabled' => false]);
        $this->assertFalse(PublishBreaker::config()['enabled']);
        $this->assertSame('off', RealtimeSettings::snapshot()['breaker.enabled']['value']);
        $this->assertSame('env', RealtimeSettings::snapshot()['breaker.enabled']['source']);
    }

    // ------------------------------------------------------------------ التحقق والذرّية

    #[Test]
    public function an_invalid_value_saves_nothing_from_the_whole_request(): void
    {
        try {
            RealtimeSettings::set(['publish.retries' => '2', 'breaker.cooldown_seconds' => '0']);
            $this->fail('cooldown 0 is out of range');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('breaker.cooldown_seconds', $e->getMessage());
        }

        $this->assertSame(0, RealtimeSetting::query()->count());
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('badValues')]
    public function out_of_range_or_malformed_values_are_rejected(string $key, string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        RealtimeSettings::set([$key => $value]);
    }

    /** @return array<string,array{string,string}> */
    public static function badValues(): array
    {
        return [
            'retries above 3'     => ['publish.retries', '4'],
            'negative retries'    => ['publish.retries', '-1'],
            'delay above 1000'    => ['publish.retry_delay_ms', '1001'],
            'breaker flag'        => ['breaker.enabled', 'maybe'],
            'threshold 0'         => ['breaker.failure_threshold', '0'],
            'cooldown too long'   => ['breaker.cooldown_seconds', '601'],
            'unknown key'         => ['publish.nonsense', '1'],
            'mode'                => ['mode', 'sometimes'],
            'port'                => ['pusher.port', '70000'],
            'host with a path'    => ['pusher.host', 'evil.com/path?x=1'],
            'key with a space'    => ['pusher.key', 'a b'],
        ];
    }

    // ------------------------------------------------------------------ الـ secret

    #[Test]
    public function the_secret_is_encrypted_at_rest_and_never_returned(): void
    {
        $changed = RealtimeSettings::set(['pusher.secret' => 'super-secret-value']);

        $this->assertSame(['pusher.secret'], $changed); // أسماء المفاتيح بس (للـ audit) من غير قيم

        $raw = RealtimeSetting::query()->where('key', 'pusher.secret')->first();
        $this->assertTrue($raw->is_secret);
        $this->assertStringNotContainsString('super-secret-value', (string) $raw->value);

        $snap = RealtimeSettings::snapshot()['pusher.secret'];
        $this->assertNull($snap['value']);
        $this->assertTrue($snap['secret']);
        $this->assertSame('db', $snap['source']);
        $this->assertStringNotContainsString('super-secret-value', json_encode(RealtimeSettings::snapshot()));
    }

    #[Test]
    public function an_empty_secret_keeps_the_saved_one(): void
    {
        RealtimeSettings::set(['pusher.secret' => 'first-secret']);
        $changed = RealtimeSettings::set(['pusher.secret' => '', 'pusher.cluster' => 'eu']);

        $this->assertSame(['pusher.cluster'], $changed);
        RealtimeSettings::apply();
        $this->assertSame('first-secret', config('broadcasting.connections.pusher.secret'));
    }

    #[Test]
    public function an_undecryptable_secret_falls_back_to_env(): void
    {
        RealtimeSettings::set(['pusher.secret' => 'first-secret']);
        DB::table('realtime_settings')->where('key', 'pusher.secret')->update(['value' => 'not-a-valid-payload']);
        // set() كتب القيمة في config الاتصال؛ نرجّع config لحالة ENV الأصلية قبل ما نبدأ من جديد (زي بداية request جديد).
        config(['broadcasting.connections.pusher.secret' => 'env-secret']);
        RealtimeSettings::reset();

        RealtimeSettings::apply();

        $this->assertSame('env-secret', config('broadcasting.connections.pusher.secret'));
    }

    // ------------------------------------------------------------------ مفاتيح Pusher

    #[Test]
    public function pusher_keys_from_the_panel_override_the_env_connection(): void
    {
        $this->assertTrue(RealtimeManager::isConfigured(RealtimeManager::PUSHER));

        RealtimeSettings::set([
            'pusher.app_id'  => '99',
            'pusher.key'     => 'panel-key',
            'pusher.secret'  => 'panel-secret',
            'pusher.cluster' => 'eu',
        ]);

        $c = config('broadcasting.connections.pusher');
        $this->assertSame('99', $c['app_id']);
        $this->assertSame('panel-key', $c['key']);
        $this->assertSame('panel-secret', $c['secret']);
        $this->assertSame('eu', $c['options']['cluster']);
        // الـ host المشتق من cluster الـ ENV بيتحسب من جديد مع الـ cluster الجديد.
        $this->assertSame('api-eu.pusher.com', $c['options']['host']);
    }

    #[Test]
    public function a_custom_host_from_env_survives_a_cluster_change_and_the_panel_host_wins(): void
    {
        config(['broadcasting.connections.pusher.options.host' => 'ws.self-hosted.test']);
        RealtimeSettings::reset();

        RealtimeSettings::set(['pusher.cluster' => 'eu']);
        $this->assertSame('ws.self-hosted.test', config('broadcasting.connections.pusher.options.host'));

        RealtimeSettings::set(['pusher.host' => 'https://panel.host.test/', 'pusher.scheme' => 'http', 'pusher.port' => '6001']);
        $o = config('broadcasting.connections.pusher.options');
        $this->assertSame('panel.host.test', $o['host']);
        $this->assertSame('http', $o['scheme']);
        $this->assertFalse($o['useTLS']);
        $this->assertSame(6001, $o['port']);
    }

    #[Test]
    public function removing_the_panel_keys_returns_to_the_env_connection(): void
    {
        RealtimeSettings::set(['pusher.key' => 'panel-key', 'pusher.cluster' => 'eu']);
        $this->assertSame('panel-key', config('broadcasting.connections.pusher.key'));

        RealtimeSettings::set(['pusher.key' => null, 'pusher.cluster' => null]);

        $c = config('broadcasting.connections.pusher');
        $this->assertSame('env-key', $c['key']);
        $this->assertSame('mt1', $c['options']['cluster']);
        $this->assertSame('api-mt1.pusher.com', $c['options']['host']);
    }
}
