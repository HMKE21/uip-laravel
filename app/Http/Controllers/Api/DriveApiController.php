<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DriveAdminSettings;
use App\Services\DriveContentSearchService;
use App\Services\DriveService;
use App\Services\WebProbeService;
use App\Services\WebSearchService;
use App\Models\DriveLibraryState;
use App\Support\DriveException;
use App\Support\LibraryStateSanitizer;
use Illuminate\Http\Request;

/**
 * "جهازي" (My PC) — نظام ملفات شخصي لكل طالب. كل روت بيشتغل على user_id صاحب التوكن بس (DriveService بيقيّد كل استعلام)،
 * فأي id بتاع حد تاني بيرجّع 404. الدور لازم يكون ضمن config('drive.roles') (افتراضي: كل الأدوار).
 *
 *   GET    /drive?parent_id=          محتوى مجلد (الجذر لو فاضي) + breadcrumb + الحصة
 *   GET    /drive/tree                كل المجلدات (الشجرة الجانبية)
 *   GET    /drive/search?q=
 *   GET    /drive/storage             مراقب التخزين: تصنيف + أكبر الملفات/المجلدات + السلة + النسخ القديمة + المكرر
 *   DELETE /drive/versions            مسح كل النسخ القديمة (سجل الإصدارات) لتحرير مساحة
 *   GET    /drive/resolve?ids=1,2,3   بيانات عناصر بالـ id (اختصارات سطح المكتب) + gone = اللي اتمسح نهائيًا
 *   GET    /drive/search-content?q=   بحث جوّه محتوى الملفات النصية (مطابقات + رقم السطر)
 *   GET    /drive/usage
 *   GET    /drive/templates           قوالب المشاريع
 *   POST   /drive/folders             {parent_id,name}  أو {parent_id,path:"a/b/c"} => mkdir -p
 *   POST   /drive/files               {parent_id,name,content}      ملف نصي جديد
 *   POST   /drive/projects            {parent_id,name,template}
 *   POST   /drive/upload              multipart: files[] (أو file) + parent_id + paths[] (مسار نسبي لرفع مجلد)
 *   GET    /drive/nodes/{id}/content  محتوى الملف (?download=1 للتنزيل)
 *   PUT    /drive/nodes/{id}/content  {content}  حفظ نص
 *   POST   /drive/nodes/{id}/replace  multipart file (+name) — حفظ من محررات الصور/PDF/ZIP
 *   GET    /drive/nodes/{id}/versions                       سجل إصدارات الملف (النسخ القديمة قبل كل حفظ)، الأحدث أول
 *   GET    /drive/nodes/{id}/versions/{vid}/content         محتوى نسخة قديمة (?download=1 للتنزيل)
 *   POST   /drive/nodes/{id}/versions/{vid}/restore         رجّع الملف لنسخة قديمة (الحالي بيتحفظ كنسخة)
 *   DELETE /drive/nodes/{id}/versions/{vid}                 امسح نسخة قديمة
 *   PATCH  /drive/nodes/{id}          {name}
 *   GET    /drive/nodes/{id}/archive  تنزيل ملف/مجلد كـ ZIP (?root=1 => محتوى المجلد في جذر الـ zip)
 *   POST   /drive/nodes/{id}/unzip    {parent_id?}
 *   POST   /drive/nodes/{id}/sync     multipart zip — مزامنة مجلد من محرر الـ ZIP
 *   POST   /drive/nodes/{id}/sandbox-token   توكن الـ sandbox (terminal / تشغيل مشروع) لمجلد
 *   POST   /drive/move | /drive/copy  {ids,target_id}
 *   POST   /drive/zip                 {ids,parent_id,name}
 *   POST   /drive/trash | /restore | /purge   {ids}
 *   GET    /drive/trash   |  DELETE /drive/trash (تفريغ)
 *   GET    /drive/config              إعدادات الواجهة: direct_upload + بيانات Google/Microsoft للنسخ الاحتياطي
 *   GET    /drive/manifest            كل الملفات/المجلدات (metadata) للنسخ الاحتياطي التزايدي
 *   GET    /drive/library-state       تفضيلات "مكتبتي" (مفضلة/تاجات/مخفي/مجلدات ذكية) — متزامنة بين الأجهزة
 *   PUT    /drive/library-state       {marks?, library?} بيستبدل القسم المبعوت بس (بعد التنضيف)
 *   POST   /drive/upload/init|complete          رفع مباشر لـ S3/R2 (رابط PUT موقّع ثم تأكيد)
 *   POST   /drive/nodes/{id}/replace/init|complete   حفظ مباشر فوق ملف موجود
 *   GET    /drive/nodes/{id}/download-url       رابط تنزيل موقّع مباشر
 */
