<?php

namespace App\Services\Deen;

/**
 * قسم الدين — بند 11: السؤال اليومي (من غير بيانات مستخدم ومن غير داتا بيز).
 * بيتختار بترتيب ثابت حسب التاريخ: اليوم d ← المجموعة رقم (d mod عدد المجموعات المتاحة) والسؤال رقم (⌊d / عدد المجموعات⌋ mod عدد أسئلتها)،
 * فكل المستخدمين بيشوفوا نفس السؤال في نفس اليوم والمواضيع بتتنوّع يوم بعد يوم. مجموعة موقوفة (أو غير معتمدة لو require_approval شغّال) بتختفي من الدوران.
 * ملف واحد بس بيتقرا في الطلب (ملف المجموعة المختارة).
 */
class DeenQuizService
{
    public function __construct(private DeenStore $store)
    {
    }

    /** @return list<array<string,mixed>> المجموعات المتاحة بترتيب العرض (order ثم code). */
    public function servable(): array
    {
        $out = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::QUIZ)['sources'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($key, 5));
            if ($key === '' || !DeenDomains::validContentCode($code) || (int) ($s['items'] ?? 0) < 1 || !$this->store->sourceServable($key)) {
                continue;
            }
            $out[] = ['code' => $code, 'key' => $key] + $s;
        }
        usort($out, fn ($a, $b) => [(int) ($a['order'] ?? 99), $a['code']] <=> [(int) ($b['order'] ?? 99), $b['code']]);

        return $out;
    }

    /**
     * @return array{set:string,set_name:?string,index:int,question:array<string,mixed>}|null
     */
    public function daily(string $date): ?array
    {
        $sets = $this->servable();
        if (!$sets) {
            return null;
        }
        $day = DeenHomeService::dayNumber($date);
        $n = count($sets);
        $set = $sets[$day % $n];
        $count = (int) $set['items'];
        $idx = intdiv($day, $n) % $count;
        $p = $this->store->file("quiz/{$set['code']}/questions.json");
        $j = $p ? json_decode((string) file_get_contents($p), true) : null;
        $list = is_array($j) ? (array) ($j['data']['questions'] ?? []) : [];
        if (!$list) {
            return null;
        }
        $q = $list[$idx % count($list)] ?? null;

        return is_array($q) ? ['set' => (string) $set['code'], 'set_name' => $set['name_ar'] ?? null, 'index' => $idx % count($list), 'question' => $q] : null;
    }
}
