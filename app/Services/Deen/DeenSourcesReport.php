<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\DB;

/**
 * قسم الدين — بند 4: تقرير المصادر (للتصدير JSON / CSV).
 *
 * صف لكل مصدر: المجال والنوع والحالة والترخيص والإسناد والبصمة (والبصمة المعتمدة) ومين قدّم وراجع واعتمد ومتى، وهل ملفاته كاملة.
 * ملخص فوقه: عدد المصادر بالحالة وبالمجال وبالترخيص، والمصادر اللي ملفاتها ناقصة أو بيانات الترخيص/الإسناد/المصدر فيها فاضية.
 * (المصدر المعتمد اللي بصمته اتغيّرت بيرجع مسودة تلقائيًا في DeenReviewService::reconcile، فمفيش حالة "معتمد بس اتغيّر" تفضل في التقرير.)
 * من غير أي بيانات مستخدمين (الأسماء المذكورة هي أسماء المراجعين/المقدّمين اللي بتظهر أصلًا في شاشة المصدر).
 */
final class DeenSourcesReport
{
    public function __construct(private DeenReviewService $review)
    {
    }

    /**
     * @param array{domain?:?string,status?:?string} $f
     * @return array{generated_at:string,filters:array<string,?string>,summary:array<string,mixed>,columns:list<string>,rows:list<array<string,mixed>>}
     */
    public function build(array $f = []): array
    {
        $domain = isset($f['domain']) && in_array((string) $f['domain'], DeenDomains::ALL, true) ? (string) $f['domain'] : null;
        $status = isset($f['status']) && in_array((string) $f['status'], DeenReview::ALL, true) ? (string) $f['status'] : null;

        $approvedSha = DB::table('deen_content_sources')->pluck('approved_sha256', 'source_key')->all();
        $rows = [];
        foreach ($this->review->sources() as $s) {
            if (($domain && $s['domain'] !== $domain) || ($status && $s['status'] !== $status)) {
                continue;
            }
            $files = $this->review->files((string) $s['key']);
            $who = fn ($p) => is_array($p) ? ($p['name'] ?? ('#' . ($p['id'] ?? ''))) : '';
            $rows[] = [
                'key' => $s['key'], 'domain' => $s['domain'], 'type' => $s['type'], 'name_ar' => $s['name_ar'], 'name_en' => $s['name_en'],
                'status' => $s['status'], 'servable' => (bool) $s['servable'], 'in_manifest' => (bool) $s['in_manifest'],
                'items' => (int) $s['items'], 'license' => (string) $s['license'], 'license_url' => (string) $s['license_url'],
                'source_url' => (string) $s['source_url'], 'attribution' => (string) $s['attribution'],
                'sha256' => (string) $s['sha256'], 'approved_sha256' => (string) ($approvedSha[$s['key']] ?? ''), 'fetched_at' => $s['fetched_at'],
                'submitted_by' => $who($s['submitted_by']), 'submitted_at' => $s['submitted_at'],
                'reviewed_by' => $who($s['reviewed_by']), 'reviewed_at' => $s['reviewed_at'],
                'approved_by' => $who($s['approved_by']), 'approved_at' => $s['approved_at'],
                'files_expected' => (int) $files['expected'], 'files_found' => (int) $files['found'],
                'review_note' => (string) $s['review_note'],
            ];
        }

        $allowed = (array) config('deen_admin.report.columns', []);

        return [
            'generated_at' => now()->toIso8601String(),
            'filters'      => ['domain' => $domain, 'status' => $status],
            'summary'      => $this->summary($rows),
            'columns'      => $allowed,
            'rows'         => array_map(fn ($r) => array_intersect_key($r, array_flip($allowed)) ?: $r, $rows),
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function summary(array $rows): array
    {
        $byStatus = array_fill_keys(DeenReview::ALL, 0);
        $byDomain = [];
        $byLicense = [];
        $incomplete = [];
        $noLicense = [];
        foreach ($rows as $r) {
            $byStatus[$r['status']] = ($byStatus[$r['status']] ?? 0) + 1;
            $byDomain[$r['domain']] = ($byDomain[$r['domain']] ?? 0) + 1;
            $lic = $r['license'] !== '' ? $r['license'] : '(none)';
            $byLicense[$lic] = ($byLicense[$lic] ?? 0) + 1;
            if ($r['license'] === '' || $r['source_url'] === '' || $r['attribution'] === '') {
                $noLicense[] = $r['key'];
            }
            if ($r['in_manifest'] && $r['files_found'] < $r['files_expected']) {
                $incomplete[] = $r['key'];
            }
        }
        ksort($byDomain);
        arsort($byLicense);

        return [
            'total' => count($rows), 'by_status' => $byStatus, 'by_domain' => $byDomain, 'by_license' => $byLicense,
            'files_incomplete' => $incomplete, 'missing_license_info' => $noLicense,
        ];
    }

    /** CSV بـ UTF-8 BOM (عشان Excel يقرا العربي) وحماية من حقن الصيغ (= + - @). */
    public function csv(array $report): string
    {
        $cols = $report['columns'] ?: array_keys($report['rows'][0] ?? []);
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, $cols);
        foreach ($report['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $v = $r[$c] ?? '';
                $v = is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v;
                $line[] = ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
            }
            fputcsv($fh, $line);
        }
        rewind($fh);
        $out = (string) stream_get_contents($fh);
        fclose($fh);

        return "\xEF\xBB\xBF" . $out;
    }
}
