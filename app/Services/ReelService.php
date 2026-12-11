<?php

namespace App\Services;

use App\Support\Cmd;
use App\Support\UploadMirror;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * الريلز (Reels) — فيديوهات رأسية قصيرة.
 *
 *  - الرفع بيعدّي على PostMediaService (نفس فحوصات الأمان + ClamAV + تحويل mp4 + صورة مصغّرة)، وبعدها بنحوّل الفيديو لمقاس
 *    رأسي (افتراضي 720x1280؛ الأفقي بيتحط على خلفية مموّهة أو بيتقص حسب REELS_CROP_MODE).
 *  - الفيديو بيتخزن في post_media (post_id = NULL) ومربوط بالريل عن طريق reels.media_id. posts:prune مبيمسحوش طالما مربوط بريل.
 *  - الرؤية: صاحب الريل بيشوف ريلزاته. غيره: مفيش حظر بينهم + (public أو followers وهو متابعه) + مفيش قفل بروفايل ضده.
 *  - الفيد: cursor (published_at + id) مش offset، فمفيش تكرار لو اتنشر ريل جديد أثناء التمرير.
 */
class ReelService
{
    public function __construct(
        private PostMediaService $media,
        private MediaProbeService $probe,
        private FileUploadService $uploads,
        private PostVisibility $vis,
        private MessagingService $messaging
    ) {
    }

    public static function enabled(): bool
    {
        return (bool) config('reels.enabled', true);
    }

    /** Video bitrate ceiling for the converted reel (ffmpeg -maxrate / -bufsize), from config('reels.max_kbps'): a smaller file = less data per reel. */
    private function maxRate(int $times = 1): string
    {
        return ((int) config('reels.max_kbps', 1800) * $times) . 'k';
    }

    /**
     * Expiry for the signed video / thumbnail links. It is rounded up to a fixed window (the TTL) instead of "now + TTL", so every
     * feed request inside the same window gets the SAME url for the same reel: the browser then finds the video in its cache
     * instead of downloading it again each time the feed (or a reel) is loaded. A link is valid for between 1x and 2x the TTL.
     */
    public static function stableExpiry(): \DateTimeInterface
    {
        $ttl = max(60, (int) config('reels.signed_ttl'));

        return \Illuminate\Support\Carbon::createFromTimestamp((int) (ceil((time() + $ttl) / $ttl) * $ttl));
    }

    /**
     * اسم الشخص بلغة المنصة (X-Locale → app()->getLocale()): عربي → name_ar، إنجليزي → name_en، ولو الاسم الناقص يرجع للتاني ثم full_name.
     * لازم الصف يكون جايب name_ar و name_en و full_name.
     */
    public static function personName($u, string $fallback = ''): string
    {
        $u = (array) $u;

        return \App\Support\BilingualName::pick(
            $u['name_ar'] ?? '',
            $u['name_en'] ?? '',
            app()->getLocale() === 'en' ? 'en' : 'ar',
            (string) ($u['full_name'] ?? $fallback)
        );
    }

    /** @throws \RuntimeException */
    private function assertEnabled(): void
    {
        if (!self::enabled()) {
            throw new \RuntimeException('Reels are turned off by the administrator.');
        }
    }

    /** إعدادات للواجهة (حدود الرفع). */
    public function config(): array
    {
        return [
            'enabled'        => self::enabled(),
            'max_seconds'    => (int) config('reels.max_seconds'),
            'source_max_seconds' => max((int) config('reels.max_seconds'), (int) config('reels.source_max_seconds')),
            'min_seconds'    => (int) config('reels.min_seconds'),
            'max_mb'         => (int) config('reels.max_mb'),
            'max_caption'    => (int) config('reels.max_caption'),
            'max_tags'       => (int) config('reels.max_tags'),
            'daily_limit'    => (int) config('reels.daily_limit'),
            'page_size'      => (int) config('reels.page_size'),
            'visibilities'   => (array) config('reels.visibilities'),
            'comments_modes' => (array) config('reels.comments_modes'),
            'chunked_max_bytes' => (int) config('messaging.chunked.max_bytes'),
            // قايمة الثلاث نقاط
            'report_reasons'      => (array) config('reels.report_reasons'),
            'hide_reasons'        => (array) config('reels.hide_reasons'),
            'feedback_categories' => (array) config('reels.feedback_categories'),
            'playback_speeds'     => (array) config('reels.playback_speeds'),
        ];
    }

    // ───────────────────────────── رفع الفيديو ─────────────────────────────

    /**
     * يرفع فيديو الريل ويجهّزه (تحقق + مقاس رأسي + صورة مصغّرة). بيرجّع شكل الميديا + media_id للاستخدام في create().
     *
     * @return array<string,mixed>
     * @throws \RuntimeException رسالتها آمنة للعرض للمستخدم
     */
    public function uploadVideo(int $uid, UploadedFile $file): array
    {
        $this->assertEnabled();
        $maxBytes = (int) config('reels.max_mb') * 1048576;
        if ($file->getSize() !== false && $file->getSize() > $maxBytes) {
            throw new \RuntimeException('The video is larger than ' . (int) config('reels.max_mb') . ' MB.');
        }

        $shape = $this->media->upload($uid, $file);
        $mediaId = (int) $shape['id'];

        try {
            if (($shape['kind'] ?? '') !== 'video') {
                throw new \RuntimeException('Only video files can be used for a reel.');
            }
            $dur = (int) ($shape['duration_seconds'] ?? 0);
            if ($dur <= 0) {
                throw new \RuntimeException('Could not read the video duration. Try another file.');
            }
            $maxS = (int) config('reels.max_seconds');
            // فيديو أطول من الحد بيتقبل كمصدر للقص (لحد REELS_SOURCE_MAX_SECONDS)، والتحويل الرأسي بيحصل بعد القص في trimVideo()
            $srcMax = max($maxS, (int) config('reels.source_max_seconds'));
            if ($dur > $srcMax) {
                throw new \RuntimeException('The video is too long (max ' . $srcMax . ' seconds). Pick a shorter file.');
            }
            if ($dur < (int) config('reels.min_seconds')) {
                throw new \RuntimeException('The video is too short.');
            }
            if ($dur <= $maxS) {
                $this->makeVertical($mediaId);
            }
        } catch (\RuntimeException $e) {
            $this->media->deleteOrphan($uid, $mediaId);
            throw $e;
        }

        $row = (array) DB::table('post_media')->where('id', $mediaId)->first();

        return $this->media->shape($row) + ['media_id' => $mediaId];
    }

