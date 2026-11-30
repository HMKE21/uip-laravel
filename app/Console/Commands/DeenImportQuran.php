<?php

namespace App\Console\Commands;

use App\Services\Deen\QuranImporter;
use Illuminate\Console\Command;

/**
 * php artisan deen:import-quran            (تحميل مباشر من Tanzil + التفسير الميسر + ترجمة en.sahih)
 * php artisan deen:import-quran --quran-file=/path/quran-uthmani.txt --meta-file=/path/quran-data.xml --no-tafsir
 */
class DeenImportQuran extends Command
{
    protected $signature = 'deen:import-quran
        {--quran-file= : ملف نص المصحف (صيغة Tanzil sura|aya|text) بدل التحميل}
        {--meta-file= : ملف quran-data.xml بدل التحميل}
        {--translation=* : ملف ترجمة محلي بصيغة code=path (مثال: en.sahih=/tmp/en.sahih.txt)}
        {--tafsir=* : استيراد تفسير بعينه فقط (slug)}
        {--no-tafsir : من غير تفاسير}';
    protected $description = 'Deen: import Quran text, metadata, translations and tafsir into static JSON files (no database).';

    public function handle(): int
    {
        $tr = [];
        foreach ((array) $this->option('translation') as $pair) {
            if (str_contains((string) $pair, '=')) {
                [$k, $v] = explode('=', (string) $pair, 2);
                $tr[trim($k)] = trim($v);
            }
        }
        try {
            $m = (new QuranImporter(fn ($l) => $this->line($l)))->run([
                'quran_file'   => $this->option('quran-file') ?: null,
                'meta_file'    => $this->option('meta-file') ?: null,
                'translations' => $tr,
                'tafsir'       => (array) $this->option('tafsir'),
                'no_tafsir'    => (bool) $this->option('no-tafsir'),
            ]);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info('Done. version=' . $m['version'] . ' sources=' . count($m['sources']));
        foreach ($m['sources'] as $s) {
            $this->line(sprintf('  - %-28s %-14s status=%s', $s['key'], $s['license'], $s['status']));
        }
        return self::SUCCESS;
    }
}
