<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenLibraryBuilder;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;

/**
 * php artisan deen:build-library                          (كل الرفوف من config deen.library.files)
 * php artisan deen:build-library --shelf=books            (رف واحد أو أكتر: books,audio,radio)
 * php artisan deen:build-library --shelf=radio --file=/path/my-radio.php   (ملف بديل لرف واحد)
 */
class DeenBuildLibrary extends Command
{
    protected $signature = 'deen:build-library
        {--shelf= : رفوف معيّنة مفصولة بفاصلة (books,audio,radio)}
        {--file= : ملفات بديلة مفصولة بفاصلة (مع رف واحد فقط)}';
    protected $description = 'Deen: build the Islamic library shelves (books, audio, radio) and register each shelf for Sharia review.';

    public function handle(): int
    {
        $say = fn ($l) => $this->line($l);
        $shelves = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('shelf')))));
        $files = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('file')))));
        try {
            $b = new DeenLibraryBuilder(new DeenContentBuilder(app(DeenStore::class), $say), $say);
            $done = $b->build(array_filter(['shelves' => $shelves ?: null, 'files' => $files ?: null], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($done as $e) {
            $this->info(sprintf('Done. %s — %d items, status=%s', $e['key'], $e['items'], $e['status']));
        }
        $this->line('Links (audio / radio / book links) are NOT checked at build time. The reviewer must open them and confirm the license allows linking.');
        $this->line('Next: php artisan deen:review sync, then have each shelf reviewed from the Deen admin page.');

        return self::SUCCESS;
    }
}
