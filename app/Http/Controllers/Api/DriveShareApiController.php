<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DriveShareService;
use App\Support\DriveException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * مشاركة ملفات "جهازي" برابط. راجع DriveShareService.
 *
 * صاحب الملف (uip.auth + نفس أدوار "جهازي"):
 *   GET    /drive/shares                  كل روابطي الحيّة
 *   GET    /drive/nodes/{id}/shares       روابط عنصر
 *   POST   /drive/nodes/{id}/shares       {expiry: 1d|7d|30d|never أو مدة مخصصة <رقم><m|h|d> زي 5m / 2h / 3d (من دقيقة لـ 365 يوم), can_download,
 *                                          require_visitor_info (اسم+إيميل+موبايل قبل الفتح), password (اختياري)}
 *                                          single_person (أول متصفح يفتحه بس), one_time + access (مرة واحدة + مدة الإتاحة بعد أول فتح: 10m / 2h / 1d)
 *   POST   /drive/shares/bundle           رابط واحد لأكتر من ملف/مجلد: {node_ids: [..], title?} + نفس خيارات الإنشاء فوق (expiry, can_download, require_visitor_info, password, single_person, one_time, access)
 *   PATCH  /drive/shares/{id}             {expiry?, can_download?, require_visitor_info?, password?, remove_password?, single_person?, one_time?, access?}
 *   POST   /drive/shares/{id}/reset-claim يفضّي ربط المتصفح (أول واحد يفتحه بعد كده هو اللي بيتربط)
 *   DELETE /drive/shares/{id}             إلغاء الرابط (نهائي)
 *   GET    /drive/shares/manage           كل روابطي (شغّالة/موقوفة/منتهية/ملغية) + عدّاد الزوار — لصفحة "روابطي المشاركة"
 *   GET    /drive/shares/{id}/activity    مين فتح الرابط: ملخص + الزوار + آخر الأحداث
 *   DELETE /drive/shares/{id}/activity    مسح سجل الزيارات (الرابط يفضل شغال)
 *   POST   /drive/shares/{id}/pause       إيقاف مؤقت
 *   POST   /drive/shares/{id}/resume      استئناف
 *   DELETE /drive/shares/{id}/forever     حذف الرابط وسجله نهائيًا
 *   POST   /drive/shares/bulk             {action: pause|resume|delete, ids?: [..], all?: true} إجراء جماعي
 *
 * أي حد معاه الرابط (من غير تسجيل دخول) — /public/drive-share/{token}:
 *   POST   /enter                        البوابة: {name,email,phone,password} -> {session}. الجلسة بتتبعت بعد كده في هيدر X-Share-Session.
 *   GET    /                              بيانات + محتوى المجلد (?node= لمجلد فرعي) — 423 لو الرابط عليه بوابة والجلسة ناقصة
 *   GET    /file                          ملف (?node=, ?download=1 لو التنزيل مسموح)
 *   GET    /zip                           ZIP (?node=) لو التنزيل مسموح
 */
class DriveShareApiController extends Controller
{
    public function __construct(private DriveShareService $shares)
    {
    }

    // -- owner ------------------------------------------------------------------------------------------

    private function guard(Request $request, callable $fn)
    {
        $d = \App\Services\DriveAdminSettings::denial((int) $request->attributes->get('uip_user_id'), (string) $request->attributes->get('uip_role'), !in_array($request->method(), ['GET', 'HEAD'], true));
        if ($d) {
            return $this->apiError($d[0], ['code' => $d[2]], $d[1]);
        }
        try {
            return $fn((int) $request->attributes->get('uip_user_id'));
        } catch (DriveException $e) {
            $c = $e->getCode();
            return $this->apiError($e->getMessage(), null, $c >= 400 && $c < 600 ? $c : 422);
        }
    }

