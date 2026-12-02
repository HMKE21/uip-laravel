<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * قسم الدين — بند 13: تسجيل موديلات التعرف على التلاوة (ONNX) كمصادر مراجعة وحزم أوفلاين.
 *
 * الشكل على الدسك (storage/app/deen/recitation/<code>/):
 *   model-card.json     بطاقة الموديل (الترخيص، الإسناد، الملفات وبصماتها، إعدادات التشغيل، نسبة الخطأ المنشورة، التحفظات) — أول ملف = اللي المراجع بيشوفه
 *   files/<name>        ملفات الموديل نفسها (model.int8.onnx, vocab.json …)
 *
 * الاستلام من storage/app/deen-incoming/recitation/<code>/ (أو --dir). مفيش تنزيل من النت هنا: المسؤول بيجيب الملفات من المصدر الأصلي بنفسه
 * ويتأكد من الترخيص، والأمر بيحسب بصمة sha256 لكل ملف ويقارنها بالمتوقعة في الإعدادات (لو اتحددت).
 *
 * البصمة العامة للمصدر بتتحسب من (كود الموديل + الترخيص + الإسناد + بصمات الملفات وأحجامها + إعدادات التشغيل):
 * أي تغيير فيها ← المصدر يرجع مسودة ويحتاج اعتماد من جديد (نفس قاعدة F3). التبديل ذري (مجلد .new ثم rename).
 *
 * الأمر بيرفض التسجيل لو: الترخيص أو رابط الترخيص أو الإسناد أو رابط المصدر فاضي | امتداد/اسم ملف غير مسموح | ملف أكبر من الحد | ملف الموديل مش موجود | بصمة مش مطابقة.
 */
class DeenRecitationBuilder
{
    /** @var callable|null */
    private $log;

    public function __construct(private DeenContentBuilder $builder, private DeenStore $store, ?callable $log = null)
    {
        $this->log = $log;
    }

    private function say(string $m): void
    {
        if ($this->log) {
            ($this->log)($m);
        }
    }

    /**
     * @param array{models?:?list<string>,dir?:?string,actor_id?:?int} $opt dir = مجلد بديل (لموديل واحد بس)
     * @return list<array<string,mixed>> مدخلات المصادر في المانيفست
     */
    public function build(array $opt = []): array
    {
        if (!config('deen_recitation.enabled')) {
            throw new RuntimeException('Recitation models are disabled (DEEN_RECITATION_ENABLED=false).');
        }
        $models = (array) config('deen_recitation.models', []);
        $only = ($opt['models'] ?? null) ?: array_keys($models);
        $dir = ($opt['dir'] ?? null) ?: null;
        if ($dir !== null && count($only) !== 1) {
            throw new RuntimeException('--dir can be used with exactly one --model.');
        }
        $entries = [];
        foreach ($only as $code) {
            $code = (string) $code;
            if (!isset($models[$code])) {
                throw new RuntimeException("Unknown model '{$code}' (configured: " . implode(', ', array_keys($models)) . ').');
            }
            $entries[] = $this->buildModel($code, (array) $models[$code], $dir);
        }
        if (!$entries) {
            throw new RuntimeException('Nothing to build: no models configured.');
        }
        $m = $this->builder->publish(DeenDomains::RECITATION, $entries, [], $opt['actor_id'] ?? null);
        $byKey = [];
        foreach ((array) $m['sources'] as $s) {
            $byKey[(string) ($s['key'] ?? '')] = $s;
        }

        return array_map(fn ($e) => $byKey[$e['key']] ?? $e, $entries);
    }

