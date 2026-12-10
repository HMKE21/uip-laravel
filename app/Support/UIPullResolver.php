<?php

namespace App\Support;

use App\Services\UIPullPageScraper;

/**
 * UIPull — محوّل روابط المشاركة: لينكات Google Drive / Docs / Sheets / Slides / Dropbox / OneDrive / GitHub / GitLab / MediaFire /
 * Pastebin / Wikimedia مش بتفتح كملف مباشر (بتفتح صفحة عرض)، فبنحوّلها لرابط التحميل الحقيقي قبل التحليل.
 *
 * النتيجة (أو null لو الرابط مش من اللي بنعرفه):
 *   ['probe' => url, 'source' => ..]                           رابط ملف مباشر واحد: التحليل يفتحه ويعرف اسمه وحجمه من الـ headers.
 *   ['items' => [[url,label,kind,ext,bytes], ...], 'title' => ..., 'source' => ..]   عدة صيغ جاهزة يختار منها الطالب (Docs / Sheets / Slides / ريبو).
 *   ['error' => [رسالة, كود]]                                 رابط معروف لكن مش ممكن تحميله (مجلد Drive، MEGA ...).
 *
 * الأمان: بنبني الروابط بس على دومينات ثابتة معروفة، والـ id لازم يطابق نمط صارم. وكل رابط ناتج بيعدّي بعد كده على
 * UIPullUrl::check (SSRF) في التحليل والتحميل زي أي رابط تاني، فالمحوّل مبيوسّعش أي صلاحية.
 */
final class UIPullResolver
{
    public function __construct(private UIPullPageScraper $scraper)
    {
    }

    /**
     * @return array<string,mixed>|null
     */
    public function resolve(string $url, string $host): ?array
    {
        if (!config('uipull.resolve_links', true)) {
            return null;
        }
        $p = parse_url($url);
        if (!is_array($p)) {
            return null;
        }
        $path = (string) ($p['path'] ?? '/');
        parse_str((string) ($p['query'] ?? ''), $q);
        $base = UIPullPlatforms::baseDomain($host);

        try {
            return match (true) {
                $host === 'drive.google.com'      => $this->drive($path, $q),
                $host === 'docs.google.com'       => $this->docs($path, $q),
                $base === 'dropbox.com'           => $this->dropbox($url, $path),
                $host === '1drv.ms', $host === 'onedrive.live.com' => $this->onedrive($url),
                $host === 'github.com'            => $this->github($path),
                $host === 'gist.github.com'       => $this->gist($path),
                $host === 'gitlab.com'            => $this->gitlab($url, $path),
                $base === 'mediafire.com'         => $this->mediafire($url, $path),
                $base === 'pastebin.com'          => $this->pastebin($path),
                $host === 'commons.wikimedia.org' => $this->wikimedia($path),
                $base === 'mega.nz', $base === 'mega.io' => ['error' => ['روابط MEGA مشفّرة من طرف المتصفح ولا يمكن تحميلها من الخادم. حمّل الملف من MEGA نفسه.', 'unsupported_host']],
                default                           => null,
            };
        } catch (\Throwable) {
            return null; // أي مشكلة في التحويل: نرجع للتحليل العادي بدل ما نوقف الطلب
        }
    }

    // ───────────────────────── Google ─────────────────────────

    private const GID = '/\A[A-Za-z0-9_-]{15,120}\z/';

    /** @param array<string,mixed> $q */
    private function drive(string $path, array $q): ?array
    {
        if (preg_match('#^/drive/(u/\d+/)?folders/#', $path) || preg_match('#^/folderview#', $path)) {
            return ['error' => ['روابط مجلدات Google Drive غير مدعومة. افتح كل ملف على حدة وانسخ رابطه.', 'unsupported_host']];
        }
        $id = null;
        if (preg_match('#/file/d/([A-Za-z0-9_-]+)#', $path, $m)) {
            $id = $m[1];
        } elseif (isset($q['id']) && is_string($q['id'])) {
            $id = $q['id'];
        }
        if ($id === null || preg_match(self::GID, $id) !== 1) {
            return null;
        }

        // drive.usercontent.google.com + confirm=t بيعدّي صفحة "الملف كبير ومفيش فحص فيروسات" اللي في الملفات الكبيرة.
        return [
            'probe'  => 'https://drive.usercontent.google.com/download?id=' . $id . '&export=download&confirm=t',
            'source' => 'GoogleDrive',
            'hint'   => 'private',
        ];
    }

