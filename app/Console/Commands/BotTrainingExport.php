<?php

namespace App\Console\Commands;

use App\Models\BotKnowledge;
use Illuminate\Console\Command;

/**
 * php artisan bot:training-export [--out=storage/app/bot-training/kb.jsonl]
 * بيصدّر مواضيع قاعدة معرفة البوت الفعّالة (curated + أدلة البوابات) لملف JSONL، سطر لكل موضوع،
 * والـ placeholders ({{founder.*}} وغيرها) متبدّلة فعلًا. الملف ده هو مدخل training/build_dataset.py.
 * شغّل php artisan bot:kb-sync الأول عشان القاعدة تبقى محدّثة.
 */
class BotTrainingExport extends Command
{
    protected $signature = 'bot:training-export {--out= : مسار الملف (الافتراضي storage/app/bot-training/kb.jsonl)}';

    protected $description = 'Export the active UIPE bot knowledge base to JSONL for fine-tuning a small model.';

    public function handle(): int
    {
        $out = (string) ($this->option('out') ?: storage_path('app/bot-training/kb.jsonl'));
        $dir = dirname($out);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->error("Cannot create directory: {$dir}");

            return self::FAILURE;
        }
        $fh = @fopen($out, 'wb');
        if (!$fh) {
            $this->error("Cannot write: {$out}");

            return self::FAILURE;
        }
        $n = 0;
        BotKnowledge::where('is_active', true)->orderBy('id')->chunk(200, function ($rows) use ($fh, &$n) {
            foreach ($rows as $e) {
                fwrite($fh, json_encode([
                    'slug' => $e->slug,
                    'category' => $e->category,
                    'audience' => $e->audience,
                    'title_ar' => $e->title_ar,
                    'title_en' => $e->title_en,
                    'answer_ar' => $e->answer_ar,
                    'answer_en' => $e->answer_en,
                    'questions_ar' => $e->questions_ar ?: [],
                    'questions_en' => $e->questions_en ?: [],
                    'keywords' => $e->keywords ?: [],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                $n++;
            }
        });
        fclose($fh);
        $this->info("Exported {$n} topics → {$out}");
        if ($n === 0) {
            $this->warn('القاعدة فاضية — شغّل php artisan bot:kb-sync الأول.');
        }

        return self::SUCCESS;
    }
}
