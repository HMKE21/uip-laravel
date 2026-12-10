<?php

namespace App\Support;

use App\Services\UIPullPageScraper;
use Illuminate\Support\Facades\Http;

/**
 * UIPull — محوّل روابط المشاركة: لينكات Google Drive (ملفات ومجلدات) / Docs / Sheets / Slides / Dropbox / OneDrive / GitHub (ريبو، فرع، release، ملف) /
 * GitLab / Bitbucket / Hugging Face / Archive.org / arXiv / Zenodo / SourceForge / Pixeldrain / Yandex Disk / PyPI / npm / MediaFire /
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
                $host === 'bitbucket.org'         => $this->bitbucket($path),
                $base === 'huggingface.co', $host === 'hf.co' => $this->huggingface($path),
                $base === 'archive.org'           => $this->archiveOrg($path),
                $base === 'arxiv.org'             => $this->arxiv($path),
                $base === 'zenodo.org'            => $this->zenodo($path),
                $base === 'sourceforge.net'       => $this->sourceforge($url, $path),
                $base === 'pixeldrain.com'        => $this->pixeldrain($path),
                $base === 'yadi.sk', $base === 'yandex.com', $base === 'yandex.ru' => $this->yandexDisk($url, $path),
                $host === 'pypi.org'              => $this->pypi($path),
                $base === 'npmjs.com'             => $this->npm($path),
                $base === 'mediafire.com'         => $this->mediafire($url, $path),
                $base === 'pastebin.com'          => $this->pastebin($path),
                $host === 'commons.wikimedia.org' => $this->wikimedia($path),
                $this->isDrmHost($host, $base)   => ['error' => ['هذه المنصة محمية بنظام DRM ولا يمكن تحميل محتواها. إذا كان المحتوى متاحًا على يوتيوب أو موقع عام آخر فالصق رابطه.', 'drm']],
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
        if (preg_match('#^/drive/(u/\d+/)?folders/([A-Za-z0-9_-]+)#', $path, $fm) || (preg_match('#^/folderview#', $path) && isset($q['id']) && is_string($q['id']))) {
            $fid = $fm[2] ?? (string) $q['id'];

            return $this->driveFolder($fid);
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
        $seg = '[A-Za-z0-9_.-]+';
        // ملف: /owner/repo/blob/ref/path  =>  raw.githubusercontent.com
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')/blob/([^/]+)/(.+)$#', $path, $m)) {
            return ['probe' => 'https://raw.githubusercontent.com/' . $m[1] . '/' . $m[2] . '/' . $m[3] . '/' . $m[4], 'source' => 'GitHub'];
        }
        // قايمة الإصدارات / إصدار بعينه: ملفات الـ release نفسها (exe/apk/zip ...) + سورس الإصدار.
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')/releases(?:/(tag/[^/]+|latest))?/?$#', $path, $m)) {
            $r = $this->githubReleases($m[1], preg_replace('/\.git$/', '', $m[2]) ?? $m[2], $m[3] ?? '');
            if ($r !== null) {
                return $r;
            }
        }
        // فرع / تاج / كومِت: ZIP للنسخة دي (حتى لو الرابط جوه مجلد فرعي، بنحمّل الريبو كله لأن GitHub مبيدّيش ZIP لمجلد).
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')/(?:tree|commit|commits)/([^/]+)#', $path, $m)) {
            $repo = preg_replace('/\.git$/', '', $m[2]) ?? $m[2];
            $ref = rawurldecode($m[3]);

            return $this->githubRepoItems($m[1], $repo, $ref);
        }
        // جذر الريبو: ZIP + tar.gz للفرع الأساسي (+ أحدث إصدار لو فيه).
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')/?$#', $path, $m)) {
            $repo = preg_replace('/\.git$/', '', $m[2]) ?? $m[2];
            if (in_array(strtolower($m[1]), ['orgs', 'sponsors', 'settings', 'topics', 'search', 'marketplace', 'features', 'about', 'login', 'explore', 'collections', 'trending', 'notifications', 'pricing', 'enterprise'], true)) {
                return null;
            }

            return $this->githubRepoItems($m[1], $repo, 'HEAD', true);
        }

        return null; // releases/download وغيرها بتشتغل كملف مباشر عادي
    }

    /** @return array<string,mixed> */
    private function githubRepoItems(string $owner, string $repo, string $ref, bool $withRelease = false): array
    {
        $root = 'https://github.com/' . $owner . '/' . $repo;
        $isHead = $ref === 'HEAD';
        $tag = $isHead ? $repo . ' (ZIP)' : $repo . ' @ ' . $ref . ' (ZIP)';
        $items = [
            ['url' => $root . '/archive/' . ($isHead ? 'HEAD' : rawurlencode($ref)) . '.zip', 'label' => $tag, 'kind' => 'file', 'ext' => 'zip', 'bytes' => null],
            ['url' => $root . '/archive/' . ($isHead ? 'HEAD' : rawurlencode($ref)) . '.tar.gz', 'label' => str_replace('(ZIP)', '(tar.gz)', $tag), 'kind' => 'file', 'ext' => 'gz', 'bytes' => null],
        ];
        if ($withRelease) {
            $rel = $this->githubReleases($owner, $repo, 'latest');
            foreach (array_slice((array) ($rel['items'] ?? []), 0, 12) as $it) {
                if (!str_contains((string) $it['url'], '/archive/') && !str_contains((string) $it['url'], '/zipball/') && !str_contains((string) $it['url'], '/tarball/')) {
                    $it['label'] = 'Release: ' . $it['label'];
                    $items[] = $it;
                }
            }
        }

        return ['items' => $items, 'title' => $owner . '/' . $repo, 'source' => 'GitHub'];
    }

    /** @return array<string,mixed>|null */
    private function githubReleases(string $owner, string $repo, string $which): ?array
    {
        $api = 'https://api.github.com/repos/' . $owner . '/' . $repo . '/releases';
        $api .= $which === 'latest' ? '/latest' : (str_starts_with($which, 'tag/') ? '/tags/' . rawurlencode(substr($which, 4)) : '?per_page=5');
        $j = $this->json($api, ['Accept' => 'application/vnd.github+json']);
        if ($j === null) {
            return null;
        }
        $rels = isset($j['assets']) || isset($j['tag_name']) ? [$j] : array_values(array_filter($j, 'is_array'));
        $items = [];
        foreach ($rels as $rel) {
            $tagName = (string) ($rel['tag_name'] ?? '');
            foreach ((array) ($rel['assets'] ?? []) as $as) {
                if (!is_array($as) || empty($as['browser_download_url'])) {
                    continue;
                }
                $name = (string) ($as['name'] ?? 'file');
                $items[] = [
                    'url' => (string) $as['browser_download_url'], 'label' => ($tagName !== '' ? $tagName . ' · ' : '') . $name,
                    'kind' => 'file', 'ext' => $this->extOf($name), 'bytes' => isset($as['size']) ? (int) $as['size'] : null,
                ];
            }
            if ($tagName !== '') {
                $items[] = ['url' => 'https://github.com/' . $owner . '/' . $repo . '/archive/refs/tags/' . rawurlencode($tagName) . '.zip', 'label' => $tagName . ' · Source (ZIP)', 'kind' => 'file', 'ext' => 'zip', 'bytes' => null];
            }
        }

        return $items === [] ? null : ['items' => array_slice($items, 0, 40), 'title' => $owner . '/' . $repo . ' releases', 'source' => 'GitHub'];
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
        // فرع / تاج: /group/proj/-/tree/ref  =>  ZIP للنسخة دي.
        if (preg_match('#^/([A-Za-z0-9_./-]+?)/-/tree/([^/]+)#', $path, $m)) {
            $name = basename($m[1]);

            return $this->gitlabZip($m[1], $name, rawurldecode($m[2]));
        }
        // جذر المشروع: /group/proj أو /group/sub/proj (من غير /-/ ولا امتداد).
        if (!str_contains($path, '/-/') && preg_match('#^/([A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)+?)/?$#', $path, $m)) {
            $proj = preg_replace('/\.git$/', '', $m[1]) ?? $m[1];

            return $this->gitlabZip($proj, basename($proj), 'HEAD');
        }

        return null;
    }

    /** @return array<string,mixed> */
    private function gitlabZip(string $proj, string $name, string $ref): array
    {
        $safeRef = str_replace('/', '-', $ref);

        return [
            'items'  => [
                ['url' => 'https://gitlab.com/' . $proj . '/-/archive/' . rawurlencode($ref) . '/' . $name . '-' . rawurlencode($safeRef) . '.zip', 'label' => $name . ($ref === 'HEAD' ? '' : ' @ ' . $ref) . ' (ZIP)', 'kind' => 'file', 'ext' => 'zip', 'bytes' => null],
                ['url' => 'https://gitlab.com/' . $proj . '/-/archive/' . rawurlencode($ref) . '/' . $name . '-' . rawurlencode($safeRef) . '.tar.gz', 'label' => $name . ($ref === 'HEAD' ? '' : ' @ ' . $ref) . ' (tar.gz)', 'kind' => 'file', 'ext' => 'gz', 'bytes' => null],
            ],
            'title'  => $proj,
            'source' => 'GitLab',
        ];
    }

    private function bitbucket(string $path): ?array
    {
        $seg = '[A-Za-z0-9_.-]+';
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')/src/([^/]+)/(.+)$#', $path, $m)) {
            return ['probe' => 'https://bitbucket.org/' . $m[1] . '/' . $m[2] . '/raw/' . $m[3] . '/' . $m[4], 'source' => 'Bitbucket'];
        }
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')(?:/src(?:/[^/]+)?)?/?$#', $path, $m) && !in_array($m[1], ['account', 'dashboard', 'product', 'blog', 'repo', 'workspace'], true)) {
            return [
                'items'  => [['url' => 'https://bitbucket.org/' . $m[1] . '/' . $m[2] . '/get/HEAD.zip', 'label' => $m[2] . ' (ZIP)', 'kind' => 'file', 'ext' => 'zip', 'bytes' => null]],
                'title'  => $m[1] . '/' . $m[2],
                'source' => 'Bitbucket',
            ];
        }

        return null;
    }

    // ───────────────────────── Hugging Face / Archive.org / arXiv / Zenodo / ... ─────────────────────────

    private function huggingface(string $path): ?array
    {
        $seg = '[A-Za-z0-9_.-]+';
        $reserved = ['models', 'datasets', 'spaces', 'docs', 'blog', 'papers', 'settings', 'join', 'login', 'pricing', 'api', 'organizations', 'collections', 'chat', 'learn', 'tasks', 'enterprise', 'new', 'posts'];
        $prefix = '';
        $p = $path;
        if (preg_match('#^/(datasets|spaces)(/.*)$#', $path, $m)) {
            $prefix = $m[1] . '/';
            $p = $m[2];
        }
        // ملف: /owner/repo/blob/ref/file أو /resolve/ => رابط تحميل مباشر
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')/blob/([^/]+)/(.+)$#', $p, $m)) {
            return ['probe' => 'https://huggingface.co/' . $prefix . $m[1] . '/' . $m[2] . '/resolve/' . $m[3] . '/' . $m[4] . '?download=true', 'source' => 'HuggingFace'];
        }
        // ريبو أو فرع/مجلد: نعرض ملفاته (المستوى الأول من المجلد) ونسيب الطالب يختار.
        if (preg_match('#^/(' . $seg . ')/(' . $seg . ')(?:/tree/([^/]+)(/.*)?)?/?$#', $p, $m) && !in_array($m[1], $reserved, true)) {
            [$owner, $repo, $ref, $dir] = [$m[1], $m[2], $m[3] ?? 'main', isset($m[4]) ? trim($m[4], '/') : ''];
            $kind = $prefix === '' ? 'models' : rtrim($prefix, '/');
            $list = $this->json('https://huggingface.co/api/' . $kind . '/' . $owner . '/' . $repo . '/tree/' . rawurlencode($ref) . ($dir !== '' ? '/' . implode('/', array_map('rawurlencode', explode('/', $dir))) : ''));
            $items = [];
            foreach ((array) $list as $f) {
                if (!is_array($f) || ($f['type'] ?? '') !== 'file' || empty($f['path'])) {
                    continue;
                }
                $fp = (string) $f['path'];
                $items[] = [
                    'url'   => 'https://huggingface.co/' . $prefix . $owner . '/' . $repo . '/resolve/' . rawurlencode($ref) . '/' . implode('/', array_map('rawurlencode', explode('/', $fp))) . '?download=true',
                    'label' => $fp, 'kind' => 'file', 'ext' => $this->extOf($fp), 'bytes' => isset($f['size']) ? (int) $f['size'] : null,
                ];
                if (count($items) >= 60) {
                    break;
                }
            }
            if ($items !== []) {
                return ['items' => $items, 'title' => $owner . '/' . $repo, 'source' => 'HuggingFace'];
            }
        }

        return null;
    }

    private function archiveOrg(string $path): ?array
    {
        if (!preg_match('#^/(?:details|download)/([A-Za-z0-9][A-Za-z0-9_.-]{0,100})/?$#', $path, $m)) {
            return null; // /download/<id>/<file> بيشتغل كملف مباشر
        }
        $id = $m[1];
        $j = $this->json('https://archive.org/metadata/' . $id);
        if ($j === null || empty($j['files'])) {
            return null;
        }
        $skipFmt = ['Metadata', 'Item Tile', 'Archive BitTorrent', 'JPEG Thumb', 'Item Image', 'Text', 'Checksums'];
        $orig = [];
        $deriv = [];
        foreach ((array) $j['files'] as $f) {
            if (!is_array($f) || empty($f['name'])) {
                continue;
            }
            $name = (string) $f['name'];
            if (preg_match('/(_meta\.xml|_files\.xml|_meta\.sqlite|_archive\.torrent|__ia_thumb\.jpg)$/i', $name) || in_array((string) ($f['format'] ?? ''), $skipFmt, true)) {
                continue;
            }
            $it = [
                'url'   => 'https://archive.org/download/' . $id . '/' . implode('/', array_map('rawurlencode', explode('/', $name))),
                'label' => $name, 'kind' => 'file', 'ext' => $this->extOf($name), 'bytes' => isset($f['size']) ? (int) $f['size'] : null,
            ];
            if (($f['source'] ?? '') === 'original') {
                $orig[] = $it;
            } else {
                $deriv[] = $it;
            }
        }
        $items = array_slice(array_merge($orig, $deriv), 0, 60);
        if ($items === []) {
            return null;
        }

        return ['items' => $items, 'title' => (string) ($j['metadata']['title'] ?? $id), 'source' => 'ArchiveOrg'];
    }

    private function arxiv(string $path): ?array
    {
        if (preg_match('#^/(?:abs|pdf|html)/([A-Za-z0-9./-]+?)(?:v\d+)?(?:\.pdf)?/?$#', $path, $m)) {
            return ['probe' => 'https://arxiv.org/pdf/' . $m[1], 'source' => 'arXiv'];
        }

        return null;
    }

    private function zenodo(string $path): ?array
    {
        if (!preg_match('#^/records?/(\d{1,12})/?$#', $path, $m)) {
            return null;
        }
        $j = $this->json('https://zenodo.org/api/records/' . $m[1]);
        $items = [];
        foreach ((array) ($j['files'] ?? []) as $f) {
            $u = is_array($f) ? (string) ($f['links']['self'] ?? '') : '';
            if ($u === '') {
                continue;
            }
            $name = (string) ($f['key'] ?? $f['filename'] ?? basename($u));
            $items[] = ['url' => $u, 'label' => $name, 'kind' => 'file', 'ext' => $this->extOf($name), 'bytes' => isset($f['size']) ? (int) $f['size'] : null];
        }

        return $items === [] ? null : ['items' => array_slice($items, 0, 60), 'title' => (string) ($j['metadata']['title'] ?? 'Zenodo'), 'source' => 'Zenodo'];
    }

    private function sourceforge(string $url, string $path): ?array
    {
        if (preg_match('#^/projects/[^/]+/files/.+/download/?$#', $path)) {
            return ['probe' => preg_replace('/[?#].*$/', '', $url) ?? $url, 'source' => 'SourceForge'];
        }

        return null;
    }

    private function pixeldrain(string $path): ?array
    {
        if (preg_match('#^/u/([A-Za-z0-9]{6,16})/?$#', $path, $m)) {
            return ['probe' => 'https://pixeldrain.com/api/file/' . $m[1] . '?download', 'source' => 'Pixeldrain'];
        }
        if (preg_match('#^/l/([A-Za-z0-9]{6,16})/?$#', $path, $m)) {
            $j = $this->json('https://pixeldrain.com/api/list/' . $m[1]);
            $items = [];
            foreach ((array) ($j['files'] ?? []) as $f) {
                if (is_array($f) && !empty($f['id'])) {
                    $name = (string) ($f['name'] ?? $f['id']);
                    $items[] = ['url' => 'https://pixeldrain.com/api/file/' . $f['id'] . '?download', 'label' => $name, 'kind' => 'file', 'ext' => $this->extOf($name), 'bytes' => isset($f['size']) ? (int) $f['size'] : null];
                }
            }

            return $items === [] ? null : ['items' => array_slice($items, 0, 60), 'title' => (string) ($j['title'] ?? 'Pixeldrain'), 'source' => 'Pixeldrain'];
        }

        return null;
    }

    private function yandexDisk(string $url, string $path): ?array
    {
        if (!preg_match('#^/(?:d|i)/#', $path)) {
            return null;
        }
        $key = rawurlencode(preg_replace('/[?#].*$/', '', $url) ?? $url);
        $meta = $this->json('https://cloud-api.yandex.net/v1/disk/public/resources?limit=60&public_key=' . $key);
        if (is_array($meta) && ($meta['type'] ?? '') === 'dir') {
            $items = [];
            foreach ((array) ($meta['_embedded']['items'] ?? []) as $f) {
                if (is_array($f) && ($f['type'] ?? '') === 'file' && !empty($f['file'])) {
                    $name = (string) ($f['name'] ?? 'file');
                    $items[] = ['url' => (string) $f['file'], 'label' => $name, 'kind' => 'file', 'ext' => $this->extOf($name), 'bytes' => isset($f['size']) ? (int) $f['size'] : null];
                }
            }

            return $items === [] ? null : ['items' => $items, 'title' => (string) ($meta['name'] ?? 'Yandex Disk'), 'source' => 'YandexDisk'];
        }
        $dl = $this->json('https://cloud-api.yandex.net/v1/disk/public/resources/download?public_key=' . $key);
        if (is_array($dl) && !empty($dl['href']) && is_string($dl['href'])) {
            return ['probe' => $dl['href'], 'source' => 'YandexDisk', 'hint' => 'private'];
        }

        return null;
    }

    private function pypi(string $path): ?array
    {
        if (!preg_match('#^/project/([A-Za-z0-9._-]+)(?:/([A-Za-z0-9._!+-]+))?/?$#', $path, $m)) {
            return null;
        }
        $j = $this->json('https://pypi.org/pypi/' . $m[1] . (isset($m[2]) ? '/' . $m[2] : '') . '/json');
        $items = [];
        foreach ((array) ($j['urls'] ?? []) as $f) {
            if (is_array($f) && !empty($f['url'])) {
                $name = (string) ($f['filename'] ?? basename((string) $f['url']));
                $items[] = ['url' => (string) $f['url'], 'label' => $name, 'kind' => 'file', 'ext' => $this->extOf($name), 'bytes' => isset($f['size']) ? (int) $f['size'] : null];
            }
        }

        return $items === [] ? null : ['items' => array_slice($items, 0, 40), 'title' => $m[1] . ' ' . (string) ($j['info']['version'] ?? ''), 'source' => 'PyPI'];
    }

    private function npm(string $path): ?array
    {
        if (!preg_match('#^/package/((?:@[A-Za-z0-9._-]+/)?[A-Za-z0-9._-]+)(?:/v/([A-Za-z0-9._+-]+))?/?$#', $path, $m)) {
            return null;
        }
        $j = $this->json('https://registry.npmjs.org/' . str_replace('/', '%2F', $m[1]) . '/' . ($m[2] ?? 'latest'));
        $tar = is_array($j) ? (string) ($j['dist']['tarball'] ?? '') : '';
        if ($tar === '') {
            return null;
        }

        return [
            'items'  => [['url' => $tar, 'label' => basename($tar), 'kind' => 'file', 'ext' => 'tgz', 'bytes' => null]],
            'title'  => $m[1] . ' ' . (string) ($j['version'] ?? ''),
            'source' => 'npm',
        ];
    }

    // ───────────────────────── مجلد Google Drive ─────────────────────────

    private function driveFolder(string $id): ?array
    {
        if (preg_match(self::GID, $id) !== 1) {
            return null;
        }
        $page = $this->scraper->fetch('https://drive.google.com/embeddedfolderview?id=' . $id);
        if ($page === null || $page['type'] !== 'html') {
            return ['error' => ['تعذّر فتح مجلد Google Drive. غالبًا هو غير مشارَك للعامة (خلّيه "أي شخص لديه الرابط").', 'private']];
        }
        $html = (string) $page['html'];
        $items = [];
        if (preg_match_all('~id="entry-([A-Za-z0-9_-]{15,120})"(.*?)flip-entry-title">(.*?)</div>~s', $html, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $e) {
                if (str_contains($e[2], '/drive/folders/') || str_contains($e[2], 'folderview')) {
                    continue; // مجلد فرعي: مش بننزل جواه
                }
                $title = trim(html_entity_decode(strip_tags($e[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $items[] = [
                    'url'   => 'https://drive.usercontent.google.com/download?id=' . $e[1] . '&export=download&confirm=t',
                    'label' => $title !== '' ? mb_substr($title, 0, 120) : $e[1], 'kind' => 'file', 'ext' => $this->extOf($title), 'bytes' => null,
                ];
                if (count($items) >= 60) {
                    break;
                }
            }
        }
        if ($items === []) {
            return ['error' => ['لا توجد ملفات ظاهرة في مجلد Drive هذا (فارغ، أو يحتوي على مجلدات فرعية فقط، أو غير مشارَك للعامة).', 'unsupported_host']];
        }

        return ['items' => $items, 'title' => 'Google Drive folder', 'source' => 'GoogleDrive', 'hint' => 'private'];
    }

    // ───────────────────────── مساعدات ─────────────────────────

    /** منصات DRM: التحميل منها مستحيل، فنقول للطالب بصراحة بدل ما نفضل نحلل. */
    private function isDrmHost(string $host, string $base): bool
    {
        return in_array($base, ['spotify.com', 'netflix.com', 'primevideo.com', 'disneyplus.com', 'hbomax.com', 'max.com', 'hulu.com', 'tidal.com', 'shahid.net', 'osnplus.com', 'watchit.com'], true)
            || in_array($host, ['music.apple.com', 'tv.apple.com', 'open.spotify.com'], true);
    }

    private function extOf(string $name): ?string
    {
        $e = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        return preg_match('/\A[a-z0-9]{1,5}\z/', $e) === 1 ? $e : null;
    }

    /**
     * طلب JSON من API عام لمنصة معروفة (دومينات ثابتة بس، نفس فحص SSRF، من غير redirects).
     *
     * @param  array<string,string> $headers
     * @return array<mixed>|null
     */
    private function json(string $url, array $headers = []): ?array
    {
        $chk = UIPullUrl::check($url);
        if (!$chk['ok']) {
            return null;
        }
        try {
            $r = Http::timeout(15)
                ->withOptions(['allow_redirects' => false, 'connect_timeout' => 8, 'http_errors' => false])
                ->withHeaders($headers + ['User-Agent' => 'UIPull/1.0 (+https://uipe.example)', 'Accept' => 'application/json'])
                ->get($chk['url']);
            if ($r->status() !== 200) {
                return null;
            }
            $j = $r->json();

            return is_array($j) ? $j : null;
        } catch (\Throwable) {
            return null;
        }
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
