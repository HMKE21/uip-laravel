<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * قسم الدين — المرحلة 1: بناء ملفات المحتوى الثابت (مجالات audio و tools) وكتابة مانيفست المجال.
 *
 * - tools : السبحة، طرق حساب المواقيت (والقبلة والتقويم الهجري)، المناسبات الهجرية، كتالوج العبادات (بند 7) — من config/deen_content.php.
 * - audio : قائمة القرّاء — من config/deen_audio.php (الملفات الصوتية نفسها بتتجاب عند الطلب من DeenAudioController).
 * - publish() مشتركة مع AdhkarImporter: بتسجّل المصادر في سجل المراجعة (F3) وتكتب manifest.json ذريًا.
 *
 * كل مصدر بصمته sha256 على محتواه الفعلي: تغيير المحتوى → المصدر يرجع مسودة ويحتاج اعتماد من جديد (نفس قاعدة F3).
 */
class DeenContentBuilder
{
    private const AYAH_COUNT = 6236;
    private const STYLES = ['murattal', 'mujawwad', 'muallim'];
    private const OCCASION_KINDS = ['fast', 'season', 'eid', 'date'];

    /** @var callable|null */
    private $log;

    public function __construct(private DeenStore $store, ?callable $log = null)
    {
        $this->log = $log;
    }

    private function say(string $m): void
    {
        if ($this->log) {
            ($this->log)($m);
        }
    }

    // ------------------------------------------------------------------ public

    /**
     * @return array<string,array<string,mixed>> مانيفست كل مجال اتبنى [domain => manifest]
     */
    public function buildAll(?int $actorId = null): array
    {
        return [
            DeenDomains::TOOLS => $this->buildTools($actorId),
            DeenDomains::AUDIO => $this->buildAudio($actorId),
        ];
    }

    /** @return array<string,mixed> */
    public function buildTools(?int $actorId = null): array
    {
        $cfg = (array) config('deen_content', []);
        $sources = [
            $this->entry(DeenDomains::TOOLS_TASBIH, 'tasbih', (array) ($cfg['tasbih'] ?? []), 'tools/tasbih.json', $this->tasbihData((array) ($cfg['tasbih'] ?? [])), count((array) ($cfg['tasbih']['items'] ?? []))),
            $this->entry(DeenDomains::TOOLS_PRAYER, 'prayer_methods', (array) ($cfg['prayer'] ?? []), 'tools/prayer-methods.json', $this->prayerData((array) ($cfg['prayer'] ?? [])), count((array) ($cfg['prayer']['methods'] ?? []))),
            $this->entry(DeenDomains::TOOLS_OCCASIONS, 'occasions', (array) ($cfg['occasions'] ?? []), 'tools/occasions.json', $this->occasionsData((array) ($cfg['occasions'] ?? [])), count((array) ($cfg['occasions']['items'] ?? []))),
            $this->worshipEntry((array) ($cfg['worship'] ?? [])),
        ];
        $m = $this->publish(DeenDomains::TOOLS, $sources, [], $actorId);
        $this->say('tools OK: ' . count($sources) . ' sources');

        return $m;
    }

    /** بند 7: كتالوج العبادات (هيكل التتبع والأهداف وخطط الختمة). التحقق في DeenWorshipCatalog. @return array<string,mixed> */
    private function worshipEntry(array $c): array
    {
        $data = DeenWorshipCatalog::normalize($c);

        return $this->entry(DeenDomains::TOOLS_WORSHIP, 'worship', $c, 'tools/worship.json', $data, count($data['items']));
    }

