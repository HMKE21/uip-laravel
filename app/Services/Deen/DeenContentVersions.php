<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 4: نسخ المحتوى والمقارنة بينها.
 *
 * كل لقطة (deen_content_versions) = بصمة المصدر + بيانات الترخيص + بصمة كل ملف من ملفاته.
 * الملفات الصغيرة (<= deen_admin.versions.max_file_bytes) بتتنسخ مضغوطة في deen_admin.versions.path (بره storage/app/deen،
 * فمفيش حاجة منها بتتقدّم للمستخدمين). الملفات الكبيرة (زي موديلات ONNX) بتتسجّل ببصمتها بس.
 *
 * المقارنة بتتم على أحد شكلين لكل طرف:
 *   - لقطة محفوظة (بالبصمة، أول 8 حروف على الأقل)  → فرق فعلي لو الملفات اتنسخت، أو فرق بصمات لو لأ.
 *   - current                                         → الملفات الحالية على الديسك (بتكشف كمان أي ملف اتغيّر أو اتمسح من برّه).
 * بصمة اتسجّلت في سجل المراجعة من غير لقطة بتظهر في القائمة كـ history بس ومتتقارنش (مفيش ملفات نقارن بيها).
 *
 * لا يحتوي على أي بيانات مستخدمين.
 */
class DeenContentVersions
{
    private const T = 'deen_content_versions';
    private const T_SRC = 'deen_content_sources';
    private const T_REV = 'deen_content_revisions';
    private const META_FIELDS = ['name_ar', 'name_en', 'license', 'license_url', 'source_url', 'attribution', 'notice'];

    public function __construct(private DeenStore $store)
    {
    }

    public static function tableReady(): bool
    {
        return Schema::hasTable(self::T);
    }

    /** مفتاح مصدر آمن (بيدخل في مسار الأرشيف). */
    public static function validKey(string $key): bool
    {
        return (bool) preg_match('/^[a-z0-9._-]{3,80}$/', $key) && !str_contains($key, '..');
    }

    // ------------------------------------------------------------------ files of a source

    /**
     * مسارات ملفات المصدر (نسبية لجذر المحتوى). بتتحدد من مدخل المصدر في المانيفست، ومن هيكل المصحف المعروف.
     *
     * @return array{paths:list<string>,truncated:bool,known:array<string,array{bytes:int,sha256:string}>}
     */
    public function filesOf(string $key): array
    {
        $max = (int) config('deen_admin.versions.max_files', 2000);
        $paths = [];
        $known = [];
        $domain = DeenDomains::ofKey($key);

        if ($domain === null || $domain === DeenDomains::QURAN) {
            $d = DeenQuranKeys::describe($key);
            $root = $this->store->root() . '/quran';
            $add = function (string $dir) use (&$paths, $root) {
                foreach (glob($root . '/' . $dir . '/*.json') ?: [] as $f) {
                    $paths[] = 'quran/' . $dir . '/' . basename($f);
                }
            };
            if ($d) {
                switch ($d['type']) {
                    case 'text':
                        $add('surah');
                        $add('page');
                        foreach (['search.txt', 'bundle.json'] as $f) {
                            if (is_file($root . '/' . $f)) {
                                $paths[] = 'quran/' . $f;
                            }
                        }
                        break;
                    case 'metadata':
                        if (is_file($root . '/index.json')) {
                            $paths[] = 'quran/index.json';
                        }
                        break;
                    case 'translation':
                        $add('tr/' . $d['code']);
                        break;
                    default:
                        $add('tafsir/' . $d['code']);
                }
            }
        } else {
            $entry = $this->store->sourceEntry($key);
            foreach ((array) ($entry['files'] ?? []) as $rel) {
                if (is_string($rel) && $rel !== '') {
                    $paths[] = $rel;
                }
            }
            // موديلات التسميع: ملفات الموديل نفسها (ليها بصمة وحجم متسجّلين وقت البناء).
            if (($entry['type'] ?? '') === 'recitation') {
                $code = (string) ($entry['code'] ?? '');
                foreach ((array) ($entry['meta']['files'] ?? []) as $f) {
                    $name = (string) ($f['name'] ?? '');
                    if ($code !== '' && $name !== '') {
                        $rel = "recitation/{$code}/files/{$name}";
                        $paths[] = $rel;
                        $known[$rel] = ['bytes' => (int) ($f['bytes'] ?? 0), 'sha256' => (string) ($f['sha256'] ?? '')];
                    }
                }
            }
        }

        $paths = array_values(array_unique($paths));
        sort($paths);
        $truncated = count($paths) > $max;

        return ['paths' => array_slice($paths, 0, $max), 'truncated' => $truncated, 'known' => $known];
    }

