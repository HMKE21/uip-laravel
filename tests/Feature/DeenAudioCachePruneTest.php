<?php

namespace Tests\Feature;

use App\Services\Deen\DeenAudioCache;
use App\Services\Deen\DeenStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — كاش الصوت المؤقت: سقف بالحجم + مدة صلاحية + تنضيف تلقائي بنظام الأقدم استخدامًا. مجلد مؤقت، مفيش شبكة.
 */
class DeenAudioCachePruneTest extends TestCase
{
    private string $tmp;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/deen-audio-' . bin2hex(random_bytes(6));
        $this->dir = $this->tmp . '/deen/audio-cache/alafasy';
        File::ensureDirectoryExists($this->dir);
        config(['deen.path' => $this->tmp . '/deen', 'deen_audio.cache_max_mb' => 0, 'deen_audio.cache_ttl_days' => 0, 'deen_audio.auto_prune' => true]);
        $this->app->forgetInstance(DeenStore::class);
        $this->app->forgetInstance(DeenAudioCache::class);
        Cache::forget('deen_audio_autoprune');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function svc(): DeenAudioCache
    {
        return app(DeenAudioCache::class);
    }

    /** ملف صوت بحجم $kb كيلوبايت وعمره $ageSeconds. */
    private function file(string $name, int $kb, int $ageSeconds): string
    {
        $p = $this->dir . '/' . $name;
        file_put_contents($p, str_repeat('a', $kb * 1024));
        touch($p, time() - $ageSeconds);

        return $p;
    }

    #[Test]
    public function without_limit_or_ttl_nothing_is_deleted(): void
    {
        $this->file('001001.mp3', 10, 99 * 86400);
        $this->assertSame(0, $this->svc()->prune(0));
        $this->assertFileExists($this->dir . '/001001.mp3');
    }

    #[Test]
    public function files_not_used_within_the_ttl_are_removed(): void
    {
        config(['deen_audio.cache_ttl_days' => 7]);
        $old = $this->file('001001.mp3', 10, 8 * 86400);
        $fresh = $this->file('001002.mp3', 10, 2 * 86400);

        $this->assertSame(1, $this->svc()->prune(0));
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
    }

    #[Test]
    public function over_the_size_limit_the_least_recently_used_go_first(): void
    {
        $a = $this->file('001001.mp3', 600, 3000);   // الأقدم
        $b = $this->file('001002.mp3', 600, 2000);
        $c = $this->file('001003.mp3', 600, 1000);   // الأحدث

        $deleted = $this->svc()->prune(1);   // 1 ميجا = يستحمل ملف واحد بس (٦٠٠ ك)

        $this->assertSame(2, $deleted);
        $this->assertFileDoesNotExist($a);
        $this->assertFileDoesNotExist($b);
        $this->assertFileExists($c);
    }

    #[Test]
    public function a_cache_hit_counts_as_use_and_saves_an_old_file_from_eviction(): void
    {
        $oldButPlayed = $this->file('001001.mp3', 600, 5 * 86400);
        $this->file('001002.mp3', 600, 3 * 86400);

        $this->assertNotNull($this->svc()->cached('alafasy', 1, 1));   // اتسمع دلوقتي

        $this->svc()->prune(1);

        $this->assertFileExists($oldButPlayed);                         // الأقدم اتحمّل بس اتسمع، فبقى الأحدث استخدامًا
        $this->assertFileDoesNotExist($this->dir . '/001002.mp3');
    }

    #[Test]
    public function a_fresh_hit_does_not_touch_the_file_again(): void
    {
        $p = $this->file('001001.mp3', 10, 60);
        clearstatcache();
        $before = filemtime($p);
        $this->svc()->cached('alafasy', 1, 1);
        clearstatcache();
        $this->assertSame($before, filemtime($p));
    }

    #[Test]
    public function orphan_temp_and_lock_files_are_cleaned_but_recent_ones_stay(): void
    {
        config(['deen_audio.cache_ttl_days' => 7]);
        $oldTmp = $this->file('001001.mp3.tmp123', 1, 7200);
        $oldLock = $this->file('warm-001.lock', 1, 7200);
        $newTmp = $this->file('001002.mp3.tmp456', 1, 30);

        $this->svc()->prune(0);

        $this->assertFileDoesNotExist($oldTmp);
        $this->assertFileDoesNotExist($oldLock);
        $this->assertFileExists($newTmp);   // تحميل شغّال دلوقتي
    }

    #[Test]
    public function auto_prune_runs_once_per_interval_and_can_be_switched_off(): void
    {
        config(['deen_audio.cache_max_mb' => 1]);
        $a = $this->file('001001.mp3', 600, 3000);
        $this->file('001002.mp3', 600, 2000);

        $this->assertSame(1, $this->svc()->autoPrune());
        $this->assertFileDoesNotExist($a);

        $this->file('001003.mp3', 600, 500);
        $this->assertSame(0, $this->svc()->autoPrune());   // لسه جوه الفترة

        Cache::forget('deen_audio_autoprune');
        config(['deen_audio.auto_prune' => false]);
        $this->assertSame(0, $this->svc()->autoPrune());
    }

    #[Test]
    public function defaults_are_small_and_expire(): void
    {
        $cfg = require base_path('config/deen_audio.php');
        $this->assertLessThanOrEqual(512, $cfg['cache_max_mb']);
        $this->assertGreaterThan(0, $cfg['cache_ttl_days']);
        $this->assertTrue($cfg['auto_prune']);
    }
}
