<?php

namespace App\Console\Commands;

use App\Services\Deen\AdhkarImporter;
use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;

/**
 * php artisan deen:import-adhkar                    (تحميل مباشر من الرابط في config/deen.php)
 * php artisan deen:import-adhkar --file=/path/adhkar.json [--code=hisn]
 */
class DeenImportAdhkar extends Command
{
    protected $signature = 'deen:import-adhkar
        {--code=hisn : مجموعة الأذكار (مفتاحها في config/deen.php → adhkar)}
        {--file= : ملف JSON محلي بدل التحميل}
        {--min-categories= : أقل عدد فئات مقبول (للاختبار بملف صغير)}
        {--min-items= : أقل عدد أذكار مقبول}';
    protected $description = 'Deen: import adhkar & duas into static JSON files and register them for Sharia review.';

    public function handle(): int
    {
        $say = fn ($l) => $this->line($l);
        try {
            $imp = new AdhkarImporter(new DeenContentBuilder(app(DeenStore::class), $say), $say);
            $e = $imp->run(array_filter([
                'code'           => (string) $this->option('code'),
                'file'           => $this->option('file') ?: null,
                'min_categories' => $this->option('min-categories') !== null && $this->option('min-categories') !== '' ? (int) $this->option('min-categories') : null,
                'min_items'      => $this->option('min-items') !== null && $this->option('min-items') !== '' ? (int) $this->option('min-items') : null,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info(sprintf('Done. %s — %d adhkar in %d categories, status=%s', $e['key'], $e['items'], $e['categories'] ?? 0, $e['status']));
        $this->line('Next: php artisan deen:review sync, then review/approve it from the Deen admin page.');
        return self::SUCCESS;
    }
}