    /** @return array<string,mixed> */
    public function buildAudio(?int $actorId = null): array
    {
        $cfg = (array) config('deen_audio', []);
        $base = (array) ($cfg['source'] ?? []);
        $sources = [];
        $seen = [];
        if (!empty($cfg['enabled'])) {
            foreach ((array) ($cfg['reciters'] ?? []) as $r) {
                $r = (array) $r;
                $id = (string) ($r['id'] ?? '');
                $folder = (string) ($r['folder'] ?? '');
                $style = (string) ($r['style'] ?? 'murattal');
                if (!DeenDomains::validCode($id) || isset($seen[$id])) {
                    throw new RuntimeException("Invalid or duplicate reciter id: {$id}");
                }
                if (!preg_match('/^[A-Za-z0-9._-]{3,80}$/', $folder) || str_contains($folder, '..')) {
                    throw new RuntimeException("Invalid folder for reciter {$id}");
                }
                if (!in_array($style, self::STYLES, true)) {
                    throw new RuntimeException("Invalid style for reciter {$id}");
                }
                $seen[$id] = true;
                $pub = [
                    'id' => $id, 'name_ar' => trim((string) ($r['name_ar'] ?? $id)), 'name_en' => trim((string) ($r['name_en'] ?? $id)),
                    'style' => $style, 'country' => strtoupper(substr((string) ($r['country'] ?? ''), 0, 2)), 'bitrate' => (int) ($r['bitrate'] ?? 0),
                    'riwaya' => 'hafs',
                ];
                $e = $this->entry(
                    DeenDomains::audioKey($id), 'audio',
                    $base + ['name_ar' => 'تلاوة ' . $pub['name_ar'], 'name_en' => 'Recitation — ' . $pub['name_en']],
                    "audio/reciters/{$id}.json", $pub + ['folder' => $folder], self::AYAH_COUNT
                );
                $e['name_ar'] = 'تلاوة ' . $pub['name_ar'];
                $e['name_en'] = 'Recitation — ' . $pub['name_en'];
                $e['meta'] = $pub;
                $e['folder'] = $folder;
                $sources[] = $e;
            }
        }
        // قرّاء اتشالوا من الإعدادات بيتشالوا من المانيفست (سجلهم في الداتا بيز بيفضل).
        $remove = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::AUDIO)['sources'] ?? []) as $old) {
            $k = (string) ($old['key'] ?? '');
            if ($k !== '' && !isset($seen[substr($k, 6)])) {
                $remove[] = $k;
            }
        }
        $m = $this->publish(DeenDomains::AUDIO, $sources, $remove, $actorId);
        $this->say('audio OK: ' . count($sources) . ' reciters');

        return $m;
    }

    /**
     * يسجّل المصادر الجديدة في سجل المراجعة، يدمجها في مانيفست المجال (المصادر التانية بتفضل زي ما هي) ويكتبه ذريًا.
     *
     * @param array<int,array<string,mixed>> $sources مصادر اتكتبت ملفاتها فعلًا (بصمة + files)
     * @param array<int,string> $removeKeys مفاتيح تتشال من المانيفست
     * @return array<string,mixed>
     */
    public function publish(string $domain, array $sources, array $removeKeys = [], ?int $actorId = null): array
    {
        if (!in_array($domain, DeenDomains::ALL, true) || $domain === DeenDomains::QURAN) {
            throw new RuntimeException("Unsupported domain: {$domain}");
        }
        $this->store->forget();
        $statuses = [];
        if (DeenReviewService::tablesReady() && $sources) {
            $statuses = app(DeenReviewService::class)->reconcile($sources, 'import', $actorId);
        } elseif ($sources) {
            $this->say('NOTE: review tables are missing (run php artisan migrate) — all sources stay draft.');
        }
        foreach ($sources as $i => $s) {
            $sources[$i]['status'] = $statuses[$s['key']] ?? 'draft';
        }

        $byKey = [];
        foreach ((array) ($this->store->manifestOf($domain)['sources'] ?? []) as $old) {
            $k = (string) ($old['key'] ?? '');
            if ($k !== '' && !in_array($k, $removeKeys, true)) {
                $byKey[$k] = $old;
            }
        }
        foreach ($sources as $s) {
            $byKey[(string) $s['key']] = $s;
        }
        $all = array_values($byKey);

        $manifest = [
            'domain'       => $domain,
            'version'      => substr(sha1(implode('|', array_map(fn ($s) => (string) ($s['sha256'] ?? ''), $all))), 0, 12),
            'generated_at' => gmdate('c'),
            'review_rev'   => (string) ((int) (microtime(true) * 1000)),
            'sources'      => $all,
        ];
        $path = $this->root() . '/' . DeenDomains::manifestPath($domain);
        File::ensureDirectoryExists(dirname($path));
        $tmp = $path . '.tmp';
        File::put($tmp, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        rename($tmp, $path);
        $this->store->forget();

        return $manifest;
    }

    /** يكتب ملف بنفس شكل apiSuccess (بيتقدّم كما هو مع ETag). بيرجّع حجمه بالبايت. */
    public function writeEnvelope(string $relative, array $data): int
    {
        $path = $this->root() . '/' . ltrim($relative, '/');
        File::ensureDirectoryExists(dirname($path));
        $json = json_encode(['success' => true, 'message' => 'OK', 'data' => $data, 'errors' => null, 'meta' => (object) []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        File::put($path, $json);

        return strlen($json);
    }

    /** بصمة ثابتة للمحتوى (نفس البيانات ← نفس البصمة). */
    public static function fingerprint(array $data): string
    {
        return hash('sha256', (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** مدخل مصدر جاهز للمانيفست (بيكتب ملفه الأول). @return array<string,mixed> */
    public function entry(string $key, string $type, array $c, string $file, array $data, int $items): array
    {
        $this->writeEnvelope($file, $data);

        return [
            'key' => $key, 'domain' => DeenDomains::ofKey($key), 'type' => $type,
            'name_ar' => (string) ($c['name_ar'] ?? $key), 'name_en' => (string) ($c['name_en'] ?? $key),
            'source_url' => (string) ($c['source_url'] ?? ''), 'license' => (string) ($c['license'] ?? ''), 'license_url' => (string) ($c['license_url'] ?? ''),
            'attribution' => (string) ($c['attribution'] ?? ''), 'notice' => (string) ($c['notice'] ?? ''),
            'sha256' => self::fingerprint($data), 'items' => $items, 'fetched_at' => gmdate('c'),
            'status' => 'draft', 'files' => [$file],
        ];
    }

    private function root(): string
    {
        return $this->store->root();
    }

    // ------------------------------------------------------------------ validation + shaping

    /** @return array<string,mixed> */
    private function tasbihData(array $c): array
    {
        $items = [];
        $ids = [];
        foreach ((array) ($c['items'] ?? []) as $it) {
            $id = (string) ($it['id'] ?? '');
            $ar = trim((string) ($it['text_ar'] ?? ''));
            $target = (int) ($it['target'] ?? 0);
            if (!preg_match('/^[a-z0-9-]{2,40}$/', $id) || isset($ids[$id]) || $ar === '' || $target < 1 || $target > 100000) {
                throw new RuntimeException("Invalid tasbih item: {$id}");
            }
            $ids[$id] = true;
            $items[] = ['id' => $id, 'text_ar' => $ar, 'text_en' => trim((string) ($it['text_en'] ?? '')), 'target' => $target];
        }
        if (!$items) {
            throw new RuntimeException('Tasbih list is empty.');
        }
        $seqs = [];
        foreach ((array) ($c['sequences'] ?? []) as $sq) {
            $sid = (string) ($sq['id'] ?? '');
            $steps = [];
            foreach ((array) ($sq['steps'] ?? []) as $st) {
                $ref = (string) ($st['item'] ?? '');
                $t = (int) ($st['target'] ?? 0);
                if (!isset($ids[$ref]) || $t < 1 || $t > 100000) {
                    throw new RuntimeException("Invalid tasbih sequence step in {$sid}");
                }
                $steps[] = ['item' => $ref, 'target' => $t];
            }
            if (!preg_match('/^[a-z0-9-]{2,40}$/', $sid) || !$steps) {
                throw new RuntimeException("Invalid tasbih sequence: {$sid}");
            }
            $seqs[] = ['id' => $sid, 'title_ar' => trim((string) ($sq['title_ar'] ?? $sid)), 'title_en' => trim((string) ($sq['title_en'] ?? $sid)), 'steps' => $steps];
        }
        $targets = [];
        foreach ((array) ($c['targets'] ?? []) as $t) {
            if (is_int($t) && $t >= 1 && $t <= 100000) {
                $targets[] = $t;
            }
        }

        return ['items' => $items, 'sequences' => $seqs, 'targets' => $targets];
    }

    /** @return array<string,mixed> */
    private function prayerData(array $c): array
    {
        $methods = [];
        $ids = [];
        foreach ((array) ($c['methods'] ?? []) as $m) {
            $id = (string) ($m['id'] ?? '');
            $fajr = (float) ($m['fajr'] ?? 0);
            $isha = isset($m['isha']) ? (float) $m['isha'] : null;
            $ishaMin = isset($m['isha_min']) ? (int) $m['isha_min'] : null;
            $ishaMinRam = isset($m['isha_min_ramadan']) ? (int) $m['isha_min_ramadan'] : $ishaMin;
            if (!preg_match('/^[a-z0-9-]{2,30}$/', $id) || isset($ids[$id]) || $fajr < 5 || $fajr > 30) {
                throw new RuntimeException("Invalid prayer method: {$id}");
            }
            if (($isha === null || $isha < 5 || $isha > 30) && ($ishaMin === null || $ishaMin < 30 || $ishaMin > 180)) {
                throw new RuntimeException("Prayer method {$id} needs an Isha angle or minutes after Maghrib.");
            }
            $ids[$id] = true;
            $methods[] = [
                'id' => $id, 'name_ar' => trim((string) ($m['name_ar'] ?? $id)), 'name_en' => trim((string) ($m['name_en'] ?? $id)),
                'fajr' => $fajr, 'isha' => $isha, 'isha_min' => $ishaMin, 'isha_min_ramadan' => $ishaMinRam,
                'regions' => array_values(array_filter(array_map('strval', (array) ($m['regions'] ?? [])))),
            ];
        }
        $default = (string) ($c['default_method'] ?? '');
        if (!isset($ids[$default])) {
            throw new RuntimeException('default_method is not one of the methods.');
        }
        $asr = [];
        foreach ((array) ($c['asr'] ?? []) as $a) {
            $f = (int) ($a['factor'] ?? 0);
            if ($f < 1 || $f > 2) {
                throw new RuntimeException('Invalid Asr factor.');
            }
            $asr[] = ['id' => (string) ($a['id'] ?? ''), 'factor' => $f, 'name_ar' => (string) ($a['name_ar'] ?? ''), 'name_en' => (string) ($a['name_en'] ?? '')];
        }
        $q = (array) ($c['qibla'] ?? []);
        $lat = (float) ($q['lat'] ?? 0);
        $lng = (float) ($q['lng'] ?? 0);
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
            throw new RuntimeException('Invalid Qibla coordinates.');
        }
        $h = (array) ($c['hijri'] ?? []);
        $hmin = (int) ($h['offset_min'] ?? -2);
        $hmax = (int) ($h['offset_max'] ?? 2);
        if ($hmin > 0 || $hmax < 0 || $hmax - $hmin > 10) {
            throw new RuntimeException('Invalid Hijri offset range.');
        }

        return [
            'default_method' => $default, 'methods' => $methods, 'asr' => $asr,
            'high_latitude' => array_values((array) ($c['high_latitude'] ?? [])),
            'adjust_range_minutes' => max(0, min(60, (int) ($c['adjust_range_minutes'] ?? 30))),
            'qibla' => ['lat' => $lat, 'lng' => $lng, 'name_ar' => (string) ($q['name_ar'] ?? ''), 'name_en' => (string) ($q['name_en'] ?? '')],
            'hijri' => ['base' => (string) ($h['base'] ?? 'umalqura'), 'offset_default' => (int) ($h['offset_default'] ?? 0), 'offset_min' => $hmin, 'offset_max' => $hmax],
        ];
    }

    /** @return array<string,mixed> */
    private function occasionsData(array $c): array
    {
        $items = [];
        $ids = [];
        foreach ((array) ($c['items'] ?? []) as $o) {
            $id = (string) ($o['id'] ?? '');
            $month = (int) ($o['month'] ?? -1);
            $day = (int) ($o['day'] ?? 0);
            $to = isset($o['to_day']) ? (int) $o['to_day'] : null;
            $kind = (string) ($o['kind'] ?? '');
            if (!preg_match('/^[a-z0-9-]{2,40}$/', $id) || isset($ids[$id]) || $month < 0 || $month > 12 || $day < 1 || $day > 30
                || ($to !== null && ($to < $day || $to > 30)) || !in_array($kind, self::OCCASION_KINDS, true)
                || trim((string) ($o['title_ar'] ?? '')) === '') {
                throw new RuntimeException("Invalid occasion: {$id}");
            }
            $ids[$id] = true;
            $row = ['id' => $id, 'month' => $month, 'day' => $day, 'kind' => $kind, 'title_ar' => trim((string) $o['title_ar']), 'title_en' => trim((string) ($o['title_en'] ?? ''))];
            if ($to !== null) {
                $row['to_day'] = $to;
            }
            $except = array_values(array_filter(array_map('intval', (array) ($o['months_except'] ?? [])), fn ($x) => $x >= 1 && $x <= 12));
            if ($except) {
                $row['months_except'] = $except;
            }
            $items[] = $row;
        }
        if (!$items) {
            throw new RuntimeException('Occasions list is empty.');
        }
        $months = [];
        foreach ((array) ($c['months'] ?? []) as $n => $nm) {
            if ((int) $n >= 1 && (int) $n <= 12) {
                $months[(int) $n] = ['ar' => (string) ($nm['ar'] ?? ''), 'en' => (string) ($nm['en'] ?? '')];
            }
        }
        if (count($months) !== 12) {
            throw new RuntimeException('Hijri month names must cover all 12 months.');
        }
        ksort($months);

        return ['items' => $items, 'months' => array_values($months)];
    }
}