class DriveApiController extends Controller
{
    public function __construct(private DriveService $drive)
    {
    }

    /**
     * فحص الدخول لـ"جهازي" (مفتاح الأدمن + الدور + حالة المستخدم: active/readonly/blocked). null = مسموح.
     * $write: الطلب بيغيّر حاجة — الحساب "قراءة فقط" بيتمنع. راجع DriveAdminSettings::denial.
     */
    private function deny(Request $request, bool $write = false)
    {
        $d = DriveAdminSettings::denial((int) $request->attributes->get('uip_user_id'), (string) $request->attributes->get('uip_role'), $write);
        return $d ? $this->apiError($d[0], ['code' => $d[2]], $d[1]) : null;
    }

    private function featureOff(string $feature, string $message)
    {
        return DriveAdminSettings::on($feature) ? null : $this->apiError($message, ['code' => 'feature_off'], 403);
    }

    /** يشغّل $fn($uid) ويحوّل DriveException لرد JSON بنفس الـ envelope. */
    private function guard(Request $request, callable $fn)
    {
        if ($d = $this->deny($request, !in_array($request->method(), ['GET', 'HEAD'], true))) {
            return $d;
        }
        try {
            return $fn((int) $request->attributes->get('uip_user_id'));
        } catch (DriveException $e) {
            $c = $e->getCode();
            return $this->apiError($e->getMessage(), null, $c >= 400 && $c < 600 ? $c : 422);
        }
    }

    private function pid(Request $r, string $key = 'parent_id'): ?int
    {
        $v = $r->input($key, $r->query($key));
        return ($v === null || $v === '' || $v === 'root' || (int) $v === 0) ? null : (int) $v;
    }

    private function ids(Request $r): array
    {
        $ids = $r->input('ids', []);
        return is_array($ids) ? $ids : [];
    }

    // -- browse -----------------------------------------------------------------------------------------