    /** @param array<string,mixed> $q */
    private function docs(string $path, array $q): ?array
    {
        if (!preg_match('#^/(document|spreadsheets|presentation)(?:/u/\d+)?/d/([A-Za-z0-9_-]+)#', $path, $m) || preg_match(self::GID, $m[2]) !== 1) {
            return null;
        }
        [$kind, $id] = [$m[1], $m[2]];
        $gid = isset($q['gid']) && is_string($q['gid']) && ctype_digit($q['gid']) ? $q['gid'] : null;
        $root = 'https://docs.google.com/' . $kind . '/d/' . $id;

        $mk = static fn (string $url, string $label, string $ext) => ['url' => $url, 'label' => $label, 'kind' => 'file', 'ext' => $ext, 'bytes' => null];
        if ($kind === 'document') {
            $items = [
                $mk($root . '/export?format=pdf', 'Google Doc (PDF)', 'pdf'),
                $mk($root . '/export?format=docx', 'Google Doc (Word)', 'docx'),
                $mk($root . '/export?format=txt', 'Google Doc (TXT)', 'txt'),
                $mk($root . '/export?format=odt', 'Google Doc (OpenDocument)', 'odt'),
            ];
            $title = 'Google Docs';
        } elseif ($kind === 'spreadsheets') {
            $csv = $root . '/export?format=csv' . ($gid !== null ? '&gid=' . $gid : '');
            $items = [
                $mk($root . '/export?format=xlsx', 'Google Sheet (Excel)', 'xlsx'),
                $mk($csv, $gid !== null ? 'Google Sheet (CSV, this tab)' : 'Google Sheet (CSV, first tab)', 'csv'),
                $mk($root . '/export?format=pdf', 'Google Sheet (PDF)', 'pdf'),
                $mk($root . '/export?format=ods', 'Google Sheet (OpenDocument)', 'ods'),
            ];
            $title = 'Google Sheets';
        } else {
            $items = [
                $mk($root . '/export/pptx', 'Google Slides (PowerPoint)', 'pptx'),
                $mk($root . '/export/pdf', 'Google Slides (PDF)', 'pdf'),
                $mk($root . '/export/txt', 'Google Slides (TXT)', 'txt'),
            ];
            $title = 'Google Slides';
        }

        return ['items' => $items, 'title' => $title, 'source' => 'GoogleDocs', 'hint' => 'private'];
    }

    // ───────────────────────── Dropbox / OneDrive ─────────────────────────

    private function dropbox(string $url, string $path): ?array
    {
        if (!preg_match('#^/(s|scl/fi|scl/fo|sh)/#', $path) && !str_starts_with($path, '/scl/')) {
            return null;
        }
        $p = parse_url($url);
        parse_str((string) ($p['query'] ?? ''), $q);
        unset($q['dl'], $q['raw'], $q['preview']);
        $q['dl'] = '1';
        $direct = 'https://' . ($p['host'] ?? 'www.dropbox.com') . $path . '?' . http_build_query($q);

        return ['probe' => $direct, 'source' => 'Dropbox', 'hint' => 'private'];
    }

    private function onedrive(string $url): array
    {
        // API المشاركة العامة: لينك مشاركة OneDrive (حتى المختصر 1drv.ms) بيتحوّل لتحميل مباشر.
        $b64 = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');

        return ['probe' => 'https://api.onedrive.com/v1.0/shares/u!' . $b64 . '/root/content', 'source' => 'OneDrive', 'hint' => 'private'];
    }

