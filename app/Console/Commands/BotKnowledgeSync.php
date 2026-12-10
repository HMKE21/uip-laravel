<?php

namespace App\Console\Commands;

use App\Services\Bot\BotKnowledgeImporter;
use Illuminate\Console\Command;

class BotKnowledgeSync extends Command
{
    protected $signature = 'bot:kb-sync {--only-new : أضف الجديد فقط دون المساس بالموجود (يحافظ على تعديلات المسؤول)} {--no-guides : دون أدلة البوابات} {--prune : امسح مواضيع الأدلة (guide-*) التي حُذفت من الملفات}';

    protected $description = 'Import/refresh the UIPE bot knowledge base (curated JSON + portal guides).';

    public function handle(BotKnowledgeImporter $importer): int
    {
        $s = $importer->sync((bool) $this->option('only-new'), !$this->option('no-guides'), (bool) $this->option('prune'));
        $this->info(sprintf(
            'curated=%d guides=%d created=%d updated=%d skipped=%d invalid=%d pruned=%d',
            $s['curated'], $s['guides'], $s['created'], $s['updated'], $s['skipped'], $s['invalid'], $s['pruned']
        ));
        if ($s['invalid'] > 0) {
            $this->warn('بعض المواضيع/الملفات ناقصة (عنوان أو إجابة بالعربي/الإنجليزي) — راجع storage/logs.');
        }

        return self::SUCCESS;
    }
}
