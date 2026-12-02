<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenContentBuilder;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenLibraryBuilder;
use App\Services\Deen\DeenReview;
use App\Services\Deen\DeenReviewException;
use App\Services\Deen\DeenReviewService;
use App\Services\Deen\DeenStore;
use App\Services\Deen\LibraryNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * قسم الدين — بند 12: ملء رفّي "الإذاعات" و"الصوتيات" في المكتبة من واجهة MP3Quran.net المفتوحة (v3 API) وبنائهم.
 *
 *   php artisan deen:import-mp3quran                       (radio + audio)
 *   php artisan deen:import-mp3quran --shelf=radio         (الإذاعات بس: كل إذاعات القرآن المباشرة)
 *   php artisan deen:import-mp3quran --shelf=audio         (التفاسير الصوتية: كل تفسير = سلسلة، كل سورة = حلقة)
 *   php artisan deen:import-mp3quran --approve --user=1 --note="راجعت الروابط"   (+ تقديم واعتماد الرفوف بعد البناء)
 *
 * بيحتاج اتصال إنترنت من السيرفر. مفيش ملفات صوت بتتخزّن عندنا (روابط بس). الروابط ما بتتجرّبش وقت البناء،
 * فلازم تتفتح وتتجرّب قبل الاعتماد. ملفات المصدر المتولّدة بتتحفظ في storage/app/deen/library-src.
 */
class DeenImportMp3Quran extends Command
{
    private const API = 'https://www.mp3quran.net/api/v3/';
    private const SITE = 'https://www.mp3quran.net';

    protected $signature = 'deen:import-mp3quran
        {--shelf=radio,audio : radio و/أو audio (مفصولة بفاصلة)}
        {--no-build : يكتب ملفات المصدر بس من غير بناء}
        {--approve : بعد البناء يقدّم الرفوف للمراجعة ويعتمدها (استخدمه بعد ما تراجع الروابط)}
        {--user= : رقم المستخدم اللي بيتسجّل باسمه الاعتماد}
        {--note= : ملاحظة الاعتماد}';
    protected $description = 'Deen library: import live Quran radios and tafsir audio series from the MP3Quran.net open API, build the shelves.';

