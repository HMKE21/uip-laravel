<?php

namespace Tests\Unit;

use App\Services\UIPullDownloader;
use Tests\TestCase;

class UIPullDownloaderHelpersTest extends TestCase
{
    private function tmp(string $bytes): string
    {
        $f = tempnam(sys_get_temp_dir(), 'uipt');
        file_put_contents($f, $bytes);

        return $f;
    }

    public function test_signature_matches_real_content_only(): void
    {
        $pdf = $this->tmp("%PDF-1.7\n...");
        $html = $this->tmp('<html><script>alert(1)</script>');
        $this->assertTrue(UIPullDownloader::signatureOk($pdf, 'pdf'));
        $this->assertFalse(UIPullDownloader::signatureOk($html, 'pdf'));
        $this->assertFalse(UIPullDownloader::signatureOk($html, 'zip'));
        $this->assertTrue(UIPullDownloader::signatureOk($html, 'txt')); // مفيش توقيع معروف للنصوص
        $this->assertTrue(UIPullDownloader::signatureOk($this->tmp("ID3\x04\x00"), 'mp3'));
        $this->assertTrue(UIPullDownloader::signatureOk($this->tmp("\xFF\xE3\x00"), 'mp3'));
        $this->assertFalse(UIPullDownloader::signatureOk($html, 'mp3'));
        foreach ([$pdf, $html] as $f) {
            @unlink($f);
        }
    }

    public function test_quality_is_clamped_to_allowed_values(): void
    {
        $this->assertSame(720, UIPullDownloader::normalizeHeight(720));
        $this->assertSame(480, UIPullDownloader::normalizeHeight(500));
        $this->assertSame(144, UIPullDownloader::normalizeHeight(10));
        $this->assertSame(192, UIPullDownloader::normalizeBitrate(999));
        $this->assertSame(320, UIPullDownloader::normalizeBitrate(320));
    }

    public function test_ytdlp_environment_hides_app_secrets(): void
    {
        putenv('UIPULL_TEST_SECRET=1');
        $env = UIPullDownloader::sanitizedEnv();
        $this->assertFalse($env['UIPULL_TEST_SECRET'] ?? null);
        $this->assertArrayNotHasKey('PATH', $env);
        putenv('UIPULL_TEST_SECRET');
    }
}