    public function index(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->listFolder($uid, $this->pid($request)), 'Folder retrieved successfully.'));
    }

    public function tree(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->tree($uid), 'Folder tree retrieved successfully.'));
    }

    public function storage(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->storageReport($uid), 'OK'));
    }

    public function clearVersions(Request $request)
    {
        return $this->guard($request, function ($uid) {
            $freed = $this->drive->clearAllVersions($uid);
            return $this->apiSuccess(['freed_bytes' => $freed, 'freed_human' => \App\Models\DriveNode::humanSize($freed)], 'Old versions deleted.');
        });
    }

    public function resolve(Request $request)
    {
        $ids = array_filter(explode(',', (string) $request->query('ids', '')), 'ctype_digit');
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->resolveNodes($uid, $ids), 'OK'));
    }

    public function searchContent(Request $request, DriveContentSearchService $content)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($content->search($uid, (string) $request->query('q', '')), 'Content search results.'));
    }

    public function search(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->search($uid, (string) $request->query('q', '')), 'Search results.'));
    }

    public function usage(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->usage($uid), 'Usage retrieved successfully.'));
    }

    public function disks(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->disks($uid), 'Disks retrieved successfully.'));
    }

    public function createDisk(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->createDisk($uid, (string) $request->input('name', ''))->toRowArray(), 'Disk created.', 201));
    }

    public function setDisk(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->setDisk($uid, (int) $id, filter_var($request->input('enabled', true), FILTER_VALIDATE_BOOLEAN))->toRowArray(), 'Updated.'));
    }

    public function templates(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(DriveService::templateKeys(), 'Templates retrieved successfully.'));
    }

    // -- create -----------------------------------------------------------------------------------------

    public function createFolder(Request $request)
    {
        if (is_string($request->input('path')) && $request->input('path') !== '') {
            return $this->guard($request, fn ($uid) => $this->apiSuccess(
                $this->drive->ensurePath($uid, $this->pid($request), (string) $request->input('path'))->toRowArray(), 'Folder created.', 201));
        }
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->createFolder($uid, $this->pid($request), (string) $request->input('name', ''))->toRowArray(), 'Folder created.', 201));
    }

    public function createFile(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->createTextFile($uid, $this->pid($request), (string) $request->input('name', ''), (string) $request->input('content', ''))->toRowArray(), 'File created.', 201));
    }

    public function createProject(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->createProject($uid, $this->pid($request), (string) $request->input('name', ''), (string) $request->input('template', 'blank'))->toRowArray(), 'Project created.', 201));
    }

    public function upload(Request $request)
    {
        return $this->guard($request, function ($uid) use ($request) {
            $files = $request->file('files', []);
            if ($request->hasFile('file')) {
                $files = array_merge(is_array($files) ? $files : [$files], [$request->file('file')]);
            }
            $files = is_array($files) ? array_values($files) : [$files];
            $paths = (array) $request->input('paths', []);
            if (!$files) {
                return $this->apiError('No file was uploaded.', null, 422);
            }
            $parent = $this->pid($request);
            $done = [];
            $failed = [];
            $firstStatus = 422;
            foreach ($files as $i => $f) {
                try {
                    $done[] = $this->drive->upload($uid, $parent, $f, isset($paths[$i]) ? (string) $paths[$i] : null)->toRowArray();
                } catch (DriveException $e) {
                    if (!$failed) {
                        $firstStatus = $e->getCode();
                    }
                    $failed[] = ['name' => $f->getClientOriginalName(), 'message' => $e->getMessage()];
                }
            }
            if (!$done) {
                return $this->apiError($failed[0]['message'], null, $firstStatus >= 400 && $firstStatus < 600 ? $firstStatus : 422);
            }
            return $this->apiSuccess(['items' => $done, 'failed' => $failed], 'Files uploaded.', 201);
        });
    }

    // -- content ----------------------------------------------------------------------------------------

    public function content(Request $request, $id)
    {
        if ($d = $this->deny($request)) {
            return $d;
        }
        try {
            [$node, $stream] = $this->drive->openStream((int) $request->attributes->get('uip_user_id'), (int) $id);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() >= 400 ? $e->getCode() : 404);
        }
        return $this->serveFile($request, $node, $stream);
    }

    // -- بث الفيديو / الصوت برابط موقّع (من غير هيدر Authorization: عنصر <video> مبيبعتوش) -----------------------

    private function streamSig(int $uid, string $role, int $id, int $exp, string $etag): string
    {
        return hash_hmac('sha256', 'drive-stream|' . $uid . '|' . $role . '|' . $id . '|' . $exp . '|' . $etag, (string) config('app.key'));
    }

    private function nodeEtag($node): string
    {
        return '"' . substr(sha1($node->id . '|' . ($node->sha1 ?: '') . '|' . (int) $node->size_bytes . '|' . (string) $node->updated_at), 0, 32) . '"';
    }

    /** GET /drive/nodes/{id}/stream-url — رابط بث قصير العمر (بيدعم Range) + etag النسخة، لتشغيل الفيديو فورًا من غير تحميله كله. */
    public function streamUrl(Request $request, $id)
    {
        if ($d = $this->deny($request)) {
            return $d;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');
        try {
            [$node, $stream] = $this->drive->openStream($uid, (int) $id);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() >= 400 ? $e->getCode() : 404);
        }
        if (is_resource($stream)) {
            fclose($stream);
        }
        $ttl = 6 * 3600;
        $exp = time() + $ttl;
        $etag = $this->nodeEtag($node);
        $sig = $this->streamSig($uid, $role, (int) $node->id, $exp, $etag);
        $url = rtrim($request->getSchemeAndHttpHost(), '/') . '/api/v1/drive/stream/' . (int) $node->id
            . '?' . http_build_query(['u' => $uid, 'r' => $role, 'exp' => $exp, 'sig' => $sig]);

        return $this->apiSuccess(['url' => $url, 'etag' => $etag, 'size_bytes' => (int) $node->size_bytes, 'expires_in' => $ttl], 'OK');
    }

    /** GET /drive/stream/{id}?u&r&exp&sig — عام (بدون توكن)، الحماية بالتوقيع HMAC + الانتهاء + ربطه بنسخة الملف. */
    public function streamSigned(Request $request, $id)
    {
        $uid = (int) $request->query('u');
        $role = (string) $request->query('r');
        $exp = (int) $request->query('exp');
        $sig = (string) $request->query('sig');
        if ($uid <= 0 || $exp < time() || $sig === '') {
            return $this->apiError('Link expired.', ['code' => 'drive_stream_expired'], 403);
        }
        if ($d = DriveAdminSettings::denial($uid, $role, false)) {
            return $this->apiError($d[0], ['code' => $d[2]], $d[1]);
        }
        try {
            [$node, $stream] = $this->drive->openStream($uid, (int) $id);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() >= 400 ? $e->getCode() : 404);
        }
        if (!hash_equals($this->streamSig($uid, $role, (int) $node->id, $exp, $this->nodeEtag($node)), $sig)) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            return $this->apiError('Invalid link.', ['code' => 'drive_stream_invalid'], 403);
        }
        return $this->serveFile($request, $node, $stream, true);
    }

    /** يرد بالملف (كامل أو Range) — مشترك بين content (بتوكن) و streamSigned (برابط موقّع). */
    private function serveFile(Request $request, $node, $stream, bool $signed = false)
    {
        // Re-validation instead of "no-store": the browser keeps its own copy and asks "still this version?" — a 304 costs no data.
        // The bytes only ever change through replace()/writeContent(), which update sha1 / size / updated_at.
        $etag = '"' . substr(sha1($node->id . '|' . ($node->sha1 ?: '') . '|' . (int) $node->size_bytes . '|' . (string) $node->updated_at), 0, 32) . '"';
        $match = trim((string) $request->header('If-None-Match'));
        if ($match !== '' && !$request->boolean('download') && in_array($etag, array_map('trim', explode(',', str_replace('W/', '', $match))), true)) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            return response('', 304, ['ETag' => $etag, 'Cache-Control' => 'private, no-cache']);
        }
        $download = $request->boolean('download');
        $name = (string) $node->name;
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', str_replace(['"', '\\'], '_', $name));
        $size = (int) $node->size_bytes;

        // HTTP Range (single "bytes=a-b" / "bytes=a-" / "bytes=-n"): lets the app read just the head of a huge CSV / log, and lets
        // <video> / <audio> seek, instead of pulling the whole file over the network every time.
        $status = 200;
        $start = 0;
        $length = $size;
        $range = trim((string) $request->header('Range'));
        if ($range !== '' && !$download && $size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                $start = max(0, $size - (int) $m[2]);
                $end = $size - 1;
            } else {
                $start = (int) $m[1];
                $end = $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;
            }
            if ($start > $end || $start >= $size) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                return response('', 416, ['Content-Range' => 'bytes */' . $size, 'Accept-Ranges' => 'bytes']);
            }
            $status = 206;
            $length = $end - $start + 1;
        }

        $headers = [
            'Content-Type'            => (!$download ? \App\Support\MediaMime::forPlayback($name, $node->mime_type) : null) ?: ($node->mime_type ?: 'application/octet-stream'),
            'Content-Length'          => (string) $length,
            'Accept-Ranges'           => 'bytes',
            'Content-Disposition'     => ($download ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            // ملف طالب = محتوى غير موثوق: مفيش sniffing ولا تنفيذ سكربتات لو اتفتح مباشرة في تبويب.
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src data:; media-src 'self'; style-src 'unsafe-inline'",
            'Cache-Control'           => $signed ? 'private, max-age=3600' : 'private, no-cache',
            'ETag'                    => $etag,
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes ' . $start . '-' . ($start + $length - 1) . '/' . $size;
        }

        return response()->stream(function () use ($stream, $start, $length) {
            if ($start > 0 && @fseek($stream, $start) !== 0) {
                // non-seekable stream (some cloud drivers): skip the unwanted bytes without keeping them
                $skip = $start;
                while ($skip > 0 && !feof($stream)) {
                    $got = fread($stream, min(1048576, $skip));
                    if ($got === false || $got === '') {
                        break;
                    }
                    $skip -= strlen($got);
                }
            }
            $left = $length;
            while ($left > 0 && !feof($stream)) {
                $chunk = fread($stream, min(1048576, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $left -= strlen($chunk);
                if (function_exists('flush')) {
                    @flush();
                }
                if (connection_aborted()) { // the app cancelled (closed the window / enough bytes read): stop reading the file
                    break;
                }
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, $status, $headers);
    }

    public function saveContent(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->writeContent($uid, (int) $id, (string) $request->input('content', ''))->toRowArray(), 'File saved.'));
    }

    public function replace(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($request, $id) {
            $file = $request->file('file');
            if (!$file) {
                return $this->apiError('No file was uploaded.', null, 422);
            }
            $name = $request->input('name');
            return $this->apiSuccess($this->drive->replaceFromUpload($uid, (int) $id, $file, is_string($name) ? $name : null)->toRowArray(), 'File saved.');
        });
    }


    // -- version history --------------------------------------------------------------------------------

    public function versions(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->versions($uid, (int) $id), 'OK'));
    }

    public function versionContent(Request $request, $id, $vid)
    {
        if ($d = $this->deny($request)) {
            return $d;
        }
        try {
            [$v, $stream] = $this->drive->openVersionStream((int) $request->attributes->get('uip_user_id'), (int) $id, (int) $vid);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() >= 400 ? $e->getCode() : 404);
        }
        $name = (string) $v->name;
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', str_replace(['"', '\\'], '_', $name));
        $headers = [
            'Content-Type'            => $v->mime_type ?: 'application/octet-stream',
            'Content-Length'          => (string) (int) $v->size_bytes,
            'Content-Disposition'     => ($request->boolean('download') ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src data:; media-src 'self'; style-src 'unsafe-inline'",
            'Cache-Control'           => 'private, max-age=3600', // a version never changes
        ];
        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, $headers);
    }

    public function restoreVersion(Request $request, $id, $vid)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->restoreVersion($uid, (int) $id, (int) $vid)->toRowArray(), 'Version restored.'));
    }

    public function deleteVersion(Request $request, $id, $vid)
    {
        return $this->guard($request, function ($uid) use ($id, $vid) {
            $this->drive->deleteVersion($uid, (int) $id, (int) $vid);
            return $this->apiSuccess(null, 'Version deleted.');
        });
    }

    // -- cloud: direct transfer + backup support --------------------------------------------------------

    public function config(Request $request)
    {
        return $this->guard($request, function () {
            $g = (array) preg_split('/\s*,\s*/', trim((string) config('services.google.client_ids')), -1, PREG_SPLIT_NO_EMPTY);
            $msId = (string) config('services.microsoft.client_id');
            return $this->apiSuccess([
                'direct_upload' => $this->drive->directEnabled(),
                'max_file_mb'   => (int) config('drive.max_file_mb'),
                'cloud'         => [
                    'google'    => ['enabled' => $g !== [], 'client_id' => $g[0] ?? null, 'server_flow' => app(\App\Services\GoogleDriveOAuthService::class)->isConfigured()],
                    'microsoft' => ['enabled' => $msId !== '', 'client_id' => $msId ?: null, 'authority' => (string) config('services.microsoft.authority')],
                ],
            ], 'OK');
        });
    }

    public function manifest(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(['items' => $this->drive->manifest($uid)], 'OK'));
    }

    /** @return array{marks:?array,library:?array,updated_at:?string} */
    private function libraryPayload(?DriveLibraryState $row): array
    {
        return [
            'marks'      => $row?->marks,
            'library'    => $row?->library,
            'updated_at' => optional($row?->updated_at)->toIso8601String(),
        ];
    }

    public function libraryState(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->libraryPayload(DriveLibraryState::where('user_id', $uid)->first()), 'OK'));
    }

    public function saveLibraryState(Request $request)
    {
        return $this->guard($request, function ($uid) use ($request) {
            $v = $request->validate(['marks' => 'sometimes|nullable|array', 'library' => 'sometimes|nullable|array']);
            $row = DriveLibraryState::firstOrNew(['user_id' => $uid]);
            if (array_key_exists('marks', $v)) {
                $row->marks = LibraryStateSanitizer::marks($v['marks']);
            }
            if (array_key_exists('library', $v)) {
                $row->library = LibraryStateSanitizer::library($v['library']);
            }
            $row->save();
            return $this->apiSuccess($this->libraryPayload($row), 'Saved.');
        });
    }

    public function uploadInit(Request $request)
    {
        return $this->guard($request, function ($uid) use ($request) {
            $v = $request->validate([
                'name' => 'required|string|max:255', 'size' => 'required|integer|min:0', 'mime' => 'nullable|string|max:150',
                'parent_id' => 'nullable|integer', 'path' => 'nullable|string|max:1000',
            ]);
            $r = $this->drive->initDirectUpload($uid, $this->pid($request), (string) $v['name'], (int) $v['size'], $v['mime'] ?? null, $v['path'] ?? null);
            return $this->apiSuccess($r, 'OK');
        });
    }

    public function uploadComplete(Request $request)
    {
        return $this->guard($request, function ($uid) use ($request) {
            $v = $request->validate(['token' => 'required|string|max:4000']);
            return $this->apiSuccess($this->drive->completeDirectUpload($uid, $v['token'])->toRowArray(), 'File uploaded.', 201);
        });
    }

    public function replaceInit(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($request, $id) {
            $v = $request->validate(['size' => 'required|integer|min:0', 'mime' => 'nullable|string|max:150']);
            return $this->apiSuccess($this->drive->initDirectReplace($uid, (int) $id, (int) $v['size'], $v['mime'] ?? null), 'OK');
        });
    }

    public function replaceComplete(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($request) {
            $v = $request->validate(['token' => 'required|string|max:4000', 'name' => 'nullable|string|max:255', 'sha1' => 'nullable|string|max:40']);
            return $this->apiSuccess($this->drive->completeDirectReplace($uid, $v['token'], $v['name'] ?? null, $v['sha1'] ?? null)->toRowArray(), 'File saved.');
        });
    }

    public function downloadUrl(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->directDownloadUrl($uid, (int) $id, $request->boolean('download')), 'OK'));
    }

    // -- organise ---------------------------------------------------------------------------------------

    public function rename(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->rename($uid, (int) $id, (string) $request->input('name', ''))->toRowArray(), 'Renamed.'));
    }

    public function move(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->move($uid, $this->ids($request), $this->pid($request, 'target_id')), 'Moved.'));
    }

    public function copy(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->copy($uid, $this->ids($request), $this->pid($request, 'target_id')), 'Copied.', 201));
    }

    // -- zip --------------------------------------------------------------------------------------------

    public function zip(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->drive->zipInto($uid, $this->ids($request), $this->pid($request), $request->input('name'))->toRowArray(), 'Archive created.', 201));
    }

    public function unzip(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->unzip($uid, (int) $id, $this->pid($request))->toRowArray(), 'Archive extracted.', 201));
    }

    public function archive(Request $request, $id)
    {
        if ($d = $this->deny($request) ?? $this->featureOff('archive', 'Downloading folders as ZIP is turned off by the administrator.')) {
            return $d;
        }
        try {
            [$tmp, $name] = $this->drive->buildZip((int) $request->attributes->get('uip_user_id'), [(int) $id], $request->boolean('root'));
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() >= 400 ? $e->getCode() : 422);
        }
        return \App\Support\SafeFile::download((string) $tmp, (string) $name, [
            'Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], true);
    }

    /** كل ملفات "جهازي" في ZIP واحد (نسخة احتياطية قبل إعادة التهيئة). لو أكبر من الحد بيرجّع 413 برسالة واضحة. */
    public function archiveAll(Request $request)
    {
        if ($d = $this->deny($request) ?? $this->featureOff('archive', 'Downloading folders as ZIP is turned off by the administrator.')) {
            return $d;
        }
        $uid = (int) $request->attributes->get('uip_user_id');
        try {
            $ids = \App\Models\DriveNode::query()->where('user_id', $uid)->whereNull('deleted_at')->whereNull('parent_id')->pluck('id')->map(fn ($i) => (int) $i)->all();
            if (!$ids) {
                return $this->apiError('There are no files to download.', null, 404);
            }
            [$tmp] = $this->drive->buildZip($uid, $ids);
        } catch (DriveException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() >= 400 ? $e->getCode() : 422);
        }
        return \App\Support\SafeFile::download((string) $tmp, 'UIPE-PC-backup.zip', [
            'Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], true);
    }

    public function sync(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($request, $id) {
            $file = $request->file('file');
            if (!$file) {
                return $this->apiError('No file was uploaded.', null, 422);
            }
            // folders the sandbox never sends back (node_modules, vendor…): when they are missing from the ZIP they are KEPT, not moved to the bin
            $preserve = array_values(array_filter((array) $request->input('preserve', []), fn ($n) => is_string($n) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $n)));
            return $this->apiSuccess($this->drive->syncFolderFromZip($uid, (int) $id, $file, array_slice($preserve, 0, 30)), 'Folder updated.');
        });
    }

    // -- sandbox ----------------------------------------------------------------------------------------

    /**
     * نفس منطق SandboxApiController::token بس للمجلد: الصلاحية = إنه مجلد عند صاحب التوكن (find بيقيّد بالـ user_id).
     * الـ pid في التوكن "drive-{id}" — الـ runner بيستخدمه كمفتاح جلسة بس.
     */
    public function sandboxToken(Request $request, $id)
    {
        if ($d = $this->featureOff('terminal', 'The terminal is turned off by the administrator.')) {
            return $d;
        }
        return $this->guard($request, function ($uid) use ($id) {
            // a folder (code editor) OR a ZIP file opened in the viewer: ownership is what matters; the id only keys the session
            $node = $this->drive->find($uid, (int) $id);
            $t = \App\Support\SandboxTokenSigner::issue($uid, 'drive-' . (int) $node->id, 'project');
            if ($t === null) {
                return $this->apiError('The sandbox is not configured on this server.', null, 503);
            }
            return $this->apiSuccess($t, 'Sandbox token issued.');
        });
    }

    /** POST /drive/terminal-token — token for the desktop Terminal app (one shell per user, not tied to a folder). */
    public function terminalToken(Request $request)
    {
        if ($d = $this->featureOff('terminal', 'The terminal is turned off by the administrator.')) {
            return $d;
        }
        return $this->guard($request, function ($uid) {
            $t = \App\Support\SandboxTokenSigner::issue($uid, 'terminal', 'terminal');
            if ($t === null) {
                return $this->apiError('The sandbox is not configured on this server.', null, 503);
            }
            return $this->apiSuccess($t, 'Sandbox token issued.');
        });
    }

    /** POST /drive/vscode-token — token for the desktop VS Code app (one VS Code per user). */
    public function vscodeToken(Request $request)
    {
        return $this->appToken($request, 'vscode', 'VS Code is turned off by the administrator.');
    }

    /** POST /drive/browser-token — token for the desktop cloud browser (one per user). */
    public function browserToken(Request $request)
    {
        return $this->appToken($request, 'browser', 'The browser is turned off by the administrator.');
    }

    private function appToken(Request $request, string $app, string $offMessage)
    {
        if ($d = $this->featureOff($app, $offMessage)) {
            return $d;
        }
        return $this->guard($request, function ($uid) use ($app) {
            // the gateway lets terminal / vscode / browser run side by side, keyed by this pid
            $t = \App\Support\SandboxTokenSigner::issue($uid, $app, $app);
            if ($t === null) {
                return $this->apiError('The sandbox is not configured on this server.', null, 503);
            }
            return $this->apiSuccess($t, 'Sandbox token issued.');
        });
    }

    /** GET /drive/web-search?q=&lang= — results for the desktop Browser app's own search page. */
    public function webSearch(Request $request, WebSearchService $search)
    {
        if ($d = $this->featureOff('browser', 'The browser is turned off by the administrator.')) {
            return $d;
        }
        return $this->guard($request, function () use ($request, $search) {
            $q = trim((string) $request->query('q', ''));
            if ($q === '' || mb_strlen($q) > 200) {
                return $this->apiError('Type something to search for.', null, 422);
            }
            if (!WebSearchService::configured()) {
                return $this->apiSuccess(['configured' => false, 'results' => []], 'Web search is not set up.');
            }
            try {
                return $this->apiSuccess(['configured' => true, 'results' => $search->search($q, (string) $request->query('lang', 'en'), 10, null, (int) $request->query('page', 1))], 'Search results.');
            } catch (\Throwable $e) { // provider down / quota used up: say so (the app offers the cloud browser instead); nothing is cached
                \Illuminate\Support\Facades\Log::warning('web_search_failed', ['error' => $e->getMessage()]);
                return $this->apiSuccess(['configured' => true, 'failed' => true, 'results' => []], 'Web search is unavailable right now.');
            }
        });
    }

    /** GET /drive/web-probe?url= — can this page be shown in an iframe? (else the app opens it in the cloud browser) */
    public function webProbe(Request $request, WebProbeService $probe)
    {
        if ($d = $this->featureOff('browser', 'The browser is turned off by the administrator.')) {
            return $d;
        }
        return $this->guard($request, fn () => $this->apiSuccess($probe->probe((string) $request->query('url', '')), 'Probed.'));
    }

    // -- recycle bin ------------------------------------------------------------------------------------

    public function trash(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(['trashed' => $this->drive->trash($uid, $this->ids($request))], 'Moved to the recycle bin.'));
    }

    public function trashList(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->trashList($uid), 'Recycle bin retrieved successfully.'));
    }

    public function restore(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->drive->restore($uid, $this->ids($request)), 'Restored.'));
    }

    public function purge(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(['purged' => $this->drive->purge($uid, $this->ids($request))], 'Deleted permanently.'));
    }

    public function emptyTrash(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(['purged' => $this->drive->emptyTrash($uid)], 'Recycle bin emptied.'));
    }
}