    /**
     * قص فيديو لسه مش منشور (بند 7): بيحتفظ بالجزء من $start لحد $end بالثواني، وبيعيد حساب المدة والصورة المصغّرة.
     * بيستخدم نفس ملف post_media (نفس الـ media_id) فالواجهة تكمّل بيه على طول. بعد القص لازم الغلاف يتحدد من جديد (الواجهة بتعمل كده).
     *
     * @return array<string,mixed> شكل الميديا بعد القص + media_id
     * @throws \RuntimeException رسالتها آمنة للعرض للمستخدم
     */
    public function trimVideo(int $uid, int $mediaId, float $start, float $end): array
    {
        $this->assertEnabled();
        $row = DB::table('post_media')->where('id', $mediaId)->where('user_id', $uid)->whereNull('post_id')->where('kind', 'video')->first();
        if (!$row || DB::table('reels')->where('media_id', $mediaId)->exists()) {
            throw new \RuntimeException('Video not found.');
        }
        $abs = FileUploadService::absolutePath((string) $row->stored_path);
        if (!is_file($abs)) {
            throw new \RuntimeException('Video not found.');
        }

        $total = (float) ($this->probe->duration($abs) ?? (int) $row->duration_seconds);
        $start = max(0.0, $start);
        $end = $total > 0 ? min($end, $total) : $end;
        $len = $end - $start;
        $maxS = (int) config('reels.max_seconds');
        $minS = (int) config('reels.min_seconds');
        if ($len < $minS || $len <= 0) {
            throw new \RuntimeException('The selected part is too short.');
        }
        if ($len > $maxS + 0.05) {
            throw new \RuntimeException('A reel can be up to ' . $maxS . ' seconds long.');
        }
        // مفيش قص فعلي (الفيديو كله): نرجّع الشكل زي ما هو من غير إعادة ترميز
        if ($start < 0.05 && $total - $end < 0.05) {
            return $this->media->shape((array) $row) + ['media_id' => $mediaId];
        }
        if (!Cmd::exists($this->ffmpeg())) {
            throw new \RuntimeException('Video trimming is not available on the server.');
        }

        $relDir = dirname((string) $row->stored_path);
        $newRel = trim($relDir, '/') . '/reel_' . bin2hex(random_bytes(12)) . '.mp4';
        $newAbs = FileUploadService::absolutePath($newRel);
        if (!is_dir(dirname($newAbs))) {
            @mkdir(dirname($newAbs), 0775, true);
        }
        $argv = [
            $this->ffmpeg(), '-y', '-ss', sprintf('%.3F', $start), '-i', $abs, '-t', sprintf('%.3F', $len),
            '-map', '0:v:0', '-map', '0:a:0?', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '24', '-maxrate', $this->maxRate(), '-bufsize', $this->maxRate(2), '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', '-avoid_negative_ts', 'make_zero', $newAbs,
        ];
        $res = Cmd::run($argv, (int) config('reels.encode_timeout'), true);
        if ($res['code'] !== 0 || !is_file($newAbs) || filesize($newAbs) === 0) {
            @unlink($newAbs);
            Log::warning('Reel trim failed', ['media' => $mediaId, 'code' => $res['code']]);
            throw new \RuntimeException('Could not trim the video. Try again.');
        }
        UploadMirror::push($newRel, $newAbs);

        $thumb = $this->probe->videoThumbnail($newAbs, $relDir);
        $dur = $this->probe->duration($newAbs);
        $update = ['stored_path' => $newRel, 'extension' => 'mp4', 'mime_type' => 'video/mp4', 'size_bytes' => (int) filesize($newAbs)];
        if ($thumb) {
            $update['thumbnail_path'] = $thumb;
        }
        if ($dur) {
            $update['duration_seconds'] = $dur;
        }
        DB::table('post_media')->where('id', $mediaId)->update($update);

        foreach ([(string) $row->stored_path, $thumb ? (string) ($row->thumbnail_path ?? '') : ''] as $old) {
            if ($old !== '') {
                try {
                    $this->uploads->delete($old);
                } catch (\Throwable $e) {
                    Log::warning('Reel trim old file delete failed', ['path' => $old, 'error' => $e->getMessage()]);
                }
            }
        }
        // المصدر الطويل ما اتحوّلش لرأسي وقت الرفع: نحوّله دلوقتي على الجزء المقصوص بس (fail-open زي الرفع)
        $this->makeVertical($mediaId);

        return $this->media->shape((array) DB::table('post_media')->where('id', $mediaId)->first()) + ['media_id' => $mediaId];
    }

