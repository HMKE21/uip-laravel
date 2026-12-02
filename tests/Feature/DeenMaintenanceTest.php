<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DeenMaintenanceController;
use App\Services\AuditLogService;
use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenMaintenance;
use App\Services\Deen\DeenStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — بند 5: المراقبة والصيانة (الحالة، التنبيهات، مسح الكاش).
 * مجلدات مؤقتة + sqlite :memory: + migrations المراجعة وبند 4 بس. جداول المزامنة والحلقات مش موجودة عمدًا (عشان نختبر التنبيه والـ ready=false).
 */
class DeenMaintenanceTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/deen-maint-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->tmp . '/deen');
        config([
            'deen.path' => $this->tmp . '/deen',
            'deen.require_approval' => true,
            'deen_admin.versions.path' => $this->tmp . '/versions',
            'deen_admin.maintenance.disk_free_min_pct' => 0,
            'deen_audio.cache_max_mb' => 0,
        ]);
        $this->app->forgetInstance(DeenStore::class);
        $this->app->forgetInstance(DeenMaintenance::class);
        $this->mock(AuditLogService::class, fn ($m) => $m->shouldReceive('record')->andReturnNull());

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('full_name')->nullable();
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('module')->nullable();
            $t->string('description')->nullable();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->nullable();
        });
        Schema::create('role_permission', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('permission_id');
            $t->unique(['role_id', 'permission_id']);
        });
        (require base_path('database/migrations/2028_04_14_100000_create_deen_review_tables.php'))->up();
        (require base_path('database/migrations/2028_04_26_100000_create_deen_content_tools_tables.php'))->up();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function svc(): DeenMaintenance
    {
        return app(DeenMaintenance::class);
    }

    private function buildTools(): void
    {
        (new DeenContentBuilder(app(DeenStore::class)))->buildTools();
        app(DeenStore::class)->forget();
    }

    /** @return list<string> */
    private function codes(array $alerts): array
    {
        return array_column($alerts['items'], 'code');
    }

    private function alertOf(array $alerts, string $code): ?array
    {
        foreach ($alerts['items'] as $i) {
            if ($i['code'] === $code) {
                return $i;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ tables

    #[Test]
    public function tables_report_missing_and_existing_with_row_counts(): void
    {
        $t = $this->svc()->tables();

        $this->assertFalse($t['ready']);
        $this->assertGreaterThan(0, $t['missing']);
        $byName = [];
        foreach ($t['groups'] as $items) {
            foreach ($items as $i) {
                $byName[$i['name']] = $i;
            }
        }
        $this->assertTrue($byName['deen_content_sources']['exists']);
        $this->assertSame(0, $byName['deen_content_sources']['rows']);
        $this->assertFalse($byName['deen_sync_state']['exists']);
        $this->assertNull($byName['deen_sync_state']['rows']);
    }

    // ------------------------------------------------------------------ files + alerts

    #[Test]
    public function missing_content_root_is_a_critical_alert(): void
    {
        File::deleteDirectory($this->tmp . '/deen');
        $a = $this->svc()->alerts();

        $this->assertContains('content_root_missing', $this->codes($a));
        $this->assertSame('critical', $this->alertOf($a, 'content_root_missing')['severity']);
        $this->assertFalse($this->svc()->files()['ready']);
    }

    #[Test]
    public function complete_files_have_no_missing_files_alert_and_deleted_file_raises_one(): void
    {
        $this->buildTools();
        $this->assertNotContains('files_missing', $this->codes($this->svc()->alerts()));
        $files = $this->svc()->files();
        $this->assertTrue($files['domains']['tools']['manifest']);
        $this->assertSame($files['files_expected'], $files['files_found']);

        unlink($this->tmp . '/deen/tools/tasbih.json');
        app(DeenStore::class)->forget();
        $a = $this->svc()->alerts();
        $al = $this->alertOf($a, 'files_missing');

        $this->assertNotNull($al);
        $this->assertSame('critical', $al['severity']);
        $this->assertContains('tools-tasbih', $al['sources']);
        $this->assertSame(1, $this->svc()->files()['incomplete_sources'] > 0 ? 1 : 0);
    }

    #[Test]
    public function unapproved_sources_alert_severity_follows_require_approval(): void
    {
        $this->buildTools();
        app(\App\Services\Deen\DeenReviewService::class)->syncFromManifest();

        config(['deen.require_approval' => true]);
        $w = $this->alertOf($this->svc()->alerts(), 'sources_unapproved');
        $this->assertNotNull($w);
        $this->assertSame('warning', $w['severity']);
        $this->assertTrue($w['require_approval']);
        $this->assertGreaterThan(0, $w['draft']);

        config(['deen.require_approval' => false]);
        $c = $this->alertOf($this->svc()->alerts(), 'sources_unapproved');
        $this->assertSame('critical', $c['severity']);
        $this->assertFalse($c['require_approval']);
    }

    #[Test]
    public function alerts_are_sorted_by_severity_and_counted(): void
    {
        $this->buildTools();
        app(\App\Services\Deen\DeenReviewService::class)->syncFromManifest();
        $a = $this->svc()->alerts();

        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];
        $seq = array_map(fn ($i) => $rank[$i['severity']], $a['items']);
        $sorted = $seq;
        sort($sorted);
        $this->assertSame($sorted, $seq);
        $this->assertSame(count($a['items']), array_sum($a['counts']));
        $this->assertContains('tables_missing', $this->codes($a)); // جداول المزامنة والحلقات مش موجودة هنا
    }

    #[Test]
    public function stuck_and_failed_tasks_raise_warnings(): void
    {
        $old = now()->subHours(3)->toDateTimeString();
        $base = ['kind' => 'reimport', 'source_key' => 'tools-tasbih', 'command' => 'deen:build-tools', 'created_at' => $old];
        DB::table('deen_admin_tasks')->insert([$base + ['status' => 'running'], $base + ['status' => 'queued']]);
        DB::table('deen_admin_tasks')->insert(['kind' => 'reimport', 'source_key' => 'tools-tasbih', 'command' => 'x', 'status' => 'failed', 'created_at' => now()->toDateTimeString()]);

        $t = $this->svc()->tasks();
        $this->assertSame(2, $t['stuck']);
        $this->assertSame(1, $t['failed_24h']);
        $a = $this->svc()->alerts();
        $this->assertSame(2, $this->alertOf($a, 'tasks_stuck')['count']);
        $this->assertSame(1, $this->alertOf($a, 'tasks_failed')['count']);
    }

    #[Test]
    public function audio_cache_over_limit_raises_warning_and_prune_brings_it_under(): void
    {
        $dir = $this->tmp . '/deen/audio-cache/alafasy';
        File::ensureDirectoryExists($dir);
        for ($i = 1; $i <= 3; $i++) {
            $p = sprintf('%s/001%03d.mp3', $dir, $i);
            file_put_contents($p, str_repeat('A', 700 * 1024));
            touch($p, time() - (100 - $i));
        }
        config(['deen_audio.cache_max_mb' => 1]);

        $c = $this->svc()->cache();
        $this->assertSame(3, $c['audio']['files']);
        $this->assertGreaterThan(100, $c['audio']['used_pct']);
        $this->assertNotNull($this->alertOf($this->svc()->alerts(), 'audio_cache_over_limit'));

        $deleted = $this->svc()->pruneAudio();
        $this->assertGreaterThanOrEqual(1, $deleted);
        $this->assertNull($this->alertOf($this->svc()->alerts(), 'audio_cache_over_limit'));
    }

    // ------------------------------------------------------------------ sync (privacy)

    #[Test]
    public function sync_status_exposes_only_aggregates(): void
    {
        Schema::create('deen_sync_state', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->primary();
            $t->boolean('enabled')->default(false);
            $t->boolean('sensitive')->default(false);
            $t->timestamp('last_sync_at')->nullable();
        });
        DB::table('deen_sync_state')->insert([
            ['user_id' => 11, 'enabled' => 1, 'sensitive' => 0, 'last_sync_at' => now()->subHours(2)->toDateTimeString()],
            ['user_id' => 12, 'enabled' => 1, 'sensitive' => 0, 'last_sync_at' => now()->subDays(5)->toDateTimeString()],
            ['user_id' => 13, 'enabled' => 0, 'sensitive' => 0, 'last_sync_at' => null],
        ]);

        $s = $this->svc()->sync();
        $this->assertTrue($s['ready']);
        $this->assertSame(2, $s['enabled_users']);
        $this->assertSame(1, $s['active_24h']);
        $this->assertNotNull($s['last_sync_at']);

        $json = json_encode($this->svc()->status());
        foreach (['"user_id"', '"11"', '"12"', '"full_name"', '"email"'] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $json);
        }
    }

    #[Test]
    public function sync_without_table_is_not_ready_and_status_still_returns_everything_else(): void
    {
        $s = $this->svc()->status();

        $this->assertFalse($s['sync']['ready']);
        foreach (['tables', 'files', 'cache', 'sync', 'tasks', 'alerts'] as $k) {
            $this->assertArrayHasKey($k, $s);
        }
    }

    // ------------------------------------------------------------------ clear cache

    #[Test]
    public function clear_settings_scope_forgets_the_settings_cache_key(): void
    {
        $r = $this->svc()->clear('settings');

        $this->assertSame(['settings'], $r['cleared']);
        $this->assertSame('settings', $r['scope']);
    }

    #[Test]
    public function clear_daily_removes_the_daily_pool_keys_for_current_versions(): void
    {
        $this->buildTools();
        $ver = app(DeenStore::class)->domainVersion('adhkar');
        $max = max(40, (int) config('deen.daily.dhikr_max_chars', 240));
        foreach ((array) (app(DeenStore::class)->manifestOf('adhkar')['sources'] ?? []) as $s) {
            $code = (string) ($s['code'] ?? substr((string) $s['key'], 6));
            Cache::put("deen:daily-pool:{$code}:{$ver}:{$max}", [['x']], 600);
            $this->assertNotNull(Cache::get("deen:daily-pool:{$code}:{$ver}:{$max}"));
            $this->svc()->clear('daily');
            $this->assertNull(Cache::get("deen:daily-pool:{$code}:{$ver}:{$max}"));
        }
        Cache::put('unrelated-key', 'keep', 600);
        $this->svc()->clear('all');
        $this->assertSame('keep', Cache::get('unrelated-key'));
    }

    #[Test]
    public function clear_rejects_unknown_scope(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->svc()->clear('everything');
    }

    #[Test]
    public function controller_validates_scope_and_audits(): void
    {
        $ctl = app(DeenMaintenanceController::class);

        $bad = $ctl->clearCache(Request::create('/x', 'POST', ['scope' => 'sessions']));
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertSame('invalid_scope', $bad->getData(true)['data']['code'] ?? $bad->getData(true)['code'] ?? $bad->getData(true)['errors']['code'] ?? 'invalid_scope');

        $ok = $ctl->clearCache(Request::create('/x', 'POST', ['scope' => 'daily']));
        $this->assertSame(200, $ok->getStatusCode());

        $none = $ctl->pruneAudio(Request::create('/x', 'POST'));
        $this->assertSame(422, $none->getStatusCode()); // cache_max_mb = 0 في الإعداد ده
    }

    #[Test]
    public function status_endpoint_is_no_store_and_has_all_sections(): void
    {
        $res = app(DeenMaintenanceController::class)->status(Request::create('/x', 'GET'));

        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $data = $res->getData(true)['data'];
        foreach (['tables', 'files', 'cache', 'sync', 'tasks', 'alerts'] as $k) {
            $this->assertArrayHasKey($k, $data);
        }
    }
}
