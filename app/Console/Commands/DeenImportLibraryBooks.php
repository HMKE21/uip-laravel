<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenBookTitlesAr;
use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenLibraryBuilder;
use App\Services\Deen\DeenReview;
use App\Services\Deen\DeenReviewException;
use App\Services\Deen\DeenReviewService;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * قسم الدين — بند 12: كتب نصية تتقرا جوّه التطبيق (kind=text) من مجموعات الحديث المتخزّنة عندك أصلًا (storage/app/deen/hadith).
 * كل كتاب = مجموعة حديث (بخاري، مسلم، …) وكل فصل = جزء من باب (بحد أقصى 80 حديث). الفقرات بنوع hadith بتشاور على نص الحديث نفسه
 * (مفيش نسخ للنص ولا ترخيص جديد: نفس مصدر قسم الحديث وبنفس درجاته).
 *
 *   php artisan deen:import-library-books                       (كل المجموعات المثبّتة)
 *   php artisan deen:import-library-books --only=bukhari,nawawi
 *   php artisan deen:import-library-books --approve --user=1 --note="راجعت الكتب"
 *
 * مش بيحتاج إنترنت. لازم المجموعات تكون مستوردة قبل كده (deen:import-hadith). بيبني رف الكتب كله (books.php + books-sunnah.php + الجديد).
 */
class DeenImportLibraryBooks extends Command
{
    private const PER_CHAPTER = 80;

    protected $signature = 'deen:import-library-books
        {--only= : أكواد مجموعات معيّنة مفصولة بفاصلة (bukhari,muslim,nawawi,…)}
        {--no-build : يكتب ملف المصدر بس من غير بناء}
        {--approve : بعد البناء يقدّم رف الكتب للمراجعة ويعتمده}
        {--user= : رقم المستخدم اللي بيتسجّل باسمه الاعتماد}
        {--note= : ملاحظة الاعتماد}';
    protected $description = 'Deen library: turn the installed hadith collections into text books readable inside the app, then build the books shelf.';

    /** روابط خارجية بتتضاف كـ "نسخ وروابط أخرى" لكل كتاب. */
    private const LINKS = [
        'bukhari' => ['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/bukhari'],
        'muslim'  => ['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/muslim'],
        'nawawi'  => ['label' => 'قراءة على sunnah.com', 'url' => 'https://sunnah.com/nawawi40'],
    ];

