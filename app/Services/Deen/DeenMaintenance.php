<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 5: المراقبة والصيانة.
 *
 * بترجّع: حالة الجداول والملفات والكاش والمزامنة، وتنبيهات (ملفات ناقصة، مصادر غير معتمدة، مجالات من غير مانيفست، مهام عالقة…)،
 * وبتنفّذ مسح الكاش (نطاقات محدّدة ومسموحة بس).
 *
 * قاعدة الخصوصية (نفس الداش بورد): أعداد وأحجام وتواريخ بس. مفيش أي اسم أو معرّف مستخدم أو محتوى مزامنة.
 * كل جزء محمي بـ safe(): جزء بيقع (جدول ناقص، ديسك مش مقروء) بيرجع ready=false والباقي يكمل.
 */
final class DeenMaintenance
{
    /** كل جداول قسم الدين المتوقعة (بعد تشغيل كل الـ migrations) — بتتفحص بالاسم بس. */
    public const TABLES = [
        'review'   => ['deen_content_sources', 'deen_content_revisions'],
        'sync'     => ['deen_sync_state', 'deen_sync_docs'],
        'halaqat'  => ['deen_halaqat_teachers', 'deen_halaqat', 'deen_halaqat_sessions', 'deen_halaqat_members', 'deen_halaqat_reports', 'deen_halaqat_revisions'],
        'recorded' => ['deen_recorded_series', 'deen_recorded_lessons', 'deen_recorded_progress'],
        'settings' => ['deen_settings'],
        'content'  => ['deen_content_versions', 'deen_admin_tasks'],
    ];

    /** نطاقات مسح الكاش المسموحة (غيرها بيترفض). */
    public const CLEAR_SCOPES = ['settings', 'store', 'daily', 'all'];

    public const SEVERITIES = ['critical', 'warning', 'info'];

    public function __construct(private DeenStore $store, private DeenAudioCache $audio)
    {
    }

    // ------------------------------------------------------------------ الحالة

    /** @return array<string,mixed> */
    public function status(): array
    {
        return [
            'generated_at' => now()->toIso8601String(),
            'tables'       => $this->safe('tables', fn () => $this->tables()),
            'files'        => $this->safe('files', fn () => $this->files()),
            'cache'        => $this->safe('cache', fn () => $this->cache()),
            'sync'         => $this->safe('sync', fn () => $this->sync()),
            'tasks'        => $this->safe('tasks', fn () => $this->tasks()),
            'alerts'       => $this->alerts(),
        ];
    }

