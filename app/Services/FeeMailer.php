<?php

namespace App\Services;

use App\Services\Comms\CommNotifier;
use App\Services\Comms\CommTemplateService;
use App\Services\Comms\OtpDelivery;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * إيميلات المصاريف للطلاب: مصروفات جديدة · تذكير قبل الاستحقاق · تأخير + غرامة · تأكيد دفع · رفض إخطار.
 * كل رسالة فيها المبلغ والتفصيل وموعد الاستحقاق (بتوقيت القاهرة) وطرق الدفع وزر لصفحة المصاريف.
 * (البند 3) الإرسال بيعدّي على بوابة الاتصالات (CommNotifier::toUser): الإيميل بالقالب القائم + SMS مختصر لمن فعّله
 * (تفضيلات المستخدم، فئة fees) أو لو الأدمن ضابط وضع الغرض fees على sms/both — برقم متوثّق ومزوّد متظبط بس، وإلا إيميل زي الأول.
 * الإرسال بيتأجّل لبعد الرد على الطلب (أو فورًا لو الأمر من الـ CLI) عشان إصدار لمئات الطلاب ميبطّأش الصفحة،
 * وأي فشل بيتسجّل في الـ log من غير ما يكسر العملية.
 */
class FeeMailer
{
    private const TZ = 'Africa/Cairo';

    public function __construct(private MailService $mail, private FeePricingService $pricing)
    {
    }

    private function later(callable $fn): void
    {
        if (app()->runningInConsole()) {
            $this->safe($fn);
            return;
        }
        app()->terminating(fn () => $this->safe($fn));
    }

