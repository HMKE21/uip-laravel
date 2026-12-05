<?php
/**
 * Service: FeeStatementService
 * المطالبة المالية (Fee Statement / Invoice) بشكل احترافي: لوجو الجامعة + بيانات الطالب + جدول تفصيلي للمبلغ
 * (رسوم أساسية / خصومات بنسبها / غرامة) + جدول الأقساط + آخر موعد سداد + سياسة الغرامة + طرق الدفع + سجل الدفعات.
 *
 * نفس الـ HTML بيتعرض في المتصفح (iframe / تبويب) وبيتطبع (Ctrl+P → حفظ PDF) وبيتحوّل لـ PDF حقيقي بـ mPDF
 * (لو مش متسطّب: بنرجع لـ PdfWriter العادي عشان التنزيل ميتعطّلش). الجداول كلها table-based عشان mPDF يرسمها صح.
 *
 * @package UIPE
 */

namespace App\Services;

use App\Services\Export\PdfWriter;
use Carbon\Carbon;

class FeeStatementService
{
    private const ACCENT = '#4830F0';

    private function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function num(float $v): string
    {
        return number_format($v, 2, '.', ',');
    }

    private function when(?string $utc, bool $withTime = false): string
    {
        if (!$utc) {
            return '—';
        }
        try {
            return Carbon::parse($utc, 'UTC')->setTimezone('Africa/Cairo')->format($withTime ? 'Y-m-d H:i' : 'Y-m-d');
        } catch (\Throwable) {
            return (string) $utc;
        }
    }

    /** @return array<string,array{0:string,1:string}> */
    private function statusLabels(): array
    {
        return ['unpaid' => ['غير مسدّد', 'Unpaid'], 'partial' => ['مسدّد جزئيًا', 'Partially paid'], 'paid' => ['مسدّد بالكامل', 'Paid in full'], 'waived' => ['معفي', 'Waived']];
    }

    private function methodLabels(): array
    {
        return ['cash' => ['نقدي (الخزينة)', 'Cash (cashier)'], 'bank_transfer' => ['تحويل بنكي', 'Bank transfer'], 'instapay' => ['إنستاباي', 'InstaPay'], 'wallet' => ['محفظة إلكترونية', 'E-wallet'], 'card' => ['بطاقة', 'Card'], 'other' => ['أخرى', 'Other']];
    }

