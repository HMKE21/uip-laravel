<?php

namespace App\Services;

use App\Jobs\UIPullDownloadJob;
use App\Models\UIPullJob;
use App\Support\DriveArchive;
use App\Support\DriveException;
use App\Support\Realtime;
use App\Support\UIPullException;
use App\Support\UIPullSafety;
use App\Support\UIPullUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * UIPull — دورة حياة طلب التحميل (البند 3 + 4):
 *
 *   create()  يتحقق من الحصة والرابط والاختيار، يسجّل الصف (queued) ويبعت الـ Job للطابور.
 *   run()     بيتنادى من UIPullDownloadJob: يحمّل (UIPullDownloader) -> يحفظ في "جهازي" (مجلد UIPull) -> إشعار + بث لحظي.
 *   cancel() / retry() / remove() / clearFinished() / listFor() / find()  للصفحة والسجل.
 *   sweep()   تنضيف دوري: jobs عالقة، سجل قديم، مجلدات مؤقتة يتيمة.
 *
 * البث اللحظي: Realtime::toUsers([uid], 'uipull', {...}) والمتصفح بيسمعه من الـ websocket الموجود (topic 'uipull').
 */
class UIPullJobService
{
    public function __construct(
        private UIPullService $svc,
        private UIPullDownloader $downloader,
        private DriveService $drive,
    ) {
        UIPullAdminSettings::applyToConfig();
    }

    // ───────────────────────── إنشاء الطلب ─────────────────────────

    /**
     * @param  array{url:string,kind:string,quality?:mixed,format?:mixed,item?:mixed,_retry?:bool} $in
     *
     * @throws UIPullException|DriveException
     */
    public function create(int $uid, array $in): UIPullJob
    {
        if (!config('uipull.enabled')) {
            throw new UIPullException('UIPE Pull متوقف حاليًا من الإدارة.', 'disabled', 503);
        }
        DriveAdminSettings::assertUploadsAllowed($uid);

        $kind = (string) ($in['kind'] ?? '');
        if (!in_array($kind, ['video', 'audio', 'image', 'file', 'subtitle'], true)) {
            throw new UIPullException('نوع التحميل غير صحيح.', 'invalid_kind', 422);
        }

        if ($kind === 'file' && !empty($in['_retry'])) {
            // إعادة محاولة لملف: الرابط هو رابط الملف نفسه (اتحلّل قبل كده)، فمنحلّلوش تاني.
            $info = $this->retryFileInfo((string) ($in['url'] ?? ''), $in);
        } else {
            UIPullLogins::as($uid); // حساب المنصة الشخصي بتاع المستخدم (لو رابطه) بيتجرّب الأول في التحليل
            try {
                $info = $this->svc->analyze((string) ($in['url'] ?? ''), $uid);
            } finally {
                UIPullLogins::as(null);
            }
        }
        if (empty($info['allowed'])) {
            throw new UIPullException((string) ($info['blocked_message'] ?: 'لا يُسمح بتحميل هذا الرابط.'), (string) ($info['blocked_reason'] ?: 'blocked'), 422);
        }
        if (empty($info['types'][$kind]['available'])) {
            throw new UIPullException('هذا النوع غير متاح لهذا الرابط.', 'type_unavailable', 422);
        }
        [$quality, $format] = $this->resolveChoice($kind, $info, $in);
        $item = $kind === 'file' ? $this->resolveItem($info, $in) : null;
        $jobUrl = $item !== null ? (string) $item['url'] : (string) $info['url'];
        if (strlen($jobUrl) > 2000) {
            throw new UIPullException('رابط الملف طويل جدًا ولا يمكن تحميله.', 'invalid_url', 422);
        }

        $lock = Cache::lock('uipull:create:' . $uid, 10);
        try {
            $lock->block(5);
        } catch (\Throwable $e) {
            throw new UIPullException('هناك طلب آخر قيد التسجيل. حاول مرة أخرى بعد ثانية.', 'busy', 429);
        }

        try {
            // نفس الطلب بالظبط شغّال دلوقتي؟ نرجّعه بدل ما نكرره.
            $dup = UIPullJob::where('user_id', $uid)->where('url', $jobUrl)->where('kind', $kind)
                ->where('quality', $quality)->where('format', $format)->whereIn('status', UIPullJob::ACTIVE)->first();
            if ($dup) {
                return $dup;
            }

            $limit = UIPullAdminSettings::dailyLimitFor($uid); // تخصيص المستخدم > حد الدور > الحد العام
            if ($limit > 0 && $this->svc->usedToday($uid) >= $limit) {
                $this->auditEvent($uid, 'uipull.limit_hit', ['code' => 'daily_limit', 'limit' => $limit, 'host' => (string) ($info['host'] ?? '')]);
                throw new UIPullException('استنفدت حصتك اليومية (' . $limit . ' تحميل). حاول غدًا.', 'daily_limit', 429);
            }
            // اللي بيشتغل فعلًا في نفس الوقت محكوم بـ max_active وقت التشغيل (run)، والمنتظر محكوم بـ max_queued.
            $maxQueued = (int) config('uipull.max_queued', 60);
            if ($this->svc->activeCount($uid) >= $maxQueued) {
                $this->auditEvent($uid, 'uipull.limit_hit', ['code' => 'too_many_active', 'limit' => $maxQueued, 'host' => (string) ($info['host'] ?? '')]);
                throw new UIPullException('لديك ' . $maxQueued . ' تحميلات منتظرة أو جارية. انتظر حتى ينتهي أحدها أو ألغِ أحدها.', 'too_many_active', 429);
            }

            $thumbSrc = $info['thumbnail'] ?? null;
            $title = (string) ($info['title'] ?? '');
            if ($item !== null) {
                if (($item['kind'] ?? '') === 'image') {
                    $thumbSrc = $item['url']; // صورة: هي نفسها المعاينة
                }
                if (count((array) ($info['types']['file']['items'] ?? [])) > 1 && !empty($item['label'])) {
                    $title = (string) $item['label']; // صفحة فيها كذا ملف: اسم الملف المختار أوضح من عنوان الصفحة
                }
            }
            $thumb = is_string($thumbSrc) && strlen($thumbSrc) <= 2000 ? $thumbSrc : null;
            $job = UIPullJob::create([
                'user_id'      => $uid,
                'url'          => $jobUrl,
                'host'         => (string) $info['host'],
                'title'        => mb_substr($title, 0, 300) ?: null,
                'thumbnail'    => $thumb,
                'kind'         => $kind,
                'quality'      => $quality,
                'format'       => $format,
                'status'       => 'queued',
                'progress'     => 0,
                'duration_sec' => $info['duration_sec'] ?? null,
            ]);
        } finally {
            $lock->release();
        }

        $this->audit($uid, 'uipull.queue', $job, ['kind' => $kind, 'host' => $job->host, 'url' => mb_substr((string) $job->url, 0, 300)]);

        try {
            UIPullDownloadJob::dispatch($job->id);
        } catch (\Throwable $e) {
            Log::error('uipull dispatch failed: ' . $e->getMessage());
            $this->failJob($job, 'تعذّر بدء التحميل (قائمة الانتظار لا تعمل). أبلغ الإدارة.', 'queue_failed', false);
            throw new UIPullException('تعذّر بدء التحميل (قائمة الانتظار لا تعمل). أبلغ الإدارة.', 'queue_failed', 503);
        }
        $this->push($job);

        return $job->refresh();
    }