    // ───────────────────────── GitHub / GitLab / Gist ─────────────────────────

    private function github(string $path): ?array
    {
        // ملف: /owner/repo/blob/ref/path  =>  raw.githubusercontent.com
        if (preg_match('#^/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)/blob/([^/]+)/(.+)$#', $path, $m)) {
            return ['probe' => 'https://raw.githubusercontent.com/' . $m[1] . '/' . $m[2] . '/' . $m[3] . '/' . $m[4], 'source' => 'GitHub'];
        }
        // جذر الريبو: نسخة ZIP من الفرع الأساسي.
        if (preg_match('#^/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)/?$#', $path, $m)) {
            $repo = preg_replace('/\.git$/', '', $m[2]) ?? $m[2];

            return [
                'items'  => [['url' => 'https://github.com/' . $m[1] . '/' . $repo . '/archive/HEAD.zip', 'label' => $repo . ' (ZIP)', 'kind' => 'file', 'ext' => 'zip', 'bytes' => null]],
                'title'  => $m[1] . '/' . $repo,
                'source' => 'GitHub',
            ];
        }

        return null; // releases/download وغيرها بتشتغل كملف مباشر عادي
    }

    private function gist(string $path): ?array
    {
        if (preg_match('#^/([A-Za-z0-9_-]+)/([a-f0-9]{8,40})/?$#', $path, $m)) {
            return ['probe' => 'https://gist.githubusercontent.com/' . $m[1] . '/' . $m[2] . '/raw', 'source' => 'GitHubGist'];
        }

        return null;
    }

    private function gitlab(string $url, string $path): ?array
    {
        if (preg_match('#^(/.+?/-)/blob/(.+)$#', $path, $m)) {
            return ['probe' => 'https://gitlab.com' . $m[1] . '/raw/' . $m[2], 'source' => 'GitLab'];
        }

        return null;
    }

    // ───────────────────────── MediaFire / Pastebin / Wikimedia ─────────────────────────

    private function mediafire(string $url, string $path): ?array
    {
        if (!preg_match('#^/(file|view|download)/#', $path) && !str_contains($url, 'mediafire.com/?')) {
            return null;
        }
        $page = $this->scraper->fetch($url);
        if ($page === null) {
            return null;
        }
        if ($page['type'] === 'file') {
            return ['probe' => $page['url'], 'source' => 'MediaFire'];
        }
        $html = (string) $page['html'];
        $direct = null;
        if (preg_match('/data-scrambled-url="([A-Za-z0-9+\/=]+)"/', $html, $m)) { // النسخة الجديدة: الرابط متشفّر base64 جوه الزر
            $d = base64_decode($m[1], true);
            $direct = is_string($d) ? $d : null;
        }
        if ($direct === null && preg_match('#href="(https?://download[0-9]*\.mediafire\.com/[^"]+)"#i', $html, $m)) {
            $direct = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if ($direct === null || !preg_match('#^https?://[a-z0-9.-]*mediafire\.com/#i', $direct)) {
            return null; // الملف اتمسح أو الصفحة اتغيّرت: نكمّل التحليل العادي
        }

        return ['probe' => $direct, 'source' => 'MediaFire'];
    }

    private function pastebin(string $path): ?array
    {
        if (preg_match('#^/(?:raw/|dl/)?([A-Za-z0-9]{6,12})/?$#', $path, $m)) {
            return ['probe' => 'https://pastebin.com/raw/' . $m[1], 'source' => 'Pastebin'];
        }

        return null;
    }

    private function wikimedia(string $path): ?array
    {
        if (preg_match('#^/wiki/File:(.+)$#', $path, $m)) {
            return ['probe' => 'https://commons.wikimedia.org/wiki/Special:FilePath/' . $m[1], 'source' => 'WikimediaCommons'];
        }

        return null;
    }
}
