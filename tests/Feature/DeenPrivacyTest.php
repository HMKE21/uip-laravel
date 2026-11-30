<?php

namespace Tests\Feature;

use App\Services\AuditLogService;
use App\Services\Deen\DeenPrivacyService;
use App\Services\Deen\DeenSyncService;
use App\Services\UserActivityService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — F6: الخصوصية. بتشغّل migration المزامنة بس على sqlite :memory:.
 */
class DeenPrivacyTest extends TestCase
{
    private DeenSyncService $sync;
    private DeenPrivacyService $privacy;

    protected function setUp(): void
    {
        parent::setUp();
        config(['deen_sync.enabled' => true]);
        (require base_path('database/migrations/2028_04_16_100000_create_deen_sync_tables.php'))->up();
        $this->app->instance(AuditLogService::class, $this->createMock(AuditLogService::class));
        $this->sync = $this->app->make(DeenSyncService::class);
        $this->privacy = $this->app->make(DeenPrivacyService::class);
    }

    private function put(int $uid, string $col, string $key, array $payload): void
    {
        $r = $this->sync->push($uid, 'd1', [['collection' => $col, 'key' => $key, 'base_rev' => 0, 'payload' => $payload]]);
        $this->assertSame('ok', $r['results'][0]['status']);
    }

    #[Test]
    public function export_has_only_my_docs_decrypted_and_skips_sensitive_without_consent(): void
    {
        $this->sync->settings(1, true, true);
        $this->sync->settings(2, true, false);
        $this->put(1, 'marks', '1:1', ['t' => 'm1']);
        $this->put(1, 'ibadah', '2026-12-01', ['fajr' => true]);
        $this->put(2, 'marks', '2:2', ['t' => 'other']);

        $e = $this->privacy->export(1);
        $this->assertSame(['t' => 'm1'], $e['collections']['marks'][0]['payload']);
        $this->assertSame(['fajr' => true], $e['collections']['ibadah'][0]['payload']);
        $this->assertCount(1, $e['collections']['marks']);
        $this->assertStringNotContainsString('other', json_encode($e));

        $e2 = $this->privacy->export(2);
        $this->assertArrayNotHasKey('ibadah', $e2['collections']);   // مفيش موافقة حساسة
        $this->assertSame(['t' => 'other'], $e2['collections']['marks'][0]['payload']);
    }

    #[Test]
    public function export_for_a_user_who_never_enabled_sync_is_empty(): void
    {
        $e = $this->privacy->export(9);
        $this->assertFalse($e['sync']['enabled']);
        $this->assertSame(0, array_sum($e['counts']));
    }

    #[Test]
    public function erasing_worship_tombstones_sensitive_docs_keeps_the_rest_and_other_devices_see_it(): void
    {
        $this->sync->settings(1, true, true);
        $this->put(1, 'marks', '1:1', ['t' => 'keep']);
        $this->put(1, 'ibadah', 'a', ['x' => 1]);
        $this->put(1, 'goals', 'g', ['x' => 2]);
        $cursor = $this->sync->changes(1, 0)['next'];

        $r = $this->privacy->eraseWorship(1);
        $this->assertSame(2, $r['deleted']);
        $this->assertFalse($r['revoked']);

        $c = $this->sync->changes(1, $cursor);
        $this->assertCount(2, $c['items']);
        foreach ($c['items'] as $it) {
            $this->assertTrue($it['deleted']);
            $this->assertNull($it['payload']);
        }
        $this->assertSame(1, $this->privacy->export(1)['counts']['marks']);
        $this->assertSame(0, $this->privacy->export(1)['counts']['ibadah']);
        $this->assertTrue($this->sync->status(1)['sensitive']);        // الموافقة لسه شغّالة
    }