    /**
     * يحوّل الفيديو لمقاس رأسي (fail-open: لو ffmpeg مش موجود أو فشل بنسيب الفيديو زي ما هو).
     * الفيديو اللي أصلًا رأسي (نسبة 1.5 → 2.2) ومقاسه معقول بيفضل زي ما هو.
     */
    private function makeVertical(int $mediaId): void
    {
        $row = DB::table('post_media')->where('id', $mediaId)->first();
        if (!$row || !Cmd::exists($this->ffmpeg())) {
            return;
        }
        $abs = FileUploadService::absolutePath((string) $row->stored_path);
        if (!is_file($abs)) {
            return;
        }

        [$w, $h] = $this->dimensions($abs);
        $W = (int) config('reels.vertical_w');
        $H = (int) config('reels.vertical_h');
        if ($w > 0 && $h > 0) {
            $ratio = $h / $w;
            if ($ratio >= 1.5 && $ratio <= 2.2 && $h <= 1920) {
                DB::table('post_media')->where('id', $mediaId)->update(['width' => $w, 'height' => $h]);

                return;
            }
        }

        $relDir = dirname((string) $row->stored_path);
        $newRel = trim($relDir, '/') . '/reel_' . bin2hex(random_bytes(12)) . '.mp4';
        $newAbs = FileUploadService::absolutePath($newRel);
        if (!is_dir(dirname($newAbs))) {
            @mkdir(dirname($newAbs), 0775, true);
        }

        if (config('reels.crop_mode') === 'crop') {
            $filter = ['-vf', "scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},setsar=1,format=yuv420p", '-map', '0:v:0'];
        } else {
            $graph = "[0:v]split=2[a][b];[a]scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},boxblur=24:6[bg];"
                . "[b]scale={$W}:{$H}:force_original_aspect_ratio=decrease[fg];[bg][fg]overlay=(W-w)/2:(H-h)/2,setsar=1,format=yuv420p[v]";
            $filter = ['-filter_complex', $graph, '-map', '[v]'];
        }

        $argv = array_merge(
            [$this->ffmpeg(), '-y', '-i', $abs],
            $filter,
            ['-map', '0:a:0?', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '24', '-maxrate', $this->maxRate(), '-bufsize', $this->maxRate(2), '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $newAbs]
        );
        $res = Cmd::run($argv, (int) config('reels.encode_timeout'), true);
        if ($res['code'] !== 0 || !is_file($newAbs) || filesize($newAbs) === 0) {
            @unlink($newAbs);
            Log::warning('Reel vertical conversion failed', ['media' => $mediaId, 'code' => $res['code']]);

            return;
        }
        UploadMirror::push($newRel, $newAbs);

        $thumb = $this->probe->videoThumbnail($newAbs, $relDir);
        $dur = $this->probe->duration($newAbs);
        $update = [
            'stored_path' => $newRel, 'extension' => 'mp4', 'mime_type' => 'video/mp4',
            'size_bytes' => (int) filesize($newAbs), 'width' => $W, 'height' => $H,
        ];
        if ($thumb) {
            $update['thumbnail_path'] = $thumb;
        }
        if ($dur) {
            $update['duration_seconds'] = $dur;
        }
        DB::table('post_media')->where('id', $mediaId)->update($update);

        foreach ([(string) $row->stored_path, $thumb ? (string) ($row->thumbnail_path ?? '') : ''] as $old) {
            if ($old !== '') {
                try {
                    $this->uploads->delete($old);
                } catch (\Throwable $e) {
                    Log::warning('Reel old file delete failed', ['path' => $old, 'error' => $e->getMessage()]);
                }
            }
        }
    }

    /** @return array{0:int,1:int} [width, height] بعد تطبيق الدوران */
    private function dimensions(string $abs): array
    {
        $res = Cmd::run([
            (string) config('messaging.media_probe.ffprobe_binary', 'ffprobe'), '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=width,height:stream_side_data=rotation:stream_tags=rotate', '-of', 'json', $abs,
        ], 15);
        $j = $res['code'] === 0 ? json_decode($res['out'], true) : null;
        $st = is_array($j) ? ($j['streams'][0] ?? null) : null;
        if (!is_array($st)) {
            return [0, 0];
        }
        $w = (int) ($st['width'] ?? 0);
        $h = (int) ($st['height'] ?? 0);
        $rot = (int) ($st['tags']['rotate'] ?? ($st['side_data_list'][0]['rotation'] ?? 0));
        if (abs($rot) === 90 || abs($rot) === 270) {
            [$w, $h] = [$h, $w];
        }

        return [$w, $h];
    }

    private function ffmpeg(): string
    {
        return (string) config('messaging.media_probe.ffmpeg_binary', 'ffmpeg');
    }

    // ───────────────────────────── إنشاء / تعديل / حذف ─────────────────────────────

    /**
     * @param  array<string,mixed> $in  media_id, caption?, visibility?, comments_mode?, audio_title?, allow_download?, allow_embed?, hide_counts?, hashtags?
     * @return array<string,mixed>
     * @throws \RuntimeException
     */
    public function create(int $uid, array $in): array
    {
        \App\Services\PublishGate::check($uid, 'reel');
        $this->assertEnabled();

        $mediaId = (int) ($in['media_id'] ?? 0);
        $m = DB::table('post_media')->where('id', $mediaId)->where('user_id', $uid)->whereNull('post_id')->where('kind', 'video')->first();
        if (!$m) {
            throw new \RuntimeException('Upload the video first.');
        }
        if (DB::table('reels')->where('media_id', $mediaId)->exists()) {
            throw new \RuntimeException('This video is already used by a reel.');
        }

        if ((int) $m->duration_seconds > (int) config('reels.max_seconds')) {
            throw new \RuntimeException('A reel can be up to ' . (int) config('reels.max_seconds') . ' seconds long. Trim the video first.');
        }

        $limit = (int) config('reels.daily_limit');
        if ($limit > 0 && DB::table('reels')->where('user_id', $uid)->where('created_at', '>=', now()->startOfDay())->count() >= $limit) {
            throw new \RuntimeException('You reached the daily limit of ' . $limit . ' reels. Try again tomorrow.');
        }

        $f = $this->cleanFields($in, true);
        $tags = $this->collectTags((string) ($f['caption'] ?? ''), $in['hashtags'] ?? []);
        $viewer = $this->vis->viewer($uid);

        $id = (int) DB::table('reels')->insertGetId($f + [
            'user_id'          => $uid,
            'university_id'    => $viewer['university_id'] ?? null,
            'media_id'         => $mediaId,
            'duration_seconds' => $m->duration_seconds,
            'width'            => $m->width,
            'height'           => $m->height,
            'status'           => 'published',
            'published_at'     => now(),
            'created_at'       => now(),
        ]);
        $this->syncTags($id, $tags);

        return $this->show($uid, $id) ?? [];
    }

    /**
     * تعديل ريل (صاحبه بس). الفيديو نفسه مبيتغيّرش — ريل جديد لو عايز فيديو تاني.
     *
     * @param  array<string,mixed> $in
     * @return array<string,mixed>
     * @throws \RuntimeException
     */
    public function update(int $uid, int $id, array $in): array
    {
        $r = DB::table('reels')->where('id', $id)->whereNull('deleted_at')->first();
        if (!$r || (int) $r->user_id !== $uid || $r->status === 'removed') {
            throw new \RuntimeException('Reel not found.');
        }
        $f = $this->cleanFields($in, false);
        if ($f === [] && !array_key_exists('hashtags', $in)) {
            return $this->show($uid, $id) ?? [];
        }
        if ($f !== []) {
            DB::table('reels')->where('id', $id)->update($f + ['edited_at' => now()]);
        }
        if (array_key_exists('caption', $f) || array_key_exists('hashtags', $in)) {
            $caption = array_key_exists('caption', $f) ? (string) $f['caption'] : (string) $r->caption;
            $this->syncTags($id, $this->collectTags($caption, $in['hashtags'] ?? []));
        }

        return $this->show($uid, $id) ?? [];
    }

    /**
     * حذف ناعم (deleted_at). الملفات بتتمسح لاحقًا في posts:prune بعد 30 يوم.
     * صاحب الريل يقدر يحذفه، والمودريتور كمان (بسبب اختياري).
     *
     * @throws \RuntimeException
     */
    public function destroy(int $uid, int $id, bool $isModerator = false, ?string $reason = null): void
    {
        $r = DB::table('reels')->where('id', $id)->whereNull('deleted_at')->first();
        if (!$r || ((int) $r->user_id !== $uid && !$isModerator)) {
            throw new \RuntimeException('Reel not found.');
        }
        $upd = ['deleted_at' => now()];
        if ((int) $r->user_id !== $uid) {
            $upd['status'] = 'removed';
            $upd['removed_reason'] = $reason !== null ? mb_substr($reason, 0, 255) : null;
        }
        DB::table('reels')->where('id', $id)->update($upd);
    }

    /** @return array<string,mixed> الحقول الصالحة للحفظ (بعد تنظيف وتحقق) */
    private function cleanFields(array $in, bool $full): array
    {
        $f = [];
        if ($full || array_key_exists('caption', $in)) {
            $c = trim((string) ($in['caption'] ?? ''));
            $c = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $c) ?? '';
            if (mb_strlen($c) > (int) config('reels.max_caption')) {
                throw new \RuntimeException('The caption is too long (max ' . (int) config('reels.max_caption') . ' characters).');
            }
            $f['caption'] = $c !== '' ? $c : null;
            $f['language'] = $c !== '' ? $this->detectLanguage($c) : null;
        }
        if ($full || array_key_exists('visibility', $in)) {
            $v = (string) ($in['visibility'] ?? 'public');
            if (!in_array($v, (array) config('reels.visibilities'), true)) {
                throw new \RuntimeException('Invalid visibility.');
            }
            $f['visibility'] = $v;
        }
        if ($full || array_key_exists('comments_mode', $in)) {
            $v = (string) ($in['comments_mode'] ?? 'everyone');
            if (!in_array($v, (array) config('reels.comments_modes'), true)) {
                throw new \RuntimeException('Invalid comments setting.');
            }
            $f['comments_mode'] = $v;
        }
        if (array_key_exists('audio_title', $in)) {
            $a = trim(preg_replace('/\s+/u', ' ', (string) $in['audio_title']) ?? '');
            $f['audio_title'] = $a !== '' ? mb_substr($a, 0, 120) : null;
        }
        foreach (['allow_download', 'allow_embed', 'hide_counts'] as $b) {
            if (array_key_exists($b, $in)) {
                $f[$b] = filter_var($in[$b], FILTER_VALIDATE_BOOL) ? 1 : 0;
            }
        }

        return $f;
    }

