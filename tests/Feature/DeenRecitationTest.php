<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DeenOfflineController;
use App\Http\Controllers\Api\DeenRecitationController;
use App\Services\AuditLogService;
use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenPrivacyService;
use App\Services\Deen\DeenRecitationBuilder;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * قسم الدين — بند 13 (تسليم 1): تسجيل موديل التعرف على التلاوة كمصدر مراجعة + حزمة أوفلاين + ملخص الخصوصية.
 * بيشتغل على مجلدات مؤقتة وsqlite :memory: (من غير جداول المراجعة: المصادر بتفضل draft، والاعتماد بيتحاكى بكتابة الحالة في المانيفست).
 */
class DeenRecitationTest extends TestCase
{
    private string $tmp;
    private string $incoming;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/deen-rec-' . bin2hex(random_bytes(6));
        $this->incoming = $this->tmp . '/incoming';
        File::ensureDirectoryExists($this->tmp . '/deen');
        File::ensureDirectoryExists($this->incoming . '/quran-asr-tiny');
        file_put_contents($this->incoming . '/quran-asr-tiny/model.int8.onnx', str_repeat('M', 2048));
        file_put_contents($this->incoming . '/quran-asr-tiny/vocab.json', '{"a":1}');
        config([
            'deen.path' => $this->tmp . '/deen',
            'deen.require_approval' => true,
            'deen_recitation.enabled' => true,
            'deen_recitation.incoming_path' => $this->incoming,
            'deen_recitation.models.quran-asr-tiny.source_url' => 'https://example.org/model',
            'deen_recitation.models.quran-asr-tiny.attribution' => 'Test Publisher',
            'deen_recitation.models.quran-asr-tiny.files' => [],
        ]);
        $this->app->forgetInstance(DeenStore::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function build(array $opt = []): array
    {
        $store = $this->app->make(DeenStore::class);

        return (new DeenRecitationBuilder(new DeenContentBuilder($store), $store))->build($opt + ['models' => ['quran-asr-tiny']]);
    }

    private function approve(): void
    {
        $this->app->make(DeenStore::class)->writeStatuses(['recitation-quran-asr-tiny' => 'approved']);
    }

    private function json($res): array
    {
        return json_decode($res->getContent(), true);
    }

    #[Test]
    public function build_registers_source_with_license_attribution_and_file_fingerprints_as_draft(): void
    {
        $e = $this->build()[0];
        $this->assertSame('recitation-quran-asr-tiny', $e['key']);
        $this->assertSame('draft', $e['status']);
        $this->assertSame('CC BY 4.0', $e['license']);
        $this->assertSame('Test Publisher', $e['attribution']);
        $this->assertSame(hash('sha256', str_repeat('M', 2048)), collect($e['meta']['files'])->firstWhere('name', 'model.int8.onnx')['sha256']);

        $card = json_decode(file_get_contents($this->tmp . '/deen/recitation/quran-asr-tiny/model-card.json'), true)['data'];
        $this->assertFalse($card['privacy']['audio_stored']);
        $this->assertFalse($card['privacy']['audio_sent_to_server']);
        $this->assertSame('Publisher-reported figure, not independently measured.', $card['published_wer_note']);
    }

    #[Test]
    public function fingerprint_changes_when_license_or_file_changes(): void
    {
        $a = $this->build()[0]['sha256'];
        $this->assertSame($a, $this->build()[0]['sha256']);

        config(['deen_recitation.models.quran-asr-tiny.attribution' => 'Someone Else']);
        $b = $this->build()[0]['sha256'];
        $this->assertNotSame($a, $b);

        file_put_contents($this->incoming . '/quran-asr-tiny/model.int8.onnx', str_repeat('N', 2048));
        $this->assertNotSame($b, $this->build()[0]['sha256']);
    }

    #[Test]
    public function build_refuses_empty_attribution_or_source(): void
    {
        config(['deen_recitation.models.quran-asr-tiny.attribution' => '']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('attribution is empty');
        $this->build();
    }

    #[Test]
    public function build_refuses_wrong_fingerprint_and_bad_files(): void
    {
        config(['deen_recitation.models.quran-asr-tiny.files' => ['model.int8.onnx' => ['sha256' => str_repeat('0', 64)]]]);
        try {
            $this->build();
            $this->fail('expected fingerprint mismatch');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('fingerprint mismatch', $e->getMessage());
        }

        config(['deen_recitation.models.quran-asr-tiny.files' => []]);
        file_put_contents($this->incoming . '/quran-asr-tiny/run.sh', 'echo hi');
        try {
            $this->build();
            $this->fail('expected disallowed type');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('file type not allowed', $e->getMessage());
        }
        unlink($this->incoming . '/quran-asr-tiny/run.sh');

        unlink($this->incoming . '/quran-asr-tiny/vocab.json');
        try {
            $this->build();
            $this->fail('expected missing vocab');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('vocab_file', $e->getMessage());
        }
    }

    #[Test]
    public function failed_build_keeps_the_previous_good_version(): void
    {
        $this->build();
        config(['deen_recitation.models.quran-asr-tiny.attribution' => '']);
        try {
            $this->build();
        } catch (RuntimeException) {
        }
        $this->assertFileExists($this->tmp . '/deen/recitation/quran-asr-tiny/files/model.int8.onnx');
    }

    #[Test]
    public function draft_is_hidden_until_approved_then_served_with_ranges_and_fingerprint_etag(): void
    {
        $this->build();
        $ctl = $this->app->make(DeenRecitationController::class);

        $this->assertSame([], $this->json($ctl->catalog(Request::create('/x')))['data']['items']);
        $this->assertSame(404, $ctl->file(Request::create('/x'), 'quran-asr-tiny', 'model.int8.onnx')->getStatusCode());
        $this->assertSame([], $this->json($this->app->make(DeenOfflineController::class)->manifest(Request::create('/x')))['data']['packs'] ?? []);

        $this->approve();
        $this->app->forgetInstance(DeenStore::class);
        $ctl = $this->app->make(DeenRecitationController::class);

        $items = $this->json($ctl->catalog(Request::create('/x')))['data']['items'];
        $this->assertCount(1, $items);
        $this->assertSame('quran-asr-tiny', $items[0]['id']);
        $this->assertSame('Test Publisher', $items[0]['attribution']);
        $this->assertSame('publisher', $items[0]['wer_source']);
        $this->assertTrue($items[0]['on_device']);

        $sha = hash('sha256', str_repeat('M', 2048));
        $res = $ctl->file(Request::create('/x'), 'quran-asr-tiny', 'model.int8.onnx');
        $this->assertInstanceOf(BinaryFileResponse::class, $res);
        $this->assertSame('"' . $sha . '"', $res->headers->get('ETag'));
        $this->assertSame('bytes', $res->headers->get('Accept-Ranges'));

        // اسم ملف مش مسجّل (حتى لو موجود على الدسك) = 404.
        file_put_contents($this->tmp . '/deen/recitation/quran-asr-tiny/files/extra.json', '{}');
        $this->assertSame(404, $ctl->file(Request::create('/x'), 'quran-asr-tiny', 'extra.json')->getStatusCode());
        $this->assertSame(404, $ctl->file(Request::create('/x'), 'quran-asr-tiny', '..model.onnx')->getStatusCode());
    }

    #[Test]
    public function offline_manifest_lists_the_pack_with_file_hashes_and_license(): void
    {
        $this->build();
        $this->approve();
        $this->app->forgetInstance(DeenStore::class);
        // المانيفست محتاج المصحف جاهز أو مجال تاني؛ المجال ده لوحده كافي (domainsReady).
        $packs = $this->json($this->app->make(DeenOfflineController::class)->manifest(Request::create('/x')))['data']['packs'];
        $p = collect($packs)->firstWhere('id', 'recitation:quran-asr-tiny');
        $this->assertNotNull($p);
        $this->assertSame('recitation', $p['type']);
        $this->assertSame(2048 + 7, $p['bytes']);
        $this->assertSame('recitation/quran-asr-tiny/files/model.int8.onnx', collect($p['files'])->firstWhere('bytes', 2048)['path']);
        $this->assertSame('CC BY 4.0', $p['license']);
        $this->assertSame('Test Publisher', $p['attribution']);
    }

    #[Test]
    public function disabled_flag_hides_everything(): void
    {
        $this->build();
        $this->approve();
        config(['deen_recitation.enabled' => false]);
        $this->app->forgetInstance(DeenStore::class);
        $ctl = $this->app->make(DeenRecitationController::class);
        $this->assertSame([], $this->json($ctl->catalog(Request::create('/x')))['data']['items']);
        $this->assertSame(404, $ctl->file(Request::create('/x'), 'quran-asr-tiny', 'model.int8.onnx')->getStatusCode());
    }

    #[Test]
    public function privacy_overview_says_no_audio_is_stored_or_sent(): void
    {
        config(['deen_sync.enabled' => true]);
        (require base_path('database/migrations/2028_04_16_100000_create_deen_sync_tables.php'))->up();
        $this->app->instance(AuditLogService::class, $this->createMock(AuditLogService::class));
        $ov = $this->app->make(DeenPrivacyService::class)->overview(1);

        $this->assertFalse($ov['guarantees']['audio_recordings_stored']);
        $this->assertFalse($ov['guarantees']['audio_sent_to_server']);
        $this->assertTrue($ov['guarantees']['recitation_processed_on_device']);
        $this->assertFalse($ov['recitation']['audio_stored']);
        $this->assertTrue($ov['recitation']['runs_on_device']);
        $this->assertFalse($ov['recitation']['available']);

        $this->build();
        $this->approve();
        $this->app->forgetInstance(DeenStore::class);
        $this->app->forgetInstance(DeenPrivacyService::class);
        $this->assertTrue($this->app->make(DeenPrivacyService::class)->overview(1)['recitation']['available']);
    }
}
