<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenGuideBuilder;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;

/**
 * php artisan deen:build-guides --domain=seasons                (الزكاة، الصيام، رمضان، الحج — من config deen.seasons.files)
 * php artisan deen:build-guides --domain=learn                  (دروس التجويد — من config deen.learn.files)
 * php artisan deen:build-guides --domain=seasons --code=zakat   (دليل واحد بس)
 * php artisan deen:build-guides --domain=seasons --file=/path/seasons.php   (محتواك المراجَع)
 * بدون --domain بيبني المجالين. آمن تعيد تشغيله: المحتوى اللي ما اتغيّرش بيحتفظ بحالة اعتماده.
 */
class DeenBuildGuides extends Command
{
    protected $signature = 'deen:build-guides
        {--domain= : seasons أو learn (الافتراضي الاتنين)}
        {--code= : أدلة معيّنة مفصولة بفاصلة (zakat,fasting,ramadan,hajj / tajweed)}
        {--file= : ملف محتوى بديل (ملف PHP بنفس شكل ملفات المحتوى)}';
    protected $description = 'Deen: build guide content (seasons: zakat/fasting/ramadan/hajj, learn: tajweed) and register each guide for Sharia review.';

    public function handle(): int
    {
        $say = fn ($l) => $this->line($l);
        $domain = (string) $this->option('domain');
        $domains = $domain === '' ? DeenDomains::GUIDES : [$domain];
        if ($domain !== '' && !in_array($domain, DeenDomains::GUIDES, true)) {
            $this->error('--domain must be seasons or learn.');

            return self::FAILURE;
        }
        $codes = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('code')))));
        $file = (string) $this->option('file');
        if ($file !== '' && count($domains) !== 1) {
            $this->error('--file needs --domain.');

            return self::FAILURE;
        }
        $b = new DeenGuideBuilder(new DeenContentBuilder(app(DeenStore::class), $say), $say);
        try {
            foreach ($domains as $d) {
                $done = $b->buildGuides($d, array_filter([
                    'files' => $file !== '' ? [$file] : null,
                    'codes' => $codes ?: null,
                ], fn ($v) => $v !== null));
                foreach ($done as $e) {
                    $this->info(sprintf('Done. %s — %d sections, status=%s', $e['key'], $e['items'], $e['status']));
                }
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('Next: php artisan deen:review sync, then have each guide reviewed by its specialist from the Deen admin page.');

        return self::SUCCESS;
    }
}