    // ------------------------------------------------------------------ capture

    /**
     * يلتقط نسخة من الحالة الحالية للمصدر (بصمات + أرشيف الملفات الصغيرة). بيرجّع اللقطة، أو null لو مفيش جدول/مصدر/بصمة.
     * لو اللقطة بنفس البصمة موجودة ومؤرشفة قبل كده بترجع زي ما هي من غير ما تتكرر.
     *
     * @return array<string,mixed>|null
     */
    public function capture(string $key, string $origin = 'snapshot', ?int $actorId = null): ?array
    {
        if (!self::tableReady() || !self::validKey($key)) {
            return null;
        }
        $src = DB::table(self::T_SRC)->where('source_key', $key)->first();
        $entry = $this->store->sourceEntry($key);
        if (!$src && !$entry) {
            return null;
        }
        $sha = (string) ($src->sha256 ?? ($entry['sha256'] ?? ''));
        if ($sha === '') {
            return null;
        }
        $cfg = (array) config('deen_admin.versions', []);
        $wantArchive = (bool) ($cfg['archive'] ?? true);

        $existing = DB::table(self::T)->where('source_key', $key)->where('sha256', $sha)->first();
        if ($existing && ($existing->archive_path !== null || !$wantArchive)) {
            return $this->format($existing);
        }

        $list = $this->filesOf($key);
        $root = $this->store->root();
        $archRoot = rtrim((string) ($cfg['path'] ?? ''), '/\\');
        $dirRel = $key . '/' . substr($sha, 0, 12);
        $dir = $archRoot . '/' . $dirRel;
        $budget = (int) ($cfg['max_archive_bytes'] ?? 0);
        $maxFile = (int) ($cfg['max_file_bytes'] ?? 0);
        $archive = $wantArchive && $archRoot !== '';
        if ($archive) {
            File::deleteDirectory($dir);
            File::ensureDirectoryExists($dir);
        }

        $files = [];
        $bytes = 0;
        $used = 0;
        $archivedCount = 0;
        foreach ($list['paths'] as $rel) {
            $abs = $this->store->file($rel);
            if (!$abs) {
                continue;
            }
            $size = (int) filesize($abs);
            $k = $list['known'][$rel] ?? null;
            $h = ($k && $k['bytes'] === $size && $k['sha256'] !== '') ? strtolower($k['sha256']) : (string) hash_file('sha256', $abs);
            $arch = false;
            if ($archive && $size <= $maxFile) {
                $raw = @file_get_contents($abs);
                $gz = $raw === false ? false : gzencode($raw, 6);
                if ($gz !== false && $used + strlen($gz) <= $budget && @file_put_contents($dir . '/' . sha1($rel) . '.gz', $gz) !== false) {
                    $used += strlen($gz);
                    $arch = true;
                    $archivedCount++;
                }
            }
            $bytes += $size;
            $files[] = ['path' => $rel, 'bytes' => $size, 'sha256' => $h, 'archived' => $arch];
        }
        if ($archive && $archivedCount === 0) {
            File::deleteDirectory($dir);
        }

        $meta = ['status' => $src->status ?? null, 'truncated' => $list['truncated']];
        foreach (self::META_FIELDS as $f) {
            $meta[$f] = $src->{$f} ?? ($entry[$f] ?? null);
        }
        $row = [
            'items'         => (int) ($src->items ?? ($entry['items'] ?? 0)),
            'fetched_at'    => $src->fetched_at ?? null,
            'meta'          => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'files'         => json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'files_count'   => count($files),
            'files_bytes'   => $bytes,
            'archive_path'  => $archivedCount > 0 ? $dirRel : null,
            'archive_bytes' => $used,
            'origin'        => in_array($origin, ['snapshot', 'before_reimport', 'after_reimport', 'rescan'], true) ? $origin : 'snapshot',
            'actor_id'      => $actorId,
        ];
        if ($existing) {
            DB::table(self::T)->where('id', $existing->id)->update($row);
        } else {
            DB::table(self::T)->insert($row + ['source_key' => $key, 'sha256' => $sha, 'created_at' => now()]);
        }
        $this->prune($key);

        return $this->format(DB::table(self::T)->where('source_key', $key)->where('sha256', $sha)->first());
    }