    private function css(bool $ar): string
    {
        $a = self::ACCENT;
        $dir = $ar ? 'rtl' : 'ltr';
        $al = $ar ? 'right' : 'left';
        $ol = $ar ? 'left' : 'right';
        return <<<CSS
@page { size: A4; margin: 12mm; }
* { box-sizing: border-box; }
body { font-family: 'DejaVu Sans', Tahoma, Arial, sans-serif; font-size: 10pt; color: #111827; direction: {$dir}; margin: 0; }
.st-screen { background: #eef0f4; padding: 18px; }
.st-sheet { background: #fff; max-width: 820px; margin: 0 auto; padding: 22px 26px; border: 1px solid #e5e7eb; }
table { width: 100%; border-collapse: collapse; }
td, th { text-align: {$al}; vertical-align: top; }
.st-head td { vertical-align: middle; }
.st-logo { width: 74px; height: 74px; object-fit: contain; }
.st-uni { font-size: 15pt; font-weight: bold; color: #111827; }
.st-uni-alt { font-size: 9pt; color: #6b7280; }
.st-title { text-align: {$ol}; }
.st-title b { font-size: 16pt; color: {$a}; display: block; }
.st-title span { font-size: 9pt; color: #6b7280; display: block; }
.st-rule { border: 0; border-top: 3px solid {$a}; margin: 10px 0 14px; }
.st-box { border: 1px solid #d1d5db; }
.st-box th { background: #f3f4f6; font-size: 9pt; padding: 6px 9px; border-bottom: 1px solid #d1d5db; color: #374151; }
.st-box td { padding: 5px 9px; font-size: 9.5pt; border-bottom: 1px solid #f1f5f9; }
.st-k { color: #6b7280; width: 38%; }
.st-h { font-size: 11pt; font-weight: bold; margin: 16px 0 6px; color: {$a}; }
.st-tbl th { background: {$a}; color: #fff; padding: 7px 9px; font-size: 9pt; }
.st-tbl td { padding: 6px 9px; border-bottom: 1px solid #e5e7eb; font-size: 9.5pt; }
.st-tbl .n { text-align: {$ol}; white-space: nowrap; }
.st-tbl .neg { color: #047857; }
.st-tbl .pen { color: #b91c1c; }
.st-tbl tr.tot td { background: #f3f4f6; font-weight: bold; border-top: 2px solid #111827; }
.st-tbl tr.due td { background: #fff7ed; font-weight: bold; color: #9a3412; }
.st-pill { display: inline-block; padding: 1px 8px; font-size: 8.5pt; font-weight: bold; border: 1px solid #d1d5db; }
.st-ok { color: #047857; border-color: #6ee7b7; background: #ecfdf5; }
.st-warn { color: #b45309; border-color: #fcd34d; background: #fffbeb; }
.st-bad { color: #b91c1c; border-color: #fca5a5; background: #fef2f2; }
.st-note { font-size: 8.5pt; color: #4b5563; margin: 5px 0; }
.st-key { border: 1px solid #fdba74; background: #fff7ed; padding: 8px 12px; margin: 10px 0; font-size: 10pt; }
.st-foot { margin-top: 18px; padding-top: 8px; border-top: 1px solid #d1d5db; font-size: 8pt; color: #6b7280; }
.st-sign td { padding-top: 26px; font-size: 9pt; color: #374151; text-align: center; }
@media print { .st-screen { background: #fff; padding: 0; } .st-sheet { border: 0; padding: 0; max-width: none; } }
CSS;
    }

    /** HTML كامل للمطالبة. $d = FeeService::statementData()['data'] */
    public function html(array $d, bool $ar, bool $screen = true): string
    {
        $fee = $d['fee'];
        $cur = $this->e($fee['currency'] ?? 'EGP');
        $t = fn (string $a, string $en) => $ar ? $a : $en;
        $st = $this->statusLabels()[$fee['status']] ?? $this->statusLabels()['unpaid'];
        $stClass = $fee['status'] === 'paid' ? 'st-ok' : ($fee['status'] === 'waived' ? 'st-ok' : ($fee['overdue'] ? 'st-bad' : 'st-warn'));
        $uni = $d['university'];
        $s = $d['student'];

        $o = '<!DOCTYPE html><html lang="' . ($ar ? 'ar' : 'en') . '" dir="' . ($ar ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $this->e($t('مطالبة مالية', 'Fee statement') . ' ' . $d['number']) . '</title>'
            . '<style>' . $this->css($ar) . '</style></head><body>';
        $o .= $screen ? '<div class="st-screen"><div class="st-sheet">' : '<div>';

        // ---- الهيدر: لوجو + اسم الجامعة + عنوان المستند
        $o .= '<table class="st-head"><tr>';
        $o .= '<td style="width:84px">' . ($uni['logo'] ? '<img class="st-logo" src="' . $uni['logo'] . '" alt="">' : '') . '</td>';
        $o .= '<td><div class="st-uni">' . $this->e($uni['name']) . '</div>'
            . ($uni['name_alt'] ? '<div class="st-uni-alt">' . $this->e($uni['name_alt']) . '</div>' : '')
            . '<div class="st-uni-alt">' . $this->e(trim(($uni['city'] ?? '') . ($uni['website'] ? ' · ' . $uni['website'] : ''), ' ·')) . '</div></td>';
        $o .= '<td class="st-title" style="width:230px"><b>' . $this->e($t('مطالبة مالية', 'FEE STATEMENT')) . '</b>'
            . '<span>' . $this->e($t('رقم المطالبة: ', 'No. ')) . $this->e($d['number']) . '</span>'
            . '<span>' . $this->e($t('تاريخ الإصدار: ', 'Issued: ')) . $this->when($d['issued_at']) . '</span>'
            . '<span class="st-pill ' . $stClass . '">' . $this->e($st[$ar ? 0 : 1]) . ($fee['overdue'] && $fee['status'] !== 'paid' ? ' · ' . $this->e($t('متأخر', 'Overdue')) : '') . '</span></td>';
        $o .= '</tr></table><hr class="st-rule">';

        // ---- بيانات الطالب + بيانات المطالبة (عمودين)
        $kv = function (array $rows): string {
            $h = '<table>';
            foreach ($rows as [$k, $v]) {
                if ($v === null || $v === '') {
                    continue;
                }
                $h .= '<tr><td class="st-k">' . $this->e($k) . '</td><td><b>' . $this->e($v) . '</b></td></tr>';
            }
            return $h . '</table>';
        };
        $o .= '<table><tr><td style="width:49%"><table class="st-box"><tr><th>' . $this->e($t('بيانات الطالب', 'Student')) . '</th></tr><tr><td>'
            . $kv([[$t('الاسم', 'Name'), $s['name']], [$t('الرقم الجامعي', 'Student no.'), $s['number']], [$t('الكلية', 'Faculty'), $s['faculty']], [$t('القسم', 'Department'), $s['department']], [$t('الفرقة', 'Year'), $s['year']]])
            . '</td></tr></table></td><td style="width:2%"></td><td style="width:49%"><table class="st-box"><tr><th>' . $this->e($t('بيانات المطالبة', 'Statement details')) . '</th></tr><tr><td>'
            . $kv([[$t('البند', 'Item'), $fee['name']], [$t('الساعات المعتمدة', 'Credit hours'), $fee['hours'] !== null ? (string) $fee['hours'] : null],
                [$t('خطة السداد', 'Payment plan'), $fee['plan_name'] ?: $t('دفعة واحدة', 'Single payment')], [$t('آخر موعد للسداد', 'Final due date'), $this->when($d['last_due_at'], true)]])
            . '</td></tr></table></td></tr></table>';
        if (!empty($fee['description'])) {
            $o .= '<p class="st-note">' . $this->e($fee['description']) . '</p>';
        }

        // ---- جدول التكاليف التفصيلي
        $o .= '<div class="st-h">' . $this->e($t('تفاصيل التكلفة', 'Cost breakdown')) . '</div>';
        $o .= '<table class="st-tbl"><tr><th style="width:42px">#</th><th>' . $this->e($t('البند', 'Description')) . '</th><th style="width:90px">' . $this->e($t('الأساس', 'Basis')) . '</th><th class="n" style="width:130px">' . $this->e($t('المبلغ', 'Amount') . " ($cur)") . '</th></tr>';
        $i = 0;
        foreach (($fee['lines'] ?: [['kind' => 'base', 'label' => $fee['name'], 'amount' => $fee['amount']]]) as $ln) {
            $i++;
            $cls = $ln['kind'] === 'discount' ? 'neg' : ($ln['kind'] === 'penalty' ? 'pen' : '');
            $amount = (float) $ln['amount'];
            $label = $ln['label'] ?? $fee['name'];
            if ($ln['kind'] === 'discount') {
                $label = $t('خصم: ', 'Discount: ') . $label;
            }
            $o .= '<tr><td>' . $i . '</td><td>' . $this->e($label) . (!empty($ln['note']) ? '<div class="st-note">' . $this->e($ln['note']) . '</div>' : '') . '</td>'
                . '<td>' . $this->e($ln['basis'] ?? '—') . '</td>'
                . '<td class="n ' . $cls . '">' . ($amount < 0 ? '- ' : '') . $this->num(abs($amount)) . '</td></tr>';
        }
        $o .= '<tr class="tot"><td colspan="3">' . $this->e($t('الإجمالي المستحق', 'Total payable')) . '</td><td class="n">' . $this->num((float) $fee['amount']) . '</td></tr>';
        $o .= '<tr><td colspan="3">' . $this->e($t('المدفوع حتى الآن', 'Paid to date')) . '</td><td class="n neg">' . $this->num((float) $fee['paid']) . '</td></tr>';
        $o .= '<tr class="due"><td colspan="3">' . $this->e($t('المتبقي', 'Balance due')) . '</td><td class="n">' . $this->num((float) $fee['balance']) . ' ' . $cur . '</td></tr></table>';
        if ($fee['discount'] > 0) {
            $o .= '<p class="st-note">' . $this->e($t('إجمالي الخصومات المطبّقة: ', 'Total discounts applied: ')) . $this->num((float) $fee['discount']) . ' ' . $cur
                . ($fee['gross'] > 0 ? ' (' . $this->e($t('من إجمالي ', 'of ')) . $this->num((float) $fee['gross']) . ')' : '') . '</p>';
        }

        // ---- جدول الأقساط
        if (!empty($fee['installments'])) {
            $o .= '<div class="st-h">' . $this->e($t('جدول الأقساط', 'Installment schedule')) . '</div>';
            $o .= '<table class="st-tbl"><tr><th style="width:42px">#</th><th>' . $this->e($t('موعد الاستحقاق', 'Due date')) . '</th><th class="n">' . $this->e($t('قيمة القسط', 'Amount')) . '</th><th class="n">' . $this->e($t('المسدّد', 'Paid')) . '</th><th class="n">' . $this->e($t('المتبقي', 'Balance')) . '</th><th>' . $this->e($t('الحالة', 'Status')) . '</th></tr>';
            foreach ($fee['installments'] as $in) {
                $is = $this->statusLabels()[$in['status']] ?? $this->statusLabels()['unpaid'];
                $o .= '<tr><td>' . (int) $in['seq'] . '</td><td>' . $this->when($in['due_at'], true) . '</td><td class="n">' . $this->num((float) $in['amount']) . '</td><td class="n">' . $this->num((float) $in['paid']) . '</td><td class="n">' . $this->num((float) $in['balance']) . '</td>'
                    . '<td>' . $this->e($is[$ar ? 0 : 1]) . ($in['overdue'] ? ' · <span class="pen">' . $this->e($t('متأخر', 'Overdue')) . '</span>' : '') . '</td></tr>';
            }
            $o .= '</table>';
        }

        // ---- آخر موعد + سياسة الغرامة
        $o .= '<div class="st-key"><b>' . $this->e($t('آخر موعد للسداد: ', 'Final payment deadline: ')) . $this->when($d['last_due_at'], true) . '</b>'
            . ($d['late_policy_text'] ? '<br>' . $this->e($d['late_policy_text']) : '<br>' . $this->e($t('لا توجد غرامة تأخير على هذا البند.', 'No late fee applies to this item.'))) . '</div>';

        // ---- طرق الدفع
        $o .= '<div class="st-h">' . $this->e($t('طرق الدفع', 'How to pay')) . '</div>';
        if (!empty($d['methods'])) {
            $ml = $this->methodLabels();
            $o .= '<table class="st-tbl"><tr><th>' . $this->e($t('الطريقة', 'Method')) . '</th><th>' . $this->e($t('اسم الحساب', 'Account name')) . '</th><th>' . $this->e($t('رقم الحساب / المحفظة', 'Account / wallet no.')) . '</th><th>' . $this->e($t('تعليمات', 'Instructions')) . '</th></tr>';
            foreach ($d['methods'] as $m) {
                $o .= '<tr><td><b>' . $this->e($m['label'] ?: ($ml[$m['kind']][$ar ? 0 : 1] ?? $m['kind'])) . '</b><div class="st-note">' . $this->e($ml[$m['kind']][$ar ? 0 : 1] ?? $m['kind']) . '</div></td>'
                    . '<td>' . $this->e($m['account_name'] ?: '—') . '</td><td dir="ltr" style="text-align:' . ($ar ? 'right' : 'left') . '">' . $this->e($m['account_number'] ?: '—') . '</td><td>' . $this->e($m['instructions'] ?: '—') . '</td></tr>';
            }
            $o .= '</table>';
        } else {
            $o .= '<p class="st-note">' . $this->e($t('السداد نقدًا بخزينة الجامعة / الكلية.', 'Pay in cash at the university / faculty cashier.')) . '</p>';
        }
        $o .= '<p class="st-note">' . $this->e($t('بعد التحويل ارفع صورة الإيصال من صفحة «المصاريف» في بوابة الطالب مع رقم المرجع، وسيتم تأكيد الدفعة من الإدارة وإصدار إيصال رسمي. الدفع النقدي يتم بالخزينة ويسجّله الموظف.', 'After transferring, upload the receipt image with the reference number from the "Fees" page of the student portal; the office will confirm it and issue an official receipt. Cash is paid at the cashier and recorded by staff.')) . '</p>';

        // ---- سجل الدفعات
        if (!empty($d['payments'])) {
            $ml = $this->methodLabels();
            $o .= '<div class="st-h">' . $this->e($t('الدفعات المؤكدة', 'Confirmed payments')) . '</div>';
            $o .= '<table class="st-tbl"><tr><th>' . $this->e($t('التاريخ', 'Date')) . '</th><th>' . $this->e($t('رقم الإيصال', 'Receipt no.')) . '</th><th>' . $this->e($t('الطريقة', 'Method')) . '</th><th>' . $this->e($t('المرجع', 'Reference')) . '</th><th class="n">' . $this->e($t('المبلغ', 'Amount')) . '</th></tr>';
            foreach ($d['payments'] as $p) {
                $o .= '<tr><td>' . $this->when($p['date']) . '</td><td>' . $this->e($p['receipt_no'] ?: '—') . '</td><td>' . $this->e($ml[$p['method']][$ar ? 0 : 1] ?? $p['method']) . '</td><td>' . $this->e($p['reference'] ?: '—') . '</td><td class="n">' . $this->num((float) $p['amount']) . '</td></tr>';
            }
            $o .= '</table>';
        }

        $o .= '<table class="st-sign"><tr><td>' . $this->e($t('ختم / توقيع الشؤون المالية', 'Finance office stamp / signature')) . '<br><br>__________________</td><td>' . $this->e($t('توقيع الطالب', 'Student signature')) . '<br><br>__________________</td></tr></table>';
        $o .= '<div class="st-foot">' . $this->e($t('مستند صادر إلكترونيًا بتاريخ ', 'Electronically generated on ')) . $this->when($d['generated_at'], true) . ' · ' . $this->e($d['number'])
            . ' · ' . $this->e($t('المبالغ بالعملة: ', 'Amounts in ')) . $cur . '</div>';
        $o .= $screen ? '</div></div>' : '</div>';
        return $o . '</body></html>';
    }

    /** PDF حقيقي بـ mPDF (RTL + لوجو). لو mPDF مش موجود → ملخّص بـ PdfWriter. @return string مسار الملف */
    public function pdf(array $d, bool $ar): string
    {
        $dir = storage_path('app/tmp');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir . '/statement_' . preg_replace('/[^A-Za-z0-9_-]/', '', $d['number']) . '_' . date('Ymd_His') . '.pdf';
        if (class_exists(\Mpdf\Mpdf::class)) {
            try {
                $mpdf = new \Mpdf\Mpdf([
                    'mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 14,
                    'default_font' => 'dejavusans', 'default_font_size' => 10, 'autoScriptToLang' => true, 'autoLangToFont' => true,
                    'tempDir' => is_dir(storage_path('app/mpdf')) || @mkdir(storage_path('app/mpdf'), 0775, true) ? storage_path('app/mpdf') : sys_get_temp_dir(),
                ]);
                $mpdf->SetTitle($d['number']);
                $mpdf->SetCreator('Unified Integrated Platform Ecosystem');
                if ($ar) {
                    $mpdf->SetDirectionality('rtl');
                }
                $mpdf->WriteHTML($this->html($d, $ar, false));
                $mpdf->Output($path, \Mpdf\Output\Destination::FILE);
                return $path;
            } catch (\Throwable $e) {
                @error_log('[FeeStatement] mPDF failed: ' . $e->getMessage());
            }
        }
        $fee = $d['fee'];
        $rows = [];
        foreach ($fee['lines'] as $ln) {
            $rows[] = [$ln['label'] . (!empty($ln['basis']) ? ' (' . $ln['basis'] . ')' : ''), number_format((float) $ln['amount'], 2) . ' ' . $fee['currency']];
        }
        $rows[] = [$ar ? 'الإجمالي' : 'Total', number_format((float) $fee['amount'], 2)];
        $rows[] = [$ar ? 'المدفوع' : 'Paid', number_format((float) $fee['paid'], 2)];
        $rows[] = [$ar ? 'المتبقي' : 'Balance', number_format((float) $fee['balance'], 2)];
        $rows[] = [$ar ? 'آخر موعد للسداد' : 'Final due date', $this->when($d['last_due_at'], true)];
        PdfWriter::writeTable($path, ($ar ? 'مطالبة مالية ' : 'Fee statement ') . $d['number'] . ' — ' . $d['student']['name'], [$ar ? 'البند' : 'Item', $ar ? 'المبلغ' : 'Amount'], $rows, $ar);
        return $path;
    }
}
