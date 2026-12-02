<?php

namespace Tests\Feature;

use App\Services\Deen\DeenActivityLog;
use App\Services\Deen\DeenSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — بند 6: سجل نشاط الأدمن. جداول users/audit_logs بسيطة على sqlite :memory: (من غير سلسلة الهاش).
 */
class DeenActivityLogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DeenSettings::forget();
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('full_name')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action', 100);
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->dateTime('created_at')->useCurrent();
        });
        DB::table('users')->insert([['id' => 1, 'full_name' => 'Admin One'], ['id' => 2, 'full_name' => 'Reviewer Two']]);
    }

    protected function tearDown(): void
    {
        DeenSettings::forget();
        parent::tearDown();
    }

    private function row(int $user, string $action, ?array $old = null, ?array $new = null, string $at = '2028-05-01 10:00:00'): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $user, 'action' => $action, 'subject_type' => 'x', 'subject_id' => 5,
            'old_values' => $old ? json_encode($old) : null, 'new_values' => $new ? json_encode($new) : null,
            'ip_address' => '10.0.0.9', 'created_at' => $at,
        ]);
    }

    private function log(): DeenActivityLog
    {
        return new DeenActivityLog();
    }

    #[Test]
    public function only_admin_actions_appear_never_user_privacy_or_sync(): void
    {
        $this->row(1, 'deen.source.approve', ['status' => 'pending'], ['status' => 'approved', 'source' => 'quran']);
        $this->row(1, 'deen.privacy.erase');
        $this->row(1, 'deen.privacy.export');
        $this->row(1, 'deen.sync.wipe');
        $this->row(1, 'deen.sync.settings');
        $this->row(1, 'mail.send');
        $res = $this->log()->list([]);

        $this->assertSame(1, $res['total']);
        $this->assertSame('deen.source.approve', $res['items'][0]['action']);
    }

    #[Test]
    public function item_has_actor_bilingual_label_and_status_transition(): void
    {
        $this->row(2, 'deen.source.approve', ['status' => 'pending'], ['status' => 'approved', 'source' => 'quran', 'note' => 'ok']);
        $it = $this->log()->list([])['items'][0];

        $this->assertSame('source', $it['group']);
        $this->assertSame(['id' => 2, 'name' => 'Reviewer Two'], $it['actor']);
        $this->assertSame('Approved a source', $it['label']['en']);
        $this->assertSame('اعتمد مصدرًا', $it['label']['ar']);
        $this->assertSame('pending', $it['details']['from_status']);
        $this->assertSame('approved', $it['details']['to_status']);
        $this->assertArrayNotHasKey('status', $it['details']);
        $this->assertSame('quran', $it['details']['source']);
    }

    #[Test]
    public function details_never_leak_ip_or_unknown_fields(): void
    {
        $this->row(1, 'deen.maintenance.clear_cache', null, ['scope' => 'all', 'cleared' => ['a', 'b'], 'ip' => '1.2.3.4', 'secret' => 'x', 'password' => 'p']);
        $it = $this->log()->list([])['items'][0];
        $json = json_encode($it);

        $this->assertSame('all', $it['details']['scope']);
        $this->assertSame(['a', 'b'], $it['details']['cleared']);
        $this->assertStringNotContainsString('10.0.0.9', $json);
        $this->assertStringNotContainsString('1.2.3.4', $json);
        $this->assertStringNotContainsString('secret', $json);
        $this->assertStringNotContainsString('password', $json);
        $this->assertArrayNotHasKey('ip_address', $it);
    }

    #[Test]
    public function snapshot_hash_is_shortened(): void
    {
        $this->row(1, 'deen.source.snapshot', null, ['source' => 'quran', 'sha256' => str_repeat('ab', 32)]);
        $this->assertSame(12, strlen($this->log()->list([])['items'][0]['details']['sha256']));
    }

    #[Test]
    public function settings_changes_are_listed_per_key(): void
    {
        $this->row(1, 'deen.settings.update', null, ['group' => 'general', 'changes' => [
            'sync_enabled' => ['from' => true, 'to' => false],
            'Bad Key!' => ['from' => 1, 'to' => 2],
        ]]);
        $d = $this->log()->list([])['items'][0]['details'];

        $this->assertSame('general', $d['group']);
        $this->assertSame(['sync_enabled' => ['from' => true, 'to' => false]], $d['changes']);
    }

    #[Test]
    public function halaqat_and_recorded_labels_are_derived_in_both_languages(): void
    {
        $l = $this->log();
        $this->assertSame(['en' => 'Approved a teacher', 'ar' => 'اعتمد معلّم'], $l->label('deen.halaqat.teacher.approve'));
        $this->assertSame(['en' => 'Published a recorded series', 'ar' => 'نشر سلسلة مسجّلة'], $l->label('deen.recorded.series.publish'));
        $unknown = $l->label('deen.source.weird_thing');
        $this->assertSame('Source weird thing', $unknown['en']);
    }

    #[Test]
    public function filters_by_group_actor_search_and_dates(): void
    {
        $this->row(1, 'deen.source.approve', null, null, '2028-05-01 10:00:00');
        $this->row(2, 'deen.settings.update', null, ['group' => 'review', 'changes' => []], '2028-05-02 10:00:00');
        $this->row(2, 'deen.halaqat.teacher.approve', null, null, '2028-05-03 23:30:00');
        $l = $this->log();

        $this->assertSame(1, $l->list(['group' => 'settings'])['total']);
        $this->assertSame(2, $l->list(['actor' => 2])['total']);
        $this->assertSame(1, $l->list(['q' => 'Reviewer', 'group' => 'halaqat'])['total']);
        $this->assertSame(1, $l->list(['q' => 'settings.update'])['total']);
        $this->assertSame(2, $l->list(['date_from' => '2028-05-02'])['total']);
        $this->assertSame(1, $l->list(['date_to' => '2028-05-01'])['total']);
        $this->assertSame(1, $l->list(['date_from' => '2028-05-03', 'date_to' => '2028-05-03'])['total']);
        $this->assertSame(3, $l->list(['group' => 'nope'])['total']);   // مجموعة غلط = من غير فلتر مجموعة
        $this->assertSame(3, $l->list(['date_from' => 'garbage'])['total']);
    }

    #[Test]
    public function like_wildcards_in_search_are_escaped(): void
    {
        $this->row(1, 'deen.source.approve');
        $this->assertSame(0, $this->log()->list(['q' => '%'])['total']);
        $this->assertSame(0, $this->log()->list(['q' => '_'])['total']);
    }

    #[Test]
    public function pagination_is_newest_first_and_capped(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->row(1, 'deen.source.approve', null, ['source' => 's' . $i]);
        }
        $p1 = $this->log()->list([], 1, 2);
        $p3 = $this->log()->list([], 3, 2);

        $this->assertSame(5, $p1['total']);
        $this->assertSame('s4', $p1['items'][0]['details']['source']);
        $this->assertCount(1, $p3['items']);
        $this->assertSame(200, $this->log()->list([], 1, 9999)['per_page']);
        $this->assertCount(8, $p1['groups']);
    }

    #[Test]
    public function settings_update_is_written_to_the_unified_audit_log(): void
    {
        (require base_path('database/migrations/2028_04_24_100000_create_deen_settings_table.php'))->up();
        config(['deen_sync.enabled' => true]);

        DeenSettings::update(DeenSettings::GROUP_GENERAL, ['sync_enabled' => false], 1, '127.0.0.1');

        $row = DB::table('audit_logs')->where('action', 'deen.settings.update')->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->user_id);
        $new = json_decode($row->new_values, true);
        $this->assertSame('general', $new['group']);
        $this->assertFalse($new['changes']['sync_enabled']['to']);

        $it = $this->log()->list([])['items'][0];
        $this->assertSame('settings', $it['group']);
        $this->assertSame('Changed Deen settings', $it['label']['en']);
    }
}
