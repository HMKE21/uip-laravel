<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — الحلقات المسجّلة: ثوابت ومساعدات صغيرة بدون شبكة ولا داتا بيز (ما عدا tablesReady).
 *
 * حالة السلسلة: draft ↔ published ، أي حالة → archived ، archived → draft (استرجاع). المنشورة بس هي اللي بتظهر للمستخدمين.
 * حالة الدرس  : published | hidden (المخفي مبيظهرش للمستخدم ومبيتحسبش في العدّاد).
 */
final class DeenRecorded
{
    public const S_DRAFT = 'draft';
    public const S_PUBLISHED = 'published';
    public const S_ARCHIVED = 'archived';
    public const SERIES_STATUSES = [self::S_DRAFT, self::S_PUBLISHED, self::S_ARCHIVED];

    public const L_PUBLISHED = 'published';
    public const L_HIDDEN = 'hidden';
    public const LESSON_STATUSES = [self::L_PUBLISHED, self::L_HIDDEN];

    /** المضيفين المسموحين لروابط يوتيوب (أي دومين تاني بيترفض). */
    private const YT_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'];

    private static ?bool $ready = null;

    public static function enabled(): bool
    {
        return DeenHalaqat::enabled() && (bool) config('deen_halaqat.recorded.enabled', true);
    }

    public static function tablesReady(): bool
    {
        if (self::$ready === true) {
            return true;
        }
        $ok = Schema::hasTable('deen_recorded_series') && Schema::hasTable('deen_recorded_lessons')
            && Schema::hasTable('deen_recorded_progress') && Schema::hasTable('deen_recorded_revisions');
        if ($ok) {
            self::$ready = true;
        }

        return $ok;
    }

    public static function limit(string $key, $default = null)
    {
        return config('deen_halaqat.recorded.limits.' . $key, $default);
    }

    /** معرّف فيديو يوتيوب (11 حرف) من رابط أو من المعرّف نفسه. null لو مش رابط يوتيوب صالح. */
    public static function videoId(string $input): ?string
    {
        $s = trim($input);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $s)) {
            return $s;
        }
        if (!preg_match('#^https?://#i', $s)) {
            $s = 'https://' . $s;
        }
        $p = parse_url($s);
        if (!is_array($p) || empty($p['host'])) {
            return null;
        }
        $host = strtolower($p['host']);
        $path = $p['path'] ?? '';
        $id = null;
        if ($host === 'youtu.be' || $host === 'www.youtu.be') {
            $id = trim(explode('/', ltrim($path, '/'))[0] ?? '');
        } elseif (in_array($host, self::YT_HOSTS, true)) {
            if ($path === '/watch' || $path === '/watch/') {
                parse_str($p['query'] ?? '', $q);
                $id = is_string($q['v'] ?? null) ? $q['v'] : null;
            } elseif (preg_match('#^/(?:embed|shorts|live|v)/([A-Za-z0-9_-]{11})#', $path, $m)) {
                $id = $m[1];
            }
        }

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
    }

    /** معرّف قائمة تشغيل من رابط (list=...) أو المعرّف نفسه (PL...). null لو مش موجود. */
    public static function playlistId(string $input): ?string
    {
        $s = trim($input);
        if (preg_match('/^(PL|UU|OL|FL|RD)[A-Za-z0-9_-]{8,62}$/', $s)) {
            return $s;
        }
        if (!preg_match('#^https?://#i', $s)) {
            $s = 'https://' . $s;
        }
        $p = parse_url($s);
        if (!is_array($p) || empty($p['host']) || !in_array(strtolower($p['host']), self::YT_HOSTS, true)) {
            return null;
        }
        parse_str($p['query'] ?? '', $q);
        $l = $q['list'] ?? null;

        // قوائم RD (mix) تلقائية ومتغيّرة، مش قائمة حقيقية: بنرفضها.
        return is_string($l) && preg_match('/^(PL|UU|OL|FL)[A-Za-z0-9_-]{8,62}$/', $l) ? $l : null;
    }

    public static function thumb(?string $youtubeId, string $quality = 'hqdefault'): ?string
    {
        if (!$youtubeId || !in_array($quality, ['default', 'mqdefault', 'hqdefault', 'sddefault', 'maxresdefault'], true)) {
            return null;
        }

        return 'https://i.ytimg.com/vi/' . $youtubeId . '/' . $quality . '.jpg';
    }

    /** رابط التضمين (iframe). بدون autoplay، بدون فيديوهات مقترحة من قنوات تانية، وبنقطة بداية/نهاية لو متحدّدة. */
    public static function embedUrl(string $youtubeId, int $start = 0, ?int $end = null): string
    {
        $host = config('deen_halaqat.recorded.privacy_domain', true) ? 'www.youtube-nocookie.com' : 'www.youtube.com';
        $q = ['rel' => 0, 'modestbranding' => 1, 'playsinline' => 1, 'enablejsapi' => 1, 'iv_load_policy' => 3];
        if ($start > 0) {
            $q['start'] = $start;
        }
        if ($end !== null && $end > $start) {
            $q['end'] = $end;
        }

        return 'https://' . $host . '/embed/' . $youtubeId . '?' . http_build_query($q);
    }

    /** رابط غلاف مخصّص: https فقط وبدون مسافات. null لو فاضي أو مش صالح. */
    public static function coverUrl(?string $u): ?string
    {
        $u = trim((string) $u);
        if ($u === '' || mb_strlen($u) > 500 || preg_match('/\s/', $u)) {
            return null;
        }
        $p = parse_url($u);
        if (!is_array($p) || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host'])) {
            return null;
        }
        $host = strtolower($p['host']);
        // رابط فيديو يوتيوب اتلصق غلط كغلاف → صورة الفيديو نفسها (الرابط ده صفحة مش صورة، فكان بيظهر الغلاف مكسور).
        if ($host === 'youtu.be' || $host === 'www.youtu.be' || in_array($host, self::YT_HOSTS, true)) {
            return self::thumb(self::videoId($u));
        }

        return $u;
    }

    /** غلاف السلسلة للعرض: المخزّن (حتى لو قديم ورابط يوتيوب) أو صورة أول فيديو. null لو مفيش. */
    public static function cover(?string $stored, ?string $firstVideo, string $quality = 'hqdefault'): ?string
    {
        return self::coverUrl($stored) ?: self::thumb($firstVideo, $quality);
    }

    /** ISO-8601 duration من YouTube API (PT1H2M3S) → ثواني. */
    public static function isoDurationSeconds(?string $iso): ?int
    {
        if (!$iso || !preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m)) {
            return null;
        }
        $s = ((int) ($m[1] ?? 0)) * 86400 + ((int) ($m[2] ?? 0)) * 3600 + ((int) ($m[3] ?? 0)) * 60 + (int) ($m[4] ?? 0);

        return $s > 0 ? $s : null;
    }
}