    /** يسيب أحدث N نسخة مؤرشفة لكل مصدر؛ الأقدم يتمسح أرشيفه (والبصمة تفضل). */
    public function prune(string $key): void
    {
        $keep = max(1, (int) config('deen_admin.versions.keep', 6));
        $root = rtrim((string) config('deen_admin.versions.path', ''), '/\\');
        $rows = DB::table(self::T)->where('source_key', $key)->whereNotNull('archive_path')->orderByDesc('id')->get();
        foreach ($rows->slice($keep) as $r) {
            $dir = $root . '/' . $r->archive_path;
            if ($root !== '' && self::validKey($key) && str_starts_with((string) $r->archive_path, $key . '/')) {
                File::deleteDirectory($dir);
            }
            $files = json_decode((string) $r->files, true);
            if (is_array($files)) {
                foreach ($files as $i => $f) {
                    $files[$i]['archived'] = false;
                }
            }
            DB::table(self::T)->where('id', $r->id)->update([
                'archive_path' => null, 'archive_bytes' => 0,
                'files' => json_encode($files ?: [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
    }

    // ------------------------------------------------------------------ list

    /**
     * نسخ المصدر (الأحدث أولًا): اللقطات المحفوظة + بصمات اتسجّلت في سجل المراجعة من غير لقطة (source = history).
     *
     * @return array{items:list<array<string,mixed>>,current_sha256:?string,approved_sha256:?string}
     */
    public function list(string $key): array
    {
        $src = DB::table(self::T_SRC)->where('source_key', $key)->first();
        $cur = $src && $src->sha256 ? (string) $src->sha256 : null;
        $appr = $src && $src->approved_sha256 ? (string) $src->approved_sha256 : null;

        $items = [];
        $seen = [];
        if (self::tableReady()) {
            foreach (DB::table(self::T)->where('source_key', $key)->orderByDesc('id')->get() as $r) {
                $f = $this->format($r);
                $f['source'] = 'snapshot';
                $items[] = $f;
                $seen[(string) $r->sha256] = true;
            }
        }
        if (Schema::hasTable(self::T_REV)) {
            $first = [];
            foreach (DB::table(self::T_REV)->where('source_key', $key)->whereNotNull('sha256')->orderBy('id')->get(['sha256', 'created_at']) as $r) {
                $first[(string) $r->sha256] ??= (string) $r->created_at;
            }
            foreach ($first as $sha => $at) {
                if (!isset($seen[$sha])) {
                    $items[] = [
                        'id' => null, 'sha256' => $sha, 'short' => substr($sha, 0, 12), 'items' => null, 'fetched_at' => null,
                        'files_count' => null, 'files_bytes' => null, 'archived' => false, 'origin' => null,
                        'created_at' => $at, 'source' => 'history',
                    ];
                }
            }
        }
        usort($items, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        foreach ($items as $i => $it) {
            $items[$i]['current'] = $cur !== null && $it['sha256'] === $cur;
            $items[$i]['approved'] = $appr !== null && $it['sha256'] === $appr;
            $items[$i]['comparable'] = $it['source'] === 'snapshot';
        }

        return ['items' => $items, 'current_sha256' => $cur, 'approved_sha256' => $appr];
    }

    // ------------------------------------------------------------------ compare

    /**
     * @param string $a بصمة (8 حروف hex على الأقل) أو current
     * @param string $b نفس الشكل
     * @return array<string,mixed>
     * @throws DeenReviewException
     */
    public function compare(string $key, string $a, string $b): array
    {
        if (!self::validKey($key) || !DB::table(self::T_SRC)->where('source_key', $key)->exists()) {
            throw new DeenReviewException('source_not_found', 'Content source not found.', 404);
        }
        $A = $this->side($key, $a);
        $B = $this->side($key, $b);

        $fa = $A['files'];
        $fb = $B['files'];
        $added = [];
        $removed = [];
        $changed = [];
        $same = 0;
        foreach ($fb as $p => $f) {
            if (!isset($fa[$p])) {
                $added[] = $p;
            } elseif ($fa[$p]['sha256'] !== $f['sha256']) {
                $changed[] = $p;
            } else {
                $same++;
            }
        }
        foreach ($fa as $p => $_) {
            if (!isset($fb[$p])) {
                $removed[] = $p;
            }
        }
        sort($added);
        sort($removed);
        sort($changed);

        $metaChanges = [];
        foreach (self::META_FIELDS as $f) {
            $va = (string) ($A['meta'][$f] ?? '');
            $vb = (string) ($B['meta'][$f] ?? '');
            if ($va !== $vb) {
                $metaChanges[] = ['field' => $f, 'from' => mb_substr($va, 0, 300), 'to' => mb_substr($vb, 0, 300)];
            }
        }

        $maxFiles = (int) config('deen_admin.versions.diff_max_files', 40);
        $details = [];
        foreach (array_slice($changed, 0, $maxFiles) as $p) {
            $details[] = $this->fileDiff($p, $fa[$p], $fb[$p], $A['read'], $B['read']);
        }

        return [
            'source'     => $key,
            'a'          => $this->sideInfo($A),
            'b'          => $this->sideInfo($B),
            'identical'  => $A['sha256'] === $B['sha256'] && !$added && !$removed && !$changed && !$metaChanges,
            'items_delta' => (int) $B['items'] - (int) $A['items'],
            'meta_changes' => $metaChanges,
            'files'      => [
                'added' => array_slice($added, 0, 200), 'removed' => array_slice($removed, 0, 200), 'changed' => array_slice($changed, 0, 200),
                'added_count' => count($added), 'removed_count' => count($removed), 'changed_count' => count($changed), 'unchanged_count' => $same,
            ],
            'details'    => $details,
            'details_truncated' => count($changed) > $maxFiles,
        ];
    }

    /**
     * @return array{label:string,sha256:string,items:int,fetched_at:?string,origin:?string,meta:array<string,mixed>,files:array<string,array<string,mixed>>,read:callable}
     * @throws DeenReviewException
     */
    private function side(string $key, string $ref): array
    {
        $ref = strtolower(trim($ref));
        if ($ref === 'current') {
            $src = DB::table(self::T_SRC)->where('source_key', $key)->first();
            $list = $this->filesOf($key);
            $files = [];
            foreach ($list['paths'] as $rel) {
                $abs = $this->store->file($rel);
                if ($abs) {
                    $k = $list['known'][$rel] ?? null;
                    $size = (int) filesize($abs);
                    $files[$rel] = ['path' => $rel, 'bytes' => $size, 'sha256' => ($k && $k['bytes'] === $size && $k['sha256'] !== '') ? strtolower($k['sha256']) : (string) hash_file('sha256', $abs), 'archived' => true];
                }
            }
            $meta = [];
            foreach (self::META_FIELDS as $f) {
                $meta[$f] = $src->{$f} ?? null;
            }
            $max = (int) config('deen_admin.versions.max_file_bytes', 0);

            return [
                'label' => 'current', 'sha256' => (string) ($src->sha256 ?? ''), 'items' => (int) ($src->items ?? 0), 'fetched_at' => $src->fetched_at ?? null,
                'origin' => null, 'meta' => $meta, 'files' => $files,
                'read' => function (string $rel) use ($max): ?string {
                    $abs = $this->store->file($rel);

                    return ($abs && filesize($abs) <= $max) ? (@file_get_contents($abs) ?: null) : null;
                },
            ];
        }
        if (!preg_match('/^[a-f0-9]{8,64}$/', $ref)) {
            throw new DeenReviewException('bad_version', 'Version must be "current" or a fingerprint prefix (at least 8 hex characters).', 422);
        }
        if (!self::tableReady()) {
            throw new DeenReviewException('versions_not_ready', 'Versions table is missing. Run php artisan migrate.', 503);
        }
        $rows = DB::table(self::T)->where('source_key', $key)->where('sha256', 'like', $ref . '%')->limit(2)->get();
        if ($rows->count() > 1) {
            throw new DeenReviewException('ambiguous_version', 'More than one version matches this fingerprint prefix; use a longer one.', 422);
        }
        $r = $rows->first();
        if (!$r) {
            throw new DeenReviewException('version_unavailable', 'No stored snapshot for this fingerprint (it is in the history as a hash only).', 404);
        }
        $files = [];
        foreach ((array) json_decode((string) $r->files, true) as $f) {
            if (is_array($f) && isset($f['path'])) {
                $files[(string) $f['path']] = $f;
            }
        }
        $meta = (array) json_decode((string) $r->meta, true);
        $archRoot = rtrim((string) config('deen_admin.versions.path', ''), '/\\');
        $archPath = $r->archive_path ? (string) $r->archive_path : null;

        return [
            'label' => substr((string) $r->sha256, 0, 12), 'sha256' => (string) $r->sha256, 'items' => (int) $r->items, 'fetched_at' => $r->fetched_at,
            'origin' => $r->origin, 'meta' => $meta, 'files' => $files,
            'read' => function (string $rel) use ($archRoot, $archPath, $files): ?string {
                if ($archPath === null || $archRoot === '' || empty($files[$rel]['archived']) || str_contains($archPath, '..')) {
                    return null;
                }
                $f = $archRoot . '/' . $archPath . '/' . sha1($rel) . '.gz';
                $raw = is_file($f) ? @file_get_contents($f) : false;
                $out = $raw === false ? false : @gzdecode($raw);

                return $out === false ? null : $out;
            },
        ];
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private function sideInfo(array $s): array
    {
        return [
            'label' => $s['label'], 'sha256' => $s['sha256'], 'items' => $s['items'], 'fetched_at' => $s['fetched_at'],
            'origin' => $s['origin'], 'files_count' => count($s['files']),
        ];
    }

    /**
     * @param array<string,mixed> $fa
     * @param array<string,mixed> $fb
     * @return array<string,mixed>
     */
    private function fileDiff(string $path, array $fa, array $fb, callable $readA, callable $readB): array
    {
        $out = ['path' => $path, 'bytes_a' => (int) $fa['bytes'], 'bytes_b' => (int) $fb['bytes'], 'kind' => 'binary', 'available' => false, 'changes' => [], 'truncated' => false];
        $ta = $readA($path);
        $tb = $readB($path);
        if ($ta === null || $tb === null) {
            return $out;   // أحد الطرفين مش مؤرشف (كبير أو اتمسح): فرق البصمة بس
        }
        $out['available'] = true;
        $max = (int) config('deen_admin.versions.diff_max_changes', 200);
        $ja = json_decode($ta, true);
        $jb = json_decode($tb, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($ja) && is_array($jb)) {
            $out['kind'] = 'json';
            $visits = 0;
            $this->jsonDiff($ja, $jb, '', $out['changes'], $max, $visits);
            $out['truncated'] = count($out['changes']) >= $max || $visits > 300000;

            return $out;
        }
        $out['kind'] = 'text';
        $la = preg_split('/\R/u', $ta) ?: [];
        $lb = preg_split('/\R/u', $tb) ?: [];
        $n = 0;
        $limit = max(count($la), count($lb));
        for ($i = 0; $i < $limit && $n < $max; $i++) {
            if (($la[$i] ?? null) !== ($lb[$i] ?? null)) {
                $out['changes'][] = [
                    'path' => 'line ' . ($i + 1),
                    'op' => !isset($la[$i]) ? 'added' : (!isset($lb[$i]) ? 'removed' : 'changed'),
                    'from' => isset($la[$i]) ? $this->short($la[$i]) : null,
                    'to' => isset($lb[$i]) ? $this->short($lb[$i]) : null,
                ];
                $n++;
            }
        }
        $out['truncated'] = $n >= $max;

        return $out;
    }

    /**
     * فرق بين قيمتين JSON بالمسار (a.0.text). المصفوفات بتتقارن بالفهرس.
     *
     * @param array<int,array<string,mixed>> $out
     */
    private function jsonDiff(mixed $a, mixed $b, string $path, array &$out, int $max, int &$visits): void
    {
        if (++$visits > 300000 || count($out) >= $max) {
            return;
        }
        if (is_array($a) && is_array($b)) {
            $keys = array_values(array_unique(array_merge(array_keys($a), array_keys($b))));
            foreach ($keys as $k) {
                $p = $path === '' ? (string) $k : $path . '.' . $k;
                $ha = array_key_exists($k, $a);
                $hb = array_key_exists($k, $b);
                if ($ha && !$hb) {
                    $out[] = ['path' => $p, 'op' => 'removed', 'from' => $this->short($a[$k]), 'to' => null];
                } elseif (!$ha && $hb) {
                    $out[] = ['path' => $p, 'op' => 'added', 'from' => null, 'to' => $this->short($b[$k])];
                } else {
                    $this->jsonDiff($a[$k], $b[$k], $p, $out, $max, $visits);
                }
                if (count($out) >= $max || $visits > 300000) {
                    return;
                }
            }

            return;
        }
        if ($a !== $b) {
            $out[] = ['path' => $path, 'op' => 'changed', 'from' => $this->short($a), 'to' => $this->short($b)];
        }
    }

    private function short(mixed $v): string
    {
        $s = is_string($v) ? $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return mb_substr($s, 0, 300);
    }

    /** @return array<string,mixed> */
    private function format(object $r): array
    {
        return [
            'id'            => (int) $r->id,
            'sha256'        => (string) $r->sha256,
            'short'         => substr((string) $r->sha256, 0, 12),
            'items'         => (int) $r->items,
            'fetched_at'    => $r->fetched_at,
            'files_count'   => (int) $r->files_count,
            'files_bytes'   => (int) $r->files_bytes,
            'archived'      => $r->archive_path !== null,
            'archive_bytes' => (int) $r->archive_bytes,
            'origin'        => $r->origin,
            'actor_id'      => $r->actor_id ? (int) $r->actor_id : null,
            'created_at'    => $r->created_at,
        ];
    }
}