    public function handle(): int
    {
        $user = $this->option('user') !== null && $this->option('user') !== '' ? (int) $this->option('user') : null;
        if ($this->option('approve') && !$user) {
            $this->error('--approve needs --user=<admin user id>.');

            return self::FAILURE;
        }
        $only = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('only')))));
        $root = rtrim((string) config('deen.path'), '/\\');
        $cfg = (array) config('deen.hadith', []);
        $cols = (array) ($cfg['collections'] ?? []);
        uasort($cols, fn ($a, $b) => ($a['order'] ?? 99) <=> ($b['order'] ?? 99));

        $books = [];
        foreach ($cols as $code => $c) {
            $code = (string) $code;
            if ($only && !in_array($code, $only, true)) {
                continue;
            }
            $index = $this->readJson("{$root}/hadith/{$code}/index.json");
            if (!$index || empty($index['books'])) {
                $this->warn("{$code}: not installed (run php artisan deen:import-hadith {$code}) — skipped");
                continue;
            }
            $chapters = [];
            foreach ((array) $index['books'] as $b) {
                $i = (int) ($b['i'] ?? 0);
                $file = $this->readJson("{$root}/hadith/{$code}/book/{$i}.json");
                $nums = [];
                foreach ((array) ($file['hadiths'] ?? []) as $h) {
                    $n = trim((string) ($h['n'] ?? ''));
                    if ($n !== '' && preg_match('/^[0-9A-Za-z.]{1,12}$/', $n)) {
                        $nums[] = $n;
                    }
                }
                if (!$nums) {
                    continue;
                }
                $en = trim((string) ($b['title'] ?? ''));
                $title = ($en !== '' ? DeenBookTitlesAr::get($code, $en) : null) ?? ($en ?: ('الباب ' . ($b['no'] ?? $i)));
                $parts = array_chunk($nums, self::PER_CHAPTER);
                foreach ($parts as $k => $part) {
                    $t = count($parts) > 1 ? sprintf('%s — الجزء %d من %d', $title, $k + 1, count($parts)) : $title;
                    $chapters[] = [
                        'id' => 'b' . $i . (count($parts) > 1 ? '-p' . ($k + 1) : ''),
                        'title_ar' => mb_substr($t, 0, 200),
                        'title_en' => mb_substr($en, 0, 200),
                        'summary' => mb_substr(sprintf('%s — الأحاديث من %s إلى %s (%d حديثًا).', $title, $part[0], $part[count($part) - 1], count($part)), 0, 600),
                        'blocks' => array_map(fn ($n) => ['type' => 'hadith', 'c' => $code, 'n' => $n], $part),
                        'order' => count($chapters) + 1,
                    ];
                }
            }
            if (!$chapters) {
                $this->warn("{$code}: no hadiths found — skipped");
                continue;
            }
            if (count($chapters) > (int) config('deen.library.limits.max_chapters', 200)) {
                $this->warn("{$code}: " . count($chapters) . ' chapters is over the limit (config deen.library.limits.max_chapters) — skipped');
                continue;
            }
            $name = (string) ($c['name_ar'] ?? $code);
            $book = [
                'id' => 'hadith-' . $code, 'title_ar' => $name, 'title_en' => (string) ($c['name_en'] ?? ''),
                'author_ar' => (string) ($c['author_ar'] ?? '') ?: 'مجموعة حديثية', 'category' => 'hadith', 'kind' => 'text',
                'summary' => 'النص كاملًا للقراءة داخل التطبيق، مرتّب على أبوابه، وبنفس نصوص ودرجات قسم الحديث.',
                'license' => (string) ($cfg['license'] ?? '') ?: 'نفس ترخيص مجموعة الحديث في التطبيق',
                'sources' => [[
                    'title' => $name, 'author' => (string) ($c['author_ar'] ?? ''), 'ref' => 'hadith-api — ' . (string) ($c['edition'] ?? $code),
                    'url' => (string) ($cfg['source_url'] ?? ''),
                ]],
                'order' => (int) ($c['order'] ?? 50), 'chapters' => $chapters,
            ];
            if (isset(self::LINKS[$code])) {
                $book['links'] = [self::LINKS[$code] + ['format' => 'html']];
            }
            $books[] = $book;
            $this->line(sprintf('%s: %d chapters', $code, count($chapters)));
        }
        if (!$books) {
            $this->error('No hadith collection is installed, nothing to build.');

            return self::FAILURE;
        }

        $dir = storage_path('app/deen/library-src');
        File::ensureDirectoryExists($dir);
        $src = "{$dir}/books-hadith.php";
        File::put($src, "<?php\n\n// Generated by php artisan deen:import-library-books on " . gmdate('c') . " — do not edit; re-run the command instead.\nreturn " . var_export(['license' => '', 'books' => $books], true) . ";\n");
        $this->info("source written: {$src}");
        if ($this->option('no-build')) {
            return self::SUCCESS;
        }

        $files = array_values(array_unique(array_merge(
            (array) config('deen.library.files.books', []),
            is_file(base_path('database/deen/library/books-sunnah.php')) ? ['database/deen/library/books-sunnah.php'] : [],
            [$src]
        )));
        try {
            $say = fn ($l) => $this->line($l);
            $b = new DeenLibraryBuilder(new DeenContentBuilder(app(DeenStore::class), $say), $say);
            $done = $b->build(['shelves' => ['books'], 'files' => $files, 'actor_id' => $user]);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($done as $e) {
            $this->info(sprintf('Done. %s — %d items, status=%s', $e['key'], $e['items'], $e['status']));
        }
        if ($this->option('approve')) {
            $this->approve('library-books', $user, (string) ($this->option('note') ?: 'Books reviewed.'));
        } else {
            $this->line('Next: php artisan deen:review approve library-books --user=<id>  (or re-run with --approve --user=<id>).');
        }

        return self::SUCCESS;
    }

    /** @return array<string,mixed> بيرجّع data من ملف بصيغة apiSuccess. */
    private function readJson(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $j = json_decode((string) file_get_contents($path), true);

        return is_array($j) ? (array) ($j['data'] ?? $j) : [];
    }

    private function approve(string $key, int $user, string $note): void
    {
        $svc = app(DeenReviewService::class);
        $svc->syncFromManifest($user);
        try {
            $status = DeenReview::DRAFT;
            foreach ($svc->sources() as $s) {
                if ($s['key'] === $key) {
                    $status = $s['status'];
                }
            }
            if ($status === DeenReview::DRAFT) {
                $svc->transition($key, 'submit', $user, $note);
                $status = DeenReview::IN_REVIEW;
            }
            if ($status === DeenReview::IN_REVIEW) {
                $svc->transition($key, 'approve', $user, $note);
            }
            $this->info("approved: {$key}");
        } catch (DeenReviewException $e) {
            $this->warn("{$key}: [{$e->errorCode}] {$e->getMessage()}");
        }
    }
}
