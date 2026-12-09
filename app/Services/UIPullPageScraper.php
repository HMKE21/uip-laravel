<?php

namespace App\Services;

use App\Support\SafeUrl;
use App\Support\UIPullUrl;
use Illuminate\Support\Facades\Http;

/**
 * UIPull — المحلّل الاحتياطي ("أي حاجة"): لما yt-dlp مبيعرفش الرابط، بنفتحه بأنفسنا ونشوف هو إيه:
 *
 *   - ملف مباشر (PDF / ZIP / Word / صورة / mp4 / mp3 ...)  => نرجّعه كعنصر واحد قابل للتحميل.
 *   - صفحة HTML => نطلّع منها الميديا الموجودة (og:video / og:image / <video> / <audio> / <img> / روابط ملفات / JSON-LD
 *     وبعض مفاتيح الـ JSON اللي المواقع بتحطها في الصفحة) ونرجّعها كقايمة يختار منها الطالب.
 *
 * الأمان (نفس قواعد UIPullUrl/SafeUrl): كل hop (redirect) بيتفحص، والـ IP اللي اتفحص بيتثبّت في cURL (CURLOPT_RESOLVE)،
 * ومبنقرأ من الصفحة أكتر من 1.5 ميجا، ومبنحمّلش جسم الملفات هنا (بنقرا الـ headers بس).
 */
final class UIPullPageScraper
{
    private const HTML_MAX = 1572864; // 1.5MB
    private const MAX_HOPS = 5;
    private const MAX_ITEMS = 24;