    public function index(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(['items' => $this->shares->listMine($uid)], 'OK'));
    }

    public function forNode(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(['items' => $this->shares->forNode($uid, (int) $id)], 'OK'));
    }

    public function create(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(
            $this->shares->create(
                $uid, (int) $id,
                $request->input('expiry') !== null ? (string) $request->input('expiry') : null,
                $request->boolean('can_download', true),
                $request->boolean('require_visitor_info', false),
                $request->filled('password') ? (string) $request->input('password') : null,
                $request->boolean('single_person', false),
                $request->boolean('one_time', false),
                $request->filled('access') ? (string) $request->input('access') : null,
            )->toRowArray(),
            'Share link created.', 201));
    }

    /** POST /drive/shares/bundle {node_ids: int[], title?: string, ...نفس خيارات create} */
    public function createBundle(Request $request)
    {
        return $this->guard($request, function ($uid) use ($request) {
            $share = $this->shares->createBundle(
                $uid,
                (array) $request->input('node_ids', []),
                $request->filled('title') ? (string) $request->input('title') : null,
                $request->input('expiry') !== null ? (string) $request->input('expiry') : null,
                $request->boolean('can_download', true),
                $request->boolean('require_visitor_info', false),
                $request->filled('password') ? (string) $request->input('password') : null,
                $request->boolean('single_person', false),
                $request->boolean('one_time', false),
                $request->filled('access') ? (string) $request->input('access') : null,
            );
            return $this->apiSuccess($share->toRowArray(), 'Share link created.', 201);
        });
    }

    public function update(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($request, $id) {
            $in = [];
            if ($request->has('can_download')) {
                $in['can_download'] = $request->boolean('can_download');
            }
            if ($request->has('expiry')) {
                $in['expiry'] = $request->input('expiry');
            }
            if ($request->has('require_visitor_info')) {
                $in['require_visitor_info'] = $request->boolean('require_visitor_info');
            }
            foreach (['single_person', 'one_time'] as $k) {
                if ($request->has($k)) {
                    $in[$k] = $request->boolean($k);
                }
            }
            if ($request->has('access')) {
                $in['access'] = $request->input('access');
            }
            if ($request->boolean('remove_password')) {
                $in['remove_password'] = true;
            } elseif ($request->filled('password')) {
                $in['password'] = (string) $request->input('password');
            }
            return $this->apiSuccess($this->shares->update($uid, (int) $id, $in)->toRowArray(), 'Share link updated.');
        });
    }

    public function resetClaim(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->shares->resetClaim($uid, (int) $id)->toRowArray(), 'Link reset.'));
    }

    public function revoke(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($id) {
            $this->shares->revoke($uid, (int) $id);
            return $this->apiSuccess(null, 'Share link turned off.');
        });
    }

    public function manage(Request $request)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess(['items' => $this->shares->manage($uid)], 'OK'));
    }

    public function activity(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->shares->activity($uid, (int) $id), 'OK'));
    }

    public function clearActivity(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($id) {
            $this->shares->clearActivity($uid, (int) $id);
            return $this->apiSuccess(null, 'Activity cleared.');
        });
    }

    public function pause(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->shares->pause($uid, (int) $id, true)->toRowArray(), 'Share link paused.'));
    }

    public function resume(Request $request, $id)
    {
        return $this->guard($request, fn ($uid) => $this->apiSuccess($this->shares->pause($uid, (int) $id, false)->toRowArray(), 'Share link resumed.'));
    }

    /** POST /drive/shares/bulk {action: pause|resume|delete, ids?: int[], all?: bool} */
    public function bulk(Request $request)
    {
        return $this->guard($request, function ($uid) use ($request) {
            $res = $this->shares->bulk(
                $uid,
                (string) $request->input('action', ''),
                (array) $request->input('ids', []),
                $request->boolean('all', false),
            );
            return $this->apiSuccess($res, 'OK');
        });
    }

    public function forever(Request $request, $id)
    {
        return $this->guard($request, function ($uid) use ($id) {
            $this->shares->forever($uid, (int) $id);
            return $this->apiSuccess(null, 'Share link deleted.');
        });
    }

    // -- public -----------------------------------------------------------------------------------------

    /** سياق الزائر: IP / User-Agent / حساب UIP (لو مسجّل دخول وuip.auth.optional اشتغلت) / session token البوابة. */
    private function ctx(Request $r, ?array $tk = null): array
    {
        $uid = $r->attributes->get('uip_user_id');
        return [
            'ip'      => $r->ip(),
            'ua'      => (string) $r->userAgent(),
            'user_id' => $uid ? (int) $uid : null,
            // a media ticket (see ticket()) carries the visitor's session inside an encrypted blob — never in clear text in a URL
            'session' => $tk ? (string) $tk['s'] : (string) $r->header('X-Share-Session', ''),
            'client'  => $tk ? (string) $tk['c'] : (string) $r->header('X-Share-Client', ''),
            'confirm' => $r->header('X-Share-Confirm') === '1',
        ];
    }

    public function enter(Request $request, string $token)
    {
        try {
            $res = $this->shares->enter($token, [
                'name'     => $request->input('name'),
                'email'    => $request->input('email'),
                'phone'    => $request->input('phone'),
                'password' => $request->input('password'),
            ], $this->ctx($request));
            return $this->apiSuccess($res, 'OK')->header('Cache-Control', 'no-store');
        } catch (DriveException $e) {
            return $this->publicError($e);
        }
    }

    private function nodeParam(Request $r): ?int
    {
        $v = $r->query('node');
        return ($v === null || $v === '' || !ctype_digit((string) $v) || (int) $v === 0) ? null : (int) $v;
    }

    private function publicError(DriveException $e)
    {
        $c = $e->getCode();
        return $this->apiError($e->getMessage(), $e->errors(), $c >= 400 && $c < 600 ? $c : 422)->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $token)
    {
        try {
            return $this->apiSuccess($this->shares->view($token, $this->nodeParam($request), $this->ctx($request)), 'OK')->header('Cache-Control', 'no-store');
        } catch (DriveException $e) {
            return $this->publicError($e);
        }
    }

    /** Coarse network + browser fingerprint a media ticket is bound to (IPv4 /24, IPv6 /48; a roaming phone stays valid, a stolen link on another network does not). */
    private function bind(Request $r): string
    {
        $ip = (string) $r->ip();
        $net = str_contains($ip, ':')
            ? implode(':', array_slice(explode(':', $ip), 0, 3))
            : implode('.', array_slice(explode('.', $ip), 0, 3));
        return hash_hmac('sha256', $net . '|' . (string) $r->userAgent(), (string) config('app.key'));
    }

    /**
     * POST /ticket {node} — trades the gate session (sent in headers, as everywhere else) for an opaque media ticket that a
     * <video> / <audio> element can use in its URL (those cannot send headers). The ticket is AES-256 encrypted + authenticated
     * (Laravel Crypt), bound to this link + file + network + browser, expires in 60 minutes and only works for inline playback
     * (never for download). Every request that uses it still goes through the full gate / revocation / claim checks.
     */
    public function ticket(Request $request, string $token)
    {
        $node = $request->input('node');
        $node = ($node === null || $node === '' || !ctype_digit((string) $node) || (int) $node === 0) ? null : (int) $node;
        $ctx = $this->ctx($request);
        $blob = Crypt::encryptString(json_encode([
            't' => $token, 'n' => $node, 's' => $ctx['session'], 'c' => $ctx['client'],
            'e' => time() + 3600, 'b' => $this->bind($request), 'k' => 'share-media-v1',
        ]));
        return $this->apiSuccess(['ticket' => $blob, 'expires_in' => 3600], 'OK')->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /** Decrypts and checks a media ticket for this link / network / browser; null = refuse. */
    private function readTicket(Request $r, string $token, string $raw): ?array
    {
        try {
            $d = json_decode(Crypt::decryptString($raw), true);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($d) || ($d['k'] ?? '') !== 'share-media-v1' || !hash_equals((string) ($d['t'] ?? ''), $token)) {
            return null;
        }
        if ((int) ($d['e'] ?? 0) < time() || !hash_equals((string) ($d['b'] ?? ''), $this->bind($r))) {
            return null;
        }
        $d['n'] = isset($d['n']) ? (int) $d['n'] : null;
        return $d;
    }

    public function file(Request $request, string $token)
    {
        $download = $request->boolean('download');
        $tk = null;
        $nodeId = $this->nodeParam($request);
        $raw = (string) $request->query('t', '');
        if ($raw !== '') {
            $tk = $this->readTicket($request, $token, $raw);
            if (!$tk || $download) {
                return $this->apiError('This media link has expired.', [], 403)->header('Cache-Control', 'no-store');
            }
            $nodeId = $tk['n'] ?: null; // the file is the one the ticket was issued for, whatever ?node= says
        }
        try {
            [$node, $stream] = $this->shares->openFile($token, $nodeId, $download, $this->ctx($request, $tk));
        } catch (DriveException $e) {
            return $this->publicError($e);
        }
        $name = (string) $node->name;
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', str_replace(['"', '\\'], '_', $name));
        $headers = [
            'Content-Type'            => $node->mime_type ?: 'application/octet-stream',
            'Content-Length'          => (string) (int) $node->size_bytes,
            'Content-Disposition'     => ($download ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            // ملف طالب = محتوى غير موثوق (نفس حماية DriveApiController::content).
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src data:; media-src 'self'; style-src 'unsafe-inline'",
            'Cache-Control'           => 'private, no-store',
            'Referrer-Policy'         => 'no-referrer',
        ];
        $size = (int) $node->size_bytes;
        $headers['Accept-Ranges'] = 'bytes';
        // HTTP Range: lets <video> / <audio> start playing at once and seek without downloading the whole file first
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = (string) $request->header('Range', '');
        if (!$download && $size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {                       // suffix: the last N bytes
                $start = max(0, $size - (int) $m[2]);
            } else {
                $start = (int) $m[1];
                $end = $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;
            }
            if ($start > $end || $start >= $size) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                return response('', 416, ['Content-Range' => 'bytes */' . $size]);
            }
            $status = 206;
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
            $headers['Content-Length'] = (string) ($end - $start + 1);
        }
        return response()->stream(function () use ($stream, $start, $end, $status) {
            if ($status === 206) {
                $seekable = (bool) (stream_get_meta_data($stream)['seekable'] ?? false);
                if ($start > 0) {
                    if ($seekable) {
                        fseek($stream, $start);
                    } else {
                        $skip = $start;                // non-seekable disk: read and drop up to the start
                        while ($skip > 0 && !feof($stream)) {
                            $chunk = fread($stream, min(1048576, $skip));
                            if ($chunk === false || $chunk === '') {
                                break;
                            }
                            $skip -= strlen($chunk);
                        }
                    }
                }
                $left = $end - $start + 1;
                while ($left > 0 && !feof($stream) && !connection_aborted()) {
                    $chunk = fread($stream, min(262144, $left));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $left -= strlen($chunk);
                    if (function_exists('flush')) {
                        flush();
                    }
                }
            } else {
                fpassthru($stream);
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, $status, $headers);
    }

    public function zip(Request $request, string $token)
    {
        try {
            [$tmp, $name] = $this->shares->zipFor($token, $this->nodeParam($request), $this->ctx($request));
        } catch (DriveException $e) {
            return $this->publicError($e);
        }
        return \App\Support\SafeFile::download((string) $tmp, (string) $name, [
            'Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], true);
    }
}