    private function detectLanguage(string $text): ?string
    {
        $ar = (int) preg_match_all('/\p{Arabic}/u', $text);
        $la = (int) preg_match_all('/[A-Za-z]/', $text);
        if ($ar === 0 && $la === 0) {
            return null;
        }

        return $ar >= $la ? 'ar' : 'en';
    }

    /** @return string[] */
    private function collectTags(string $caption, $explicit): array
    {
        $tags = PostService::extractTags($caption);
        foreach ((array) $explicit as $t) {
            $t = mb_strtolower(ltrim(trim((string) $t), '#'));
            if (preg_match('/^[\p{L}\p{N}_]{2,40}$/u', $t)) {
                $tags[] = $t;
            }
        }

        return array_slice(array_values(array_unique($tags)), 0, (int) config('reels.max_tags'));
    }

    /** @param string[] $tags */
    private function syncTags(int $reelId, array $tags): void
    {
        DB::table('reel_hashtags')->where('reel_id', $reelId)->delete();
        if ($tags) {
            DB::table('reel_hashtags')->insertOrIgnore(array_map(fn ($t) => ['reel_id' => $reelId, 'tag' => $t], $tags));
        }
    }

    // ───────────────────────────── الرؤية والفيد ─────────────────────────────

    /** استعلام على reels as r (+ users as u) فيه كل شروط الرؤية. */
    public function visibleQuery(int $uid)
    {
        $notBlocked = 'NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_user_id = ? AND b.blocked_user_id = r.user_id)
                    OR (b.blocker_user_id = r.user_id AND b.blocked_user_id = ?))';
        $follows = 'EXISTS (SELECT 1 FROM post_follows f WHERE f.follower_id = ? AND f.followee_id = r.user_id)';
        $notLocked = str_replace('p.user_id', 'r.user_id', ProfilePrivacyService::SQL_NOT_LOCKED_OUT);

        return DB::table('reels as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->whereNull('r.deleted_at')
            ->whereNull('u.deleted_at')
            ->where('u.status', 'active')
            ->where('r.status', 'published')
            ->whereNotNull('r.media_id')
            ->where(function ($w) use ($uid, $notBlocked, $follows, $notLocked) {
                $w->where('r.user_id', $uid)->orWhere(function ($x) use ($uid, $notBlocked, $follows, $notLocked) {
                    $x->whereRaw($notBlocked, [$uid, $uid])
                        ->whereRaw($notLocked, [$uid, $uid, $uid])
                        ->where(function ($a) use ($uid, $follows) {
                            $a->where('r.visibility', 'public')
                                ->orWhere(fn ($c) => $c->where('r.visibility', 'followers')->whereRaw($follows, [$uid]));
                        });
                });
            });
    }

