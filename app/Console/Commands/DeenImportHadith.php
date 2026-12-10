<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenStore;
use App\Services\Deen\HadithImporter;
use Illuminate\Console\Command;

/**
 * php artisan deen:import-hadith --code=bukhari                 (تحميل مباشر من الرابط في config/deen.php)
 * php artisan deen:import-hadith --code=muslim --file=/path/ara-muslim.json
 * php artisan deen:import-hadith --all                          (كل الكتب المعرّفة في config/deen.php → hadith.collections؛ اللي يفشل بيتكمّل اللي بعده)
 */
class DeenImportHadith extends Command
{
    protected $signature = 'deen:import-hadith
        {--code= : الكتاب (مفتاحه في config/deen.php → hadith.collections)}
        {--all : استيراد كل الكتب المعرّفة}
        {--file= : ملف JSON محلي بدل التحميل (مع --code فقط)}
        {--edition= : اسم نسخة مختلفة في مصدر التحميل (مع --code فقط)}
        {--min-hadith= : أقل عدد أحاديث مقبول (للاختبار بملف صغير)}';
    protected $description = 'Deen: import a hadith collection into static JSON files and register it for Sharia review.';

    public function handle(): int
    {
        $say = fn ($l) => $this->line($l);
        $all = (array) config('deen.hadith.collections', []);
        $codes = $this->option('all') ? array_keys($all) : array_filter([(string) $this->option('code')]);
        if (!$codes) {
            $this->error('Pass --code=<collection> or --all. Known: ' . implode(', ', array_keys($all)));

            return self::FAILURE;
        }
        if ($this->option('all') && ($this->option('file') || $this->option('edition'))) {
            $this->error('--file / --edition only work with a single --code.');

            return self::FAILURE;
        }
        $failed = 0;
        foreach ($codes as $code) {
            $this->line("== {$code}");
            try {
                $imp = new HadithImporter(new DeenContentBuilder(app(DeenStore::class), $say), $say);
                $e = $imp->run(array_filter([
                    'code'       => $code,
                    'file'       => $this->option('file') ?: null,
                    'edition'    => $this->option('edition') ?: null,
                    'min_hadith' => $this->option('min-hadith') !== null && $this->option('min-hadith') !== '' ? (int) $this->option('min-hadith') : null,
                ], fn ($v) => $v !== null));
                $this->info(sprintf('Done. %s — %d hadiths in %d books (%d with a grade), status=%s', $e['key'], $e['items'], $e['books'] ?? 0, $e['graded'] ?? 0, $e['status']));
            } catch (\Throwable $e) {
                $failed++;
                $this->error("{$code}: " . $e->getMessage());
            }
        }
        $this->line('Next: php artisan deen:review sync, then review/approve each collection from the Deen admin page.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
