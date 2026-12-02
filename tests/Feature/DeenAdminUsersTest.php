<?php

namespace Tests\Feature;

use App\Services\Deen\DeenAdminUsers;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — بند 6 (إضافة): تفاصيل المستخدمين وراء أرقام الداش بورد. sqlite :memory: بجداول بسيطة.
 */
class DeenAdminUsersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('full_name');
            $t->string('email');
            $t->string('status')->default('active');
            $t->string('preferred_language')->nullable();
            $t->dateTime('last_login_at')->nullable();
            $t->string('last_login_ip', 45)->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('deen_sync_state', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->primary();
            $t->boolean('enabled')->default(false);
            $t->boolean('sensitive')->default(false);
            $t->unsignedBigInteger('seq')->default(0);
            $t->unsignedInteger('epoch')->default(1);
            $t->timestamp('last_sync_at')->nullable();
            $t->timestamps();
        });
        Schema::create('deen_sync_docs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('collection');
            $t->string('doc_key');
            $t->longText('payload')->nullable();
            $t->boolean('deleted')->default(false);
            $t->string('device_id')->nullable();
        });
        Schema::create('user_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('ip_address')->nullable();
            $t->string('user_agent')->nullable();
            $t->string('device_label')->nullable();
            $t->string('location_label')->nullable();
            $t->boolean('is_active')->default(true);
            $t->dateTime('last_activity_at')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action');
            $t->dateTime('created_at')->nullable();
        });

        foreach ([1 => 'Ali Syncer', 2 => 'Sara Old', 3 => 'Omar Never'] as $id => $name) {
            DB::table('users')->insert(['id' => $id, 'full_name' => $name, 'email' => strtolower(explode(' ', $name)[0]) . '@x.test',
                'last_login_at' => '2028-05-01 09:00:00', 'last_login_ip' => '10.1.1.' . $id, 'created_at' => '2028-01-01 00:00:00']);
        }
        DB::table('deen_sync_state')->insert([
            ['user_id' => 1, 'enabled' => true, 'sensitive' => true, 'seq' => 12, 'epoch' => 3, 'last_sync_at' => now()->subDays(2), 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => 2, 'enabled' => true, 'sensitive' => false, 'seq' => 4, 'last_sync_at' => now()->subDays(20), 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => 3, 'enabled' => false, 'sensitive' => false, 'seq' => 0, 'last_sync_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function svc(): DeenAdminUsers
    {
        return new DeenAdminUsers();
    }

    #[Test]
    public function segments_match_the_dashboard_numbers(): void
    {
        $s = $this->svc();
        $this->assertSame(['ever' => 3, 'synced' => 2, 'active_7d' => 1, 'active_30d' => 2, 'sensitive' => 1], $s->counts());
        $this->assertSame(2, $s->list(['segment' => 'synced'])['total']);
        $this->assertSame(1, $s->list(['segment' => 'active_7d'])['total']);
        $this->assertSame(2, $s->list(['segment' => 'active_30d'])['total']);
        $this->assertSame(1, $s->list(['segment' => 'sensitive'])['total']);
        $this->assertSame(3, $s->list(['segment' => 'ever'])['total']);
        $this->assertSame(2, $s->list(['segment' => 'nope'])['total']);   // شريحة غلط = synced
    }

    #[Test]
    public function list_shows_account_and_sync_state_but_no_ip(): void
    {
        $out = $this->svc()->list(['segment' => 'synced']);
        $first = $out['items'][0];

        $this->assertSame(1, $first['id']);               // الأحدث مزامنة الأول
        $this->assertSame('Ali Syncer', $first['name']);
        $this->assertSame('ali@x.test', $first['email']);
        $this->assertTrue($first['sync']['sensitive']);
        $this->assertSame(12, $first['sync']['changes']);
        $this->assertStringNotContainsString('10.1.1', json_encode($out));
    }

    #[Test]
    public function search_by_name_email_or_id(): void
    {
        $s = $this->svc();
        $this->assertSame(1, $s->list(['segment' => 'ever', 'q' => 'sara'])['total']);
        $this->assertSame(1, $s->list(['segment' => 'ever', 'q' => 'omar@x'])['total']);
        $this->assertSame(1, $s->list(['segment' => 'ever', 'q' => '2'])['total']);
        $this->assertSame(0, $s->list(['segment' => 'ever', 'q' => '%'])['total']);
    }

    #[Test]
    public function show_has_sessions_with_ip_and_only_counts_for_sync_data(): void
    {
        DB::table('user_sessions')->insert([
            ['user_id' => 1, 'ip_address' => '203.0.113.7', 'device_label' => 'Chrome / Windows', 'location_label' => 'Cairo, EG', 'is_active' => true, 'last_activity_at' => '2028-05-02 10:00:00', 'created_at' => '2028-05-01 09:00:00'],
            ['user_id' => 2, 'ip_address' => '198.51.100.9', 'last_activity_at' => '2028-05-02 10:00:00'],
        ]);
        DB::table('deen_sync_docs')->insert([
            ['user_id' => 1, 'collection' => 'worship', 'doc_key' => 'SECRET-KEY-1', 'payload' => 'ENCRYPTED-PAYLOAD', 'device_id' => 'dev-a'],
            ['user_id' => 1, 'collection' => 'worship', 'doc_key' => 'SECRET-KEY-2', 'payload' => 'ENCRYPTED-PAYLOAD', 'device_id' => 'dev-b'],
            ['user_id' => 1, 'collection' => 'bookmarks', 'doc_key' => 'k3', 'payload' => 'x', 'device_id' => 'dev-a'],
            ['user_id' => 1, 'collection' => 'bookmarks', 'doc_key' => 'gone', 'payload' => null, 'deleted' => true, 'device_id' => 'dev-c'],
        ]);
        DB::table('audit_logs')->insert([
            ['user_id' => 1, 'action' => 'deen.sync.wipe', 'created_at' => '2028-05-03 08:00:00'],
            ['user_id' => 1, 'action' => 'mail.send', 'created_at' => '2028-05-03 09:00:00'],
        ]);

        $u = $this->svc()->show(1);

        $this->assertSame('10.1.1.1', $u['last_login_ip']);
        $this->assertCount(1, $u['sessions']);           // جلسات المستخدم ده بس
        $this->assertSame('203.0.113.7', $u['sessions'][0]['ip']);
        $this->assertSame('Cairo, EG', $u['sessions'][0]['location']);
        $this->assertSame(3, $u['sync_docs']['total']);  // المحذوف مش محسوب
        $this->assertSame(['bookmarks' => 1, 'worship' => 2], $u['sync_docs']['by_collection']);
        $this->assertSame(3, $u['sync_docs']['devices']);
        $this->assertSame(2, $u['sync']['resets']);
        $this->assertCount(1, $u['events']);             // أحداث المزامنة/الخصوصية بس
        $this->assertSame('deen.sync.wipe', $u['events'][0]['action']);

        $json = json_encode($u);
        $this->assertStringNotContainsString('SECRET-KEY', $json);
        $this->assertStringNotContainsString('ENCRYPTED-PAYLOAD', $json);
        $this->assertStringNotContainsString('198.51.100.9', $json);
    }

    #[Test]
    public function show_returns_null_for_unknown_user_and_null_sync_for_user_who_never_enabled(): void
    {
        DB::table('users')->insert(['id' => 9, 'full_name' => 'No Sync', 'email' => 'n@x.test']);
        $this->assertNull($this->svc()->show(404));
        $this->assertNull($this->svc()->show(9)['sync']);
    }
}