    /** ريل واحد لو المستخدم يقدر يشوفه (أو صاحبه / مودريتور)، وإلا null. */
    public function find(int $uid, int $id, bool $isModerator = false): ?object
    {
        $own = DB::table('reels')->where('id', $id)->whereNull('deleted_at')->first();
        if (!$own) {
            return null;
        }
        if (((int) $own->user_id === $uid && $own->status !== 'removed') || $isModerator) {
            return $own;
        }

        return $this->visibleQuery($uid)->where('r.id', $id)->first(['r.*']) ?: null;
    }

    /** @return array<string,mixed>|null */
    public function show(int $uid, int $id, bool $isModerator = false, int $repostedBy = 0): ?array
    {
        $r = $this->find($uid, $id, $isModerator);
        if (!$r) {
            return null;
        }

        // فتح ريل من صفحة "إعادة النشر" بتاعة حد: نرجّع معاه بيانات معيد النشر (لو الريبوست موجود فعلًا ومفيش حظر)
        $ctx = [];
        if ($repostedBy > 0) {
            $row = DB::table('reel_reposts as xr')
                ->join('users as xu', 'xu.id', '=', 'xr.user_id')
                ->where('xr.reel_id', $id)->where('xr.user_id', $repostedBy)
                ->whereNull('xu.deleted_at')->where('xu.status', 'active')
                ->whereRaw('NOT EXISTS (SELECT 1 FROM user_blocks xb WHERE (xb.blocker_user_id = ? AND xb.blocked_user_id = xr.user_id) OR (xb.blocker_user_id = xr.user_id AND xb.blocked_user_id = ?))', [$uid, $uid])
                ->first(['xr.user_id', 'xr.created_at']);
            if ($row) {
                $ctx[$id] = ['user_id' => (int) $row->user_id, 'at' => $row->created_at];
            }
        }

        return $this->shapeMany($uid, [(array) $r], $ctx)[0] ?? null;
    }