    public const UA_BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
    /** user-agent بتاع معاينة الروابط (link preview): مواقع كتير بتدّي الـ og tags للمحتوى العام للـ crawler ده حتى لو الصفحة محتاجة دخول للبشر. */
    public const UA_PREVIEW = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)';

    public const IMG_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif', 'tif', 'tiff', 'heic'];
    public const VID_EXT = ['mp4', 'webm', 'mov', 'm4v', 'mkv', 'avi', 'flv', '3gp', 'wmv', 'ogv'];
    public const AUD_EXT = ['mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wav', 'flac', 'wma', 'amr'];
    public const DOC_EXT = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'epub', 'mobi',
        'zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'json', 'xml', 'psd', 'ai',
    ];
    /** امتدادات مش بنحفظها أبدًا (تنفيذية / سكريبتات / صفحات): حماية للطلبة وللمنصة. */
    public const BLOCKED_EXT = [
        'php', 'phtml', 'phar', 'html', 'htm', 'xhtml', 'shtml', 'svg', 'js', 'mjs', 'exe', 'msi', 'bat', 'cmd', 'com', 'scr',
        'sh', 'dll', 'jar', 'vbs', 'ps1', 'apk', 'app', 'deb', 'rpm', 'dmg', 'iso',
    ];

    private const MIME_EXT = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/bmp' => 'bmp',
        'image/avif' => 'avif', 'image/tiff' => 'tif', 'image/heic' => 'heic',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/x-matroska' => 'mkv', 'video/ogg' => 'ogv',
        'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav',
        'audio/x-wav' => 'wav', 'audio/flac' => 'flac', 'audio/webm' => 'webm',
        'application/pdf' => 'pdf', 'application/zip' => 'zip', 'application/x-zip-compressed' => 'zip',
        'application/vnd.rar' => 'rar', 'application/x-rar-compressed' => 'rar', 'application/x-7z-compressed' => '7z',
        'application/gzip' => 'gz', 'application/json' => 'json', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/epub+zip' => 'epub',
    ];

    public static function extFromMime(string $mime): ?string
    {
        return self::MIME_EXT[strtolower(trim(explode(';', $mime)[0]))] ?? null;
    }

    /** 'image' | 'video' | 'audio' | 'file' من الامتداد. */
    public static function kindOfExt(string $ext): string
    {
        $ext = strtolower($ext);

        return in_array($ext, self::IMG_EXT, true) ? 'image'
            : (in_array($ext, self::VID_EXT, true) ? 'video'
            : (in_array($ext, self::AUD_EXT, true) ? 'audio' : 'file'));
    }

    // ───────────────────────── فتح الرابط ─────────────────────────

    /**
     * يفتح الرابط (headers + أول 1.5 ميجا لو HTML) من غير ما يحمّل الملفات الكبيرة.
     *
     * @return array{type:'file'|'html',url:string,host:string,content_type:string,bytes:?int,filename:?string,html:?string}|null
     */
    public function fetch(string $url, string $ua = self::UA_BROWSER): ?array
    {
        try {
            for ($hop = 0; $hop <= self::MAX_HOPS; $hop++) {
                $chk = UIPullUrl::check($url);
                if (!$chk['ok']) {
                    return null;
                }
                $p = parse_url($chk['url']);
                $port = (int) ($p['port'] ?? (($p['scheme'] ?? 'https') === 'http' ? 80 : 443));
                $ips = SafeUrl::resolve($chk['host']);
                $opts = ['allow_redirects' => false, 'connect_timeout' => 8, 'http_errors' => false, 'stream' => true];
                if ($ips !== [] && defined('CURLOPT_RESOLVE')) {
                    $ip = $ips[0];
                    $opts['curl'] = [CURLOPT_RESOLVE => [$chk['host'] . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]];
                }
                $res = Http::timeout(25)->withOptions($opts)->withHeaders([
                    'User-Agent'      => $ua,
                    'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'en-US,en;q=0.9,ar;q=0.8',
                ])->get($chk['url']);

                $status = $res->status();
                if (in_array($status, [301, 302, 303, 307, 308], true)) {
                    $loc = (string) $res->header('Location');
                    $res->toPsrResponse()->getBody()->close();
                    if ($loc === '') {
                        return null;
                    }
                    $url = self::absolutize($loc, $chk['url']);
                    if ($url === null) {
                        return null;
                    }
                    continue;
                }
                if ($status < 200 || $status >= 300) {
                    $res->toPsrResponse()->getBody()->close();

                    return null;
                }

                $ct = strtolower(trim(explode(';', (string) $res->header('Content-Type'))[0]));
                $len = $res->header('Content-Length');
                $bytes = is_numeric($len) ? (int) $len : null;
                $filename = self::dispositionName((string) $res->header('Content-Disposition'));
                $isHtml = in_array($ct, ['text/html', 'application/xhtml+xml'], true) && $filename === null;

                if (!$isHtml) {
                    $res->toPsrResponse()->getBody()->close();

                    return ['type' => 'file', 'url' => $chk['url'], 'host' => $chk['host'], 'content_type' => $ct, 'bytes' => $bytes, 'filename' => $filename, 'html' => null];
                }

                $body = $res->toPsrResponse()->getBody();
                $html = '';
                while (!$body->eof() && strlen($html) < self::HTML_MAX) {
                    $chunk = $body->read(65536);
                    if ($chunk === '') {
                        break;
                    }
                    $html .= $chunk;
                }
                $body->close();

                return ['type' => 'html', 'url' => $chk['url'], 'host' => $chk['host'], 'content_type' => $ct, 'bytes' => null, 'filename' => null, 'html' => $html];
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    // ───────────────────────── استخراج الميديا من HTML ─────────────────────────

    /**
     * @return array{title:string,thumbnail:?string,items:list<array{url:string,label:string,kind:string,ext:?string,bytes:?int}>}
     */
    public function extract(string $html, string $pageUrl): array
    {
        $html = $this->toUtf8($html);
        $items = [];
        $seen = [];
        $title = '';
        $thumb = null;

        $add = function (?string $raw, string $kind, ?string $label = null, ?string $ext = null) use (&$items, &$seen, $pageUrl) {
            if ($raw === null || count($items) >= self::MAX_ITEMS) {
                return;
            }
            $raw = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($raw === '' || str_starts_with($raw, 'data:') || str_starts_with($raw, 'blob:') || str_starts_with($raw, 'javascript:')) {
                return;
            }
            $abs = self::absolutize($raw, $pageUrl);
            if ($abs === null || isset($seen[$abs])) {
                return;
            }
            $seen[$abs] = true;
            $path = (string) parse_url($abs, PHP_URL_PATH);
            $e = $ext ?? strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
            if (!preg_match('/\A[a-z0-9]{1,5}\z/', $e)) {
                $e = '';
            }
            if ($e !== '' && in_array($e, self::BLOCKED_EXT, true)) {
                return;
            }
            $name = rawurldecode((string) pathinfo($path, PATHINFO_BASENAME));
            $items[] = [
                'url'   => $abs,
                'label' => mb_substr(trim($label ?? ($name !== '' ? $name : parse_url($abs, PHP_URL_HOST))), 0, 120),
                'kind'  => $kind,
                'ext'   => $e !== '' ? $e : null,
                'bytes' => null,
            ];
        };

        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $meta = [];
        $base = $pageUrl;
        if ($ok) {
            $xp = new \DOMXPath($dom);
            $t = $xp->query('//title');
            $title = $t && $t->length ? trim((string) $t->item(0)->textContent) : '';
            $b = $xp->query('//base[@href]');
            if ($b && $b->length) {
                $base = self::absolutize((string) $b->item(0)->getAttribute('href'), $pageUrl) ?? $pageUrl;
            }
            foreach ($xp->query('//meta[@content]') ?: [] as $m) {
                $k = strtolower(trim((string) ($m->getAttribute('property') ?: $m->getAttribute('name'))));
                if ($k !== '') {
                    $meta[$k][] = (string) $m->getAttribute('content');
                }
            }
            foreach ($xp->query('//link[@rel="image_src"][@href]') ?: [] as $l) {
                $meta['image_src'][] = (string) $l->getAttribute('href');
            }

            $ogTitle = $meta['og:title'][0] ?? $meta['twitter:title'][0] ?? '';
            if ($ogTitle !== '') {
                $title = trim($ogTitle);
            }

            // 1) فيديو (og:video / twitter:player:stream) — نقبله لو النوع video/* أو الامتداد فيديو (مش صفحة player مضمّنة).
            $vtype = strtolower((string) ($meta['og:video:type'][0] ?? ''));
            foreach (['og:video:secure_url', 'og:video:url', 'og:video', 'twitter:player:stream'] as $k) {
                foreach ($meta[$k] ?? [] as $v) {
                    $ext = strtolower((string) pathinfo((string) parse_url($v, PHP_URL_PATH), PATHINFO_EXTENSION));
                    if (str_starts_with($vtype, 'video/') || in_array($ext, self::VID_EXT, true)) {
                        $add($v, 'video', null, in_array($ext, self::VID_EXT, true) ? $ext : (self::extFromMime($vtype) ?? 'mp4'));
                    }
                }
            }
            foreach (['og:audio:secure_url', 'og:audio:url', 'og:audio'] as $k) {
                foreach ($meta[$k] ?? [] as $v) {
                    $ext = strtolower((string) pathinfo((string) parse_url($v, PHP_URL_PATH), PATHINFO_EXTENSION));
                    if (in_array($ext, self::AUD_EXT, true) || str_starts_with(strtolower((string) ($meta['og:audio:type'][0] ?? '')), 'audio/')) {
                        $add($v, 'audio', null, in_array($ext, self::AUD_EXT, true) ? $ext : 'mp3');
                    }
                }
            }

            // 2) <video> / <audio> / <source>
            foreach ($xp->query('//video[@src] | //video/source[@src] | //video[@data-src]') ?: [] as $n) {
                $add($n->getAttribute('src') ?: $n->getAttribute('data-src'), 'video');
            }
            foreach ($xp->query('//audio[@src] | //audio/source[@src]') ?: [] as $n) {
                $add($n->getAttribute('src'), 'audio');
            }

            // 3) صور: og:image أولًا (الأهم)، وبعدها <img> الكبيرة.
            foreach (['og:image:secure_url', 'og:image:url', 'og:image', 'twitter:image', 'twitter:image:src', 'image_src'] as $k) {
                foreach ($meta[$k] ?? [] as $v) {
                    $add($v, 'image');
                    $thumb ??= self::absolutize(trim(html_entity_decode($v)), $pageUrl);
                }
            }
            $imgs = 0;
            foreach ($xp->query('//img[@src or @data-src or @srcset]') ?: [] as $n) {
                if ($imgs >= 10) {
                    break;
                }
                $w = (int) $n->getAttribute('width');
                $h = (int) $n->getAttribute('height');
                if (($w > 0 && $w < 120) || ($h > 0 && $h < 120)) {
                    continue;
                }
                $src = $n->getAttribute('data-src') ?: $n->getAttribute('src');
                $set = $n->getAttribute('srcset');
                if ($set !== '') { // أكبر نسخة في srcset
                    $best = null;
                    $bestW = 0;
                    foreach (explode(',', $set) as $part) {
                        $bits = preg_split('/\s+/', trim($part)) ?: [];
                        $wv = isset($bits[1]) ? (int) $bits[1] : 0;
                        if (!empty($bits[0]) && $wv >= $bestW) {
                            $best = $bits[0];
                            $bestW = $wv;
                        }
                    }
                    $src = $best ?? $src;
                }
                if ($src === '' || preg_match('/(sprite|icon|logo|pixel|blank|spacer|avatar|emoji|badge|tracking)/i', $src)) {
                    continue;
                }
                $before = count($items);
                $add($src, 'image');
                if (count($items) > $before) {
                    $imgs++;
                }
            }

            // 4) روابط ملفات (PDF, ZIP, DOCX ...)
            $docs = 0;
            foreach ($xp->query('//a[@href]') ?: [] as $a) {
                if ($docs >= 12) {
                    break;
                }
                $href = (string) $a->getAttribute('href');
                $ext = strtolower((string) pathinfo((string) parse_url($href, PHP_URL_PATH), PATHINFO_EXTENSION));
                $k = self::kindOfExt($ext);
                if ($ext !== '' && ($k !== 'file' || in_array($ext, self::DOC_EXT, true)) && !in_array($ext, self::BLOCKED_EXT, true)) {
                    $txt = trim(preg_replace('/\s+/u', ' ', (string) $a->textContent) ?? '');
                    $before = count($items);
                    $add($href, $k, $txt !== '' ? mb_substr($txt, 0, 80) : null, $ext);
                    if (count($items) > $before) {
                        $docs++;
                    }
                }
            }

            // 5) JSON-LD (VideoObject / ImageObject / AudioObject)
            foreach ($xp->query('//script[@type="application/ld+json"]') ?: [] as $s) {
                $j = json_decode((string) $s->textContent, true);
                if (is_array($j)) {
                    $this->walkLd($j, $add);
                }
            }
        }

        // 6) مفاتيح JSON معروفة جوه سكريبتات الصفحة (فيسبوك وغيره بيحطوا رابط الفيديو فيها).
        if (preg_match_all('/"(?:playable_url_quality_hd|playable_url|browser_native_hd_url|browser_native_sd_url|hd_src|sd_src|video_url|videoUrl|audio_url|contentUrl)"\s*:\s*"(https?:\\\\?\/\\\\?\/[^"]+)"/i', $html, $mm)) {
            foreach (array_slice(array_unique($mm[1]), 0, 6) as $raw) {
                $u = json_decode('"' . $raw . '"');
                if (is_string($u)) {
                    $ext = strtolower((string) pathinfo((string) parse_url($u, PHP_URL_PATH), PATHINFO_EXTENSION));
                    $k = self::kindOfExt($ext);
                    $add($u, in_array($k, ['video', 'audio'], true) ? $k : 'video', null, $ext !== '' ? $ext : 'mp4');
                }
            }
        }

        // ترتيب: فيديو، صوت، صورة، ملفات.
        $rank = ['video' => 0, 'audio' => 1, 'image' => 2, 'file' => 3];
        usort($items, static fn ($a, $b) => ($rank[$a['kind']] ?? 9) <=> ($rank[$b['kind']] ?? 9));

        return ['title' => mb_substr(trim(preg_replace('/\s+/u', ' ', $title) ?? ''), 0, 300), 'thumbnail' => $thumb, 'items' => $items];
    }

    /** @param array<mixed> $node */
    private function walkLd(array $node, callable $add, int $depth = 0): void
    {
        if ($depth > 6) {
            return;
        }
        $type = $node['@type'] ?? null;
        $types = is_array($type) ? $type : [$type];
        if (in_array('VideoObject', $types, true) && !empty($node['contentUrl']) && is_string($node['contentUrl'])) {
            $add($node['contentUrl'], 'video');
        }
        if (in_array('AudioObject', $types, true) && !empty($node['contentUrl']) && is_string($node['contentUrl'])) {
            $add($node['contentUrl'], 'audio');
        }
        if (in_array('ImageObject', $types, true)) {
            $u = $node['contentUrl'] ?? $node['url'] ?? null;
            if (is_string($u)) {
                $add($u, 'image');
            }
        }
        foreach ($node as $v) {
            if (is_array($v)) {
                $this->walkLd($v, $add, $depth + 1);
            }
        }
    }

    // ───────────────────────── مساعدات ─────────────────────────

    /** رابط مطلق http(s) من رابط نسبي (أو null). */
    public static function absolutize(string $ref, string $base): ?string
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $ref)) {
            return $ref;
        }
        $b = parse_url($base);
        if (!$b || empty($b['host']) || empty($b['scheme'])) {
            return null;
        }
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($ref, '//')) {
            return $b['scheme'] . ':' . $ref;
        }
        if (str_starts_with($ref, '/')) {
            return $origin . $ref;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref)) {
            return null; // mailto: / tel: / javascript: ...
        }
        $dir = isset($b['path']) ? preg_replace('#/[^/]*$#', '/', $b['path']) : '/';

        return $origin . ($dir ?: '/') . $ref;
    }

    /** اسم الملف من Content-Disposition (filename* أو filename). */
    public static function dispositionName(string $cd): ?string
    {
        if ($cd === '') {
            return null;
        }
        if (preg_match("/filename\*\s*=\s*[^']*'[^']*'([^;]+)/i", $cd, $m)) {
            $n = rawurldecode(trim($m[1], " \"'"));
        } elseif (preg_match('/filename\s*=\s*"([^"]+)"/i', $cd, $m) || preg_match('/filename\s*=\s*([^;]+)/i', $cd, $m)) {
            $n = trim($m[1], " \"'");
        } else {
            return null;
        }
        $n = trim(basename(str_replace('\\', '/', $n)));

        return $n !== '' ? mb_substr($n, 0, 160) : null;
    }

    private function toUtf8(string $html): string
    {
        if (mb_check_encoding($html, 'UTF-8')) {
            return $html;
        }
        $cs = 'ISO-8859-1';
        if (preg_match('/charset\s*=\s*["\']?([a-z0-9_\-]+)/i', substr($html, 0, 4096), $m)) {
            $cs = $m[1];
        }
        $out = @mb_convert_encoding($html, 'UTF-8', $cs);

        return is_string($out) ? $out : (string) @mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1');
    }
}
