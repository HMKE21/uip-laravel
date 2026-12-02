<?php

namespace App\Services\Deen;

use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — F3: سجل المصادر + سير المراجعة الشرعية + سجل التعديلات.
 *
 * - الداتا بيز (deen_content_sources) هي مصدر الحقيقة لحالة كل مصدر.
 * - بعد أي تغيير بتتنسخ الحالة في manifest.json (ذريًا) عشان تقديم المحتوى للمستخدمين يفضل من غير استعلام داتا بيز.
 * - كل انتقال بيتسجّل في deen_content_revisions (append-only) وفي audit_logs (سلسلة التدقيق العامة للمنصة).
 * - الاعتماد مربوط ببصمة sha256 للمحتوى: لو المحتوى اتغيّر (استيراد جديد) الحالة بترجع draft تلقائيًا.
 */
class DeenReviewService
{
    private const T_SRC = 'deen_content_sources';
    private const T_REV = 'deen_content_revisions';

    private static ?bool $ready = null;

    public function __construct(private DeenStore $store, private AuditLogService $audit)
    {
    }

    public static function tablesReady(): bool
    {
        if (self::$ready === true) {
            return true;
        }
        $ok = Schema::hasTable(self::T_SRC) && Schema::hasTable(self::T_REV);
        if ($ok) {
            self::$ready = true; // مبنخزّنش false: الـ migration ممكن تشتغل بعدين في نفس الـ worker
        }

        return $ok;
    }

    // ------------------------------------------------------------------ registry / import

