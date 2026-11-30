<?php

namespace Tests\Unit;

use App\Services\Deen\DeenAudioCache;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenHomeService;
use PHPUnit\Framework\TestCase;

class DeenHomeServiceTest extends TestCase
{
    public function test_resolve_date_accepts_only_valid_dates_within_two_days(): void
    {
        $now = strtotime('2026-12-01 12:00:00 UTC');
        $this->assertSame('2026-12-02', DeenHomeService::resolveDate('2026-12-02', $now));
        $this->assertSame('2026-11-29', DeenHomeService::resolveDate('2026-11-29', $now));
        $this->assertSame('2026-12-01', DeenHomeService::resolveDate('2026-12-09', $now));
        $this->assertSame('2026-12-01', DeenHomeService::resolveDate('2026-02-31', $now));
        $this->assertSame('2026-12-01', DeenHomeService::resolveDate('garbage', $now));
        $this->assertSame('2026-12-01', DeenHomeService::resolveDate(null, $now));
    }

    public function test_day_number_is_consecutive(): void
    {
        $this->assertSame(DeenHomeService::dayNumber('2026-12-01') + 1, DeenHomeService::dayNumber('2026-12-02'));
    }

    public function test_ayah_counts_table_is_complete(): void
    {
        $this->assertCount(114, DeenAudioCache::AYAH_COUNTS);
        $this->assertSame(6236, array_sum(DeenAudioCache::AYAH_COUNTS));
        $this->assertSame(286, DeenAudioCache::ayahCount(2));
        $this->assertNull(DeenAudioCache::ayahCount(115));
        $this->assertSame('002255.mp3', DeenAudioCache::fileName(2, 255));
    }

    public function test_mp3_sniffing_and_domain_keys(): void
    {
        $this->assertTrue(DeenAudioCache::looksLikeMp3('ID3' . str_repeat("\0", 10)));
        $this->assertTrue(DeenAudioCache::looksLikeMp3("\xFF\xFB\x90\x00"));
        $this->assertFalse(DeenAudioCache::looksLikeMp3('<html>error</html>'));
        $this->assertSame(DeenDomains::AUDIO, DeenDomains::ofKey('audio-alafasy'));
        $this->assertSame(DeenDomains::TOOLS, DeenDomains::ofKey('tools-tasbih'));
        $this->assertNull(DeenDomains::ofKey('other-x'));
        $this->assertTrue(DeenDomains::validCode('husary-mujawwad'));
        $this->assertFalse(DeenDomains::validCode('../x'));
    }
}
