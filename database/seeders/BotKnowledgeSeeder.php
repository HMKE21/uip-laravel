<?php

namespace Database\Seeders;

use App\Services\Bot\BotKnowledgeImporter;
use Illuminate\Database\Seeder;

/**
 * قاعدة معرفة بوت UIPE (عربي/إنجليزي): المحتوى اليدوي (data/kb/*.json) + أدلة البوابات.
 * تشغيل: php artisan db:seed --class=BotKnowledgeSeeder    (أو: php artisan bot:kb-sync)
 * آمن للتكرار: بيعمل upsert بالـ slug.
 */
class BotKnowledgeSeeder extends Seeder
{
    public function run(): void
    {
        $s = app(BotKnowledgeImporter::class)->sync();
        $this->command?->info(sprintf(
            'Bot knowledge: %d curated + %d guide topics (created %d, updated %d, invalid %d).',
            $s['curated'], $s['guides'], $s['created'], $s['updated'], $s['invalid']
        ));
    }
}
