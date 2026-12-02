<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 4: إدارة موديلات التسميع (الإصدار والبصمة والتراخيص) من صفحة الأدمن.
 *
 * بيجمع في مكان واحد: اللي معرّف في config/deen_recitation.php + اللي اتسجّل فعلًا (المانيفست + سجل المراجعة)،
 * ويرجّع لكل موديل: الإصدار (أول 12 حرف من بصمة المصدر)، بصمة كل ملف (المسجّلة والمتوقعة في الإعدادات)، الترخيص والإسناد ورابط المصدر،
 * حالة المراجعة، هل هو الافتراضي، وقائمة مشاكل (issues) واضحة بأكواد ثابتة.
 *
 * list() خفيفة (من غير ما تحسب بصمات ملفات كبيرة: بتفحص الوجود والحجم بس). verify() بتعيد حساب sha256 لكل ملف من الديسك فعلًا.
 * التسجيل نفسه (البناء) بيفضل من أمر deen:build-recitation أو زر إعادة الاستيراد؛ تغيير الموديل الافتراضي من إعدادات بند 3.
 * السيرفر مبيستقبلش صوت ولا نتايج تعرّف، والخدمة دي مفيهاش أي بيانات مستخدمين.
 */
final class DeenRecitationModels
{
    public function __construct(private DeenStore $store)
    {
    }

    /**
     * @return array{enabled:bool,default:string,default_servable:bool,ready:bool,require_approval:bool,items:list<array<string,mixed>>}
     */
    public function list(): array
    {
        $cfg = (array) config('deen_recitation.models', []);
        $default = (string) config('deen_recitation.default_model', '');
        $registered = [];
        foreach ((array) ($this->store->manifestOf(DeenDomains::RECITATION)['sources'] ?? []) as $s) {
            $code = (string) ($s['code'] ?? substr((string) ($s['key'] ?? ''), 11));
            if (DeenDomains::validCode($code)) {
                $registered[$code] = (array) $s;
            }
        }
        $codes = array_values(array_unique(array_merge(array_keys($cfg), array_keys($registered))));
        sort($codes);

        $items = [];
        foreach ($codes as $code) {
            $items[] = $this->describe((string) $code, (array) ($cfg[$code] ?? []), $registered[$code] ?? null, $default);
        }
        $defItem = null;
        foreach ($items as $i) {
            if ($i['default']) {
                $defItem = $i;
            }
        }

        return [
            'enabled'          => (bool) config('deen_recitation.enabled'),
            'default'          => $default,
            'default_servable' => $defItem !== null && $defItem['servable'],
            'ready'            => $this->store->domainReady(DeenDomains::RECITATION),
            'require_approval' => (bool) config('deen.require_approval'),
            'items'            => $items,
        ];
    }

