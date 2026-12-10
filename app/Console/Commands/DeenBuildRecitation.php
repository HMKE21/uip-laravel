<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenRecitationBuilder;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;

/**
 * php artisan deen:build-recitation                               (كل الموديلات المعرّفة في config deen_recitation.models)
 * php artisan deen:build-recitation --model=quran-asr-tiny        (موديل واحد أو أكتر مفصولين بفاصلة)
 * php artisan deen:build-recitation --model=quran-asr-tiny --dir=/path/to/files   (مجلد استلام بديل لموديل واحد)
 */
class DeenBuildRecitation extends Command
{
    protected $signature = 'deen:build-recitation
        {--model= : أكواد موديلات معيّنة مفصولة بفاصلة}
        {--dir= : مجلد استلام بديل (مع موديل واحد فقط)}';
    protected $description = 'Deen: register on-device recitation-recognition models (license, attribution, fingerprint) for Sharia/technical review and offline packs.';

    public function handle(): int
    {
        $say = fn ($l) => $this->line($l);
        $models = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('model')))));
        $dir = trim((string) $this->option('dir'));
        try {
            $store = app(DeenStore::class);
            $b = new DeenRecitationBuilder(new DeenContentBuilder($store, $say), $store, $say);
            $done = $b->build(array_filter(['models' => $models ?: null, 'dir' => $dir !== '' ? $dir : null], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($done as $e) {
            $this->info(sprintf('Done. %s — %d files, status=%s', $e['key'], $e['items'], $e['status']));
        }
        $this->line('The model is NOT served until it is approved (when DEEN_REQUIRE_APPROVAL=true) — the reviewer must confirm the license and attribution on the original page.');
        $this->line('Next: php artisan deen:review sync, then have each model reviewed from the Deen admin page.');

        return self::SUCCESS;
    }
}
