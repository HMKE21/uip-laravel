<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** صف واحد = موضوع في قاعدة معرفة البوت (عربي + إنجليزي). شوف App\Services\Bot\KnowledgeRetriever. */
class BotKnowledge extends Model
{
    protected $table = 'bot_knowledge';

    protected $fillable = [
        'slug', 'category', 'audience', 'title_ar', 'title_en', 'answer_ar', 'answer_en',
        'questions_ar', 'questions_en', 'keywords', 'links', 'related', 'priority', 'is_active',
    ];

    protected $casts = [
        'questions_ar' => 'array', 'questions_en' => 'array', 'keywords' => 'array',
        'links' => 'array', 'related' => 'array', 'is_active' => 'boolean', 'priority' => 'integer',
    ];
}
