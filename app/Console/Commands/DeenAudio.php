<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenAudioCache;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * php artisan deen:audio verify [--reciter=alafasy]       يجرّب 3 آيات من كل قارئ على المصدر (HEAD) ويقولك مين شغّال
 * php artisan deen:audio warm --reciter=alafasy --surah=1-3   يحمّل التلاوة مسبقًا على كاش السيرفر (بدل أول مستخدم)
 * php artisan deen:audio prune                              يمسح الأقدم لحد ما الكاش ينزل تحت DEEN_AUDIO_CACHE_MAX_MB
 * php artisan deen:audio stats
 */
class DeenAudio extends Command
{
    protected $signature = 'deen:audio {action : verify|warm|prune|stats} {--reciter= : معرّف القارئ} {--surah= : رقم سورة أو مدى 1-114 (للتسخين)}';
    protected $description = 'Deen: check the recitation source, pre-fetch recitations, and manage the audio cache.';

    public function handle(DeenStore $store, DeenAudioCache $cache): int
    {
        return match ((string) $this->argument('action')) {
            'verify' => $this->verify($store, $cache),
            'warm'   => $this->warm($store, $cache),
            'prune'  => $this->prune($cache),
            'stats'  => $this->stats($cache),
            default  => $this->bail('Unknown action. Use verify | warm | prune | stats.'),
        };
    }

    private function bail(string $m): int
    {
        $this->error($m);

        return self::FAILURE;
    }

    /** @return list<array<string,mixed>> */
    private function reciters(DeenStore $store): array
    {
        $want = (string) $this->option('reciter');
        $out = [];
        foreach ((array) ($store->manifestOf(DeenDomains::AUDIO)['sources'] ?? []) as $s) {
            if ($want === '' || ($s['meta']['id'] ?? null) === $want) {
                $out[] = $s;
            }
        }

        return $out;
    }

    private function verify(DeenStore $store, DeenAudioCache $cache): int
    {
        $list = $this->reciters($store);
        if (!$list) {
            return $this->bail('No reciters in the manifest. Run: php artisan deen:build-content');
        }
        $bad = 0;
        foreach ($list as $s) {
            $folder = (string) ($s['folder'] ?? '');
            $ok = true;
            foreach ([[1, 1], [2, 286], [114, 6]] as [$sr, $ay]) {
                try {
                    $r = Http::timeout(15)->withHeaders(['User-Agent' => 'UIPE-Deen'])->head($cache->upstreamUrl($folder, $sr, $ay));
                    $ok = $ok && $r->successful();
                } catch (\Throwable $e) {
                    $ok = false;
                }
            }
            $this->line(sprintf('  %-22s %-44s %s', $s['meta']['id'] ?? '?', $folder, $ok ? 'OK' : 'FAILED'));
            $bad += $ok ? 0 : 1;
        }
        $bad ? $this->warn("{$bad} reciter(s) failed: fix their folder in config/deen_audio.php (or set enabled) then run deen:build-content.") : $this->info('All reachable.');

        return $bad ? self::FAILURE : self::SUCCESS;
    }

    private function warm(DeenStore $store, DeenAudioCache $cache): int
    {
        $list = $this->reciters($store);
        if (!$list || (string) $this->option('reciter') === '') {
            return $this->bail('Pass --reciter=<id> (see: deen:audio verify).');
        }
        $range = (string) $this->option('surah');
        if (!preg_match('/^(\d{1,3})(?:-(\d{1,3}))?$/', $range, $m)) {
            return $this->bail('Pass --surah=<n> or --surah=<from>-<to>.');
        }
        $from = (int) $m[1];
        $to = isset($m[2]) ? (int) $m[2] : $from;
        if ($from < 1 || $to > 114 || $from > $to) {
            return $this->bail('Surah range must be inside 1..114.');
        }
        $s0 = $list[0];
        $id = (string) $s0['meta']['id'];
        $folder = (string) ($s0['folder'] ?? '');
        $done = 0;
        $failed = 0;
        for ($sr = $from; $sr <= $to; $sr++) {
            for ($ay = 1; $ay <= (int) DeenAudioCache::ayahCount($sr); $ay++) {
                $st = null;
                $had = $cache->cached($id, $sr, $ay) !== null;
                $p = $cache->ensure($id, $folder, $sr, $ay, $st);
                if ($p === null) {
                    $failed++;
                    $this->warn("  {$sr}:{$ay} failed ({$st})");
                    if ($failed >= 5) {
                        return $this->bail('Too many failures, stopping.');
                    }
                } elseif (!$had) {
                    $done++;
                }
            }
            $this->line("  surah {$sr} done");
        }
        $this->info("Fetched {$done} new file(s).");

        return self::SUCCESS;
    }

    private function prune(DeenAudioCache $cache): int
    {
        $n = $cache->prune((int) config('deen_audio.cache_max_mb', 4096));
        $this->info("Removed {$n} file(s).");

        return self::SUCCESS;
    }

    private function stats(DeenAudioCache $cache): int
    {
        $st = $cache->stats(((string) $this->option('reciter')) ?: null);
        $this->info(sprintf('%d file(s), %.1f MB', $st['files'], $st['bytes'] / 1048576));

        return self::SUCCESS;
    }
}