    /**
     * يسجّل/يحدّث مصادر المانيفست في الداتا بيز ويرجّع الحالة الفعلية لكل مصدر [key => status].
     *
     * - مصدر جديد: draft (أو suspended لو كان موقوف في الملف). حالة "approved" في ملف من غير سجل مراجعة مش بتتصدّق.
     * - مصدر موجود ومحتواه ما اتغيّرش: حالته زي ما هي (الاعتماد يفضل).
     * - مصدر موجود ومحتواه اتغيّر (sha256 مختلف): يرجع draft ويتمسح الاعتماد (الموقوف يفضل موقوف لحد ما يتفتح من جديد).
     *
     * @param array<int,array<string,mixed>> $sources عناصر زي اللي بيكتبها QuranImporter في manifest
     * @param string $origin import = جاي من أمر الاستيراد، sync = تسجيل لمحتوى موجود فعلًا
     * @return array<string,string>
     */
    public function reconcile(array $sources, string $origin = 'sync', ?int $actorId = null): array
    {
        $map = [];
        foreach ($sources as $s) {
            $key = (string) ($s['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $sha = isset($s['sha256']) && $s['sha256'] !== '' ? (string) $s['sha256'] : null;
            $fetched = !empty($s['fetched_at']) && ($ts = strtotime((string) $s['fetched_at'])) ? date('Y-m-d H:i:s', $ts) : null;
            $fields = [
                'domain'      => in_array((string) ($s['domain'] ?? ''), DeenDomains::ALL, true) ? (string) $s['domain'] : (DeenDomains::ofKey($key) ?? DeenDomains::QURAN),
                'type'        => (string) ($s['type'] ?? 'text'),
                'name_ar'     => mb_substr((string) ($s['name_ar'] ?? $key), 0, 190),
                'name_en'     => mb_substr((string) ($s['name_en'] ?? $key), 0, 190),
                'source_url'  => mb_substr((string) ($s['source_url'] ?? ''), 0, 500) ?: null,
                'license'     => mb_substr((string) ($s['license'] ?? ''), 0, 190) ?: null,
                'license_url' => mb_substr((string) ($s['license_url'] ?? ''), 0, 500) ?: null,
                'attribution' => (string) ($s['attribution'] ?? '') ?: null,
                'notice'      => (string) ($s['notice'] ?? '') ?: null,
                'sha256'      => $sha,
                'items'       => (int) ($s['items'] ?? 0),
                'fetched_at'  => $fetched,
            ];
            $fileStatus = DeenReview::normalize($s['status'] ?? null);

            $map[$key] = DB::transaction(function () use ($key, $sha, $fields, $fileStatus, $origin, $actorId) {
                $row = DB::table(self::T_SRC)->where('source_key', $key)->lockForUpdate()->first();
                $now = now();

                if (!$row) {
                    $status = $fileStatus === DeenReview::SUSPENDED ? DeenReview::SUSPENDED : DeenReview::DRAFT;
                    DB::table(self::T_SRC)->insert($fields + [
                        'source_key' => $key, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->revision($key, 'register', null, $status, $actorId, $origin === 'import' ? 'registered by import' : 'registered from existing content', $sha);

                    return $status;
                }

                $status = (string) $row->status;
                $contentChanged = $sha !== null && (
                    ($row->sha256 !== null && $row->sha256 !== $sha)
                    || ($status === DeenReview::APPROVED && $row->approved_sha256 !== $sha)
                );

                $update = [];
                foreach ($fields as $col => $val) {
                    if ((string) ($row->{$col} ?? '') !== (string) ($val ?? '')) {
                        $update[$col] = $val;
                    }
                }

                if ($contentChanged) {
                    $new = ($status === DeenReview::SUSPENDED) ? DeenReview::SUSPENDED : DeenReview::DRAFT;
                    $update += [
                        'status' => $new, 'approved_by' => null, 'approved_at' => null, 'approved_sha256' => null,
                        'review_note' => null,
                    ];
                    $this->revision($key, 'content_changed', $status, $new, $actorId, 'content hash changed; approval cleared', $sha);
                    $status = $new;
                } elseif ($origin === 'import') {
                    $this->revision($key, 'import', $status, $status, $actorId, 'content unchanged', $sha);
                }

                if ($update) {
                    $update['updated_at'] = $now;
                    DB::table(self::T_SRC)->where('id', $row->id)->update($update);
                }

                return $status;
            });
        }

        return $map;
    }

    /** يسجّل مصادر الـ manifest الحالي في الداتا بيز (لو لسه) ويثبّت حالات الداتا بيز في الملف. */
    public function syncFromManifest(?int $actorId = null): void
    {
        foreach (DeenDomains::ALL as $domain) {
            $m = $this->store->manifestOf($domain);
            if ($m) {
                $this->reconcile((array) ($m['sources'] ?? []), 'sync', $actorId);
            }
        }
        $this->pushManifest();
    }

    /** ينسخ حالات الداتا بيز لـ manifest.json. */
    public function pushManifest(): bool
    {
        $map = DB::table(self::T_SRC)->pluck('status', 'source_key')->all();

        return $this->store->writeStatuses($map);
    }

    // ------------------------------------------------------------------ workflow

    /**
     * @return array<string,mixed> تفاصيل المصدر بعد الانتقال
     * @throws DeenReviewException
     */
    public function transition(string $key, string $action, ?int $actorId, ?string $note = null, ?string $ip = null): array
    {
        $def = DeenReview::ACTIONS[$action] ?? null;
        if (!$def) {
            throw new DeenReviewException('unknown_action', 'Unknown review action.', 422);
        }
        $note = $note !== null ? trim(mb_substr($note, 0, 1000)) : null;
        if ($note === '') {
            $note = null;
        }
        if ($def['note'] && $note === null) {
            throw new DeenReviewException('note_required', 'A note explaining the reason is required for this action.', 422);
        }

        [$id, $from, $to] = DB::transaction(function () use ($key, $action, $def, $actorId, $note, $ip) {
            $row = DB::table(self::T_SRC)->where('source_key', $key)->lockForUpdate()->first();
            if (!$row) {
                throw new DeenReviewException('source_not_found', 'Content source not found.', 404);
            }
            $from = (string) $row->status;
            if (!in_array($from, $def['from'], true)) {
                throw new DeenReviewException('invalid_transition', "Cannot {$action} a source that is {$from}.", 409);
            }
            $now = now();
            $upd = ['status' => $def['to'], 'updated_at' => $now];

            switch ($action) {
                case 'submit':
                case 'reopen':
                    $upd += ['submitted_by' => $actorId, 'submitted_at' => $now, 'review_note' => $note];
                    break;
                case 'approve':
                    if (!config('deen.allow_self_approve', true) && $actorId && (int) $row->submitted_by === $actorId) {
                        throw new DeenReviewException('self_approval', 'The reviewer must be a different person than the one who submitted it.', 403);
                    }
                    if (empty($row->sha256)) {
                        throw new DeenReviewException('content_missing', 'This source has no content fingerprint; re-import it first.', 422);
                    }
                    $f = $this->files($key);
                    if (!$f['ok']) {
                        throw new DeenReviewException('content_missing', "Content files are incomplete ({$f['found']} of {$f['expected']}); re-import before approving.", 422);
                    }
                    $upd += [
                        'reviewed_by' => $actorId, 'reviewed_at' => $now, 'approved_by' => $actorId, 'approved_at' => $now,
                        'approved_sha256' => $row->sha256, 'review_note' => $note,
                    ];
                    break;
                case 'reject':
                    $upd += ['reviewed_by' => $actorId, 'reviewed_at' => $now, 'review_note' => $note];
                    break;
                case 'suspend':
                    $upd += [
                        'reviewed_by' => $actorId, 'reviewed_at' => $now, 'review_note' => $note,
                        'approved_by' => null, 'approved_at' => null, 'approved_sha256' => null,
                    ];
                    break;
            }

            DB::table(self::T_SRC)->where('id', $row->id)->update($upd);
            $this->revision($key, $action, $from, $def['to'], $actorId, $note, $row->sha256, $ip);

            return [(int) $row->id, $from, $def['to']];
        });

        $this->pushManifest();
        $this->audit->record($actorId, 'deen.source.' . $action, 'deen_source', $id, ['status' => $from], ['status' => $to, 'source' => $key, 'note' => $note], $ip);

        return $this->detail($key);
    }

    // ------------------------------------------------------------------ reads

    /** @return array<string,mixed> */
    public function overview(): array
    {
        $counts = array_fill_keys(DeenReview::ALL, 0);
        foreach (DB::table(self::T_SRC)->selectRaw('status, COUNT(*) as c')->groupBy('status')->get() as $r) {
            $counts[(string) $r->status] = (int) $r->c;
        }
        $last = DB::table(self::T_REV)->orderByDesc('id')->first(['created_at']);

        return [
            'ready'            => $this->store->ready(),
            'version'          => $this->store->manifest()['version'] ?? null,
            'generated_at'     => $this->store->manifest()['generated_at'] ?? null,
            'require_approval' => (bool) config('deen.require_approval'),
            'allow_self_approve' => (bool) config('deen.allow_self_approve', true),
            'counts'           => $counts,
            'domains'          => $this->domainCounts(),
            'total'            => array_sum($counts),
            'last_activity_at' => $last?->created_at,
        ];
    }

    /** @return array<string,int> عدد المصادر في كل مجال (المسجّلة في الداتا بيز). */
    private function domainCounts(): array
    {
        $out = array_fill_keys(DeenDomains::ALL, 0);
        foreach (DB::table(self::T_SRC)->selectRaw('domain, COUNT(*) as c')->groupBy('domain')->get() as $r) {
            $out[(string) $r->domain] = (int) $r->c;
        }

        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function sources(): array
    {
        $this->syncFromManifest();
        $rows = DB::table(self::T_SRC)->orderBy('domain')->orderBy('type')->orderBy('source_key')->get();
        $names = $this->names($rows);

        return $rows->map(fn ($r) => $this->format($r, $names))->all();
    }

    /** @return array<string,mixed> */
    public function detail(string $key): array
    {
        $row = DB::table(self::T_SRC)->where('source_key', $key)->first();
        if (!$row) {
            throw new DeenReviewException('source_not_found', 'Content source not found.', 404);
        }
        $revs = DB::table(self::T_REV . ' as r')->leftJoin('users as u', 'u.id', '=', 'r.actor_id')
            ->where('r.source_key', $key)->orderByDesc('r.id')->limit(50)
            ->select('r.*', 'u.full_name as actor_name')->get();
        $names = $this->names(collect([$row]));

        return $this->format($row, $names) + [
            'files'     => $this->files($key),
            'revisions' => $revs->map(fn ($r) => $this->formatRevision($r))->all(),
        ];
    }

    /**
     * سجل التعديلات (الأحدث أولًا). فلاتر: source, action, actor_id, from, to (تواريخ Y-m-d).
     *
     * @param array<string,mixed> $f
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int}
     */
    public function revisions(array $f, int $page = 1, int $perPage = 30): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $q = DB::table(self::T_REV . ' as r')->leftJoin('users as u', 'u.id', '=', 'r.actor_id');
        if (!empty($f['source'])) {
            $q->where('r.source_key', (string) $f['source']);
        }
        // بند 2: فلتر القسم (المجال). المفتاح بيبدأ باسم المجال (quran-… / hadith-…)، والقيمة بتتقبل لو من DeenDomains::ALL بس (مفيش LIKE على إدخال حر).
        if (!empty($f['domain']) && in_array((string) $f['domain'], DeenDomains::ALL, true)) {
            $q->where('r.source_key', 'like', (string) $f['domain'] . '-%');
        }
        if (!empty($f['action'])) {
            $q->where('r.action', (string) $f['action']);
        }
        if (!empty($f['actor_id'])) {
            $q->where('r.actor_id', (int) $f['actor_id']);
        }
        if (!empty($f['from']) && strtotime((string) $f['from'])) {
            $q->where('r.created_at', '>=', date('Y-m-d 00:00:00', strtotime((string) $f['from'])));
        }
        if (!empty($f['to']) && strtotime((string) $f['to'])) {
            $q->where('r.created_at', '<=', date('Y-m-d 23:59:59', strtotime((string) $f['to'])));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('r.id')->forPage($page, $perPage)->select('r.*', 'u.full_name as actor_name')->get();

        return [
            'items'    => $rows->map(fn ($r) => $this->formatRevision($r))->all(),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /** عيّنة من محتوى المصدر للمراجع (سورة كاملة، أو الفهرس) من غير بوابة الحالة. */
    public function preview(string $key, int $n): array
    {
        $domain = DeenDomains::ofKey($key);
        if ($domain !== null && $domain !== DeenDomains::QURAN) {
            return $this->previewDomain($key, $n);
        }
        $d = DeenQuranKeys::describe($key);
        if (!$d) {
            throw new DeenReviewException('source_not_found', 'Content source not found.', 404);
        }
        if ($d['type'] !== 'metadata' && ($n < 1 || $n > 114)) {
            throw new DeenReviewException('bad_surah', 'Surah must be between 1 and 114.', 422);
        }
        $rel = match ($d['type']) {
            'text'        => "quran/surah/{$n}.json",
            'translation' => "quran/tr/{$d['code']}/{$n}.json",
            'tafsir'      => "quran/tafsir/{$d['code']}/{$n}.json",
            default       => 'quran/index.json',
        };
        $p = $this->store->file($rel);
        if (!$p) {
            throw new DeenReviewException('file_missing', 'Content file is missing; re-import this source.', 404);
        }
        $j = json_decode((string) file_get_contents($p), true);

        return is_array($j) ? ($j['data'] ?? $j) : [];
    }

    /**
     * عيّنة من مصدر في مجال غير المصحف (قارئ، أذكار، أدوات). الملفات بتتحدد من مدخل المصدر في مانيفست مجاله.
     * أذكار: n = رقم الفئة (من 1). الباقي بيرجع كله.
     *
     * @return array<string,mixed>
     */
    private function previewDomain(string $key, int $n): array
    {
        $entry = $this->store->sourceEntry($key);
        $rel = $entry ? (string) (((array) ($entry['files'] ?? []))[0] ?? '') : '';
        $p = $rel !== '' ? $this->store->file($rel) : null;
        if (!$p) {
            throw new DeenReviewException('file_missing', 'Content file is missing; rebuild this source.', 404);
        }
        $type = (string) ($entry['type'] ?? '');
        if ($type === 'hadith') {
            // n = رقم الكتاب (من 1): فهرس الكتاب + أحاديث الكتاب ده (للمراجع يشوف النص والدرجة والتخريج).
            $code = (string) ($entry['code'] ?? '');
            $idx = json_decode((string) file_get_contents($p), true);
            $books = (array) ($idx['data']['books'] ?? []);
            $i = max(1, min(max(1, count($books)), $n));
            $bp = $this->store->file("hadith/{$code}/book/{$i}.json");
            $bj = $bp ? json_decode((string) file_get_contents($bp), true) : null;

            return ['books_count' => count($books), 'index' => $i, 'grades' => $idx['data']['grades'] ?? null, 'book' => is_array($bj) ? ($bj['data'] ?? null) : null];
        }
        if ($type === 'knowledge') {
            // n = رقم الموضوع (من 1): مواده كاملة بفقراتها ومراجعها.
            $kj = json_decode((string) file_get_contents($p), true);
            $topics = (array) ($kj['data']['topics'] ?? []);
            $i = max(1, min(max(1, count($topics)), $n));

            return ['topics_count' => count($topics), 'index' => $i, 'topic' => $topics[$i - 1] ?? null];
        }
        if ($type === 'guide') {
            // n = رقم القسم (من 1): القسم كامل بفقراته ومراجعه + البيانات المنظّمة للدليل (النصاب، الأيام…).
            $gj = json_decode((string) file_get_contents($p), true);
            $secs = (array) ($gj['data']['sections'] ?? []);
            $i = max(1, min(max(1, count($secs)), $n));

            return ['sections_count' => count($secs), 'index' => $i, 'data' => $gj['data']['data'] ?? null, 'section' => $secs[$i - 1] ?? null];
        }
        if ($type === 'library') {
            // بند 12: n = رقم العنصر (من 1) للكتب والصوتيات (كتاب بفصوله وروابطه ومراجعه / سلسلة بحلقاتها وروابطها)، ورقم الصفحة (20 إذاعة) للإذاعات.
            // المراجع لازم يفتح كل رابط ويتأكد إنه شغّال وإن الترخيص بيسمح قبل الاعتماد (الروابط ما بتتجرّبش وقت البناء).
            $shelf = (string) ($entry['code'] ?? '');
            $cj = json_decode((string) file_get_contents($p), true);
            $items = (array) ($cj['data']['items'] ?? []);
            if ($shelf === 'radio') {
                $per = 20;
                $pages = max(1, (int) ceil(count($items) / $per));
                $i = max(1, min($pages, $n));

                return ['shelf' => $shelf, 'count' => count($items), 'categories' => $cj['data']['categories'] ?? null, 'pages' => $pages, 'index' => $i, 'stations' => array_slice($items, ($i - 1) * $per, $per)];
            }
            $i = max(1, min(max(1, count($items)), $n));
            $id = (string) ($items[$i - 1]['id'] ?? '');
            $rel2 = $shelf === 'audio' ? "library/audio/series/{$id}.json" : "library/books/{$id}/index.json";
            $ip = DeenDomains::validCode($id) ? $this->store->file($rel2) : null;
            $ij = $ip ? json_decode((string) file_get_contents($ip), true) : null;

            return ['shelf' => $shelf, 'count' => count($items), 'categories' => $cj['data']['categories'] ?? null, 'index' => $i, 'item' => is_array($ij) ? ($ij['data'] ?? null) : null];
        }
        if ($type === 'quiz') {
            // n = رقم الصفحة (20 سؤال في الصفحة): السؤال والخيارات والإجابة الصحيحة والتعليل.
            $qj = json_decode((string) file_get_contents($p), true);
            $qs = (array) ($qj['data']['questions'] ?? []);
            $per = 20;
            $pages = max(1, (int) ceil(count($qs) / $per));
            $i = max(1, min($pages, $n));

            return ['count' => count($qs), 'levels' => $qj['data']['levels'] ?? null, 'pages' => $pages, 'index' => $i, 'questions' => array_slice($qs, ($i - 1) * $per, $per)];
        }
        $j = json_decode((string) file_get_contents($p), true);
        $data = is_array($j) ? ($j['data'] ?? $j) : [];
        if (isset($data['categories']) && is_array($data['categories'])) {
            $total = count($data['categories']);
            $i = max(1, min($total, $n)) - 1;

            return ['categories_count' => $total, 'index' => $i + 1, 'category' => $data['categories'][$i] ?? null];
        }

        return is_array($data) ? $data : [];
    }

    /** هل ملفات المصدر كاملة على الديسك؟ @return array{ok:bool,expected:int,found:int} */
    public function files(string $key): array
    {
        $domain = DeenDomains::ofKey($key);
        if ($domain !== null && $domain !== DeenDomains::QURAN) {
            $entry = $this->store->sourceEntry($key);
            $list = $entry ? array_values(array_filter((array) ($entry['files'] ?? []), 'is_string')) : [];
            $found = 0;
            foreach ($list as $rel) {
                if ($this->store->file($rel) !== null) {
                    $found++;
                }
            }

            return ['ok' => $list !== [] && $found >= count($list), 'expected' => count($list), 'found' => $found];
        }
        $d = DeenQuranKeys::describe($key);
        if (!$d) {
            return ['ok' => false, 'expected' => 0, 'found' => 0];
        }
        $root = $this->store->root() . '/quran';
        $count = fn (string $dir) => count(glob($root . '/' . $dir . '/*.json') ?: []);
        switch ($d['type']) {
            case 'text':
                $expected = 114 + 604 + 2;
                $found = $count('surah') + $count('page') + (is_file($root . '/search.txt') ? 1 : 0) + (is_file($root . '/bundle.json') ? 1 : 0);
                break;
            case 'metadata':
                $expected = 1;
                $found = is_file($root . '/index.json') ? 1 : 0;
                break;
            case 'translation':
                $expected = 114;
                $found = $count('tr/' . $d['code']);
                break;
            default:
                $expected = 114;
                $found = $count('tafsir/' . $d['code']);
        }

        return ['ok' => $found >= $expected, 'expected' => $expected, 'found' => $found];
    }

    // ------------------------------------------------------------------ helpers

    private function revision(string $key, string $action, ?string $from, ?string $to, ?int $actorId, ?string $note, ?string $sha, ?string $ip = null): void
    {
        DB::table(self::T_REV)->insert([
            'source_key' => $key, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'actor_id' => $actorId, 'note' => $note, 'sha256' => $sha, 'ip_address' => $ip, 'created_at' => now(),
        ]);
    }

    /** @param \Illuminate\Support\Collection<int,object> $rows @return array<int,string> */
    private function names($rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            foreach (['submitted_by', 'reviewed_by', 'approved_by'] as $c) {
                if (!empty($r->{$c})) {
                    $ids[(int) $r->{$c}] = true;
                }
            }
        }
        if (!$ids) {
            return [];
        }

        return DB::table('users')->whereIn('id', array_keys($ids))->pluck('full_name', 'id')->all();
    }

    /** @param array<int,string> $names @return array<string,mixed> */
    private function format(object $r, array $names): array
    {
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[(int) $id] ?? null] : null;
        $inManifest = $this->store->sourceStatus((string) $r->source_key) !== null;

        return [
            'key'          => $r->source_key,
            'domain'       => $r->domain,
            'type'         => $r->type,
            'name_ar'      => $r->name_ar,
            'name_en'      => $r->name_en,
            'status'       => $r->status,
            'license'      => $r->license,
            'license_url'  => $r->license_url,
            'source_url'   => $r->source_url,
            'attribution'  => $r->attribution,
            'notice'       => $r->notice,
            'sha256'       => $r->sha256,
            'items'        => (int) $r->items,
            'fetched_at'   => $r->fetched_at,
            'review_note'  => $r->review_note,
            'submitted_by' => $who($r->submitted_by),
            'submitted_at' => $r->submitted_at,
            'reviewed_by'  => $who($r->reviewed_by),
            'reviewed_at'  => $r->reviewed_at,
            'approved_by'  => $who($r->approved_by),
            'approved_at'  => $r->approved_at,
            'in_manifest'  => $inManifest,
            'servable'     => $inManifest && $this->store->sourceServable((string) $r->source_key),
            'updated_at'   => $r->updated_at,
        ];
    }

    /** @return array<string,mixed> */
    private function formatRevision(object $r): array
    {
        return [
            'id'          => (int) $r->id,
            'source'      => $r->source_key,
            'action'      => $r->action,
            'from_status' => $r->from_status,
            'to_status'   => $r->to_status,
            'actor'       => $r->actor_id ? ['id' => (int) $r->actor_id, 'name' => $r->actor_name ?? null] : null,
            'note'        => $r->note,
            'sha256'      => $r->sha256,
            'ip_address'  => $r->ip_address,
            'created_at'  => $r->created_at,
        ];
    }
}
