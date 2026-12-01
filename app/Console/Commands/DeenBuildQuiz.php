<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenGuideBuilder;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;

/**
 * php artisan deen:build-quiz                       (كل مجموعات config deen.quiz.files)
 * php artisan deen:build-quiz --set=tajweed,quran   (مجموعات معيّنة بس)
 * php artisan deen:build-quiz --file=/a.php,/b.php  (ملفات بديلة)
 */
class DeenBuildQuiz extends Command
{
    protected $signature = 'deen:build-quiz
        {--set= : مجموعات معيّنة مفصولة بفاصلة (tajweed,quran,seerah,fiqh)}
        {--file= : ملفات مجموعات بديلة مفصولة بفاصلة}';
    protected $description = 'Deen: build quiz sets (tajweed, quran, seerah, fiqh) and register each set for Sharia review.';

    public function handle(): int
    {
        $say = fn ($l) => $this->line($l);
        $sets = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('set')))));
        $files = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('file')))));
        try {
            $b = new DeenGuideBuilder(new DeenContentBuilder(app(DeenStore::class), $say), $say);
            $done = $b->buildQuiz(array_filter(['sets' => $sets ?: null, 'files' => $files ?: null], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($done as $e) {
            $this->info(sprintf('Done. %s — %d questions, status=%s', $e['key'], $e['items'], $e['status']));
        }
        $this->line('Next: php artisan deen:review sync, then have each set reviewed from the Deen admin page.');

        return self::SUCCESS;
    }
}