    /**
     * فيد بصفحات (cursor).
     *
     * @param  array{tab?:string,user_id?:int,tag?:string,cursor?:?string,limit?:int} $opts
     *   tab: for_you (الكل، الأحدث أولًا) | following (اللي بتتابعهم + اللي أعادوا نشره) | mine (ريلزاتي) | saved (المحفوظة)
     *        | user (ريلزات شخص معيّن = user_id) | reposts (الريلز اللي user_id أعاد نشرها، ولو user_id فاضي = أنا)
     * @return array{items:list<array<string,mixed>>,next_cursor:?string,has_more:bool}
     */
    public function feed(int $uid, array $opts): array
    {
        $this->assertEnabled();
        $tab = in_array($opts['tab'] ?? 'for_you', ['for_you', 'following', 'mine', 'saved', 'user', 'reposts'], true) ? $opts['tab'] : 'for_you';
        $limit = min(20, max(1, (int) ($opts['limit'] ?? config('reels.page_size'))));

        $q = $this->visibleQuery($uid);
        $userId = (int) ($opts['user_id'] ?? 0);
        $repostBy = [];
        $cols = ['r.*'];
        $effSql = null;
        $effB = [];
        $target = 0;

        if ($tab === 'mine') {
            $q->where('r.user_id', $uid);
        } elseif ($tab === 'user') {
            if ($userId <= 0) {
                $userId = $uid;
            }
        } elseif ($tab === 'reposts') {
            // الريلز اللي $target أعاد نشرها (الأصل لازم يكون ظاهر للمشاهد — visibleQuery). فلتر user_id هنا بيخص معيد النشر مش صاحب الريل.
            $target = $userId > 0 ? $userId : $uid;
            $userId = 0;
            $q->join('reel_reposts as rp', function ($j) use ($target) {
                $j->on('rp.reel_id', '=', 'r.id')->where('rp.user_id', '=', $target);
            });
            if ($target !== $uid) {
                $q->join('users as ru', 'ru.id', '=', 'rp.user_id')->whereNull('ru.deleted_at')->where('ru.status', 'active');
                $q->whereRaw('NOT EXISTS (SELECT 1 FROM user_blocks b2 WHERE (b2.blocker_user_id = ? AND b2.blocked_user_id = rp.user_id) OR (b2.blocker_user_id = rp.user_id AND b2.blocked_user_id = ?))', [$uid, $uid]);
                $q->whereRaw(str_replace('p.user_id', 'rp.user_id', ProfilePrivacyService::SQL_NOT_LOCKED_OUT), [$uid, $uid, $uid]);
            }
            $cols = ['r.*', 'rp.created_at as rp_at'];
        } elseif ($tab === 'following') {
            $author = 'EXISTS (SELECT 1 FROM post_follows ff WHERE ff.follower_id = ? AND ff.followee_id = r.user_id)';
            // ريبوست من حد بتتابعه (مش محظور وحسابه شغّال)
            $xr = 'xr.reel_id = r.id AND xr.user_id <> ?
                AND EXISTS (SELECT 1 FROM post_follows xf WHERE xf.follower_id = ? AND xf.followee_id = xr.user_id)
                AND EXISTS (SELECT 1 FROM users xu WHERE xu.id = xr.user_id AND xu.deleted_at IS NULL AND xu.status = \'active\')
                AND NOT EXISTS (SELECT 1 FROM user_blocks xb WHERE (xb.blocker_user_id = ? AND xb.blocked_user_id = xr.user_id) OR (xb.blocker_user_id = xr.user_id AND xb.blocked_user_id = ?))';
            $q->where(function ($w) use ($uid, $author, $xr) {
                $w->whereRaw($author, [$uid])->orWhereRaw('EXISTS (SELECT 1 FROM reel_reposts xr WHERE ' . $xr . ')', [$uid, $uid, $uid, $uid]);
            });
            // وقت الظهور: لو الريل لحد مش متابَع وأعاد نشره حد متابَع، بيطلع وقت الريبوست (آخر ريبوست) مش وقت النشر الأصلي
            $effSql = 'GREATEST(r.published_at, COALESCE((SELECT MAX(xr.created_at) FROM reel_reposts xr WHERE ' . $xr
                . ' AND NOT EXISTS (SELECT 1 FROM post_follows xa WHERE xa.follower_id = ? AND xa.followee_id = r.user_id)), r.published_at))';
            $effB = [$uid, $uid, $uid, $uid, $uid];
        } elseif ($tab === 'saved') {
            $q->whereRaw('EXISTS (SELECT 1 FROM reel_saves rs WHERE rs.reel_id = r.id AND rs.user_id = ?)', [$uid]);
        } else {
            // الفيد العام: من غير اللي كتمهم المستخدم
            $q->whereRaw('NOT EXISTS (SELECT 1 FROM post_author_mutes m WHERE m.user_id = ? AND m.muted_user_id = r.user_id)', [$uid]);
        }
        // "عرض أقل": الريلز اللي المستخدم أخفاها مبتظهرش في الفيد العام ولا المتابَعين (لكن ظاهرة في ريلزاتي والمحفوظة وصفحة الكاتب).
        if (in_array($tab, ['for_you', 'following'], true) && $userId <= 0) {
            $q->whereRaw('NOT EXISTS (SELECT 1 FROM reel_hides hd WHERE hd.reel_id = r.id AND hd.user_id = ?)', [$uid]);
        }
        if ($userId > 0) {
            $q->where('r.user_id', $userId);
        }
        $tag = mb_strtolower(ltrim(trim((string) ($opts['tag'] ?? '')), '#'));
        if ($tag !== '' && preg_match('/^[\p{L}\p{N}_]{2,40}$/u', $tag)) {
            $q->whereRaw('EXISTS (SELECT 1 FROM reel_hashtags h WHERE h.reel_id = r.id AND h.tag = ?)', [$tag]);
        }

        $ranked = $tab === 'for_you' && $userId <= 0 && $tag === '';
        $cursor = (string) ($opts['cursor'] ?? '');
        $offset = str_starts_with($cursor, 'r:') ? max(0, (int) substr($cursor, 2)) : 0;
        if (!$ranked && $cur = $this->decodeCursor($opts['cursor'] ?? null)) {
            [$ts, $cid] = $cur;
            if ($tab === 'reposts') {
                $q->where(function ($w) use ($ts, $cid) {
                    $w->where('rp.created_at', '<', $ts)->orWhere(fn ($x) => $x->where('rp.created_at', $ts)->where('r.id', '<', $cid));
                });
            } elseif ($effSql !== null) {
                $q->whereRaw('(' . $effSql . ' < ? OR (' . $effSql . ' = ? AND r.id < ?))', array_merge($effB, [$ts], $effB, [$ts, $cid]));
            } else {
                $q->where(function ($w) use ($ts, $cid) {
                    $w->where('r.published_at', '<', $ts)->orWhere(fn ($x) => $x->where('r.published_at', $ts)->where('r.id', '<', $cid));
                });
            }
        }

        if ($tab === 'reposts') {
            $q->orderByDesc('rp.created_at')->orderByDesc('r.id');
        } elseif ($effSql !== null) {
            $q->selectRaw('r.*, ' . $effSql . ' as eff_at', $effB)->orderByDesc('eff_at')->orderByDesc('r.id');
            $cols = [];
        } else {
            $q->orderByDesc('r.published_at')->orderByDesc('r.id');
        }

        if ($ranked) {
            // Rank once, keep the order while the person scrolls, so pages never repeat or skip.
            $key = "reels:rank:$uid";
            $order = $offset ? \Illuminate\Support\Facades\Cache::get($key) : null;
            if ($order === null) {
                $all = (clone $q)->limit(400)->get($cols ?: ['r.*'])->map(fn ($r) => (array) $r)->all();
                $order = array_column(SmartRank::reels($uid, $all), 'id');
                \Illuminate\Support\Facades\Cache::put($key, $order, now()->addMinutes(30));
            }
            $slice = array_slice($order, $offset, $limit + 1);
            $found = (clone $q)->whereIn('r.id', $slice)->limit($limit + 1)->get($cols ?: ['r.*'])->keyBy('id');
            $rows = collect($slice)->map(fn ($id) => $found[$id] ?? null)->filter()->values();
        } else {
            $rows = ($cols ? $q->limit($limit + 1)->get($cols) : $q->limit($limit + 1)->get());
        }
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->map(fn ($r) => (array) $r)->all();
        $last = $rows ? end($rows) : null;

        if ($tab === 'reposts') {
            foreach ($rows as $r) {
                $repostBy[(int) $r['id']] = ['user_id' => $target, 'at' => $r['rp_at'] ?? null];
            }
        } elseif ($tab === 'following' && $rows) {
            // الريلز اللي ظهرت بسبب ريبوست (صاحبها مش متابَع): نعلّم مين من اللي بتتابعهم أعاد نشرها (آخر واحد)
            $ids = array_map(fn ($r) => (int) $r['id'], $rows);
            $authorOf = [];
            foreach ($rows as $r) {
                $authorOf[(int) $r['id']] = (int) $r['user_id'];
            }
            $followed = array_flip(DB::table('post_follows')->where('follower_id', $uid)->whereIn('followee_id', array_values(array_unique($authorOf)))->pluck('followee_id')->all());
            $reps = DB::table('reel_reposts as xr')
                ->join('users as xu', 'xu.id', '=', 'xr.user_id')
                ->whereIn('xr.reel_id', $ids)->where('xr.user_id', '<>', $uid)
                ->whereNull('xu.deleted_at')->where('xu.status', 'active')
                ->whereRaw('EXISTS (SELECT 1 FROM post_follows xf WHERE xf.follower_id = ? AND xf.followee_id = xr.user_id)', [$uid])
                ->whereRaw('NOT EXISTS (SELECT 1 FROM user_blocks xb WHERE (xb.blocker_user_id = ? AND xb.blocked_user_id = xr.user_id) OR (xb.blocker_user_id = xr.user_id AND xb.blocked_user_id = ?))', [$uid, $uid])
                ->orderByDesc('xr.created_at')
                ->get(['xr.reel_id', 'xr.user_id', 'xr.created_at']);
            foreach ($reps as $x) {
                $rid = (int) $x->reel_id;
                if (isset($repostBy[$rid]) || isset($followed[$authorOf[$rid] ?? 0])) {
                    continue;
                }
                $repostBy[$rid] = ['user_id' => (int) $x->user_id, 'at' => $x->created_at];
            }
        }

        $cursorTs = null;
        if ($last) {
            $cursorTs = (string) ($tab === 'reposts' ? ($last['rp_at'] ?? $last['published_at']) : ($effSql !== null ? ($last['eff_at'] ?? $last['published_at']) : $last['published_at']));
        }

        return [
            'items'       => $this->shapeMany($uid, $rows, $repostBy),
            'next_cursor' => $ranked ? ($hasMore ? 'r:' . ($offset + $limit) : null) : ($hasMore && $last ? $this->encodeCursor($cursorTs, (int) $last['id']) : null),
            'has_more'    => $hasMore,
        ];
    }

    private function encodeCursor(string $ts, int $id): string
    {
        return rtrim(strtr(base64_encode($ts . '|' . $id), '+/', '-_'), '=');
    }

    /** @return array{0:string,1:int}|null */
    private function decodeCursor(?string $c): ?array
    {
        if ($c === null || $c === '' || strlen($c) > 80) {
            return null;
        }
        $raw = base64_decode(strtr($c, '-_', '+/'), true);
        if ($raw === false || !preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d+)$/', $raw, $m)) {
            return null;
        }

        return [$m[1], (int) $m[2]];
    }