    private function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Log::warning('FeeMailer failed: ' . $e->getMessage());
        }
    }

    private function frontend(string $path): string
    {
        return rtrim((string) (config('app.frontend_url') ?: config('app.url', 'http://localhost')), '/') . $path;
    }

    private function fmtMoney(float $v, string $cur): string
    {
        return number_format($v, 2) . ' ' . $cur;
    }

    private function fmtDue(?int $ts, bool $ar): string
    {
        if (!$ts) {
            return $ar ? 'غير محدد' : 'Not set';
        }
        $c = Carbon::createFromTimestampUTC($ts)->setTimezone(self::TZ);
        return $c->format('Y-m-d h:i A') . ($ar ? ' (بتوقيت القاهرة)' : ' (Cairo time)');
    }

    /** @return array{0:object,1:object,2:string,3:string,4:int}|null [fee, item, email, name, userId] */
    private function load(int $feeId): ?array
    {
        $f = DB::table('student_fees')->where('id', $feeId)->first();
        if (!$f) {
            return null;
        }
        $item = DB::table('fee_items')->where('id', $f->fee_item_id)->first();
        $row = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->where('s.id', $f->student_id)->first(['u.id as user_id', 'u.email', 'u.full_name']);
        if (!$item || !$row || !$row->email) {
            return null;
        }
        return [$f, $item, (string) $row->email, (string) ($row->full_name ?: ''), (int) $row->user_id];
    }

    /** @return array<int,array{label:string,value:string}> */
    private function breakdown(int $feeId, string $cur, bool $ar): array
    {
        $rows = [];
        foreach (DB::table('fee_lines')->where('student_fee_id', $feeId)->orderBy('id')->get() as $ln) {
            $m = $ln->meta ? json_decode($ln->meta, true) : [];
            $label = match ($ln->kind) {
                'base' => ($m['part'] ?? '') === 'credit'
                    ? ($ar ? "رسوم {$m['hours']} ساعة × {$m['rate']}" : "{$m['hours']} credit hours × {$m['rate']}")
                    : ($ar ? 'الرسوم الأساسية' : 'Base fee'),
                'discount' => ($ar ? 'خصم: ' : 'Discount: ') . $ln->label,
                'penalty' => $ar ? 'غرامة تأخير' : 'Late fee',
                default => $ln->label ?: ($ar ? 'تعديل' : 'Adjustment'),
            };
            $rows[] = ['label' => $label, 'value' => $this->fmtMoney((float) $ln->amount, $cur)];
        }
        return $rows;
    }

    /** @return array<int,array{label:string,value:string}> */
    private function methods(object $item, bool $ar): array
    {
        $ids = $item->method_ids ? (array) json_decode($item->method_ids, true) : null;
        $q = DB::table('fee_methods')->where('university_id', $item->university_id)->where('active', true)
            ->where(fn ($w) => $w->whereNull('faculty_id')->when($item->faculty_id, fn ($x) => $x->orWhere('faculty_id', $item->faculty_id)))
            ->orderBy('sort_order')->orderBy('id');
        if ($ids) {
            $q->whereIn('id', $ids);
        }
        $out = [];
        foreach ($q->limit(6)->get() as $m) {
            $parts = array_filter([$m->account_name, $m->account_number, $m->instructions]);
            $out[] = ['label' => ($ar ? 'طريقة الدفع: ' : 'Pay via: ') . $m->label, 'value' => $parts ? implode(' — ', $parts) : '—'];
        }
        return $out;
    }

    private function latePolicyLine(object $item, bool $ar): ?string
    {
        $t = $item->late_type ?? 'none';
        if ($t === 'none' || (float) $item->late_value <= 0) {
            return null;
        }
        $v = rtrim(rtrim(number_format((float) $item->late_value, 2, '.', ''), '0'), '.');
        $cur = $item->currency ?: 'EGP';
        $grace = (int) $item->grace_days;
        $g = $grace ? ($ar ? " بعد مهلة {$grace} يوم" : " after a {$grace}-day grace period") : '';
        return match ($t) {
            'fixed' => $ar ? "غرامة تأخير ثابتة {$v} {$cur}{$g}." : "A fixed late fee of {$v} {$cur} applies{$g}.",
            'percent' => $ar ? "غرامة تأخير {$v}% من المبلغ{$g}." : "A late fee of {$v}% applies{$g}.",
            'per_day' => $ar ? "غرامة تأخير {$v} {$cur} عن كل يوم{$g}." : "A late fee of {$v} {$cur} per day applies{$g}.",
            'per_week' => $ar ? "غرامة تأخير {$v} {$cur} عن كل أسبوع{$g}." : "A late fee of {$v} {$cur} per week applies{$g}.",
            default => null,
        };
    }

    private function dueTsOf(object $f, object $item): ?int
    {
        return $this->pricing->dueTs((object) ['f_due_at' => $f->due_at, 'due_at' => $item->due_at, 'due_on' => $f->due_on ?: $item->due_on]);
    }

    private function send(int $feeId, string $kind, ?string $extra = null): void
    {
        $ctx = $this->load($feeId);
        if (!$ctx) {
            return;
        }
        [$f, $item, $email, $name, $userId] = $ctx;
        if (!$item->send_email && in_array($kind, ['issued', 'reminder'], true)) {
            return;
        }
        $ar = true;
        $cur = $item->currency ?: 'EGP';
        $balance = max(0, (float) $f->amount - (float) $f->paid_amount);
        $dueTs = $this->dueTsOf($f, $item);
        $lines = [];
        $meta = [];
        $variant = 'info';
        $itemName = mb_substr((string) $item->name, 0, 40);
        $smsDue = $dueTs ? Carbon::createFromTimestampUTC($dueTs)->setTimezone(self::TZ)->format('Y-m-d') : 'غير محدد';
        $smsText = null;
        $smsVars = ['item' => $itemName];   // البند 4: متغيرات قالب fees.{kind}
        $priority = 'normal';

        switch ($kind) {
            case 'issued':
                $subject = "مصروفات جديدة: {$item->name}";
                $heading = "أهلاً {$name}";
                $lines[] = "تم إصدار مستحق جديد عليك: «{$item->name}». التفاصيل والمطلوب سداده في الأسفل.";
                $meta = array_merge($this->breakdown($f->id, $cur, $ar), [
                    ['label' => 'الإجمالي المطلوب', 'value' => $this->fmtMoney((float) $f->amount, $cur)],
                    ['label' => 'آخر موعد للسداد', 'value' => $this->fmtDue($dueTs, $ar)],
                ]);
                $smsText = "UIPE: مصروفات جديدة «{$itemName}» بقيمة " . $this->fmtMoney((float) $f->amount, $cur) . ". آخر موعد: {$smsDue}.";
                $smsVars += ['amount' => $this->fmtMoney((float) $f->amount, $cur), 'due' => $smsDue];
                break;
            case 'reminder':
                $subject = "تذكير بسداد المصروفات: {$item->name}";
                $heading = "تذكير يا {$name}";
                $lines[] = "اقترب موعد سداد «{$item->name}». المتبقي عليك " . $this->fmtMoney($balance, $cur) . '.';
                $meta = [['label' => 'آخر موعد للسداد', 'value' => $this->fmtDue($dueTs, $ar)], ['label' => 'المتبقي', 'value' => $this->fmtMoney($balance, $cur)]];
                $smsText = "UIPE: تذكير بسداد «{$itemName}». المتبقي " . $this->fmtMoney($balance, $cur) . ". آخر موعد: {$smsDue}.";
                $smsVars += ['balance' => $this->fmtMoney($balance, $cur), 'due' => $smsDue];
                $priority = 'high';
                break;
            case 'overdue':
                $subject = "تأخر سداد المصروفات: {$item->name}";
                $heading = "مصروفات متأخرة";
                $hasPenalty = DB::table('fee_lines')->where('student_fee_id', $f->id)->where('kind', 'penalty')->exists();
                $lines[] = $hasPenalty
                    ? "فات موعد سداد «{$item->name}» وتم تطبيق غرامة التأخير. سدّد في أقرب وقت لتجنّب زيادتها."
                    : "فات موعد سداد «{$item->name}». سدّد في أقرب وقت.";
                $meta = array_merge($this->breakdown($f->id, $cur, $ar), [['label' => 'المتبقي دلوقتي', 'value' => $this->fmtMoney($balance, $cur)]]);
                $smsText = "UIPE: تأخر سداد «{$itemName}». المتبقي " . $this->fmtMoney($balance, $cur) . '. سدّد في أقرب وقت لتجنّب زيادة الغرامة.';
                $smsVars += ['balance' => $this->fmtMoney($balance, $cur)];
                $priority = 'high';
                break;
            case 'confirmed':
                $subject = "تم تأكيد دفعتك: {$item->name}";
                $heading = 'تم استلام دفعتك';
                $lines[] = "تم تأكيد دفعتك على «{$item->name}». " . ($balance > 0 ? 'المتبقي ' . $this->fmtMoney($balance, $cur) . '.' : 'تم سداد المستحق بالكامل.') . ' الإيصال متاح للتحميل من صفحة المصاريف.';
                $meta = [['label' => 'المبلغ المؤكَّد', 'value' => (string) $extra], ['label' => 'المتبقي', 'value' => $this->fmtMoney($balance, $cur)]];
                $smsText = "UIPE: تم تأكيد دفعتك على «{$itemName}» ({$extra}). " . ($balance > 0 ? 'المتبقي ' . $this->fmtMoney($balance, $cur) . '.' : 'تم السداد بالكامل.');
                $smsVars += ['extra' => (string) $extra, 'balance_note' => $balance > 0 ? 'المتبقي ' . $this->fmtMoney($balance, $cur) . '.' : 'تم السداد بالكامل.'];
                break;
            case 'rejected':
                $subject = "تم رفض إخطار الدفع: {$item->name}";
                $heading = 'إخطار الدفع مرفوض';
                $lines[] = "تم رفض إخطار الدفع الخاص بـ «{$item->name}». راجع السبب وأعد الإرسال.";
                $meta = [['label' => 'السبب', 'value' => (string) $extra]];
                $smsText = "UIPE: تم رفض إخطار الدفع لـ «{$itemName}». السبب: " . mb_substr((string) $extra, 0, 60) . '. راجع صفحة المصاريف.';
                $smsVars += ['reason' => mb_substr((string) $extra, 0, 60)];
                $priority = 'high';
                break;
            default:
                return;
        }

        if (in_array($kind, ['issued', 'reminder', 'overdue', 'rejected'], true)) {
            if ($line = $this->latePolicyLine($item, $ar)) {
                $lines[] = $line;
            }
            $meta = array_merge($meta, $this->methods($item, $ar));
        }

        // البند 4: نص الـ SMS من القالب (جامعة ← عام ← افتراضي). لو القالب مش متاح بنكمّل بالنص المكتوب فوق.
        $tpl = app(CommTemplateService::class)->smsFor('fees.' . $kind, 'ar', $smsVars, OtpDelivery::universityIdFor((int) $userId));
        if ($tpl !== null) {
            $smsText = $tpl;
        }

        $button = ['label' => 'فتح صفحة المصاريف', 'url' => $this->frontend('/student/fees')];
        app(CommNotifier::class)->toUser(
            $userId, 'fees', 'fees', 'ar', $smsText,
            fn () => (bool) $this->mail->sendFeeEmail($email, $subject, $heading, $lines, $button, $meta, 'ar'),
            $priority, $email, $name, templateKey: 'fees.' . $kind,
        );
    }

    // ---------------------------------------------------------------- public (deferred)

    /** @param array<int,int> $feeIds */
    public function issued(array $feeIds): void
    {
        $this->later(function () use ($feeIds) {
            foreach ($feeIds as $id) {
                $this->safe(function () use ($id) {
                    $this->send($id, 'issued');
                    DB::table('student_fees')->where('id', $id)->update(['issued_email_at' => now()]);
                });
            }
        });
    }

    public function confirmed(int $feeId, float $amount): void
    {
        $cur = (string) (DB::table('fee_items as i')->join('student_fees as f', 'f.fee_item_id', '=', 'i.id')->where('f.id', $feeId)->value('i.currency') ?: 'EGP');
        $this->later(fn () => $this->send($feeId, 'confirmed', $this->fmtMoney($amount, $cur)));
    }

    public function rejected(int $feeId, string $reason): void
    {
        $this->later(fn () => $this->send($feeId, 'rejected', $reason));
    }

    /** للـ scheduler: تذكير قبل الاستحقاق (remind_days) + إيميل التأخير (مرة واحدة). بيرجّع عدد الرسائل. */
    public function dispatchDue(): int
    {
        $n = 0;
        $now = time();
        $rows = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->whereIn('f.status', ['unpaid', 'partial'])->whereNull('f.reminder_sent_at')->where('i.send_email', true)->where('i.remind_days', '>', 0)
            ->whereNotNull('f.due_at')  // المستحقات القديمة (من غير موعد بالدقيقة) مبتبعتش إيميلات تلقائي
            ->get(['f.id', 'f.due_at as f_due_at', 'i.due_at', 'f.due_on', 'i.remind_days']);
        foreach ($rows as $r) {
            $ts = $this->pricing->dueTs($r);
            if ($ts && $ts > $now && $ts - $now <= ((int) $r->remind_days) * 86400) {
                $this->safe(function () use ($r) {
                    $this->send((int) $r->id, 'reminder');
                    DB::table('student_fees')->where('id', $r->id)->update(['reminder_sent_at' => now()]);
                });
                $n++;
            }
        }
        // إيميل التأخير: مرة واحدة لكل مستحق فات موعده (مع ذكر الغرامة لو اتطبّقت).
        $late = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->whereIn('f.status', ['unpaid', 'partial'])->whereNull('f.overdue_sent_at')->where('i.send_email', true)->whereNotNull('f.due_at')
            ->get(['f.id', 'f.due_at as f_due_at', 'i.due_at', 'f.due_on']);
        foreach ($late as $r) {
            $ts = $this->pricing->dueTs($r);
            if ($ts && $ts < $now) {
                $this->safe(function () use ($r) {
                    $this->send((int) $r->id, 'overdue');
                    DB::table('student_fees')->where('id', $r->id)->update(['overdue_sent_at' => now()]);
                });
                $n++;
            }
        }
        return $n;
    }
}
