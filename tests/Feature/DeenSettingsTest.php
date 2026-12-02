<?php

namespace Tests\Feature;

use App\Services\Deen\DeenSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — بند 3: إعدادات القسم في DB فوق .env. بتشغّل migration الإعدادات بس على sqlite :memory:.
 */
class DeenSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DeenSettings::forget();
        config([
            'deen_recitation.enabled' => true,
            'deen_recitation.default_model' => 'quran-asr-small',
            'deen.require_approval' => false,
            'deen_sync.enabled' => true,
        ]);
        (require base_path('database/migrations/2028_04_24_100000_create_deen_settings_table.php'))->up();
    }

    protected function tearDown(): void
    {
        DeenSettings::forget();
        parent::tearDown();
    }

    private function item(array $data, string $key): array
    {
        foreach ($data['items'] as $i) {
            if ($i['key'] === $key) {
                return $i;
            }
        }
        $this->fail("missing item $key");
    }

    #[Test]
    public function without_overrides_everything_follows_env(): void
    {
        $d = DeenSettings::describe();
        $this->assertTrue($d['ready']);
        $this->assertSame('0', $d['rev']);
        $i = $this->item($d, 'recitation_enabled');
        $this->assertTrue($i['value']);
        $this->assertSame('env', $i['source']);
        $this->assertSame('quran-asr-small', $this->item($d, 'recitation_default_model')['value']);
    }

    #[Test]
    public function update_stores_applies_to_config_and_reports_source_db(): void
    {
        $d = DeenSettings::update(DeenSettings::GROUP_GENERAL, ['recitation_enabled' => false, 'sync_enabled' => false], 7, '127.0.0.1');

        $this->assertFalse(config('deen_recitation.enabled'));
        $this->assertFalse(config('deen_sync.enabled'));
        $i = $this->item($d, 'recitation_enabled');
        $this->assertFalse($i['value']);
        $this->assertTrue($i['default']);
        $this->assertSame('db', $i['source']);
        $this->assertSame(7, $i['updated_by']);
        $this->assertNotSame('0', $d['rev']);
    }

    #[Test]
    public function apply_on_boot_restores_saved_overrides_over_env(): void
    {
        DB::table('deen_settings')->insert(['key' => 'require_approval', 'value' => 'true', 'updated_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DeenSettings::forget();
        config(['deen.require_approval' => false]);

        DeenSettings::apply();

        $this->assertTrue(config('deen.require_approval'));
    }

    #[Test]
    public function null_resets_to_env_value(): void
    {
        DeenSettings::update(DeenSettings::GROUP_GENERAL, ['recitation_enabled' => false], 1);
        $d = DeenSettings::update(DeenSettings::GROUP_GENERAL, ['recitation_enabled' => null], 1);

        $this->assertTrue(config('deen_recitation.enabled'));
        $this->assertSame('env', $this->item($d, 'recitation_enabled')['source']);
        $this->assertSame(0, DB::table('deen_settings')->count());
        $this->assertSame('0', $d['rev']);
    }

    #[Test]
    public function a_group_cannot_write_keys_of_the_other_group(): void
    {
        // deen.manage (general) مينفعش يغيّر اشتراط الاعتماد (review) والعكس.
        try {
            DeenSettings::update(DeenSettings::GROUP_GENERAL, ['require_approval' => true], 1);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertArrayHasKey('require_approval', json_decode($e->getMessage(), true));
        }
        try {
            DeenSettings::update(DeenSettings::GROUP_REVIEW, ['sync_enabled' => false], 1);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertArrayHasKey('sync_enabled', json_decode($e->getMessage(), true));
        }
        $this->assertSame(0, DB::table('deen_settings')->count());
        $this->assertFalse(config('deen.require_approval'));
    }

    #[Test]
    public function invalid_values_and_unknown_models_are_rejected_and_nothing_is_saved(): void
    {
        foreach ([
            ['recitation_enabled' => 'maybe'],
            ['recitation_enabled' => [true]],
            ['recitation_default_model' => 'no-such-model'],
            ['recitation_default_model' => '../etc/passwd'],
            ['not_a_setting' => true],
        ] as $bad) {
            try {
                DeenSettings::update(DeenSettings::GROUP_GENERAL, $bad, 1);
                $this->fail('expected InvalidArgumentException for ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, DB::table('deen_settings')->count());
    }

    #[Test]
    public function default_model_accepts_only_models_that_exist_in_config(): void
    {
        $d = DeenSettings::update(DeenSettings::GROUP_GENERAL, ['recitation_default_model' => 'quran-asr-tiny'], 1);

        $this->assertSame('quran-asr-tiny', config('deen_recitation.default_model'));
        $this->assertSame('quran-asr-tiny', $this->item($d, 'recitation_default_model')['value']);
        $this->assertContains('quran-asr-small', $this->item($d, 'recitation_default_model')['options']);
    }

    #[Test]
    public function a_saved_model_that_was_removed_from_config_falls_back_to_env(): void
    {
        DB::table('deen_settings')->insert(['key' => 'recitation_default_model', 'value' => '"gone-model"', 'updated_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DeenSettings::forget();

        DeenSettings::apply();

        $this->assertSame('quran-asr-small', config('deen_recitation.default_model'));
    }

    #[Test]
    public function unknown_rows_and_garbage_values_in_the_table_are_ignored(): void
    {
        DB::table('deen_settings')->insert([
            ['key' => 'something_else', 'value' => 'true', 'updated_by' => null, 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'sync_enabled', 'value' => '{not json', 'updated_by' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DeenSettings::forget();

        DeenSettings::apply();

        $this->assertTrue(config('deen_sync.enabled'));
        $this->assertSame('env', $this->item(DeenSettings::describe(), 'sync_enabled')['source']);
    }

    #[Test]
    public function missing_table_is_harmless(): void
    {
        DB::statement('DROP TABLE deen_settings');
        DeenSettings::forget();

        DeenSettings::apply();   // مفيش استثناء

        $this->assertFalse(DeenSettings::tableReady());
        $this->assertSame('0', DeenSettings::rev());
        $this->assertFalse(DeenSettings::describe()['ready']);
        $this->assertTrue(config('deen_recitation.enabled'));
    }
}