    public function handle(): int
    {
        $shelves = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $this->option('shelf'))))));
        foreach ($shelves as $sh) {
            if (!in_array($sh, ['radio', 'audio'], true)) {
                $this->error("Unknown shelf '{$sh}' (use radio and/or audio).");

                return self::FAILURE;
            }
        }
        if (!$shelves) {
            $this->error('Nothing to import.');

            return self::FAILURE;
        }
        $user = $this->option('user') !== null && $this->option('user') !== '' ? (int) $this->option('user') : null;
        if ($this->option('approve') && !$user) {
            $this->error('--approve needs --user=<admin user id>.');

            return self::FAILURE;
        }

        $say = fn ($l) => $this->line($l);
        $builder = new DeenLibraryBuilder(new DeenContentBuilder(app(DeenStore::class), $say), $say);
        $built = [];

        foreach ($shelves as $shelf) {
            try {
                $this->info("== {$shelf}");
                $file = $shelf === 'radio' ? $this->radioSource() : $this->audioSource();
                if ($file === null) {
                    $this->warn("{$shelf}: nothing usable came back from the API — shelf skipped.");
                    continue;
                }
                if ($this->option('no-build')) {
                    $this->line("source written: {$file}");
                    continue;
                }
                $files = [$file];
                $static = base_path("database/deen/library/{$shelf}.php");
                if (is_file($static)) {
                    array_unshift($files, $static); // الملف اليدوي الأول (الترخيص والإذاعات اللي أضفتها بإيدك)
                }
                foreach ($builder->build(['shelves' => [$shelf], 'files' => $files, 'actor_id' => $user]) as $e) {
                    $this->info(sprintf('Done. %s — %d items, status=%s', $e['key'], $e['items'], $e['status']));
                    $built[] = (string) $e['key'];
                }
            } catch (\Throwable $e) {
                $this->error("{$shelf}: " . $e->getMessage());

                return self::FAILURE;
            }
        }

        if ($this->option('approve') && $built) {
            $this->approve($built, $user, (string) ($this->option('note') ?: 'Links checked by the reviewer.'));
        } elseif ($built) {
            $this->line('Next: open the links yourself, then  php artisan deen:review approve <key> --user=<id>  (or re-run with --approve --user=<id>).');
        }

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ API

    /** @return array<string,mixed> */
    private function api(string $path, array $query = []): array
    {
        $res = Http::timeout(max(20, (int) config('deen.http_timeout', 90)))->retry(2, 800, throw: false)
            ->withHeaders(['User-Agent' => 'UIPE-Deen-Importer', 'Accept' => 'application/json'])
            ->get(self::API . $path, $query + ['language' => 'ar']);
        if (!$res->ok()) {
            throw new \RuntimeException("MP3Quran API '{$path}' failed (HTTP {$res->status()}). Check the server's internet access.");
        }
        $j = $res->json();
        if (!is_array($j)) {
            throw new \RuntimeException("MP3Quran API '{$path}' returned an unexpected body.");
        }

        return $j;
    }

    private function sourceFile(string $name, array $data): string
    {
        $dir = storage_path('app/deen/library-src');
        File::ensureDirectoryExists($dir);
        $file = "{$dir}/{$name}.php";
        File::put($file, "<?php\n\n// Generated by php artisan deen:import-mp3quran on " . gmdate('c') . " — do not edit; re-run the command instead.\nreturn " . var_export($data, true) . ";\n");

        return $file;
    }

    private function clean(string $s, int $max): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? '');

        return mb_substr($s, 0, $max);
    }

    // ------------------------------------------------------------------ radio

    private function radioSource(): ?string
    {
        $list = (array) ($this->api('radios')['radios'] ?? []);
        $have = [];
        $static = base_path('database/deen/library/radio.php');
        if (is_file($static)) {
            foreach ((array) ((require $static)['stations'] ?? []) as $s) {
                $have[strtolower((string) ($s['stream_url'] ?? ''))] = true;
            }
        }
        $out = [];
        $skipped = 0;
        foreach ($list as $r) {
            $id = (int) ($r['id'] ?? 0);
            $name = $this->clean((string) ($r['name'] ?? ''), 160);
            $url = trim((string) ($r['url'] ?? ''));
            if ($id <= 0 || $name === '' || LibraryNormalizer::url($url, []) === null || isset($have[strtolower($url)])) {
                $skipped++;
                continue;
            }
            $have[strtolower($url)] = true;
            $out[] = [
                'id' => 'mp3quran-radio-' . $id, 'name_ar' => $name, 'operator' => 'MP3Quran.net',
                'category' => str_contains($name, 'تفسير') ? 'tafsir' : 'quran',
                'stream_url' => $url, 'format' => 'mp3', 'website' => self::SITE . '/ar/live',
            ];
        }
        $this->line(sprintf('radios: %d usable, %d skipped (invalid link or already in radio.php)', count($out), $skipped));
        if (!$out) {
            return null;
        }

        return $this->sourceFile('radio-mp3quran', [
            'license' => 'روابط بث عامة من MP3Quran.net عبر واجهتهم المفتوحة (API)', 'license_url' => self::SITE . '/ar/api',
            'attribution' => 'MP3Quran.net', 'notice' => 'البث من الجهة المشغّلة مباشرة. لا نخزّن أي صوت.', 'source_url' => self::SITE . '/ar/live',
            'stations' => $out,
        ]);
    }

    // ------------------------------------------------------------------ audio (tafsir)

    /** يجمع كل عناصر الصوت (لها url) من أي شكل JSON متداخل. @return list<array{sura:int,name:string,url:string}> */
    private function collectEpisodes(mixed $node, array &$out): void
    {
        if (!is_array($node)) {
            return;
        }
        if (isset($node['url']) && is_string($node['url']) && preg_match('#\.(mp3|m4a|ogg)(\?|$)#i', $node['url'])) {
            $out[] = ['sura' => (int) ($node['sura_id'] ?? $node['id'] ?? 0), 'name' => (string) ($node['name'] ?? ''), 'url' => trim($node['url'])];

            return;
        }
        foreach ($node as $v) {
            $this->collectEpisodes($v, $out);
        }
    }

    private function audioSource(): ?string
    {
        $list = (array) ($this->api('tafasir')['tafasir'] ?? []);
        $hosts = (array) config('deen.library.audio_hosts', []);
        $maxEp = (int) config('deen.library.limits.max_episodes', 500);
        $series = [];
        $dropped = [];
        foreach ($list as $i => $t) {
            $id = (int) ($t['id'] ?? 0);
            $name = $this->clean((string) ($t['name'] ?? ''), 200);
            if ($id <= 0 || $name === '') {
                continue;
            }
            try {
                $d = $this->api('tafsir', ['tafsir' => $id]);
            } catch (\Throwable $e) {
                $this->warn("tafsir {$id}: " . $e->getMessage());
                continue;
            }
            $raw = [];
            $this->collectEpisodes($d['tafasir'] ?? $d, $raw);
            usort($raw, fn ($a, $b) => [$a['sura'], $a['url']] <=> [$b['sura'], $b['url']]);
            $eps = [];
            $seen = [];
            foreach ($raw as $e) {
                if (isset($seen[$e['url']])) {
                    continue;
                }
                if (LibraryNormalizer::url($e['url'], $hosts) === null) {
                    $bad = strtolower((string) parse_url($e['url'], PHP_URL_HOST));
                    $dropped[$bad] = ($dropped[$bad] ?? 0) + 1;
                    continue;
                }
                $seen[$e['url']] = true;
                $title = $this->clean($e['name'], 200) ?: ('سورة رقم ' . $e['sura']);
                $eps[] = ['title_ar' => $title, 'url' => $e['url']];
                if (count($eps) >= $maxEp) {
                    break;
                }
            }
            if (!$eps) {
                $this->warn("tafsir {$id} ({$name}): no valid audio links — skipped");
                continue;
            }
            $this->line(sprintf('tafsir %d: %s — %d episodes', $id, $name, count($eps)));
            $series[] = [
                'id' => 'mp3quran-tafsir-' . $id, 'title_ar' => $name, 'speaker_ar' => $name, 'category' => 'tafsir',
                'summary' => $this->clean("تفسير القرآن الكريم مسموعًا سورةً سورة: {$name}. من مكتبة MP3Quran.net الصوتية.", 600),
                'license' => 'روابط استماع عامة من MP3Quran.net (لا نخزّن ملفات الصوت)', 'attribution' => 'MP3Quran.net',
                'source_url' => self::SITE . '/ar/tafsirs', 'downloadable' => false, 'episodes' => $eps, 'order' => 50 + $i,
            ];
        }
        foreach ($dropped as $h => $n) {
            $this->warn("dropped {$n} link(s) on host '{$h}' — not in config deen.library.audio_hosts (add it there if it is MP3Quran's own server)");
        }
        if (!$series) {
            return null;
        }

        return $this->sourceFile('audio-mp3quran-tafsir', [
            'license' => 'روابط استماع عامة من MP3Quran.net عبر واجهتهم المفتوحة (API)', 'license_url' => self::SITE . '/ar/api',
            'attribution' => 'MP3Quran.net', 'notice' => 'الملفات على سيرفرات MP3Quran.net. لا نخزّن أي صوت.', 'source_url' => self::SITE . '/ar/tafsirs',
            'series' => $series,
        ]);
    }

    // ------------------------------------------------------------------ approve

    /** @param list<string> $keys */
    private function approve(array $keys, int $user, string $note): void
    {
        $svc = app(DeenReviewService::class);
        $svc->syncFromManifest($user);
        foreach ($keys as $key) {
            try {
                $row = null;
                foreach ($svc->sources() as $s) {
                    if ($s['key'] === $key) {
                        $row = $s;
                    }
                }
                $status = $row['status'] ?? DeenReview::DRAFT;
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
}