    #[Test]
    public function erasing_worship_with_revoke_also_turns_the_sensitive_consent_off(): void
    {
        $this->sync->settings(1, true, true);
        $this->put(1, 'ibadah', 'a', ['x' => 1]);

        $this->privacy->eraseWorship(1, true);
        $this->assertFalse($this->sync->status(1)['sensitive']);
        $r = $this->sync->push(1, 'd1', [['collection' => 'ibadah', 'key' => 'b', 'base_rev' => 0, 'payload' => ['x' => 1]]]);
        $this->assertSame('consent_required', $r['results'][0]['code']);
    }

    #[Test]
    public function erasing_worship_does_not_touch_other_users(): void
    {
        $this->sync->settings(1, true, true);
        $this->sync->settings(2, true, true);
        $this->put(1, 'ibadah', 'a', ['x' => 1]);
        $this->put(2, 'ibadah', 'a', ['x' => 2]);

        $this->privacy->eraseWorship(1);
        $this->assertSame(1, $this->privacy->export(2)['counts']['ibadah']);
    }

    #[Test]
    public function erase_all_wipes_everything_and_bumps_the_epoch(): void
    {
        $this->sync->settings(1, true, true);
        $this->put(1, 'marks', '1:1', ['t' => 'm']);
        $this->put(1, 'ibadah', 'a', ['x' => 1]);
        $epoch = $this->sync->status(1)['epoch'];

        $r = $this->privacy->eraseAll(1);
        $this->assertSame(2, $r['deleted']);
        $this->assertSame(0, DB::table('deen_sync_docs')->where('user_id', 1)->count());
        $st = $this->sync->status(1);
        $this->assertFalse($st['enabled']);
        $this->assertSame($epoch + 1, $st['epoch']);
    }

    #[Test]
    public function account_deletion_removes_state_and_docs(): void
    {
        $this->sync->settings(1, true, true);
        $this->put(1, 'ibadah', 'a', ['x' => 1]);

        $this->privacy->eraseForDeletedAccount(1);
        $this->assertSame(0, DB::table('deen_sync_docs')->where('user_id', 1)->count());
        $this->assertSame(0, DB::table('deen_sync_state')->where('user_id', 1)->count());
    }

    #[Test]
    public function sensitive_tombstones_are_pruned_sooner_than_normal_ones(): void
    {
        config(['deen_sync.limits.tombstone_days' => 90, 'deen_sync.limits.sensitive_tombstone_days' => 14]);
        $this->sync->settings(1, true, true);
        $this->put(1, 'marks', '1:1', ['t' => 'm']);
        $this->put(1, 'ibadah', 'a', ['x' => 1]);
        $this->sync->push(1, 'd1', [
            ['collection' => 'marks', 'key' => '1:1', 'base_rev' => 1, 'deleted' => true],
            ['collection' => 'ibadah', 'key' => 'a', 'base_rev' => 1, 'deleted' => true],
        ]);
        DB::table('deen_sync_docs')->update(['updated_at' => Carbon::now()->subDays(20)]);

        $this->assertSame(1, $this->sync->prune());                       // الحساس بس (عدّى 14 يوم)
        $this->assertSame(1, DB::table('deen_sync_docs')->count());        // marks لسه (أقل من 90)
    }

    #[Test]
    public function deen_section_activity_is_never_recorded(): void
    {
        $this->assertTrue(UserActivityService::isDeenActivity(['path' => '/deen/worship']));
        $this->assertTrue(UserActivityService::isDeenActivity(['endpoint' => 'api/v1/deen/sync/push']));
        $this->assertTrue(UserActivityService::isDeenActivity(['url' => '/api/v1/deen/sync/changes?collections=ibadah']));
        $this->assertTrue(UserActivityService::isDeenActivity(['path' => '/deen']));
        $this->assertFalse(UserActivityService::isDeenActivity(['path' => '/dashboard', 'endpoint' => 'api/v1/posts']));
        $this->assertFalse(UserActivityService::isDeenActivity(['path' => '/indeen/x']));
    }
}
