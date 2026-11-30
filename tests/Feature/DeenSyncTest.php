<?php

namespace Tests\Feature;

use App\Services\AuditLogService;
use App\Services\Deen\DeenSyncException;
use App\Services\Deen\DeenSyncService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — F5: المزامنة. بتشغّل migration المزامنة بس (من غير باقي migrations المشروع) على sqlite :memory: اللي في phpunit.xml.
 */
class DeenSyncTest extends TestCase
{
    private DeenSyncService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['deen_sync.enabled' => true, 'deen_sync.limits.max_docs' => 10]);
        (require base_path('database/migrations/2028_04_16_100000_create_deen_sync_tables.php'))->up();
        $this->app->instance(AuditLogService::class, $this->createMock(AuditLogService::class));
        $this->svc = $this->app->make(DeenSyncService::class);
    }

    private function mark(string $key, array $payload = ['t' => 'x'], int $base = 0, bool $deleted = false): array
    {
        return ['collection' => 'marks', 'key' => $key, 'base_rev' => $base, 'deleted' => $deleted, 'payload' => $deleted ? null : $payload];
    }

    private function enable(int $uid = 1, bool $sensitive = false): void
    {
        $this->svc->settings($uid, true, $sensitive);
    }

    #[Test]
    public function nothing_is_stored_or_accepted_before_the_user_opts_in(): void
    {
        $this->assertFalse($this->svc->status(1)['enabled']);
        $this->expectException(DeenSyncException::class);
        $this->svc->push(1, 'dev1', [$this->mark('1:1')]);
    }

    #[Test]
    public function push_then_pull_round_trips_and_payload_is_encrypted_at_rest(): void
    {
        $this->enable();
        $r = $this->svc->push(1, 'dev1', [$this->mark('2:255', ['t' => 'secret-text'])]);
        $this->assertSame('ok', $r['results'][0]['status']);
        $this->assertSame(1, $r['results'][0]['rev']);
        $this->assertStringNotContainsString('secret-text', (string) DB::table('deen_sync_docs')->value('payload'));

        $c = $this->svc->changes(1, 0);
        $this->assertCount(1, $c['items']);
        $this->assertSame(['t' => 'secret-text'], $c['items'][0]['payload']);
        $this->assertFalse($c['has_more']);
        $this->assertSame($c['seq'], $c['next']);
        $this->assertCount(0, $this->svc->changes(1, $c['next'])['items']);
    }

    #[Test]
    public function stale_base_rev_conflicts_and_identical_retry_is_idempotent(): void
    {
        $this->enable();
        $this->svc->push(1, 'a', [$this->mark('1:1', ['t' => 'one'])]);
        $this->svc->push(1, 'a', [$this->mark('1:1', ['t' => 'two'], 1)]);            // rev 2

        $stale = $this->svc->push(1, 'b', [$this->mark('1:1', ['t' => 'three'], 1)]);  // device b still on rev 1
        $this->assertSame('conflict', $stale['results'][0]['status']);
        $this->assertSame(2, $stale['results'][0]['server']['rev']);
        $this->assertSame(['t' => 'two'], $stale['results'][0]['server']['payload']);

        $retry = $this->svc->push(1, 'a', [$this->mark('1:1', ['t' => 'two'], 1)]);    // same content again
        $this->assertSame('ok', $retry['results'][0]['status']);
        $this->assertTrue($retry['results'][0]['unchanged']);
        $this->assertSame(2, $retry['results'][0]['rev']);

        $fixed = $this->svc->push(1, 'b', [$this->mark('1:1', ['t' => 'three'], 2)]);
        $this->assertSame(3, $fixed['results'][0]['rev']);
    }

    #[Test]
    public function deletes_become_tombstones_and_prune_removes_old_ones(): void
    {
        $this->enable();
        $this->svc->push(1, 'a', [$this->mark('1:1')]);
        $del = $this->svc->push(1, 'a', [$this->mark('1:1', [], 1, true)]);
        $this->assertSame(2, $del['results'][0]['rev']);
        $item = $this->svc->changes(1, 0)['items'][0];
        $this->assertTrue($item['deleted']);
        $this->assertNull($item['payload']);

        $this->assertSame(0, $this->svc->prune());
        DB::table('deen_sync_docs')->update(['updated_at' => now()->subDays(200)]);
        $this->assertSame(1, $this->svc->prune());
    }

    #[Test]
    public function invalid_changes_are_rejected_per_item_without_failing_the_batch(): void
    {
        $this->enable();
        $res = $this->svc->push(1, 'a', [
            ['collection' => 'nope', 'key' => 'main', 'base_rev' => 0, 'payload' => ['a' => 1]],
            ['collection' => 'prefs', 'key' => 'other', 'base_rev' => 0, 'payload' => ['a' => 1]],           // single → must be "main"
            ['collection' => 'marks', 'key' => 'bad key!', 'base_rev' => 0, 'payload' => ['a' => 1]],
            ['collection' => 'marks', 'key' => '1:1', 'base_rev' => 0, 'payload' => 'not-an-object'],
            ['collection' => 'marks', 'key' => '1:2', 'base_rev' => 0, 'payload' => ['t' => str_repeat('x', 5000)]],
            $this->mark('1:3'),
        ])['results'];
        $this->assertSame(['unknown_collection', 'invalid_key', 'invalid_key', 'invalid_payload', 'payload_too_large'], array_column(array_slice($res, 0, 5), 'code'));
        $this->assertSame('ok', $res[5]['status']);
    }

    #[Test]
    public function sensitive_collections_need_consent_and_are_erased_when_consent_is_withdrawn(): void
    {
        $this->enable();
        $blocked = $this->svc->push(1, 'a', [['collection' => 'ibadah', 'key' => '2026-12-01', 'base_rev' => 0, 'payload' => ['fajr' => true]]]);
        $this->assertSame('consent_required', $blocked['results'][0]['code']);

        $this->enable(1, true);
        $ok = $this->svc->push(1, 'a', [['collection' => 'ibadah', 'key' => '2026-12-01', 'base_rev' => 0, 'payload' => ['fajr' => true]]]);
        $this->assertSame('ok', $ok['results'][0]['status']);
        $this->assertCount(1, $this->svc->changes(1, 0)['items']);

        $this->enable(1, false);
        $this->assertSame(0, DB::table('deen_sync_docs')->where('collection', 'ibadah')->count());
    }

    #[Test]
    public function users_are_isolated_and_quota_is_enforced(): void
    {
        $this->enable(1);
        $this->enable(2);
        $this->svc->push(1, 'a', [$this->mark('1:1')]);
        $this->assertCount(0, $this->svc->changes(2, 0)['items']);

        $batch = [];
        for ($i = 1; $i <= 12; $i++) {
            $batch[] = $this->mark("3:{$i}");
        }
        $r = $this->svc->push(2, 'a', $batch)['results'];
        $this->assertSame(10, count(array_filter($r, fn ($x) => $x['status'] === 'ok')));
        $this->assertSame('quota_exceeded', $r[10]['code']);
    }

    #[Test]
    public function wipe_deletes_everything_disables_sync_and_bumps_epoch(): void
    {
        $this->enable();
        $this->svc->push(1, 'a', [$this->mark('1:1')]);
        $epoch = $this->svc->status(1)['epoch'];
        $s = $this->svc->wipe(1);
        $this->assertSame(0, DB::table('deen_sync_docs')->count());
        $this->assertFalse($s['enabled']);
        $this->assertSame($epoch + 1, $s['epoch']);
    }

    #[Test]
    public function pull_is_paged_by_seq(): void
    {
        $this->enable();
        $batch = [];
        for ($i = 1; $i <= 5; $i++) {
            $batch[] = $this->mark("4:{$i}");
        }
        $this->svc->push(1, 'a', $batch);
        $p1 = $this->svc->changes(1, 0, 2);
        $this->assertTrue($p1['has_more']);
        $this->assertCount(2, $p1['items']);
        $p2 = $this->svc->changes(1, $p1['next'], 10);
        $this->assertFalse($p2['has_more']);
        $this->assertCount(3, $p2['items']);
    }
}