    // ───────────────────────────── الشكل اللي بيروح للواجهة ─────────────────────────────

    /**
     * @param  list<array<string,mixed>> $rows
     * @param  array<int,array{user_id:int,at:?string}> $repostBy  reel id => مين أعاد نشره (بيظهر في الواجهة كعلامة "أعاد النشر")
     * @return list<array<string,mixed>>
     */
    public function shapeMany(int $uid, array $rows, array $repostBy = []): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(fn ($r) => (int) $r['id'], $rows);
        $authorIds = array_values(array_unique(array_map(fn ($r) => (int) $r['user_id'], $rows)));
        $mediaIds = array_values(array_filter(array_map(fn ($r) => (int) ($r['media_id'] ?? 0), $rows)));

        $authors = DB::table('users')->whereIn('id', $authorIds)->get(['id', 'full_name', 'name_ar', 'name_en', 'avatar_path'])->keyBy('id');
        $reposterIds = array_values(array_unique(array_map(fn ($x) => (int) $x['user_id'], $repostBy)));
        $reposters = $reposterIds ? DB::table('users')->whereIn('id', $reposterIds)->get(['id', 'full_name', 'name_ar', 'name_en', 'avatar_path'])->keyBy('id') : collect();
        $media = DB::table('post_media')->whereIn('id', $mediaIds)->get(['id', 'thumbnail_path', 'size_bytes'])->keyBy('id');
        $liked = array_flip(DB::table('reel_likes')->where('user_id', $uid)->whereIn('reel_id', $ids)->pluck('reel_id')->all());
        $saved = array_flip(DB::table('reel_saves')->where('user_id', $uid)->whereIn('reel_id', $ids)->pluck('reel_id')->all());
        $reposted = array_flip(DB::table('reel_reposts')->where('user_id', $uid)->whereIn('reel_id', $ids)->pluck('reel_id')->all());
        $following = array_flip(DB::table('post_follows')->where('follower_id', $uid)->whereIn('followee_id', $authorIds)->pluck('followee_id')->all());
        // طلبات متابعة معلّقة (حساب بموافقة يدوية / بروفايل مقفول) — عشان زرار Follow يعرض "تم الطلب" بعد الريفريش
        $requested = array_flip(DB::table('post_follow_requests')->where('follower_id', $uid)->whereIn('followee_id', $authorIds)->pluck('followee_id')->all());
        $tagsBy = [];
        foreach (DB::table('reel_hashtags')->whereIn('reel_id', $ids)->get() as $t) {
            $tagsBy[(int) $t->reel_id][] = $t->tag;
        }

        $ttl = (int) config('reels.signed_ttl');
        $tenant = \App\Services\Tenancy\TenantContext::signedParams();
        $sign = fn (int $rid, string $variant) => URL::temporarySignedRoute(
            'reels.media.signed',
            self::stableExpiry(),
            ['id' => $rid, 'variant' => $variant, 'u' => $uid] + $tenant,
            absolute: false
        );

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $authorId = (int) $r['user_id'];
            $a = $authors[$authorId] ?? null;
            $isMine = $authorId === $uid;
            $showCounts = $isMine || !(bool) $r['hide_counts'];
            $m = $media[(int) ($r['media_id'] ?? 0)] ?? null;