    /** @return array<string,mixed>|null */
    public function get(string $code): ?array
    {
        if (!DeenDomains::validCode($code)) {
            return null;
        }
        foreach ($this->list()['items'] as $i) {
            if ($i['code'] === $code) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $cfg
     * @param array<string,mixed>|null $reg
     * @return array<string,mixed>
     */
    private function describe(string $code, array $cfg, ?array $reg, string $default): array
    {
        $key = DeenDomains::recitationKey($code);
        $row = Schema::hasTable('deen_content_sources') ? DB::table('deen_content_sources')->where('source_key', $key)->first() : null;
        $meta = (array) ($reg['meta'] ?? []);
        $expected = (array) ($cfg['files'] ?? []);
        $files = [];
        $missing = 0;
        $pinnedAll = $reg !== null;
        $sizeMismatch = false;
        foreach ((array) ($meta['files'] ?? []) as $f) {
            $name = (string) ($f['name'] ?? '');
            $abs = $name !== '' ? $this->store->file("recitation/{$code}/files/{$name}") : null;
            $want = strtolower(trim((string) (((array) ($expected[$name] ?? []))['sha256'] ?? '')));
            $got = strtolower((string) ($f['sha256'] ?? ''));
            $exists = $abs !== null;
            if (!$exists) {
                $missing++;
            } elseif ((int) filesize($abs) !== (int) ($f['bytes'] ?? -1)) {
                $sizeMismatch = true;
            }
            if ($want === '') {
                $pinnedAll = false;
            }
            $files[] = [
                'name' => $name, 'bytes' => (int) ($f['bytes'] ?? 0), 'sha256' => $got,
                'expected_sha256' => $want !== '' ? $want : null, 'pinned' => $want !== '',
                'matches_expected' => $want === '' ? null : $want === $got,
                'exists' => $exists,
            ];
        }

        $status = $row ? (string) $row->status : ($reg ? DeenReview::normalize($reg['status'] ?? null) : null);
        $servable = $reg !== null && $this->store->sourceServable($key) && (bool) config('deen_recitation.enabled');
        $license = [
            'license'     => (string) ($row->license ?? ($reg['license'] ?? ($cfg['license'] ?? ''))),
            'license_url' => (string) ($row->license_url ?? ($reg['license_url'] ?? ($cfg['license_url'] ?? ''))),
            'attribution' => (string) ($row->attribution ?? ($reg['attribution'] ?? ($cfg['attribution'] ?? ''))),
            'source_url'  => (string) ($row->source_url ?? ($reg['source_url'] ?? ($cfg['source_url'] ?? ''))),
            'notice'      => (string) ($row->notice ?? ($reg['notice'] ?? ($cfg['notice'] ?? ''))),
        ];

        $issues = [];
        if (!config('deen_recitation.enabled')) {
            $issues[] = 'disabled';
        }
        if ($reg === null) {
            $issues[] = 'not_registered';
        }
        if ($cfg === []) {
            $issues[] = 'not_in_config';
        }
        if ($reg !== null && $cfg !== []) {
            foreach (['license', 'license_url', 'attribution', 'source_url'] as $f) {
                if (trim((string) ($cfg[$f] ?? '')) !== trim($license[$f])) {
                    $issues[] = 'license_changed';
                    break;
                }
            }
        }
        if ($reg !== null && !$pinnedAll) {
            $issues[] = 'unpinned_fingerprint';
        }
        if ($missing > 0) {
            $issues[] = 'files_missing';
        }
        if ($sizeMismatch) {
            $issues[] = 'files_size_mismatch';
        }
        foreach ($files as $f) {
            if ($f['matches_expected'] === false) {
                $issues[] = 'fingerprint_not_expected';
                break;
            }
        }
        if ($reg !== null && $status !== DeenReview::APPROVED) {
            $issues[] = 'not_approved';
        }
        if ($code === $default && $reg !== null && !$servable) {
            $issues[] = 'default_not_servable';
        }
        foreach (['license', 'license_url', 'attribution', 'source_url'] as $f) {
            if ($license[$f] === '') {
                $issues[] = 'license_info_missing';
                break;
            }
        }

        return [
            'code'          => $code,
            'key'           => $key,
            'name_ar'       => (string) ($row->name_ar ?? ($reg['name_ar'] ?? ($cfg['name_ar'] ?? $code))),
            'name_en'       => (string) ($row->name_en ?? ($reg['name_en'] ?? ($cfg['name_en'] ?? $code))),
            'registered'    => $reg !== null,
            'in_config'     => $cfg !== [],
            'status'        => $status,
            'servable'      => $servable,
            'default'       => $code === $default,
            'version'       => $reg ? substr((string) ($reg['sha256'] ?? ''), 0, 12) : null,
            'sha256'        => $reg ? (string) ($reg['sha256'] ?? '') : null,
            'approved_sha256' => $row && $row->approved_sha256 ? (string) $row->approved_sha256 : null,
            'fetched_at'    => $reg['fetched_at'] ?? null,
            'bytes'         => (int) ($meta['bytes'] ?? 0),
            'files'         => $files,
            'runtime'       => $this->runtimeSummary((array) ($meta['runtime'] ?? ($cfg['runtime'] ?? []))),
            'license'       => $license,
            'published_wer' => $meta['published_wer'] ?? ($cfg['published_wer'] ?? null),
            'wer_source'    => 'publisher',
            'limitations'   => (array) ($cfg['limitations'] ?? []),
            'incoming_ready' => $this->incomingReady($code),
            'issues'        => array_values(array_unique($issues)),
        ];
    }

    /**
     * يعيد حساب sha256 لكل ملف موديل من الديسك ويقارنه بالمسجّل وبالمتوقع في الإعدادات. بيقرا الملفات فعلًا (ممكن ياخد ثواني للملفات الكبيرة).
     *
     * @return array<string,mixed>|null null لو الموديل مش مسجّل
     */
    public function verify(string $code): ?array
    {
        if (!DeenDomains::validCode($code)) {
            return null;
        }
        $entry = $this->store->sourceEntry(DeenDomains::recitationKey($code));
        if (!$entry) {
            return null;
        }
        $expected = (array) config("deen_recitation.models.{$code}.files", []);
        $out = [];
        $ok = true;
        foreach ((array) ($entry['meta']['files'] ?? []) as $f) {
            $name = (string) ($f['name'] ?? '');
            $abs = $name !== '' ? $this->store->file("recitation/{$code}/files/{$name}") : null;
            $actual = $abs ? (string) hash_file('sha256', $abs) : null;
            $reg = strtolower((string) ($f['sha256'] ?? ''));
            $want = strtolower(trim((string) (((array) ($expected[$name] ?? []))['sha256'] ?? '')));
            $fileOk = $actual !== null && $actual === $reg && ($want === '' || $actual === $want) && (int) filesize((string) $abs) === (int) ($f['bytes'] ?? -1);
            $ok = $ok && $fileOk;
            $out[] = [
                'name' => $name, 'exists' => $abs !== null,
                'bytes_registered' => (int) ($f['bytes'] ?? 0), 'bytes_actual' => $abs ? (int) filesize($abs) : null,
                'sha256_registered' => $reg, 'sha256_expected' => $want !== '' ? $want : null, 'sha256_actual' => $actual,
                'ok' => $fileOk,
            ];
        }
        $names = array_column($out, 'name');
        $runtime = (array) ($entry['meta']['runtime'] ?? []);
        $modelFile = (string) ($runtime['model_file'] ?? '');
        $modelOk = $modelFile !== '' && in_array($modelFile, $names, true);

        return [
            'code' => $code, 'ok' => $ok && $out !== [] && $modelOk, 'model_file_present' => $modelOk,
            'checked_at' => now()->toIso8601String(), 'files' => $out,
        ];
    }

    /** @param array<string,mixed> $rt @return array<string,mixed> */
    private function runtimeSummary(array $rt): array
    {
        return array_intersect_key($rt, array_flip(['engine', 'format', 'quantization', 'model_file', 'vocab_file', 'sample_rate', 'language', 'riwaya']));
    }

    private function incomingReady(string $code): bool
    {
        $base = rtrim((string) config('deen_recitation.incoming_path'), '/\\');

        return $base !== '' && DeenDomains::validCode($code) && is_dir($base . '/' . $code);
    }
}