    /**
     * @param callable():array<string,mixed> $fn
     * @return array<string,mixed>
     */
    private function safe(string $part, callable $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return ['ready' => false, 'error' => true, 'part' => $part];
        }
    }

    /**
     * حالة كل جدول: موجود ولا لأ، وعدد الصفوف (COUNT بس).
     *
     * @return array<string,mixed>
     */
    public function tables(): array
    {
        $groups = [];
        $missing = 0;
        $total = 0;
        foreach (self::TABLES as $group => $names) {
            $items = [];
            foreach ($names as $t) {
                $exists = Schema::hasTable($t);
                $total++;
                if (!$exists) {
                    $missing++;
                }
                $items[] = ['name' => $t, 'exists' => $exists, 'rows' => $exists ? (int) DB::table($t)->count() : null];
            }
            $groups[$group] = $items;
        }

        return ['ready' => $missing === 0, 'total' => $total, 'missing' => $missing, 'groups' => $groups];
    }

    /**
     * ملفات المحتوى: المانيفست لكل مجال، وعدد المصادر، والملفات المتوقعة مقابل الموجودة، وحجم المجلد، والمساحة الفاضية.
     *
     * @return array<string,mixed>
     */
    public function files(): array
    {
        $root = $this->store->root();
        $out = [
            'ready' => is_dir($root), 'root_exists' => is_dir($root), 'root_writable' => is_dir($root) && is_writable($root),
            'domains' => [], 'sources_total' => 0, 'files_expected' => 0, 'files_found' => 0, 'incomplete_sources' => 0,
            'content_bytes' => 0, 'disk_free_bytes' => null, 'disk_total_bytes' => null, 'versions_archive' => $this->versionsArchive(),
        ];
        if (!is_dir($root)) {
            return $out;
        }

        $review = app(DeenReviewService::class);
        foreach (DeenDomains::ALL as $d) {
            $manifest = $this->store->manifestOf($d);
            $sources = (array) ($manifest['sources'] ?? []);
            $expected = 0;
            $found = 0;
            $incomplete = 0;
            foreach ($sources as $s) {
                $key = (string) ($s['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $f = $review->files($key);
                $expected += (int) $f['expected'];
                $found += (int) $f['found'];
                if ($f['found'] < $f['expected'] || $f['expected'] === 0) {
                    $incomplete++;
                }
            }
            $out['domains'][$d] = [
                'manifest' => $manifest !== null, 'version' => $manifest !== null ? (string) ($manifest['version'] ?? '0') : null,
                'sources' => count($sources), 'files_expected' => $expected, 'files_found' => $found, 'incomplete_sources' => $incomplete,
            ];
            $out['sources_total'] += count($sources);
            $out['files_expected'] += $expected;
            $out['files_found'] += $found;
            $out['incomplete_sources'] += $incomplete;
        }

        $out['content_bytes'] = $this->dirBytes($root, ['audio-cache']);
        $free = @disk_free_space($root);
        $total = @disk_total_space($root);
        $out['disk_free_bytes'] = $free === false ? null : (int) $free;
        $out['disk_total_bytes'] = $total === false ? null : (int) $total;

        return $out;
    }

    /** @return array<string,mixed> */
    private function versionsArchive(): array
    {
        $path = (string) config('deen_admin.versions.path');
        $exists = $path !== '' && is_dir($path);

        return ['enabled' => (bool) config('deen_admin.versions.archive', true), 'exists' => $exists, 'bytes' => $exists ? $this->dirBytes($path) : 0];
    }

    /**
     * كاش الصوت على الديسك + إعدادات الكاش العامة (الدرايفر فقط، من غير مفاتيح).
     *
     * @return array<string,mixed>
     */
    public function cache(): array
    {
        $stats = $this->audio->stats();
        $maxMb = (int) config('deen_audio.cache_max_mb', 0);
        $limit = $maxMb > 0 ? $maxMb * 1024 * 1024 : null;

        return [
            'ready'        => true,
            'driver'       => (string) config('cache.default'),
            'settings_rev' => DeenSettings::rev(),
            'audio'        => [
                'enabled' => (bool) config('deen_audio.enabled', true), 'files' => $stats['files'], 'bytes' => $stats['bytes'],
                'limit_bytes' => $limit, 'used_pct' => $limit ? round($stats['bytes'] / $limit * 100, 1) : null,
            ],
            'clear_scopes' => self::CLEAR_SCOPES,
        ];
    }

    /**
     * حالة المزامنة: هل الميزة شغّالة وعدد المتزامنين وآخر مزامنة (تاريخ بس). من جدول الحالة فقط.
     *
     * @return array<string,mixed>
     */
    public function sync(): array
    {
        $out = ['ready' => false, 'feature_enabled' => (bool) config('deen_sync.enabled', true), 'enabled_users' => 0, 'active_24h' => 0, 'last_sync_at' => null];
        if (!Schema::hasTable('deen_sync_state')) {
            return $out;
        }
        $out['ready'] = true;
        // query builder بدل CASE WHEN enabled = 1: المقارنة boolean = integer بتفشل على PostgreSQL.
        $enabled = fn () => DB::table('deen_sync_state')->where('enabled', true);
        $out['enabled_users'] = (int) $enabled()->count();
        $out['active_24h'] = (int) $enabled()->where('last_sync_at', '>=', now()->subDay())->count();
        $out['last_sync_at'] = DB::table('deen_sync_state')->max('last_sync_at');

        return $out;
    }

    /**
     * مهام إعادة الاستيراد: أعداد بالحالة، وعالقة (running/queued أقدم من الحد)، وآخر فشل.
     *
     * @return array<string,mixed>
     */
    public function tasks(): array
    {
        $out = ['ready' => false, 'by_status' => ['queued' => 0, 'running' => 0, 'done' => 0, 'failed' => 0], 'stuck' => 0, 'failed_24h' => 0, 'last_failed_at' => null];
        if (!Schema::hasTable('deen_admin_tasks')) {
            return $out;
        }
        $out['ready'] = true;
        foreach (DB::table('deen_admin_tasks')->selectRaw('status, COUNT(*) as c')->groupBy('status')->get() as $r) {
            $out['by_status'][(string) $r->status] = (int) $r->c;
        }
        $stuckAfter = max(5, (int) config('deen_admin.maintenance.stuck_task_minutes', 60));
        $out['stuck'] = (int) DB::table('deen_admin_tasks')->whereIn('status', ['queued', 'running'])->where('created_at', '<', now()->subMinutes($stuckAfter))->count();
        $out['failed_24h'] = (int) DB::table('deen_admin_tasks')->where('status', 'failed')->where('created_at', '>=', now()->subDay())->count();
        $out['last_failed_at'] = DB::table('deen_admin_tasks')->where('status', 'failed')->max('created_at');

        return $out;
    }

    // ------------------------------------------------------------------ التنبيهات

    /**
     * تنبيهات مرتّبة بالخطورة. كل تنبيه: code ثابت (للترجمة في الفرونت) + severity + أرقام/مفاتيح مصادر (مش نصوص جاهزة).
     *
     * @return array{ready:bool,counts:array<string,int>,items:list<array<string,mixed>>}
     */
    public function alerts(): array
    {
        $items = [];
        $push = function (string $code, string $sev, array $data = []) use (&$items) {
            $items[] = ['code' => $code, 'severity' => $sev] + $data;
        };

        try {
            $this->collectAlerts($push);
        } catch (\Throwable $e) {
            report($e);
            $push('alerts_check_failed', 'warning');
        }

        $rank = array_flip(self::SEVERITIES);
        usort($items, fn ($a, $b) => $rank[$a['severity']] <=> $rank[$b['severity']]);
        $counts = array_fill_keys(self::SEVERITIES, 0);
        foreach ($items as $i) {
            $counts[$i['severity']]++;
        }

        return ['ready' => true, 'counts' => $counts, 'items' => $items];
    }

    private function collectAlerts(callable $push): void
    {
        $maxList = max(1, (int) config('deen_admin.maintenance.alert_list_max', 25));
        $cut = fn (array $keys) => array_slice(array_values($keys), 0, $maxList);

        // الجداول
        $missingTables = [];
        foreach (self::TABLES as $names) {
            foreach ($names as $t) {
                if (!Schema::hasTable($t)) {
                    $missingTables[] = $t;
                }
            }
        }
        if ($missingTables) {
            $push('tables_missing', 'critical', ['count' => count($missingTables), 'tables' => $cut($missingTables)]);
        }

        // مجلد المحتوى
        $root = $this->store->root();
        if (!is_dir($root)) {
            $push('content_root_missing', 'critical');

            return; // باقي فحوص الملفات ملهاش لازمة من غير المجلد
        }
        if (!is_writable($root)) {
            $push('content_root_not_writable', 'warning');
        }

        // المانيفست والملفات الناقصة
        $review = app(DeenReviewService::class);
        $noManifest = [];
        $incomplete = [];
        foreach (DeenDomains::ALL as $d) {
            if (!$this->store->domainReady($d)) {
                $noManifest[] = $d;
                continue;
            }
            foreach ((array) ($this->store->manifestOf($d)['sources'] ?? []) as $s) {
                $key = (string) ($s['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $f = $review->files($key);
                if ($f['expected'] === 0 || $f['found'] < $f['expected']) {
                    $incomplete[] = $key;
                }
            }
        }
        if ($noManifest) {
            $push('domain_no_manifest', 'info', ['count' => count($noManifest), 'domains' => $noManifest]);
        }
        if ($incomplete) {
            $push('files_missing', 'critical', ['count' => count($incomplete), 'sources' => $cut($incomplete)]);
        }

        // حالة المصادر (من جدول المراجعة)
        if (Schema::hasTable('deen_content_sources')) {
            $requireApproval = (bool) config('deen.require_approval');
            $by = ['draft' => [], 'in_review' => [], 'suspended' => []];
            $noLicense = [];
            foreach (DB::table('deen_content_sources')->get(['source_key', 'status', 'license', 'source_url', 'attribution']) as $r) {
                $st = DeenReview::normalize((string) $r->status);
                if (isset($by[$st])) {
                    $by[$st][] = (string) $r->source_key;
                }
                if ($this->licenseInfoMissing((string) $r->source_key, (string) $r->license, (string) $r->source_url, (string) $r->attribution)) {
                    $noLicense[] = (string) $r->source_key;
                }
            }
            if ($by['draft'] || $by['in_review']) {
                $unapproved = array_merge($by['draft'], $by['in_review']);
                // لو اشتراط الاعتماد شغّال المصدر ده مش بيظهر للمستخدمين (warning)؛ لو مقفول بيتقدّم من غير اعتماد (critical، لأنه محتوى شرعي).
                $push('sources_unapproved', $requireApproval ? 'warning' : 'critical', [
                    'count' => count($unapproved), 'draft' => count($by['draft']), 'in_review' => count($by['in_review']),
                    'require_approval' => $requireApproval, 'sources' => $cut($unapproved),
                ]);
            }
            if ($by['suspended']) {
                $push('sources_suspended', 'info', ['count' => count($by['suspended']), 'sources' => $cut($by['suspended'])]);
            }
            if ($noLicense) {
                $push('license_info_missing', 'warning', ['count' => count($noLicense), 'sources' => $cut($noLicense)]);
            }
        }

        // مهام إعادة الاستيراد
        $t = $this->tasks();
        if (($t['stuck'] ?? 0) > 0) {
            $push('tasks_stuck', 'warning', ['count' => $t['stuck']]);
        }
        if (($t['failed_24h'] ?? 0) > 0) {
            $push('tasks_failed', 'warning', ['count' => $t['failed_24h']]);
        }

        // الديسك وكاش الصوت
        $free = @disk_free_space($root);
        $total = @disk_total_space($root);
        if ($free !== false && $total) {
            $freePct = $free / $total * 100;
            $min = (float) config('deen_admin.maintenance.disk_free_min_pct', 10);
            if ($freePct < $min) {
                $push('disk_low', $freePct < $min / 2 ? 'critical' : 'warning', ['free_pct' => round($freePct, 1), 'free_bytes' => (int) $free]);
            }
        }
        $maxMb = (int) config('deen_audio.cache_max_mb', 0);
        if ($maxMb > 0) {
            $bytes = $this->audio->stats()['bytes'];
            if ($bytes > $maxMb * 1024 * 1024) {
                $push('audio_cache_over_limit', 'warning', ['bytes' => $bytes, 'limit_bytes' => $maxMb * 1024 * 1024]);
            }
        }

        // المزامنة: الميزة شغّالة بس الجدول ناقص (متغطّي فوق في tables_missing)، أو مفيش أي مزامنة من فترة طويلة
        if (config('deen_sync.enabled', true) && Schema::hasTable('deen_sync_state')) {
            $s = $this->sync();
            $staleDays = (int) config('deen_admin.maintenance.sync_stale_days', 0);
            if ($staleDays > 0 && $s['enabled_users'] > 0 && $s['last_sync_at'] && strtotime((string) $s['last_sync_at']) < now()->subDays($staleDays)->getTimestamp()) {
                $push('sync_stale', 'warning', ['last_sync_at' => $s['last_sync_at'], 'days' => $staleDays]);
            }
        }
    }

    // ------------------------------------------------------------------ مسح الكاش

    /**
     * يمسح نطاق كاش مسموح. بيرجّع اللي اتمسح فعلًا. مبيمسحش كاش التطبيق كله (فيه جلسات وأقفال).
     *
     * settings = كاش إعدادات القسم (deen_settings) — بيتقرا من الداتا بيز تاني.
     * store    = نسخة المانيفست المحفوظة في الـ process (بتتقرا من الملفات تاني).
     * daily    = كاش آية/ذكر/حديث اليوم (بيتبني تاني من المحتوى).
     * all      = الثلاثة.
     * كاش ملفات الصوت على الديسك مش هنا (ده محتوى مش كاش حسابي): بيتحكم فيه prune بسقف الحجم.
     *
     * @return array{scope:string,cleared:list<string>,keys:int}
     */
    public function clear(string $scope): array
    {
        if (!in_array($scope, self::CLEAR_SCOPES, true)) {
            throw new \InvalidArgumentException('Unknown cache scope.');
        }
        $cleared = [];
        $keys = 0;
        $all = $scope === 'all';

        if ($all || $scope === 'settings') {
            DeenSettings::forget();
            $cleared[] = 'settings';
            $keys++;
        }
        if ($all || $scope === 'store') {
            $this->store->forget();
            app(DeenStore::class)->forget();
            $cleared[] = 'store';
        }
        if ($all || $scope === 'daily') {
            $keys += $this->forgetDaily();
            $cleared[] = 'daily';
        }

        return ['scope' => $scope, 'cleared' => $cleared, 'keys' => $keys];
    }

    /** يمسح مفاتيح الكاش اليومي بنفس صيغة DeenHomeService (من النسخ الحالية). بيرجّع عدد المفاتيح اللي اتحاولت. */
    private function forgetDaily(): int
    {
        $n = 0;
        $forget = function (string $key) use (&$n): void {
            try {
                Cache::forget($key);
            } catch (\Throwable) {
            }
            $n++;
        };

        $max = max(40, (int) config('deen.daily.dhikr_max_chars', 240));
        $ver = $this->store->domainVersion(DeenDomains::ADHKAR);
        foreach ((array) ($this->store->manifestOf(DeenDomains::ADHKAR)['sources'] ?? []) as $s) {
            $k = (string) ($s['key'] ?? '');
            $code = (string) ($s['code'] ?? substr($k, 6));
            if ($k !== '' && DeenDomains::validCode($code)) {
                $forget("deen:daily-pool:{$code}:{$ver}:{$max}");
            }
        }

        $cfg = (array) config('deen.hadith.daily', []);
        $hmax = max(80, (int) ($cfg['max_chars'] ?? 400));
        $grades = array_values(array_filter((array) ($cfg['grades'] ?? ['sahih']), 'is_string'));
        $hver = $this->store->domainVersion(DeenDomains::HADITH) . '.' . $this->store->domainReviewRev(DeenDomains::HADITH);
        foreach ((array) ($cfg['collections'] ?? []) as $c) {
            if (DeenDomains::validCode((string) $c)) {
                $forget("deen:daily-hadith:{$c}:{$hver}:{$hmax}:" . implode(',', $grades));
            }
        }

        return $n;
    }

    /** يمسح الأقدم استخدامًا من كاش الصوت لحد السقف (deen_audio.cache_max_mb). بيرجّع عدد الملفات. */
    public function pruneAudio(): int
    {
        return $this->audio->prune((int) config('deen_audio.cache_max_mb', 0));
    }

    // ------------------------------------------------------------------ helpers

    /** مجموع أحجام الملفات تحت مجلد (من غير ما نتبع روابط رمزية)، مع تخطّي مجلدات فرعية على المستوى الأول. */
    private function dirBytes(string $dir, array $skipTop = []): int
    {
        $total = 0;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    function (\SplFileInfo $f, $k, \RecursiveDirectoryIterator $iter) use ($dir, $skipTop) {
                        if ($f->isLink()) {
                            return false;
                        }

                        return !($f->isDir() && $iter->getPath() === $dir && in_array($f->getFilename(), $skipTop, true));
                    }
                )
            );
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $total += (int) $f->getSize();
                }
            }
        } catch (\Throwable) {
        }

        return $total;
    }

    /**
     * هل بيانات الترخيص ناقصة فعلًا؟ المحتوى اللي اتألّف عندنا ("Original compilation…") مالوش رابط مصدر خارجي أصلًا، فالرابط مش مطلوب له.
     * رف كتب المكتبة ترخيصه على مستوى كل كتاب (بيترفض أي كتاب نصي من غير ترخيص وقت البناء)، فمش بيتطلب ترخيص على مستوى الرف.
     */
    private function licenseInfoMissing(string $key, string $license, string $url, string $attribution): bool
    {
        if ($key === 'library-books') {
            return false;
        }
        $original = stripos(trim($license), 'Original compilation') === 0;

        return trim($license) === '' || trim($attribution) === '' || (!$original && trim($url) === '');
    }
}
