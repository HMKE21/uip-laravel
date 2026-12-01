<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenStore;
use App\Services\Deen\KnowledgeImporter;
use Illuminate\Console\Command;

/**
 * php artisan deen:import-knowledge                              (المحتوى الأولي: database/deen/knowledge/seed.json)
 * php artisan deen:import-knowledge --file=/path/knowledge.json  (محتواك المراجَع)
 * php artisan deen:import-knowledge --section=fiqh,seerah        (أقسام معيّنة بس)
 */
class DeenImportKnowledge extends Command
{
    protected $signature = 'deen:import-knowledge
        {--file= : ملف JSON (الافتراضي config deen.knowledge.seed_file)}
        {--section= : أقسام معيّنة مفصولة بفاصلة (fiqh,seerah,prophets,history)}';
    protected $description = 'Deen: import Islamic knowledge (fiqh, seerah, prophets, history) and register each section for Sharia review.';

    public function handle(): int
    {
        $say = fn ($l) => $this->line($l);
        $sections = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('section')))));
        try {
            $imp = new KnowledgeImporter(new DeenContentBuilder(app(DeenStore::class), $say), $say);
            $done = $imp->run(array_filter([
                'file'     => $this->option('file') ?: null,
                'sections' => $sections ?: null,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($done as $e) {
            $this->info(sprintf('Done. %s — %d entries in %d topics, status=%s', $e['key'], $e['items'], $e['topics'] ?? 0, $e['status']));
        }
        $this->line('Next: php artisan deen:review sync, then have each section reviewed by its specialist from the Deen admin page.');

        return self::SUCCESS;
    }
}
