<?php

namespace App\Services\Bot;

use App\Models\BotKnowledge;
use Illuminate\Support\Facades\Cache;

/**
 * فهرس المواضيع للتصفّح (قايمة /topics في تليجرام + GET /bot/topics للموقع): تصنيفات ومواضيع كل تصنيف،
 * مفلترة بصلاحية دور المستخدم (محتوى الأمان/الأدمن/التحليل مش بيظهر لغير أدواره).
 */
class BotTopicCatalog
{
    /** category => [عربي, English] */
    private const LABELS = [
        'platform' => ['عن المنصة', 'About the platform'], 'support' => ['الدعم والتواصل', 'Support & contact'],
        'account' => ['الحساب وتسجيل الدخول', 'Account & sign-in'], 'student' => ['الطالب والمشاريع', 'Students & projects'],
        'ai' => ['الذكاء الاصطناعي', 'AI features'], 'exams' => ['الامتحانات', 'Exams'], 'graduation' => ['التخرج والشهادات', 'Graduation & certificates'],
        'academics' => ['الدراسة والمقررات', 'Academics & courses'], 'community' => ['المجتمع', 'Community'],
        'institutions' => ['الجامعة والكلية والمشرف', 'University, faculty & supervisor'], 'communication' => ['الاجتماعات والمراسلات', 'Meetings & messaging'],
        'security' => ['الأمان وحماية الحساب', 'Security & account safety'], 'security-internal' => ['الأمان (فريق الأمان)', 'Security (security team)'],
        'bot' => ['عن البوت', 'About the bot'], 'troubleshooting' => ['حل المشاكل', 'Troubleshooting'], 'admin' => ['الإدارة', 'Administration'],
        'guide-student' => ['أدلة بوابة الطالب', 'Student portal guides'], 'guide-university' => ['أدلة بوابة الجامعة', 'University portal guides'],
        'guide-faculty' => ['أدلة بوابة الكلية', 'Faculty portal guides'], 'guide-academic-staff' => ['أدلة هيئة التدريس', 'Academic staff guides'],
        'guide-supervisor' => ['أدلة المشرف', 'Supervisor guides'], 'guide-admin' => ['أدلة الأدمن', 'Admin guides'],
        'guide-security' => ['أدلة بوابة الأمان', 'Security portal guides'], 'guide-data-analysis' => ['أدلة تحليل البيانات', 'Data analysis guides'],
    ];

    /** @return list<array<string,mixed>> صفوف خفيفة من القاعدة، مفلترة بالدور. */
    private function rows(?string $role): array
    {
        $key = 'uipe_bot:topics:v1:' . ($role ?: 'guest');

        return Cache::remember($key, 300, function () use ($role) {
            $out = [];
            foreach (BotKnowledge::where('is_active', true)->get(['id', 'slug', 'category', 'audience', 'title_ar', 'title_en', 'priority', 'hit_count']) as $e) {
                if (!KnowledgeRetriever::visibleTo($e, $role)) {
                    continue;
                }
                $out[] = [
                    'id' => (int) $e->id, 'category' => (string) $e->category, 'title_ar' => (string) $e->title_ar, 'title_en' => (string) $e->title_en,
                    'rank' => (int) $e->priority * 1000 + min(999, (int) $e->hit_count),
                ];
            }

            return $out;
        });
    }

    /** @return list<array{key:string,label_ar:string,label_en:string,count:int}> */
    public function categories(?string $role): array
    {
        $count = [];
        foreach ($this->rows($role) as $r) {
            $count[$r['category']] = ($count[$r['category']] ?? 0) + 1;
        }
        $out = [];
        foreach (array_keys(self::LABELS) as $k) {
            if (isset($count[$k])) {
                $out[] = ['key' => $k, 'label_ar' => self::LABELS[$k][0], 'label_en' => self::LABELS[$k][1], 'count' => $count[$k]];
            }
        }

        return $out;
    }

    /** @return array{items:list<array{id:int,title_ar:string,title_en:string}>,total:int,pages:int} */
    public function topics(string $category, ?string $role, int $page = 0, int $per = 8): array
    {
        $rows = array_values(array_filter($this->rows($role), fn ($r) => $r['category'] === $category));
        usort($rows, fn ($a, $b) => $b['rank'] <=> $a['rank']);
        $total = count($rows);
        $pages = max(1, (int) ceil($total / max(1, $per)));
        $page = max(0, min($page, $pages - 1));
        $items = array_map(fn ($r) => ['id' => $r['id'], 'title_ar' => $r['title_ar'], 'title_en' => $r['title_en']], array_slice($rows, $page * $per, $per));

        return ['items' => $items, 'total' => $total, 'pages' => $pages];
    }

    public function label(string $category, string $lang): string
    {
        $l = self::LABELS[$category] ?? [$category, $category];

        return $lang === 'ar' ? $l[0] : $l[1];
    }

    public static function knownCategory(string $category): bool
    {
        return isset(self::LABELS[$category]);
    }
}