    /**
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    private function buildModel(string $code, array $cfg, ?string $dirOverride): array
    {
        if (!DeenDomains::validCode($code)) {
            throw new RuntimeException("Invalid model code: {$code}");
        }
        foreach (['license' => 'license', 'license_url' => 'license URL', 'attribution' => 'attribution', 'source_url' => 'source URL'] as $k => $label) {
            if (trim((string) ($cfg[$k] ?? '')) === '') {
                throw new RuntimeException("{$code}: the {$label} is empty. Fill it from the model's original page before registering (config/deen_recitation.php or .env).");
            }
        }
        if (!preg_match('#^https://#i', (string) $cfg['source_url']) || !preg_match('#^https://#i', (string) $cfg['license_url'])) {
            throw new RuntimeException("{$code}: source_url and license_url must be https links.");
        }

        $incoming = $dirOverride ?: rtrim((string) config('deen_recitation.incoming_path'), '/\\') . '/' . $code;
        if (!is_dir($incoming)) {
            throw new RuntimeException("{$code}: incoming folder not found: {$incoming}");
        }
        $files = $this->scan($code, $incoming, (array) ($cfg['files'] ?? []));

        $runtime = (array) ($cfg['runtime'] ?? []);
        $names = array_column($files, 'name');
        $modelFile = (string) ($runtime['model_file'] ?? '');
        if ($modelFile === '' || !in_array($modelFile, $names, true)) {
            throw new RuntimeException("{$code}: runtime.model_file '{$modelFile}' is not among the incoming files (" . implode(', ', $names) . ').');
        }
        $vocab = (string) ($runtime['vocab_file'] ?? '');
        if ($vocab !== '' && !in_array($vocab, $names, true)) {
            throw new RuntimeException("{$code}: runtime.vocab_file '{$vocab}' is not among the incoming files. Add it, or set vocab_file to '' if the model does not need one.");
        }

        $wer = $cfg['published_wer'] ?? null;
        $card = [
            'id'          => $code,
            'name_ar'     => (string) ($cfg['name_ar'] ?? $code),
            'name_en'     => (string) ($cfg['name_en'] ?? $code),
            'source_url'  => (string) $cfg['source_url'],
            'license'     => (string) $cfg['license'],
            'license_url' => (string) $cfg['license_url'],
            'attribution' => (string) $cfg['attribution'],
            'notice'      => (string) ($cfg['notice'] ?? ''),
            'files'       => array_map(fn ($f) => ['name' => $f['name'], 'bytes' => $f['bytes'], 'sha256' => $f['sha256']], $files),
            'bytes'       => array_sum(array_column($files, 'bytes')),
            'runtime'     => $runtime,
            // رقم الناشر نفسه (مش قياس مستقل). الفرونت بيعرضه كـ "منشورة من الناشر"، وصفحة الفحص (التسليم 2) بتقيس على جهاز المستخدم.
            'published_wer'      => is_numeric($wer) ? (float) $wer : null,
            'published_wer_note' => 'Publisher-reported figure, not independently measured.',
            'limitations' => (array) ($cfg['limitations'] ?? []),
            'privacy'     => ['runs_on_device' => true, 'audio_sent_to_server' => false, 'audio_stored' => false],
        ];
        $sha = DeenContentBuilder::fingerprint([
            'code' => $code, 'license' => $card['license'], 'license_url' => $card['license_url'], 'attribution' => $card['attribution'],
            'source_url' => $card['source_url'], 'files' => $card['files'], 'runtime' => $runtime,
        ]);

        // نكتب كل حاجة في .new ثم نبدّل ذريًا. لو حصل خطأ قبل التبديل، المصدر الحالي مبيتأثرش.
        $root = $this->store->root() . '/recitation';
        $new = "{$root}/{$code}.new";
        $cur = "{$root}/{$code}";
        $old = "{$root}/{$code}.old";
        File::deleteDirectory($new);
        File::ensureDirectoryExists("{$new}/files");
        try {
            foreach ($files as $f) {
                if (!@copy($f['path'], "{$new}/files/{$f['name']}")) {
                    throw new RuntimeException("{$code}: failed to copy {$f['name']}.");
                }
                // نتأكد إن النسخة مطابقة للأصل (نفس البصمة) قبل التبديل.
                if (hash_file('sha256', "{$new}/files/{$f['name']}") !== $f['sha256']) {
                    throw new RuntimeException("{$code}: copy of {$f['name']} does not match its fingerprint.");
                }
            }
            File::put("{$new}/model-card.json", json_encode(['success' => true, 'message' => 'OK', 'data' => $card, 'errors' => null, 'meta' => (object) []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            File::deleteDirectory($new);
            throw $e;
        }
        File::deleteDirectory($old);
        if (is_dir($cur)) {
            rename($cur, $old);
        }
        rename($new, $cur);
        File::deleteDirectory($old);
        $this->say("{$code}: " . count($files) . ' files, ' . $this->mb($card['bytes']) . ' MB, sha256=' . substr($sha, 0, 12) . '…');

        return [
            'key'         => DeenDomains::recitationKey($code),
            'domain'      => DeenDomains::RECITATION,
            'type'        => 'recitation',
            'code'        => $code,
            'name_ar'     => $card['name_ar'],
            'name_en'     => $card['name_en'],
            'source_url'  => $card['source_url'],
            'license'     => $card['license'],
            'license_url' => $card['license_url'],
            'attribution' => $card['attribution'],
            'notice'      => $card['notice'],
            'sha256'      => $sha,
            'items'       => count($files),
            'fetched_at'  => gmdate('c'),
            'status'      => 'draft',
            'files'       => ["recitation/{$code}/model-card.json"],
            'meta'        => ['bytes' => $card['bytes'], 'runtime' => $runtime, 'files' => $card['files'], 'published_wer' => $card['published_wer']],
        ];
    }

    /**
     * يفحص مجلد الاستلام: ملفات عادية بس (من غير symlinks ولا مجلدات)، أسماء وامتدادات مسموحة، حدود الحجم، وبصمات متوقعة.
     *
     * @param array<string,mixed> $expected اسم الملف => ['sha256' => …]
     * @return list<array{name:string,path:string,bytes:int,sha256:string}>
     */
    private function scan(string $code, string $dir, array $expected): array
    {
        $lim = (array) config('deen_recitation.limits', []);
        $allowed = array_keys((array) config('deen_recitation.allowed_extensions', []));
        $out = [];
        $total = 0;
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path) || !is_file($path)) {
                throw new RuntimeException("{$code}: '{$name}' is not a regular file (symlinks and folders are not allowed).");
            }
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/', $name) || str_contains($name, '..')) {
                throw new RuntimeException("{$code}: unsafe file name '{$name}'.");
            }
            if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $allowed, true)) {
                throw new RuntimeException("{$code}: file type not allowed: '{$name}' (allowed: " . implode(', ', $allowed) . ').');
            }
            $bytes = (int) filesize($path);
            if ($bytes < 1 || $bytes > (int) ($lim['max_file_bytes'] ?? 0)) {
                throw new RuntimeException("{$code}: '{$name}' is empty or larger than the allowed size.");
            }
            $total += $bytes;
            $sha = (string) hash_file('sha256', $path);
            $want = strtolower(trim((string) (((array) ($expected[$name] ?? []))['sha256'] ?? '')));
            if ($want !== '' && $want !== $sha) {
                throw new RuntimeException("{$code}: '{$name}' fingerprint mismatch (expected {$want}, got {$sha}). Wrong or corrupted file.");
            }
            $out[] = ['name' => $name, 'path' => $path, 'bytes' => $bytes, 'sha256' => $sha];
        }
        if (!$out || count($out) > (int) ($lim['max_files'] ?? 12) || $total > (int) ($lim['max_total_bytes'] ?? 0)) {
            throw new RuntimeException("{$code}: no files, too many files, or total size over the limit.");
        }
        foreach (array_keys($expected) as $name) {
            if (!in_array((string) $name, array_column($out, 'name'), true)) {
                throw new RuntimeException("{$code}: expected file '{$name}' (listed in config) is missing from the incoming folder.");
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $out;
    }

    private function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 1);
    }
}