    /**
     * تحميل جماعي (فيديوهات قايمة تشغيل، أو عدة روابط ملصوقة): بيسجّل كل الطلبات فورًا من غير تحليل (التحليل بيحصل وقت التحميل نفسه)
     * عشان الرد يرجع في ثانية حتى لو 50 رابط. الحصة اليومية بتتحسب لكل رابط، واللي يزيد عنها بيتتخطّى.
     *
     * @param  list<array<string,mixed>> $items [{url, title?, thumbnail?, duration_sec?}]
     * @return array{jobs:list<array<string,mixed>>,skipped:int,failed:list<array{url:string,reason:string}>}
     *
     * @throws UIPullException|DriveException
     */
    public function createBatch(int $uid, array $items, string $kind, ?int $quality, ?string $format): array
    {
        if (!config('uipull.enabled')) {
            throw new UIPullException('UIPE Pull متوقف حاليًا من الإدارة.', 'disabled', 503);
        }
        DriveAdminSettings::assertUploadsAllowed($uid);
        if (!in_array($kind, ['auto', 'video', 'audio', 'image', 'file'], true)) {
            throw new UIPullException('نوع التحميل غير صحيح.', 'invalid_kind', 422);
        }
        $items = array_slice(array_values(array_filter($items, 'is_array')), 0, (int) config('uipull.batch_max', 50));
        if ($items === []) {
            throw new UIPullException('لا توجد روابط للتحميل.', 'empty', 422);
        }

        // فحص الروابط (SSRF) برّه القفل: الـ DNS ممكن يبطّأ.
        $ok = [];
        $failed = [];
        $seen = [];
        foreach ($items as $it) {
            $raw = trim((string) ($it['url'] ?? ''));
            $chk = UIPullUrl::check($raw);
            if (!$chk['ok']) {
                UIPullSafety::onRefused($chk['code'], $raw, $uid); // محتوى إباحي: تسجيل المحاولة باسم المستخدم
                $failed[] = ['url' => mb_substr($raw, 0, 200), 'reason' => UIPullUrl::message($chk['code'])];
                continue;
            }
            if (UIPullSafety::textHit((string) ($it['title'] ?? '')) !== null) { // عنوان العنصر نفسه (قايمة تشغيل / روابط ملصوقة)
                UIPullSafety::flag($uid, 'uipull_title', 'batch item title | ' . (string) $chk['host']);
                $failed[] = ['url' => mb_substr($raw, 0, 200), 'reason' => UIPullSafety::message()];
                continue;
            }
            if (isset($seen[$chk['url']])) {
                continue;
            }
            $seen[$chk['url']] = true;
            $ok[] = ['chk' => $chk, 'it' => $it];
        }
        if ($ok === []) {
            return ['jobs' => [], 'skipped' => 0, 'failed' => $failed];
        }

        $lock = Cache::lock('uipull:create:' . $uid, 10);
        try {
            $lock->block(5);
        } catch (\Throwable $e) {
            throw new UIPullException('هناك طلب آخر قيد التسجيل. حاول مرة أخرى بعد ثانية.', 'busy', 429);
        }

        $created = [];
        $skipped = 0;
        try {
            $limit = UIPullAdminSettings::dailyLimitFor($uid);
            $room = PHP_INT_MAX;
            if ($limit > 0) {
                $room = max(0, $limit - $this->svc->usedToday($uid));
                if ($room <= 0) {
                    $this->auditEvent($uid, 'uipull.limit_hit', ['code' => 'daily_limit', 'limit' => $limit, 'batch' => count($ok)]);
                    throw new UIPullException('استنفدت حصتك اليومية (' . $limit . ' تحميل). حاول غدًا.', 'daily_limit', 429);
                }
            }
            $maxQueued = (int) config('uipull.max_queued', 60);
            $queuedRoom = max(0, $maxQueued - $this->svc->activeCount($uid));
            if ($queuedRoom <= 0) {
                throw new UIPullException('لديك ' . $maxQueued . ' تحميلات منتظرة أو جارية. انتظر حتى ينتهي أحدها أو ألغِ أحدها.', 'too_many_active', 429);
            }
            $room = min($room, $queuedRoom);

            foreach ($ok as $row) {
                $url = (string) $row['chk']['url'];
                $it = $row['it'];
                if (count($created) >= $room) {
                    $skipped++;
                    continue;
                }
                [$k, $q, $f] = $this->batchChoice($kind, $url, $quality, $format);
                $dup = UIPullJob::where('user_id', $uid)->where('url', $url)->where('kind', $k)
                    ->where('quality', $q)->where('format', $f)->whereIn('status', UIPullJob::ACTIVE)->exists();
                if ($dup) {
                    $skipped++;
                    continue;
                }
                $thumb = isset($it['thumbnail']) && is_string($it['thumbnail']) && strlen($it['thumbnail']) <= 2000 ? $it['thumbnail'] : null;
                $title = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($it['title'] ?? '')));
                $dur = isset($it['duration_sec']) && is_numeric($it['duration_sec']) && $it['duration_sec'] > 0 ? (int) $it['duration_sec'] : null;
                $created[] = UIPullJob::create([
                    'user_id'      => $uid,
                    'url'          => $url,
                    'host'         => mb_substr((string) $row['chk']['host'], 0, 190),
                    'title'        => $title !== '' ? mb_substr($title, 0, 300) : null,
                    'thumbnail'    => $thumb !== null && $k !== 'file' ? $thumb : ($k === 'image' && $f === 'direct' ? $url : null),
                    'kind'         => $k,
                    'quality'      => $q,
                    'format'       => $f,
                    'status'       => 'queued',
                    'progress'     => 0,
                    'duration_sec' => $dur,
                ]);
            }
        } finally {
            $lock->release();
        }

        $out = [];
        foreach ($created as $job) {
            $this->audit($uid, 'uipull.queue', $job, ['kind' => $job->kind, 'host' => $job->host, 'batch' => true, 'url' => mb_substr((string) $job->url, 0, 300)]);
            try {
                UIPullDownloadJob::dispatch($job->id);
            } catch (\Throwable $e) {
                Log::error('uipull batch dispatch failed: ' . $e->getMessage());
                $this->failJob($job, 'تعذّر بدء التحميل (قائمة الانتظار لا تعمل). أبلغ الإدارة.', 'queue_failed', false);
                $out[] = $this->present($job->refresh());
                continue;
            }
            $this->push($job);
            $out[] = $this->present($job->refresh());
        }

        return ['jobs' => $out, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * النوع والجودة والصيغة الفعلية لرابط في تحميل جماعي من غير تحليل. "auto": الامتداد بيحدد (صورة / ملف مباشر)، وغير كده فيديو.
     *
     * @return array{0:string,1:?int,2:string} [kind, quality, format]
     */
    private function batchChoice(string $kind, string $url, ?int $quality, ?string $format): array
    {
        $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $directImg = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif'], true);
        $known = in_array($ext, array_merge(UIPullPageScraper::IMG_EXT, UIPullPageScraper::VID_EXT, UIPullPageScraper::AUD_EXT, UIPullPageScraper::DOC_EXT), true)
            && !in_array($ext, UIPullPageScraper::BLOCKED_EXT, true);

        if ($kind === 'auto') {
            if ($directImg) {
                return ['image', null, 'direct'];
            }
            if ($known) {
                return ['file', null, $ext];
            }
            $kind = 'video';
        }
        if ($kind === 'image') {
            return ['image', null, $directImg ? 'direct' : 'jpg'];
        }
        if ($kind === 'file') {
            return ['file', null, preg_match('/\A[a-z0-9]{1,5}\z/', $ext) === 1 && !in_array($ext, UIPullPageScraper::BLOCKED_EXT, true) ? $ext : 'bin'];
        }
        if ($kind === 'audio') {
            $formats = array_values((array) config('uipull.audio_formats', ['mp3', 'm4a']));
            $rates = array_map('intval', (array) config('uipull.audio_bitrates', [320, 192, 128, 64]));
            $fmt = in_array((string) $format, $formats, true) ? (string) $format : ($formats[0] ?? 'mp3');
            if (in_array($fmt, (array) config('uipull.audio_lossless', ['flac', 'wav']), true)) {
                return ['audio', null, $fmt];
            }
            $br = (int) $quality;

            return ['audio', in_array($br, $rates, true) ? $br : (in_array(192, $rates, true) ? 192 : ($rates[0] ?? 192)), $fmt];
        }
        $q = $quality !== null && $quality > 0 ? max(100, min(4320, $quality)) : 720;
        $cont = in_array((string) $format, (array) config('uipull.video_containers', ['mp4']), true) ? (string) $format : 'mp4';

        return ['video', $q, $cont];
    }

    /**
     * يحوّل اختيار الطالب لقيم صالحة فعلًا للرابط ده (لو الجودة المطلوبة مش موجودة ناخد أقرب أقل منها).
     *
     * @param  array<string,mixed> $info
     * @param  array<string,mixed> $in
     * @return array{0:?int,1:string}
     */
    private function resolveChoice(string $kind, array $info, array $in): array
    {
        if ($kind === 'video') {
            $heights = array_values(array_unique(array_map('intval', array_column((array) ($info['types']['video']['options'] ?? []), 'height'))));
            rsort($heights);
            if ($heights === []) {
                throw new UIPullException('لا توجد جودات فيديو متاحة لهذا الرابط.', 'type_unavailable', 422);
            }
            $want = (int) ($in['quality'] ?? 0);
            $pick = null;
            if ($want > 0) {
                foreach ($heights as $h) {
                    if ($h <= $want) {
                        $pick = $h;
                        break;
                    }
                }
            } else {
                foreach ($heights as $h) { // الافتراضي: أعلى جودة لحد 720
                    if ($h <= 720) {
                        $pick = $h;
                        break;
                    }
                }
            }

            $cont = in_array((string) ($in['format'] ?? ''), (array) config('uipull.video_containers', ['mp4']), true) ? (string) $in['format'] : 'mp4';

            return [$pick ?? end($heights), $cont];
        }
        if ($kind === 'audio') {
            $formats = array_values((array) config('uipull.audio_formats', ['mp3', 'm4a']));
            $rates = array_map('intval', (array) config('uipull.audio_bitrates', [320, 192, 128, 64]));
            $fmt = in_array((string) ($in['format'] ?? ''), $formats, true) ? (string) $in['format'] : ($formats[0] ?? 'mp3');
            $br = (int) ($in['quality'] ?? 0);
            if (in_array($fmt, (array) config('uipull.audio_lossless', ['flac', 'wav']), true)) {
                return [null, $fmt]; // بدون ضغط: مفيش bitrate
            }

            return [in_array($br, $rates, true) ? $br : (in_array(192, $rates, true) ? 192 : ($rates[0] ?? 192)), $fmt];
        }

        if ($kind === 'subtitle') {
            $langs = array_map('strval', array_column((array) ($info['types']['subtitle']['options'] ?? []), 'lang'));
            $want = trim((string) ($in['format'] ?? ''));
            if ($want === '' && count($langs) === 1) {
                $want = $langs[0];
            }
            if (!in_array($want, $langs, true)) {
                throw new UIPullException('اختر لغة الترجمة أولًا.', 'item_required', 422);
            }

            return [null, $want];
        }

        if ($kind === 'file') {
            $item = $this->resolveItem($info, $in);
            $ext = strtolower((string) ($item['ext'] ?? ($in['format'] ?? '')));

            return [null, preg_match('/\A[a-z0-9]{1,5}\z/', $ext) === 1 ? $ext : 'bin'];
        }

        return [null, ($info['types']['image']['kind'] ?? '') === 'direct' ? 'direct' : 'jpg'];
    }

    /**
     * العنصر اللي الطالب اختاره من قايمة الملفات (لازم يكون واحد من اللي التحليل رجّعه بالظبط — مفيش رابط من برّه).
     *
     * @param  array<string,mixed> $info
     * @param  array<string,mixed> $in
     * @return array<string,mixed>
     *
     * @throws UIPullException
     */
    private function resolveItem(array $info, array $in): array
    {
        $items = array_values(array_filter((array) ($info['types']['file']['items'] ?? []), 'is_array'));
        if ($items === []) {
            throw new UIPullException('لا توجد ملفات متاحة لهذا الرابط.', 'type_unavailable', 422);
        }
        $want = trim((string) ($in['item'] ?? ''));
        if ($want === '') {
            if (count($items) === 1) {
                return $items[0];
            }
            throw new UIPullException('اختر الملف الذي تريد تحميله أولًا.', 'item_required', 422);
        }
        foreach ($items as $it) {
            if ((string) ($it['url'] ?? '') === $want) {
                return $it;
            }
        }
        // الرابط اتحلّل تاني وطلع بصيغة مختلفة (redirect / رابط مشاركة اتحوّل لرابط تحميل مباشر / كاش قديم)،
        // فبدل ما نرفض ملف سليم نقبله لو ينفع أمنيًا (نفس فحص SSRF، والتحميل نفسه بيعيد الفحص كمان مرة).
        $chk = UIPullUrl::check($want);
        if ($chk['ok'] && $this->itemBelongsToAnalysis($info, $chk['url'], (string) $chk['host'])) {
            $ext = strtolower((string) pathinfo((string) parse_url($chk['url'], PHP_URL_PATH), PATHINFO_EXTENSION));
            $ext = preg_match('/\A[a-z0-9]{1,5}\z/', $ext) === 1 ? $ext : strtolower((string) ($in['format'] ?? ''));

            return [
                'url' => $chk['url'], 'label' => (string) ($info['title'] ?? $chk['host']), 'kind' => 'file',
                'ext' => preg_match('/\A[a-z0-9]{1,5}\z/', $ext) === 1 ? $ext : null, 'bytes' => null,
            ];
        }
        throw new UIPullException('الملف ده مش من الملفات اللي لقيناها في الرابط. الصق الرابط وحلّله تاني.', 'invalid_item', 422);
    }

    /**
     * الرابط المختار لازم يكون "من نفس العيلة" بتاعة نتيجة التحليل: نفس الدومين الأساسي لأي عنصر، أو أي عنصر بنفس الاسم/المسار،
     * أو نفس الدومين الأساسي للرابط المحلَّل. ده بيمنع إن العميل يبعت رابط عشوائي مالوش علاقة بالتحليل.
     *
     * @param array<string,mixed> $info
     */
    private function itemBelongsToAnalysis(array $info, string $url, string $host): bool
    {
        $base = \App\Support\UIPullPlatforms::baseDomain($host);
        $cands = [(string) ($info['host'] ?? '')];
        foreach ((array) ($info['types']['file']['items'] ?? []) as $it) {
            if (is_array($it) && !empty($it['url'])) {
                $cands[] = strtolower((string) parse_url((string) $it['url'], PHP_URL_HOST));
            }
        }
        foreach ($cands as $c) {
            if ($c !== '' && \App\Support\UIPullPlatforms::baseDomain($c) === $base) {
                return true;
            }
        }
        // ملفات الاستضافة: github.com => codeload.github.com / objects.githubusercontent.com ... وهكذا بعد الـ redirect.
        $family = [
            'github.com' => ['githubusercontent.com', 'github.com'], 'gitlab.com' => ['gitlab.com'], 'dropbox.com' => ['dropboxusercontent.com', 'dropbox.com'],
            'google.com' => ['googleusercontent.com', 'google.com', 'gstatic.com'], 'onedrive.com' => ['onedrive.com', 'sharepoint.com', '1drv.com', 'live.com'],
            'huggingface.co' => ['huggingface.co', 'hf.co'], 'archive.org' => ['archive.org'], 'sourceforge.net' => ['sourceforge.net'],
        ];
        $mine = \App\Support\UIPullPlatforms::baseDomain((string) ($info['host'] ?? ''));
        foreach ($family as $k => $allowed) {
            if ($mine === $k || in_array($mine, $allowed, true)) {
                return in_array($base, $allowed, true) || $base === $k;
            }
        }

        return false;
    }

    /**
     * معلومات جاهزة لإعادة محاولة تحميل ملف (من غير تحليل جديد). الرابط بيتفحص أمنيًا زي أي رابط.
     *
     * @param  array<string,mixed> $in
     * @return array<string,mixed>
     *
     * @throws UIPullException
     */
    private function retryFileInfo(string $url, array $in): array
    {
        $chk = UIPullUrl::check($url);
        if (!$chk['ok']) {
            throw new UIPullException(UIPullUrl::message($chk['code']), $chk['code'], 422);
        }
        $fmt = strtolower((string) ($in['format'] ?? ''));
        $item = [
            'url' => $chk['url'], 'label' => (string) ($in['title'] ?? $chk['host']), 'kind' => 'file',
            'ext' => preg_match('/\A[a-z0-9]{1,5}\z/', $fmt) === 1 ? $fmt : null, 'bytes' => null,
        ];

        return [
            'url' => $chk['url'], 'host' => $chk['host'], 'title' => (string) ($in['title'] ?? $chk['host']), 'thumbnail' => $in['thumbnail'] ?? null,
            'duration_sec' => null, 'allowed' => true,
            'types' => ['file' => ['available' => true, 'kind' => 'direct', 'items' => [$item]]],
        ];
    }

    // ───────────────────────── التنفيذ (من الـ Job) ─────────────────────────

    public function run(int $jobId): void
    {
        // التشغيل المتزامن لكل مستخدم محكوم بـ max_active: لو وصل للحد (تحميل جماعي مثلًا) نأجّل الطلب ده ونرجّع نسأل بعد شوية.
        $pre = UIPullJob::whereKey($jobId)->first(['id', 'user_id', 'status']);
        if (!$pre || $pre->status !== 'queued') {
            return;
        }
        $maxActive = max(1, (int) config('uipull.max_active', 2));
        if (UIPullJob::where('user_id', $pre->user_id)->where('status', 'running')->count() >= $maxActive) {
            try {
                UIPullDownloadJob::dispatch($jobId)->delay(now()->addSeconds(20));

                return;
            } catch (\Throwable $e) {
                // التأجيل مش متاح (driver مبيدعمش delay): نكمّل ونشغّله دلوقتي أحسن من ما يفضل واقف.
            }
        }

        // ناخد الـ job بشكل ذري: لو اتلغى وهو في الطابور أو واحد تاني خده، مانعملش حاجة.
        $claimed = UIPullJob::whereKey($jobId)->where('status', 'queued')
            ->update(['status' => 'running', 'progress' => 1, 'started_at' => now()]);
        if ($claimed === 0) {
            return;
        }
        $job = UIPullJob::find($jobId);
        if (!$job) {
            return;
        }
        $uid = (int) $job->user_id;
        // الأدمن قفل UIPull (كله أو على المستخدم ده) بعد ما الطلب دخل الطابور: منكمّلش.
        if ($deny = UIPullAdminSettings::denial($uid)) {
            $this->failJob($job, $deny[0], 'denied_' . $deny[2]);

            return;
        }
        $this->push($job);

        $dir = rtrim((string) config('uipull.tmp_dir'), '/') . '/job-' . $job->id . '-' . bin2hex(random_bytes(4));
        $last = ['t' => 0.0, 'p' => 1];
        $progress = function (int $p, ?float $speed = null, ?int $eta = null) use ($job, &$last) {
            $now = microtime(true);
            if ($p <= $last['p'] || ($now - $last['t'] < 1.0 && $p < 92)) {
                return;
            }
            $last = ['t' => $now, 'p' => $p];
            UIPullJob::whereKey($job->id)->where('status', 'running')->update(['progress' => $p]);
            // السرعة والوقت المتبقي لحظيين بس (مش بيتخزّنوا في الـ DB): بيروحوا للمتصفح عبر الـ websocket.
            $this->push($job, ['status' => 'running', 'progress' => $p, 'speed' => $speed !== null ? (int) round($speed) : null, 'eta' => $eta]);
        };

        try {
            // منع المحتوى الإباحي (1/2): الرابط والعنوان قبل ما نبدأ تحميل (طلبات التحميل الجماعي مبتتحلّلش قبل كده).
            UIPullSafety::assertUrl((string) $job->url, $uid);
            UIPullSafety::assertText((string) $job->title, $uid);

            $res = $this->downloader->download($job, $dir, $progress);

            // اتلغى والتحميل بيخلص؟ نرمي الملف.
            if (UIPullJob::whereKey($job->id)->value('status') !== 'running') {
                return;
            }
            UIPullJob::whereKey($job->id)->where('status', 'running')->update(['progress' => 95]);
            $this->push($job, ['status' => 'running', 'progress' => 95]);

            // منع المحتوى الإباحي (2/2): الملف نفسه قبل ما يتحفظ في "جهازي" — اسم الملف + فحص الصورة / إطارات الفيديو بالفاحص.
            // لو اتحجب: الملف بيتمسح مع مجلد التحميل المؤقت (finally) ومبيتحفظش أبدًا، والمخالفة بتتسجّل وبتروح الحجر للمراجعة.
            UIPullSafety::assertText(pathinfo(basename((string) $res['path']), PATHINFO_FILENAME), $uid, 'uipull_filename');
            UIPullSafety::assertFile($uid, (string) $res['path'], $this->fileName($job, (string) $res['ext']));

            $node = $this->saveToDrive($job, $res);

            $done = UIPullJob::whereKey($job->id)->where('status', 'running')->update([
                'status'      => 'done',
                'progress'    => 100,
                'node_id'     => $node->id,
                'size_bytes'  => (int) ($node->size_bytes ?? $res['size']),
                'format'      => $res['ext'],
                'error'       => null,
                'error_code'  => null,
                'finished_at' => now(),
            ]);
            if ($done === 0) { // اتلغى أثناء الحفظ: نشيل الملف اللي اتحفظ
                $this->discardNode($uid, (int) $node->id);

                return;
            }

            $job->refresh();
            Realtime::toUsers([$uid], 'drive', ['node_id' => (int) $node->id, 'kind' => 'tree']);
            $this->push($job);
            $this->notify($job, true);
            $this->audit($uid, 'uipull.done', $job, ['kind' => $job->kind, 'host' => $job->host, 'size' => $job->size_bytes]);
        } catch (UIPullException $e) {
            if ($e->errorCode() === 'canceled') {
                $this->markCanceled($job);
            } else {
                $this->failJob($job, $e->getMessage(), $e->errorCode());
            }
        } catch (DriveException $e) {
            [$msg, $code] = $this->driveError($e);
            $this->failJob($job, $msg, $code);
        } catch (\Throwable $e) {
            Log::error('uipull job #' . $job->id . ' crashed: ' . $e->getMessage());
            $this->failJob($job, 'حدث خطأ غير متوقع أثناء التحميل. حاول مرة أخرى.', 'internal');
        } finally {
            $this->rmDir($dir);
        }
    }

    /** بيتنادى لو الـ worker اتقتل (timeout) أو الـ job عدّى المحاولات. */
    public function failedHard(int $jobId, string $reason = ''): void
    {
        $job = UIPullJob::find($jobId);
        if ($job && in_array($job->status, UIPullJob::ACTIVE, true)) {
            $this->failJob($job, 'توقف التحميل قبل اكتماله (أُعيد تشغيل الخادم أو انتهت المهلة). حاول مرة أخرى.', 'worker_stopped');
        }
    }

    /** @param array{path:string,ext:string,mime:string,size:int} $res */
    private function saveToDrive(UIPullJob $job, array $res): \App\Models\DriveNode
    {
        $uid = (int) $job->user_id;
        $folder = $this->drive->ensurePath($uid, null, (string) config('uipull.folder', 'UIPE Pull'));
        $upload = new UploadedFile($res['path'], $this->fileName($job, $res['ext']), $res['mime'], null, true);

        return $this->drive->upload($uid, (int) $folder->id, $upload);
    }

    private function fileName(UIPullJob $job, string $ext): string
    {
        $base = trim((string) preg_replace('/\s+/u', ' ', (string) ($job->title ?: $job->host ?: 'UIPull')));
        $base = DriveArchive::cleanName($base, 120) ?: 'UIPull';
        if ($job->kind === 'video' && $job->quality) {
            $base .= ' [' . (int) $job->quality . 'p]';
        } elseif ($job->kind === 'subtitle') {
            $lang = preg_replace('/[^A-Za-z0-9-]/', '', (string) $job->format) ?: 'sub';
            $base .= ' [' . $lang . ']';
        } elseif ($job->kind === 'image' && $job->format !== 'direct') {
            $base .= ' (thumbnail)';
        } elseif ($job->kind === 'file' && $ext !== '' && str_ends_with(strtolower($base), '.' . strtolower($ext))) {
            $base = substr($base, 0, -(strlen($ext) + 1)) ?: 'UIPull'; // الاسم أصلًا فيه الامتداد: منكرّروش
        }

        return $base . '.' . $ext;
    }

    /** @return array{0:string,1:string} */
    private function driveError(DriveException $e): array
    {
        $m = $e->getMessage();
        if (str_contains($m, 'Not enough storage')) {
            return ['مساحتك في جهازي غير كافية. أفرغ سلة المحذوفات أو احذف بعض الملفات ثم حاول مرة أخرى.', 'drive_full'];
        }
        if (str_contains($m, 'larger than the maximum')) {
            return ['حجم الملف أكبر من الحد المسموح في جهازي. اختر جودة أقل.', 'too_large'];
        }
        if ($e->getCode() === 403) {
            return ['الحفظ في جهازي معطّل لحسابك حاليًا.', 'drive_blocked'];
        }

        return ['تعذّر حفظ الملف في جهازي. حاول مرة أخرى.', 'save_failed'];
    }

    private function discardNode(int $uid, int $nodeId): void
    {
        try {
            $this->drive->trash($uid, [$nodeId]);
            $this->drive->purge($uid, [$nodeId]);
        } catch (\Throwable $e) {
            Log::debug('uipull discard failed: ' . $e->getMessage());
        }
    }

    // ───────────────────────── إلغاء / إعادة / حذف ─────────────────────────

    /** @throws UIPullException */
    public function cancel(int $uid, int $id): UIPullJob
    {
        $job = $this->find($uid, $id);
        if (!in_array($job->status, UIPullJob::ACTIVE, true)) {
            throw new UIPullException('اكتمل هذا التحميل بالفعل.', 'not_active', 409);
        }
        // الـ downloader بيسأل الـ DB كل ثانية ويقتل yt-dlp لما يلاقي canceled.
        UIPullJob::whereKey($job->id)->whereIn('status', UIPullJob::ACTIVE)->update(['status' => 'canceled', 'finished_at' => now()]);
        $job->refresh();
        $this->push($job);

        return $job;
    }

    /** @throws UIPullException|DriveException */
    public function retry(int $uid, int $id): UIPullJob
    {
        $old = $this->find($uid, $id);
        if (!in_array($old->status, ['failed', 'canceled'], true)) {
            throw new UIPullException('يمكنك إعادة المحاولة للتحميلات الفاشلة أو الملغاة فقط.', 'not_retryable', 409);
        }

        $new = $this->create($uid, [
            'url' => $old->url, 'kind' => $old->kind, 'quality' => $old->quality, 'format' => $old->format === 'direct' ? null : $old->format,
            'item' => $old->kind === 'file' ? $old->url : null, '_retry' => $old->kind === 'file', 'title' => $old->title, 'thumbnail' => $old->thumbnail,
        ]);

        // المحاولة الجديدة بتحل محل الصف الفاشل القديم، عشان مايفضلش "فشل" ظاهر جنب نسخة نجحت بنفس العنوان.
        try {
            $old->delete();
            Realtime::toUsers([$uid], 'uipull', ['job_id' => $id, 'status' => 'removed']);
        } catch (\Throwable) {
            // مش مهم: الصف القديم يفضل في السجل ويتمسح يدوي.
        }

        return $new;
    }

    /** يمسح صف من السجل (مش الملف نفسه في جهازي). @throws UIPullException */
    public function remove(int $uid, int $id): void
    {
        $job = $this->find($uid, $id);
        if (in_array($job->status, UIPullJob::ACTIVE, true)) {
            throw new UIPullException('ألغِ التحميل أولًا ثم احذفه من السجل.', 'still_active', 409);
        }
        $job->delete();
        Realtime::toUsers([$uid], 'uipull', ['job_id' => $id, 'status' => 'removed']);
    }

    public function clearFinished(int $uid): int
    {
        $n = UIPullJob::where('user_id', $uid)->whereNotIn('status', UIPullJob::ACTIVE)->delete();
        if ($n > 0) {
            Realtime::toUsers([$uid], 'uipull', ['status' => 'cleared']);
        }

        return (int) $n;
    }

    // ───────────────────────── قراءة ─────────────────────────

    /** @throws UIPullException */
    public function find(int $uid, int $id): UIPullJob
    {
        $job = UIPullJob::where('user_id', $uid)->whereKey($id)->first();
        if (!$job) {
            throw new UIPullException('هذا التحميل غير موجود.', 'not_found', 404);
        }

        return $job;
    }

    /** @return list<array<string,mixed>> */
    public function listFor(int $uid, int $limit = 50): array
    {
        return UIPullJob::where('user_id', $uid)->orderByDesc('id')->limit(max(1, min(200, $limit)))->get()
            ->map(fn (UIPullJob $j) => $this->present($j))->all();
    }

    /** @return array<string,mixed> */
    public function present(UIPullJob $j): array
    {
        return [
            'id'           => (int) $j->id,
            'url'          => $j->url,
            'host'         => $j->host,
            'title'        => $j->title,
            'thumbnail'    => $j->thumbnail,
            'kind'         => $j->kind,
            'quality'      => $j->quality,
            'format'       => $j->format,
            'status'       => $j->status,
            'progress'     => (int) $j->progress,
            'size_bytes'   => $j->size_bytes,
            'duration_sec' => $j->duration_sec,
            'node_id'      => $j->node_id,
            'error'        => $j->error,
            'error_code'   => $j->error_code,
            'active'       => in_array($j->status, UIPullJob::ACTIVE, true),
            'created_at'   => optional($j->created_at)->toIso8601String(),
            'started_at'   => optional($j->started_at)->toIso8601String(),
            'finished_at'  => optional($j->finished_at)->toIso8601String(),
        ];
    }

    // ───────────────────────── تنضيف دوري ─────────────────────────

    /** @return array{stuck:int,pruned:int,tmp:int} */
    public function sweep(): array
    {
        // running من وقت أطول من أقصى مدة تحميل + هامش = الـ worker اتقتل.
        $grace = (int) config('uipull.download_timeout', 700) + 300;
        $stuck = 0;
        foreach (UIPullJob::where('status', 'running')->where('started_at', '<', now()->subSeconds($grace))->limit(100)->get() as $j) {
            $this->failJob($j, 'توقف التحميل قبل اكتماله. حاول مرة أخرى.', 'worker_stopped');
            $stuck++;
        }
        // queued من مدة طويلة (UIPULL_QUEUE_STALL_MIN، افتراضي 4 ساعات لأن التحميل الجماعي بيستنى دوره): الطابور غالبًا مش شغّال.
        foreach (UIPullJob::where('status', 'queued')->where('created_at', '<', now()->subMinutes((int) config('uipull.queue_stall_min', 240)))->limit(100)->get() as $j) {
            $this->failJob($j, 'لم يُنفَّذ التحميل في الوقت المناسب (قائمة الانتظار لا تعمل). حاول مرة أخرى.', 'queue_stalled');
            $stuck++;
        }

        $pruned = (int) UIPullJob::whereNotIn('status', UIPullJob::ACTIVE)
            ->where('created_at', '<', now()->subDays((int) config('uipull.keep_jobs_days', 30)))->delete();

        $tmp = 0;
        $root = rtrim((string) config('uipull.tmp_dir'), '/');
        foreach (glob($root . '/job-*', GLOB_ONLYDIR) ?: [] as $d) {
            if (filemtime($d) < time() - 86400) {
                $this->rmDir($d);
                $tmp++;
            }
        }

        return ['stuck' => $stuck, 'pruned' => $pruned, 'tmp' => $tmp];
    }

    // ───────────────────────── مساعدات ─────────────────────────

    private function markCanceled(UIPullJob $job): void
    {
        UIPullJob::whereKey($job->id)->whereIn('status', UIPullJob::ACTIVE)->update(['status' => 'canceled', 'finished_at' => now()]);
        $job->refresh();
        $this->push($job);
    }

    private function failJob(UIPullJob $job, string $message, string $code, bool $notify = true): void
    {
        $n = UIPullJob::whereKey($job->id)->whereIn('status', UIPullJob::ACTIVE)->update([
            'status' => 'failed', 'error' => mb_substr($message, 0, 500), 'error_code' => mb_substr($code, 0, 40), 'finished_at' => now(),
        ]);
        if ($n === 0) { // اتلغى قبل ما يفشل
            return;
        }
        $job->refresh();
        $this->push($job);
        if ($notify) {
            $this->notify($job, false);
        }
        $this->audit((int) $job->user_id, 'uipull.failed', $job, ['code' => $code]);
    }

    /** @param array<string,mixed> $override */
    private function push(UIPullJob $job, array $override = []): void
    {
        Realtime::toUsers([(int) $job->user_id], 'uipull', array_merge([
            'job_id'     => (int) $job->id,
            'status'     => $job->status,
            'progress'   => (int) $job->progress,
            'title'      => $job->title,
            'node_id'    => $job->node_id,
            'size_bytes' => $job->size_bytes,
            'error'      => $job->error,
            'error_code' => $job->error_code,
        ], $override));
    }

    private function notify(UIPullJob $job, bool $ok): void
    {
        try {
            $title = mb_substr((string) ($job->title ?: $job->host), 0, 80);
            app(NotificationService::class)->notify(
                (int) $job->user_id,
                $ok ? 'uipull_done' : 'uipull_failed',
                $ok ? 'تم التحميل: ' . $title : 'فشل التحميل: ' . $title,
                $ok ? 'حُفظ الملف في جهازي › ' . config('uipull.folder', 'UIPE Pull') . '.' : (string) $job->error,
                '/uipull'
            );
        } catch (\Throwable $e) {
            Log::debug('uipull notify failed: ' . $e->getMessage());
        }
    }

    /** @param array<string,mixed> $new */
    private function audit(int $uid, string $action, UIPullJob $job, array $new = []): void
    {
        try {
            app(AuditLogService::class)->record($uid, $action, 'uipull_job', $job->id, null, $new);
        } catch (\Throwable $e) {
            // التسجيل مش لازم يبوّظ التحميل
        }
    }

    /** @param array<string,mixed> $new حدث مش مربوط بـ job (حصة خلصت...). */
    private function auditEvent(int $uid, string $action, array $new = []): void
    {
        try {
            app(AuditLogService::class)->record($uid, $action, 'uipull', null, null, $new);
        } catch (\Throwable $e) {
            // التسجيل مش لازم يبوّظ الطلب
        }
    }

    private function rmDir(string $dir): void
    {
        try {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        } catch (\Throwable $e) {
        }
    }
}