            $out[] = [
                'id'               => $id,
                'caption'          => $r['caption'],
                'language'         => $r['language'],
                'audio_title'      => $r['audio_title'],
                'visibility'       => $r['visibility'],
                'comments_mode'    => $r['comments_mode'],
                'allow_download'   => (bool) $r['allow_download'],
                'allow_embed'      => (bool) $r['allow_embed'],
                'hide_counts'      => (bool) $r['hide_counts'],
                'duration_seconds' => $r['duration_seconds'] !== null ? (int) $r['duration_seconds'] : null,
                'width'            => $r['width'] !== null ? (int) $r['width'] : null,
                'height'           => $r['height'] !== null ? (int) $r['height'] : null,
                'status'           => $r['status'],
                'published_at'     => $r['published_at'],
                'created_at'       => $r['created_at'],
                'edited_at'        => $r['edited_at'],
                'counts'           => $showCounts ? [
                    'likes' => (int) $r['likes_count'], 'comments' => (int) $r['comments_count'], 'reposts' => (int) $r['reposts_count'],
                    'saves' => (int) $r['saves_count'], 'shares' => (int) $r['shares_count'], 'views' => (int) $r['views_count'],
                ] : null,
                'author'           => [
                    'id'           => $authorId,
                    'full_name'    => $a ? self::personName($a, 'Deleted user') : 'Deleted user',
                    'name_ar'      => $a->name_ar ?? null,
                    'name_en'      => $a->name_en ?? null,
                    'avatar_path'  => $a && !$this->messaging->isAvatarHidden($authorId, $uid) ? $a->avatar_path : null,
                    'is_me'        => $isMine,
                    'is_following' => isset($following[$authorId]),
                    'follow_requested' => !isset($following[$authorId]) && isset($requested[$authorId]),
                ],
                'reposted_by'      => $this->shapeReposter($repostBy[$id] ?? null, $reposters, $uid),
                'hashtags'         => $tagsBy[$id] ?? [],
                'liked_by_me'      => isset($liked[$id]),
                'saved_by_me'      => isset($saved[$id]),
                'reposted_by_me'   => isset($reposted[$id]),
                'video_url'        => $m ? $sign($id, 'file') : null,
                'thumbnail_url'    => $m && !empty($m->thumbnail_path) ? $sign($id, 'thumbnail') : null,
                'urls'             => ['link' => '/api/v1/reels/' . $id . '/link'],
            ];
        }

        return $out;
    }

    /**
     * مين تفاعل مع الريل: مشاهدين (كل شخص مرة واحدة + عدد مرات المشاهدة وأطول مدة) / لايكات / مشاركات (مع القناة) / إعادة نشر / حفظ.
     * لصاحب الريل أو المودريتور بس (غيرهم null). الأعداد بتتحسب من الجداول نفسها فمش بتتأثر بإخفاء العدّادات.
     *
     * @return array{items: array<int,array<string,mixed>>, counts: array<string,int>, has_more: bool, kind: string}|null
     */
    public function audience(int $uid, int $reelId, string $kind = 'views', int $page = 1, int $perPage = 20, bool $isModerator = false): ?array
    {
        $reel = DB::table('reels')->where('id', $reelId)->whereNull('deleted_at')->first();
        if (!$reel || ((int) $reel->user_id !== $uid && !$isModerator)) {
            return null;
        }
        $tables = ['views' => 'reel_views', 'likes' => 'reel_likes', 'shares' => 'reel_shares', 'reposts' => 'reel_reposts', 'saves' => 'reel_saves'];
        if (!isset($tables[$kind])) {
            $kind = 'views';
        }
        $page = max(1, $page);
        $perPage = min(50, max(1, $perPage));

        $counts = [];
        foreach ($tables as $k => $t) {
            $counts[$k] = (int) DB::table($t)->where('reel_id', $reelId)->count();
        }
        $counts['viewers'] = (int) DB::table('reel_views')->where('reel_id', $reelId)->distinct()->count('user_id');
        $counts['comments'] = (int) $reel->comments_count;

        $q = DB::table($tables[$kind])->where('reel_id', $reelId);
        if ($kind === 'views') {
            $q->groupBy('user_id')->selectRaw('user_id, MAX(created_at) as at, COUNT(*) as times, MAX(watched_ms) as watched_ms, MAX(completed) as completed')->orderByDesc('at');
        } elseif ($kind === 'shares') {
            $q->select('user_id', 'channel', 'created_at as at')->orderByDesc('created_at')->orderByDesc('id');
        } else {
            $q->select('user_id', 'created_at as at')->orderByDesc('created_at');
        }
        $rows = $q->offset(($page - 1) * $perPage)->limit($perPage + 1)->get()->all();
        $hasMore = count($rows) > $perPage;
        $rows = array_slice($rows, 0, $perPage);

        $ids = array_values(array_unique(array_map(fn ($r) => (int) $r->user_id, $rows)));
        $users = $ids ? DB::table('users')->whereIn('id', $ids)->get(['id', 'full_name', 'name_ar', 'name_en', 'avatar_path'])->keyBy('id') : collect();

        $items = [];
        foreach ($rows as $r) {
            $u = $users[(int) $r->user_id] ?? null;
            $row = [
                'user' => [
                    'id'          => (int) $r->user_id,
                    'full_name'   => $u ? self::personName($u, 'Deleted user') : 'Deleted user',
                    'name_ar'     => $u->name_ar ?? null,
                    'name_en'     => $u->name_en ?? null,
                    'avatar_path' => $u && !$this->messaging->isAvatarHidden((int) $u->id, $uid) ? $u->avatar_path : null,
                ],
                'at' => $r->at,
            ];
            if ($kind === 'views') {
                $row['times'] = (int) $r->times;
                $row['watched_ms'] = (int) $r->watched_ms;
                $row['completed'] = (bool) $r->completed;
            } elseif ($kind === 'shares') {
                $row['channel'] = $r->channel;
            }
            $items[] = $row;
        }

        return ['items' => $items, 'counts' => $counts, 'has_more' => $hasMore, 'kind' => $kind];
    }

    /** مين أعاد نشر الريل (للعلامة في الفيد وصفحة إعادة النشر). null لو الريل ظاهر بصاحبه عادي. */
    private function shapeReposter(?array $ctx, $reposters, int $uid): ?array
    {
        if (!$ctx) {
            return null;
        }
        $u = $reposters[(int) $ctx['user_id']] ?? null;
        if (!$u) {
            return null;
        }

        return [
            'id'          => (int) $u->id,
            'full_name'   => self::personName($u),
            'name_ar'     => $u->name_ar ?? null,
            'name_en'     => $u->name_en ?? null,
            'avatar_path' => !$this->messaging->isAvatarHidden((int) $u->id, $uid) ? $u->avatar_path : null,
            'is_me'       => (int) $u->id === $uid,
            'at'          => $ctx['at'] ?? null,
        ];
    }
}
