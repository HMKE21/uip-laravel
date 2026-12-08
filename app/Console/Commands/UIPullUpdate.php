<?php

namespace App\Console\Commands;

use App\Models\UIPullJob;
use App\Services\UIPullBinary;
use Illuminate\Console\Command;

/**
 * UIPull — صيانة دورية:
 *   php artisan uipull:update           ينزّل yt-dlp لو مش موجود، ويحدّثه لو فيه نسخة أحدث (بيحترم UIPULL_UPDATE_HOURS)
 *   php artisan uipull:update --force   تحديث فوري بغض النظر عن آخر فحص
 *   php artisan uipull:update --status  يعرض حالة الأداة بس من غير ما يغيّر حاجة
 *
 * ومعاه تنضيف سجل التحميلات المنتهية الأقدم من UIPULL_KEEP_JOBS_DAYS.
 * اتجدول يوميًا في routes/console.php. شغّله مرة يدويًا بعد أول نشر عشان الأداة تتنزّل قبل أول طالب يستخدمها.
 */
class UIPullUpdate extends Command
{
    protected $signature = 'uipull:update {--force : تحديث فوري} {--status : عرض الحالة فقط}';
    protected $description = 'Install/update yt-dlp for UIPull and prune old finished download jobs';

    public function handle(UIPullBinary $binary): int
    {
        if ($this->option('status')) {
            $this->line('yt-dlp: ' . ($binary->available() ? ($binary->version() ?? 'installed (version unknown)') : 'NOT installed'));
            $this->line('path:   ' . ($binary->path(false) ?? '-'));

            return self::SUCCESS;
        }

        if (!config('uipull.enabled')) {
            $this->warn('UIPull is disabled (UIPULL_ENABLED=false).');

            return self::SUCCESS;
        }

        $r = $binary->update((bool) $this->option('force'));
        $this->info('yt-dlp ' . ($r['version'] ?? '?') . ' — ' . $r['reason']);

        $days = (int) config('uipull.keep_jobs_days', 30);
        $deleted = UIPullJob::whereIn('status', ['done', 'failed', 'canceled'])
            ->where('created_at', '<', now()->subDays($days))
            ->delete();
        $this->info("Pruned {$deleted} finished jobs older than {$days} days.");

        return in_array($r['reason'], ['install_failed'], true) ? self::FAILURE : self::SUCCESS;
    }
}
