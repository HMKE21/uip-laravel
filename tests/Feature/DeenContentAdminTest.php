<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DeenContentAdminController;
use App\Services\AuditLogService;
use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenContentVersions;
use App\Services\Deen\DeenRecitationBuilder;
use App\Services\Deen\DeenRecitationModels;
use App\Services\Deen\DeenReimport;
use App\Services\Deen\DeenReviewException;
use App\Services\Deen\DeenReviewService;
use App\Services\Deen\DeenSourcesReport;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — بند 4: إدارة المحتوى (نسخ ومقارنة، إعادة استيراد، تقرير المصادر، موديلات التسميع).
 * بيشتغل على مجلدات مؤقتة وsqlite :memory: ويشغّل migrations المراجعة وبند 4 بس (والجداول الصغيرة اللي بتحتاجها).
 */
class DeenContentAdminTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/deen-adm-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->tmp . '/deen');
        File::ensureDirectoryExists($this->tmp . '/incoming/quran-asr-tiny');
        file_put_contents($this->tmp . '/incoming/quran-asr-tiny/model.int8.onnx', str_repeat('M', 2048));
        file_put_contents($this->tmp . '/incoming/quran-asr-tiny/tokens.txt', '<blk> 0');
        config([
            'deen.path' => $this->tmp . '/deen',
            'deen.require_approval' => true,
            'deen_admin.versions.path' => $this->tmp . '/versions',
            'deen_admin.versions.archive' => true,
            'deen_admin.versions.keep' => 6,
            'deen_admin.reimport.network' => true,
            'deen_recitation.enabled' => true,
            'deen_recitation.default_model' => 'quran-asr-small',
            'deen_recitation.incoming_path' => $this->tmp . '/incoming',
            'deen_recitation.models.quran-asr-tiny.source_url' => 'https://example.org/model',
            'deen_recitation.models.quran-asr-tiny.attribution' => 'Test Publisher',
            'deen_recitation.models.quran-asr-tiny.files' => [],
        ]);
        $this->app->forgetInstance(DeenStore::class);
        $this->mock(AuditLogService::class, fn ($m) => $m->shouldReceive('record')->andReturnNull());

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('full_name')->nullable();
        });
        // الـ migration بتاعة المراجعة بتعمل insert في permissions/roles.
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

    private function store(): DeenStore
    {
        return new DeenStore();
    }

    private function versions(): DeenContentVersions
    {
        return new DeenContentVersions($this->store());
    }

    private function buildTools(): void
    {
        (new DeenContentBuilder($this->store()))->buildTools();
    }

    private function tamper(string $rel, callable $fn): void
    {
        $p = $this->tmp . '/deen/' . $rel;
        $j = json_decode((string) file_get_contents($p), true);
        $j = $fn($j);
        file_put_contents($p, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function code(callable $fn): ?string
    {
        try {
            $fn();
        } catch (DeenReviewException $e) {
            return $e->errorCode;
        }

        return null;
    }

    // ------------------------------------------------------------------ versions

    #[Test]
    public function capture_records_fingerprints_archives_small_files_and_is_idempotent(): void
    {
        $this->buildTools();
        $v = $this->versions();
        $a = $v->capture('tools-tasbih', 'snapshot', 5);

        $this->assertNotNull($a);
        $this->assertTrue($a['archived']);
        $this->assertSame(1, $a['files_count']);
        $this->assertSame(64, strlen($a['sha256']));
        $this->assertDirectoryExists($this->tmp . '/versions/tools-tasbih/' . substr($a['sha256'], 0, 12));

        $b = $v->capture('tools-tasbih');
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame(1, DB::table('deen_content_versions')->where('source_key', 'tools-tasbih')->count());
    }

    #[Test]
    public function capture_without_archive_keeps_hashes_only(): void
    {
        config(['deen_admin.versions.archive' => false]);
        $this->buildTools();
        $a = $this->versions()->capture('tools-tasbih');

        $this->assertFalse($a['archived']);
        $this->assertSame(1, $a['files_count']);
        $this->assertDirectoryDoesNotExist($this->tmp . '/versions');
    }

    #[Test]
    public function compare_snapshot_with_current_reports_the_changed_path(): void
    {
        $this->buildTools();
        $v = $this->versions();
        $snap = $v->capture('tools-tasbih');

        $same = $v->compare('tools-tasbih', substr($snap['sha256'], 0, 12), 'current');
        $this->assertTrue($same['identical']);
        $this->assertSame(0, $same['files']['changed_count']);

        $this->tamper('tools/tasbih.json', function (array $j) {
            $j['data']['_probe'] = 'edited';

            return $j;
        });
        $r = $this->versions()->compare('tools-tasbih', substr($snap['sha256'], 0, 12), 'current');

        $this->assertFalse($r['identical']);
        $this->assertSame(1, $r['files']['changed_count']);
        $this->assertSame('tools/tasbih.json', $r['files']['changed'][0]);
        $d = $r['details'][0];
        $this->assertTrue($d['available']);
        $this->assertSame('json', $d['kind']);
        $this->assertSame('data._probe', $d['changes'][0]['path']);
        $this->assertSame('added', $d['changes'][0]['op']);
    }

    #[Test]
    public function compare_rejects_bad_or_unknown_references(): void
    {
        $this->buildTools();
        $v = $this->versions();

        $this->assertSame('bad_version', $this->code(fn () => $v->compare('tools-tasbih', 'zz', 'current')));
        $this->assertSame('bad_version', $this->code(fn () => $v->compare('tools-tasbih', 'abc', 'current')));
        $this->assertSame('version_unavailable', $this->code(fn () => $v->compare('tools-tasbih', 'abcdef12', 'current')));
        $this->assertSame('source_not_found', $this->code(fn () => $v->compare('tools-nope', 'abcdef12', 'current')));
    }

    #[Test]
    public function list_merges_snapshots_with_hash_only_history_and_flags_current(): void
    {
        $this->buildTools();
        $v = $this->versions();
        $snap = $v->capture('tools-tasbih');
        DB::table('deen_content_revisions')->insert([
            'source_key' => 'tools-tasbih', 'action' => 'import', 'sha256' => str_repeat('c', 64), 'created_at' => '2020-01-01 00:00:00',
        ]);

        $l = $v->list('tools-tasbih');
        $this->assertSame($snap['sha256'], $l['current_sha256']);
        $by = [];
        foreach ($l['items'] as $i) {
            $by[$i['sha256']] = $i;
        }
        $this->assertSame('snapshot', $by[$snap['sha256']]['source']);
        $this->assertTrue($by[$snap['sha256']]['current']);
        $this->assertTrue($by[$snap['sha256']]['comparable']);
        $this->assertSame('history', $by[str_repeat('c', 64)]['source']);
        $this->assertFalse($by[str_repeat('c', 64)]['comparable']);
        $this->assertFalse($by[str_repeat('c', 64)]['current']);
    }

    #[Test]
    public function prune_keeps_only_the_latest_archived_versions_but_keeps_their_hashes(): void
    {
        config(['deen_admin.versions.keep' => 1]);
        $this->buildTools();
        $v = $this->versions();
        $a = $v->capture('tools-tasbih');

        // محتوى جديد: البصمة تتغيّر في السجل والملف يتغيّر على الديسك.
        $newSha = str_repeat('b', 64);
        DB::table('deen_content_sources')->where('source_key', 'tools-tasbih')->update(['sha256' => $newSha]);
        $this->tamper('tools/tasbih.json', function (array $j) {
            $j['data']['_probe'] = 'v2';

            return $j;
        });
        $b = $this->versions()->capture('tools-tasbih');

        $this->assertDirectoryDoesNotExist($this->tmp . '/versions/tools-tasbih/' . substr($a['sha256'], 0, 12));
        $this->assertDirectoryExists($this->tmp . '/versions/tools-tasbih/' . substr($newSha, 0, 12));
        $items = [];
        foreach ($this->versions()->list('tools-tasbih')['items'] as $i) {
            $items[$i['sha256']] = $i;
        }
        $this->assertFalse($items[$a['sha256']]['archived']);
        $this->assertTrue($items[$b['sha256']]['archived']);

        // النسخة القديمة اتشال أرشيفها: المقارنة معاها بتبقى بصمات بس (من غير فرق تفصيلي).
        $r = $this->versions()->compare('tools-tasbih', substr($a['sha256'], 0, 12), substr($newSha, 0, 12));
        $this->assertSame(1, $r['files']['changed_count']);
        $this->assertFalse($r['details'][0]['available']);
    }

    // ------------------------------------------------------------------ reimport

    #[Test]
    public function plan_is_a_fixed_whitelist_built_from_the_key_only(): void
    {
        $q = DeenReimport::plan('quran-tafsir-ibn-kathir');
        $this->assertSame('deen:import-quran', $q['command']);
        $this->assertSame([], $q['params']);          // المصحف بيتعاد كله، مفيش خيارات جزئية
        $this->assertSame('domain', $q['scope']);
        $this->assertTrue($q['network']);

        $this->assertSame(['--code' => 'bukhari'], DeenReimport::plan('hadith-bukhari')['params']);
        $this->assertSame(['--model' => 'quran-asr-tiny'], DeenReimport::plan('recitation-quran-asr-tiny')['params']);
        $this->assertSame(['--only' => 'tools'], DeenReimport::plan('tools-tasbih')['params']);
        $this->assertSame(['--only' => 'audio'], DeenReimport::plan('audio-alafasy')['params']);
        $this->assertSame(['--domain' => 'seasons', '--code' => 'zakat'], DeenReimport::plan('seasons-zakat')['params']);
        $this->assertSame(['--shelf' => 'radio'], DeenReimport::plan('library-radio')['params']);
        $this->assertFalse(DeenReimport::plan('library-radio')['network']);

        foreach (['library-comics', 'hadith-../x', 'hadith-A$', 'hadith-', 'zzz-unknown', 'quran-nope', '../../etc'] as $bad) {
            $this->assertNull(DeenReimport::plan($bad), $bad);
        }
    }

    #[Test]
    public function enqueue_validates_network_flag_support_and_concurrency(): void
    {
        $this->buildTools();
        foreach (['quran-text-uthmani' => 'quran', 'zzz-unknown' => 'quran'] as $k => $d) {
            DB::table('deen_content_sources')->insert(['source_key' => $k, 'domain' => $d, 'type' => 'text', 'name_ar' => $k, 'name_en' => $k]);
        }
        $svc = new DeenReimport();

        config(['deen_admin.reimport.network' => false]);
        $this->assertSame('network_import_disabled', $this->code(fn () => $svc->enqueue('quran-text-uthmani', 1, '127.0.0.1')));
        config(['deen_admin.reimport.network' => true]);
        $this->assertSame('reimport_unsupported', $this->code(fn () => $svc->enqueue('zzz-unknown', 1, '127.0.0.1')));
        $this->assertSame('source_not_found', $this->code(fn () => $svc->enqueue('tools-nope', 1, '127.0.0.1')));

        $t = $svc->enqueue('tools-tasbih', 1, '127.0.0.1');
        $this->assertSame('queued', $t['status']);
        $this->assertSame('deen:build-content --only=tools', $t['command']);
        $this->assertSame('task_in_progress', $this->code(fn () => $svc->enqueue('tools-prayer-methods', 1, '127.0.0.1')));
    }

    #[Test]
    public function stale_tasks_are_released_so_the_queue_never_stays_locked(): void
    {
        $this->buildTools();
        $svc = new DeenReimport();
        $t = $svc->enqueue('tools-tasbih', 1, null);
        DB::table('deen_admin_tasks')->where('id', $t['id'])->update(['created_at' => now()->subHours(3)]);

        $again = $svc->enqueue('tools-tasbih', 1, null);

        $this->assertNotSame($t['id'], $again['id']);
        $this->assertSame('failed', $svc->task((int) $t['id'])['status']);
    }

    #[Test]
    public function run_executes_the_local_build_records_the_result_and_snapshots_before(): void
    {
        $this->buildTools();
        $svc = new DeenReimport();
        $t = $svc->enqueue('tools-tasbih', 1, '127.0.0.1');
        $svc->run((int) $t['id']);

        $done = $svc->task((int) $t['id']);
        $this->assertSame('done', $done['status'], (string) ($done['error'] . ' ' . $done['output']));
        $this->assertFalse($done['changed']);                       // نفس الإعدادات ← نفس البصمة
        $this->assertSame($done['before_sha256'], $done['after_sha256']);
        $this->assertSame('draft', $done['status_after']);
        $this->assertNotNull($done['finished_at']);
        $this->assertSame(1, DB::table('deen_content_versions')->where('source_key', 'tools-tasbih')->count());
        $this->assertSame('before_reimport', DB::table('deen_content_versions')->where('source_key', 'tools-tasbih')->value('origin'));

        // تاني مرة بتشتغل من غير مشاكل (القفل اتفك).
        $t2 = $svc->enqueue('tools-tasbih', 1, '127.0.0.1');
        $svc->run((int) $t2['id']);
        $this->assertSame('done', $svc->task((int) $t2['id'])['status']);
    }

    #[Test]
    public function run_ignores_tasks_that_are_not_queued(): void
    {
        $this->buildTools();
        $svc = new DeenReimport();
        $t = $svc->enqueue('tools-tasbih', 1, null);
        DB::table('deen_admin_tasks')->where('id', $t['id'])->update(['status' => 'done']);
        $svc->run((int) $t['id']);

        $this->assertNull(DB::table('deen_admin_tasks')->where('id', $t['id'])->value('started_at'));
    }

    // ------------------------------------------------------------------ report

    #[Test]
    public function report_summarises_sources_and_filters_by_domain_and_status(): void
    {
        $this->buildTools();
        $rep = new DeenSourcesReport(new DeenReviewService($this->store(), app(AuditLogService::class)));

        $all = $rep->build();
        $this->assertSame(4, $all['summary']['total']);
        $this->assertSame(['tools' => 4], $all['summary']['by_domain']);
        $this->assertSame(4, $all['summary']['by_status']['draft']);
        $this->assertSame([], $all['summary']['files_incomplete']);
        $this->assertCount(4, $all['rows']);
        $this->assertSame('tools-occasions', $all['rows'][0]['key']);

        $this->assertCount(0, $rep->build(['status' => 'approved'])['rows']);
        $this->assertCount(4, $rep->build(['domain' => 'tools', 'status' => 'draft'])['rows']);
        $this->assertCount(4, $rep->build(['domain' => 'nope'])['rows']);   // فلتر غير معروف بيتتجاهل
    }

    #[Test]
    public function csv_has_bom_header_and_neutralises_formula_cells(): void
    {
        $rep = new DeenSourcesReport(new DeenReviewService($this->store(), app(AuditLogService::class)));
        $csv = $rep->csv(['columns' => ['key', 'name_en', 'servable'], 'rows' => [
            ['key' => 'a', 'name_en' => '=HYPERLINK("http://x")', 'servable' => true],
            ['key' => 'b', 'name_en' => 'مصدر, بفاصلة', 'servable' => false],
        ]]);

        $this->assertStringStartsWith("\xEF\xBB\xBFkey,name_en,servable\n", $csv);
        $this->assertStringContainsString("a,\"'=HYPERLINK(", $csv);
        $this->assertStringContainsString('b,"مصدر, بفاصلة",no', $csv);
    }

    // ------------------------------------------------------------------ recitation models

    private function buildTinyModel(): void
    {
        $store = $this->store();
        (new DeenRecitationBuilder(new DeenContentBuilder($store), $store))->build(['models' => ['quran-asr-tiny']]);
    }

    #[Test]
    public function models_list_reports_version_fingerprints_license_and_issues(): void
    {
        $this->buildTinyModel();
        $list = (new DeenRecitationModels($this->store()))->list();

        $by = [];
        foreach ($list['items'] as $i) {
            $by[$i['code']] = $i;
        }
        $tiny = $by['quran-asr-tiny'];
        $this->assertTrue($tiny['registered']);
        $this->assertSame(12, strlen($tiny['version']));
        $this->assertSame('MIT', $tiny['license']['license']);
        $this->assertSame('Test Publisher', $tiny['license']['attribution']);
        $this->assertCount(2, $tiny['files']);
        $this->assertSame(hash('sha256', str_repeat('M', 2048)), collect($tiny['files'])->firstWhere('name', 'model.int8.onnx')['sha256']);
        $this->assertTrue($tiny['incoming_ready']);
        $this->assertContains('unpinned_fingerprint', $tiny['issues']);
        $this->assertContains('not_approved', $tiny['issues']);
        $this->assertSame('publisher', $tiny['wer_source']);

        $this->assertFalse($by['quran-asr-small']['registered']);
        $this->assertContains('not_registered', $by['quran-asr-small']['issues']);
        $this->assertSame('quran-asr-small', $list['default']);
        $this->assertFalse($list['default_servable']);
    }

    #[Test]
    public function default_model_must_be_servable_and_approval_clears_the_issue(): void
    {
        config(['deen_recitation.default_model' => 'quran-asr-tiny']);
        $this->buildTinyModel();
        $find = fn () => collect((new DeenRecitationModels($this->store()))->list()['items'])->firstWhere('code', 'quran-asr-tiny');

        $this->assertTrue($find()['default']);
        $this->assertContains('default_not_servable', $find()['issues']);

        DB::table('deen_content_sources')->where('source_key', 'recitation-quran-asr-tiny')->update(['status' => 'approved']);
        $this->store()->writeStatuses(['recitation-quran-asr-tiny' => 'approved']);

        $this->assertTrue($find()['servable']);
        $this->assertNotContains('default_not_servable', $find()['issues']);
        $this->assertNotContains('not_approved', $find()['issues']);
        $this->assertTrue((new DeenRecitationModels($this->store()))->list()['default_servable']);
    }

    #[Test]
    public function verify_rehashes_files_and_detects_tampering(): void
    {
        $this->buildTinyModel();
        $m = new DeenRecitationModels($this->store());

        $ok = $m->verify('quran-asr-tiny');
        $this->assertTrue($ok['ok']);
        $this->assertTrue($ok['model_file_present']);
        $this->assertCount(2, $ok['files']);

        file_put_contents($this->tmp . '/deen/recitation/quran-asr-tiny/files/tokens.txt', 'tampered');
        $bad = $m->verify('quran-asr-tiny');
        $this->assertFalse($bad['ok']);
        $tokens = collect($bad['files'])->firstWhere('name', 'tokens.txt');
        $this->assertFalse($tokens['ok']);
        $this->assertNotSame($tokens['sha256_registered'], $tokens['sha256_actual']);
        $this->assertTrue(collect($bad['files'])->firstWhere('name', 'model.int8.onnx')['ok']);

        $this->assertNull($m->verify('quran-asr-small'));   // مش مسجّل
        $this->assertNull($m->verify('../etc'));             // كود غير صالح
    }

    // ------------------------------------------------------------------ controller

    #[Test]
    public function controller_returns_clean_errors_and_csv_download(): void
    {
        $this->buildTools();
        $c = $this->app->make(DeenContentAdminController::class);

        $this->assertSame(404, $c->versions(Request::create('/x'), 'nope-key')->getStatusCode());
        $this->assertSame(422, $c->compare(Request::create('/x', 'GET', ['b' => 'current']), 'tools-tasbih')->getStatusCode());
        $this->assertSame(404, $c->reimportPlan(Request::create('/x'), 'quran-text-uthmani')->getStatusCode());
        $this->assertSame(404, $c->task(Request::create('/x'), 999)->getStatusCode());
        $this->assertSame(404, $c->model(Request::create('/x'), 'quran-asr-small-x')->getStatusCode());

        $plan = json_decode($c->reimportPlan(Request::create('/x'), 'tools-tasbih')->getContent(), true)['data'];
        $this->assertTrue($plan['supported']);
        $this->assertSame('deen:build-content --only=tools', $plan['command']);
        $this->assertNull($plan['running']);

        $res = $c->report(Request::create('/x', 'GET', ['format' => 'csv']));
        $this->assertStringStartsWith('text/csv', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="deen-sources-', (string) $res->headers->get('Content-Disposition'));
        $this->assertStringStartsWith("\xEF\xBB\xBFkey,domain", $res->getContent());

        $snap = $c->snapshot(Request::create('/x', 'POST'), 'tools-tasbih');
        $this->assertSame(200, $snap->getStatusCode());
        $this->assertSame(404, $c->snapshot(Request::create('/x', 'POST'), 'tools-nope')->getStatusCode());
    }
}
