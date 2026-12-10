<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;

/**
 * php artisan deen:build-content [--only=tools|audio]
 * بيبني المحتوى الثابت (السبحة، طرق حساب المواقيت، المناسبات، قائمة القرّاء) من config/deen_content.php و config/deen_audio.php
 * ويسجّله في المراجعة الشرعية. آمن تعيد تشغيله: المحتوى اللي ما اتغيّرش بيحتفظ بحالة اعتماده.
 */
class DeenBuildContent extends Command
{
    protected $signature = 'deen:build-content {--only= : tools أو audio فقط}';
    protected $description = 'Deen: build static tools/audio content (tasbih, prayer methods, occasions, reciters) and register it for review.';

    public function handle(): int
    {
        $b = new DeenContentBuilder(app(DeenStore::class), fn ($l) => $this->line($l));
        try {
            $only = (string) $this->option('only');
            $done = [];
            if ($only === '' || $only === 'tools') {
                $done['tools'] = $b->buildTools();
            }
            if ($only === '' || $only === 'audio') {
                $done['audio'] = $b->buildAudio();
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        foreach ($done as $domain => $m) {
            foreach ((array) $m['sources'] as $s) {
                $this->line(sprintf('  [%s] %-28s %s', $domain, $s['key'], $s['status'] ?? 'draft'));
            }
        }
        $this->info('Done. Next: php artisan deen:review sync (then approve the sources you reviewed).');
        return self::SUCCESS;
    }
}
