<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * كروت الهوية الجامعية (طلاب + هيئة تدريس/معيدين/عمداء/إداريين):
 *
 *  - id_card_settings : إعداد الجامعة (تصميم holo + رسوم البدل + نصوص) + override لكل كلية (لون مميز ورسوم).
 *  - user_profile_photos : صورة 4×6 (400×600) متولّدة من الصورة الشخصية لكل طالب/عضو (id_photo_path/id_photo_src).
 *  - student_id_cards : الطلاب النشطين = كارت مطبوع ساري (أغلبهم) / جاهز للطباعة / منتظر السداد (بدل فاقد/تالف/مسروق + مطالبة رسوم)
 *                       / بدل مسدّد ومطبوع (والقديم ملغي) / كروت سنة سابقة ملغية؛ الخريجين = كارت منتهي؛ الموقوفين/المفصولين = كارت ملغي.
 *  - staff_id_cards : كل أعضاء هيئة التدريس والمعيدين والعمداء والإداريين (مطبوع / جاهز / بدل فاقد).
 *
 * بيشتغل بعد DemoPaymentsSeeder. آمن للإعادة (بيتخطّى لو الكروت موجودة).
 */
class DemoIdCardsSeeder extends Seeder
{
    private int $uniId = 0;
    private int $uniUserId = 0;
    private string $label = '';
    private Carbon $now;

    /** @var array<int,array> faculty_id => [id, user_id, ar, color, accent] */
    private array $facs = [];
    /** @var array<int,array> faculty_id => settings */
    private array $cfg = [];
    private array $paymentMethods = ['cash' => 35, 'instapay' => 30, 'bank_transfer' => 20, 'wallet' => 15];

    private array $st = [
        'photos' => 0, 'printed' => 0, 'ready' => 0, 'awaiting' => 0, 'void' => 0, 'expired' => 0, 'paid_repl' => 0,
        'fees' => 0, 'staff_printed' => 0, 'staff_ready' => 0, 'staff_void' => 0,
    ];

    private const PALETTE = [
        ['#0f4c81', '#c9a227'], ['#9d1c31', '#d4a017'], ['#0f766e', '#e0a526'], ['#5b21b6', '#d9a441'], ['#b45309', '#1f4e79'],
    ];

    public function run(): void
    {
        DemoKit::seed(20262011);
        DemoKit::flush();
        $this->command?->info('▶ Demo ID Cards: كروت الهوية للطلاب والهيئة + صور 4×6 + بدل الفاقد');

        foreach (['id_card_settings', 'student_id_cards', 'staff_id_cards'] as $t) {
            if (!DemoKit::has($t)) {
                $this->command?->error("جدول {$t} غير موجود — شغّل php artisan migrate الأول.");

                return;
            }
        }
        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        if (!$uni) {
            $this->command?->error('حساب الجامعة غير موجود — شغّل DemoCoreSeeder الأول.');

            return;
        }
        $this->uniUserId = (int) $uni->id;
        $this->uniId = (int) DB::table('universities')->where('user_id', $uni->id)->value('id');
        if (DB::table('student_id_cards')->where('university_id', $this->uniId)->exists()) {
            $this->command?->warn('كروت الهوية الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }
        if (!DB::table('students')->where('university_id', $this->uniId)->exists()) {
            $this->command?->error('مفيش طلاب — شغّل DemoCoreSeeder الأول.');

            return;
        }

        $this->now = Carbon::now();
        $y = (int) $this->now->format('Y');
        $start = ((int) $this->now->format('n')) >= 8 ? $y : $y - 1;
        $this->label = $start . '/' . ($start + 1);

        DB::transaction(function () {
            $this->seedSettings();
            foreach ($this->facs as $fid => $f) {
                $this->seedStudents($fid, $f);
                $this->seedStaff($fid, $f);
            }
            $this->seedUniversityStaff();
        });

        $s = $this->st;
        $this->command?->info(sprintf(
            '✓ صور 4×6: %d | كروت طلاب: مطبوع %d · جاهز %d · منتظر سداد %d · ملغي %d · منتهي %d | بدل مسدّد %d | مطالبات رسوم %d | كروت هيئة: مطبوع %d · جاهز %d · ملغي %d',
            $s['photos'], $s['printed'], $s['ready'], $s['awaiting'], $s['void'], $s['expired'], $s['paid_repl'], $s['fees'],
            $s['staff_printed'], $s['staff_ready'], $s['staff_void']
        ));
    }

    // ───────────────────────────── settings ─────────────────────────────

    private function seedSettings(): void
    {
        $now = DemoKit::now();
        DemoKit::insert('id_card_settings', [
            'university_id' => $this->uniId, 'faculty_id' => null,
            'first_issue_fee' => 0, 'lost_fee' => 150, 'damaged_fee' => 100, 'stolen_fee' => 150,
            'require_payment' => 1, 'payment_due_days' => 7, 'validity_years' => 1,
            'primary_color' => '#0f4c81', 'accent_color' => '#c9a227',
            'back_text_ar' => 'هذا الكارت ملك للجامعة ويُستخدم لإثبات شخصية حامله داخل الحرم الجامعي. في حال العثور عليه يُرجى تسليمه لإدارة الجامعة.',
            'back_text_en' => 'This card is the property of the university and identifies its holder on campus. If found, please return it to the university administration.',
            'return_address' => 'إدارة شئون الطلاب - المبنى الإداري - الحرم الجامعي الرئيسي',
            'require_academic_year' => 1, 'card_design' => 'holo',
            'design_opts' => json_encode([
                'short_name' => 'UIPE', 'tagline_en' => 'University Integrated Platform', 'tagline_ar' => 'المنصة الجامعية المتكاملة',
                'slogan' => 'Knowledge · Integrity · Excellence', 'website' => 'www.uipe.com', 'email' => 'info@uipe.com',
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $i = 0;
        foreach (DemoCatalog::faculties() as $key => $f) {
            $row = DB::table('faculties')->where('university_id', $this->uniId)->where('code', $f['code'])->first(['id', 'user_id']);
            if (!$row) {
                continue;
            }
            [$c1, $c2] = self::PALETTE[$i % count(self::PALETTE)];
            $i++;
            $lost = $key === 'dent' || $key === 'med' ? 200 : 150;
            $fac = [
                'id' => (int) $row->id, 'user_id' => (int) ($row->user_id ?: $this->uniUserId), 'ar' => $f['ar'], 'key' => $key,
                'color' => $c1, 'accent' => $c2, 'lost' => $lost, 'damaged' => (int) ($lost * 2 / 3), 'stolen' => $lost,
            ];
            $this->facs[$fac['id']] = $fac;
            DemoKit::insert('id_card_settings', [
                'university_id' => $this->uniId, 'faculty_id' => $fac['id'],
                'first_issue_fee' => 0, 'lost_fee' => $fac['lost'], 'damaged_fee' => $fac['damaged'], 'stolen_fee' => $fac['stolen'],
                'require_payment' => 1, 'payment_due_days' => 7, 'validity_years' => 1,
                'primary_color' => $c1, 'accent_color' => $c2, 'require_academic_year' => 1,
                'return_address' => 'شئون الطلاب - ' . $f['ar'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    // ───────────────────────────── photos ─────────────────────────────

    /** صورة 4×6 للمستخدم (user_profile_photos) — بترجع المسار أو null. */
    private function photo(int $userId, ?string $avatar, array &$buf): ?string
    {
        if (!$avatar) {
            return null;
        }
        $id = DemoAvatar::idPhoto($avatar);
        if (!$id) {
            return null;
        }
        $buf[] = [
            'user_id' => $userId, 'original_path' => $avatar, 'id_photo_path' => $id, 'id_photo_src' => $avatar,
            'updated_at' => DemoKit::now(),
        ];
        $this->st['photos']++;

        return $id;
    }

    // ───────────────────────────── students ─────────────────────────────

    private function seedStudents(int $fid, array $f): void
    {
        $rows = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.university_id', $this->uniId)->where('s.faculty_id', $fid)
            ->orderBy('s.id')
            ->get(['s.id', 's.user_id', 's.student_number', 's.academic_year', 's.academic_status', 's.faculty', 's.department',
                'u.full_name', 'u.avatar_path']);

        $photos = [];
        $cards = [];
        $feeSpecs = [];   // مطالبات الرسوم اللي لازم تتكتب بعد الكروت
        $nextCard = DemoKit::nextId('student_id_cards');
        $prevLabel = ($this->startYear() - 1) . '/' . $this->startYear();

        foreach ($rows as $s) {
            $this->photo((int) $s->user_id, $s->avatar_path, $photos);
            $status = (string) $s->academic_status;
            $snap = json_encode([
                'name' => $s->full_name, 'student_number' => $s->student_number, 'faculty' => $f['ar'], 'department' => $s->department,
                'academic_year' => $s->academic_year,
            ], JSON_UNESCAPED_UNICODE);

            if ($status === 'graduated') {
                // كارت قديم منتهي الصلاحية (طُبع قبل التخرج)
                $printed = $this->now->copy()->subMonths(mt_rand(8, 20))->subDays(mt_rand(0, 25));
                $cards[] = $this->card($nextCard++, $fid, $s, 'initial', 'printed', $prevLabel, $printed, $snap, null, ['valid_until' => $printed->copy()->addYear()->format('Y-m-d')]);
                $this->st['printed']++;
                $this->st['expired']++;
                continue;
            }
            if (in_array($status, ['suspended', 'withdrawn', 'dismissed'], true)) {
                $printed = $this->now->copy()->subMonths(mt_rand(2, 10))->subDays(mt_rand(0, 25));
                $cards[] = $this->card($nextCard++, $fid, $s, 'initial', 'void', $prevLabel, $printed, $snap, null, [
                    'void_reason' => 'إلغاء الكارت بسبب تغيّر الحالة الأكاديمية (' . ['suspended' => 'إيقاف قيد', 'withdrawn' => 'سحب ملف', 'dismissed' => 'فصل'][$status] . ')',
                ]);
                $this->st['void']++;
                continue;
            }

            // طالب نشط — توزيع الحالات
            $scenario = DemoKit::weighted([
                'printed' => 74, 'ready' => 9, 'awaiting' => 6, 'replaced' => 5, 'none' => 4, 'lost_void' => 2,
            ]);
            $yr = (int) $s->academic_year;

            // كارت السنة اللي فاتت (ملغي بتجديد السنة) لأغلب طلاب الفرق الأعلى
            if ($yr > 1 && $scenario !== 'none' && DemoKit::chance(55)) {
                $old = $this->now->copy()->subMonths(mt_rand(12, 15))->subDays(mt_rand(0, 20));
                $cards[] = $this->card($nextCard++, $fid, $s, 'initial', 'void', $prevLabel, $old, $snap, null, [
                    'void_reason' => 'حلّت محلها بطاقة جديدة', 'valid_until' => $old->copy()->addYear()->format('Y-m-d'),
                ]);
                $this->st['void']++;
            }

            if ($scenario === 'none') {
                continue;
            }

            $printedAt = $this->now->copy()->subDays(mt_rand(3, 95))->setTime(mt_rand(9, 15), mt_rand(0, 59));
            $reason = $yr > 1 ? DemoKit::weighted(['new_year' => 80, 'initial' => 10, 'data_change' => 10]) : DemoKit::weighted(['initial' => 92, 'data_change' => 8]);

            switch ($scenario) {
                case 'printed':
                    $cards[] = $this->card($nextCard++, $fid, $s, $reason, 'printed', $this->label, $printedAt, $snap, null, []);
                    $this->st['printed']++;
                    break;

                case 'ready':
                    $cards[] = $this->card($nextCard++, $fid, $s, $reason === 'data_change' ? 'initial' : $reason, 'ready', $this->label, $this->now->copy()->subDays(mt_rand(0, 6)), $snap, null, []);
                    $this->st['ready']++;
                    break;

                case 'awaiting':
                case 'lost_void':
                    $rs = DemoKit::pick(['lost', 'damaged', 'stolen']);
                    $created = $this->now->copy()->subDays(mt_rand(0, 6))->subHours(mt_rand(0, 20));
                    if ($scenario === 'lost_void') {
                        // فاقد: الكارت المطبوع القديم بقى ملغي والبدل منتظر السداد
                        $old = $this->now->copy()->subDays(mt_rand(30, 120));
                        $cards[] = $this->card($nextCard++, $fid, $s, 'initial', 'void', $this->label, $old, $snap, null, [
                            'void_reason' => $rs === 'stolen' ? 'الكارت اتبلّغ مسروق' : 'الكارت اتبلّغ فاقد', 'valid_until' => $old->copy()->addYear()->format('Y-m-d'),
                        ]);
                        $this->st['void']++;
                        $rs = $rs === 'damaged' ? 'lost' : $rs;
                    }
                    $fee = $this->feeAmount($f, $rs);
                    $cards[] = $this->card($nextCard++, $fid, $s, $rs, 'awaiting_payment', $this->label, $created, $snap, $fee, ['__fee' => 'unpaid']);
                    $feeSpecs[$nextCard - 1] = ['student' => $s, 'reason' => $rs, 'amount' => $fee, 'paid' => false, 'at' => $created];
                    $this->st['awaiting']++;
                    break;

                case 'replaced':
                    $rs = DemoKit::pick(['lost', 'damaged', 'stolen', 'lost']);
                    $oldAt = $this->now->copy()->subDays(mt_rand(60, 150));
                    if ($rs !== 'damaged') {
                        $cards[] = $this->card($nextCard++, $fid, $s, 'initial', 'void', $this->label, $oldAt, $snap, null, [
                            'void_reason' => $rs === 'stolen' ? 'الكارت اتبلّغ مسروق' : 'الكارت اتبلّغ فاقد', 'valid_until' => $oldAt->copy()->addYear()->format('Y-m-d'),
                        ]);
                    } else {
                        $cards[] = $this->card($nextCard++, $fid, $s, 'initial', 'void', $this->label, $oldAt, $snap, null, [
                            'void_reason' => 'حلّت محلها بطاقة جديدة', 'valid_until' => $oldAt->copy()->addYear()->format('Y-m-d'),
                        ]);
                    }
                    $this->st['void']++;
                    $fee = $this->feeAmount($f, $rs);
                    $created = $this->now->copy()->subDays(mt_rand(10, 50));
                    $printedAt = $created->copy()->addDays(mt_rand(1, 6))->setTime(mt_rand(9, 15), mt_rand(0, 59));
                    $cards[] = $this->card($nextCard++, $fid, $s, $rs, 'printed', $this->label, $printedAt, $snap, $fee, ['__fee' => 'paid', 'created' => $created]);
                    $feeSpecs[$nextCard - 1] = ['student' => $s, 'reason' => $rs, 'amount' => $fee, 'paid' => true, 'at' => $created];
                    $this->st['printed']++;
                    $this->st['paid_repl']++;
                    break;
            }
        }

        // 1) كروت (بدون student_fee_id لسه) — بنكتبها ونملأ الرسوم بعدين
        $fixed = [];
        foreach ($cards as $c) {
            unset($c['__fee'], $c['__created']);
            $fixed[] = $c;
        }
        // user_profile_photos: ممكن يكون فيه صف قديم لنفس المستخدم، فبنعمل upsert صريح
        $this->upsertPhotos($photos);
        DemoKit::insertMany('student_id_cards', $fixed);

        // 2) المطالبات والدفعات
        foreach ($feeSpecs as $cardId => $spec) {
            $this->writeFee((int) $cardId, $fid, $f, $spec);
        }
        $this->command?->line('  • ' . $f['ar'] . ': ' . count($rows) . ' طالب → ' . count($fixed) . ' كارت');
    }

    private function startYear(): int
    {
        return (int) substr($this->label, 0, 4);
    }

    private function feeAmount(array $f, string $reason): int
    {
        return match ($reason) {
            'lost' => $f['lost'], 'damaged' => $f['damaged'], 'stolen' => $f['stolen'], default => 0,
        };
    }

    /**
     * صف كارت طالب. $fee = رسوم البدل (null = من غير رسوم). $x['__fee'] علامة داخلية بتتشال قبل الإدخال.
     * الـ id بنحدده يدويًا عشان نبني الـ serial الحقيقي (IDC-2026-000123) من غير update إضافي.
     */
    private function card(int $id, int $fid, object $s, string $reason, string $status, string $label, Carbon $at, string $snap, ?int $fee, array $x): array
    {
        $printed = $status === 'printed';
        $createdAt = ($x['created'] ?? $at)->format('Y-m-d H:i:s');
        $role = DemoKit::chance(70) ? 'faculty' : 'university';
        $by = $role === 'faculty' ? ($this->facs[$fid]['user_id'] ?? $this->uniUserId) : $this->uniUserId;
        $validUntil = $printed || isset($x['valid_until']) ? ($x['valid_until'] ?? $at->copy()->addYear()->format('Y-m-d')) : null;

        return [
            'id' => $id, 'university_id' => $this->uniId, 'faculty_id' => $fid, 'student_id' => (int) $s->id,
            'serial' => sprintf('IDC-%s-%06d', substr($label, 0, 4), $id),
            'qr_token' => substr(md5('uip-student-card-' . $id), 0, 32),
            'reason' => $reason, 'status' => $status, 'academic_year' => $s->academic_year ?: null, 'study_year_label' => $label,
            'fee_amount' => $fee ?? 0, 'valid_until' => $validUntil,
            'requested_by_user_id' => $by, 'requested_by_role' => $role,
            'printed_by_user_id' => $printed || isset($x['valid_until']) ? $by : null,
            'printed_at' => $printed || isset($x['valid_until']) ? $at->format('Y-m-d H:i:s') : null,
            'print_count' => $printed || isset($x['valid_until']) ? (DemoKit::chance(12) ? 2 : 1) : 0,
            'voided_at' => $status === 'void' ? $at->copy()->addDays(mt_rand(5, 60))->min($this->now)->format('Y-m-d H:i:s') : null,
            'void_reason' => $x['void_reason'] ?? null,
            'note' => $reason === 'data_change' ? 'تعديل بيانات الطالب (الاسم/الصورة)' : null,
            'snapshot' => $printed || $status === 'void' ? $snap : null,
            '__fee' => $x['__fee'] ?? null,
            'created_at' => $createdAt, 'updated_at' => $at->format('Y-m-d H:i:s'),
        ];
    }

    /** مطالبة رسوم كارت (fee_item + student_fee + fee_line + دفعة مؤكدة لو مسدّدة) وربطها بالكارت. */
    private function writeFee(int $cardId, int $fid, array $f, array $spec): void
    {
        $s = $spec['student'];
        $at = $spec['at'];
        $amount = (float) $spec['amount'];
        $reasonName = ['lost' => 'بدل فاقد', 'damaged' => 'بدل تالف', 'stolen' => 'بدل مسروق'][$spec['reason']] ?? 'إصدار';
        $due = $at->copy()->addDays(7);
        $ts = $at->format('Y-m-d H:i:s');

        $itemId = DemoKit::insert('fee_items', [
            'university_id' => $this->uniId, 'faculty_id' => $fid,
            'name' => "{$reasonName} كارت هوية — " . $s->student_number, 'kind' => 'service', 'amount' => $amount, 'currency' => 'EGP',
            'due_on' => $due->format('Y-m-d'), 'due_at' => $due->format('Y-m-d H:i:s'),
            'description' => 'رسوم كارت الهوية الجامعية (' . $reasonName . ')', 'pricing_mode' => 'fixed', 'apply_discounts' => 0,
            'late_type' => 'none', 'late_value' => 0, 'grace_days' => 0, 'remind_days' => 2, 'send_email' => 1, 'source' => 'id_card',
            'created_by_user_id' => $f['user_id'], 'created_at' => $ts, 'updated_at' => $ts,
        ]);
        $overdue = !$spec['paid'] && $due->lt($this->now);
        $feeId = DemoKit::insert('student_fees', [
            'fee_item_id' => $itemId, 'student_id' => (int) $s->id, 'amount' => $amount, 'paid_amount' => $spec['paid'] ? $amount : 0,
            'due_on' => $due->format('Y-m-d'), 'due_at' => $due->format('Y-m-d H:i:s'),
            'status' => $spec['paid'] ? 'paid' : 'unpaid', 'issued_email_at' => $ts,
            'created_at' => $ts, 'updated_at' => $spec['paid'] ? $at->copy()->addDays(mt_rand(0, 3))->format('Y-m-d H:i:s') : $ts,
        ]);
        DemoKit::insert('fee_lines', [
            'student_fee_id' => $feeId, 'kind' => 'base', 'label' => null, 'amount' => $amount,
            'meta' => json_encode(['part' => 'fixed']), 'created_at' => $ts, 'updated_at' => $ts,
        ]);
        $this->st['fees']++;

        if ($spec['paid']) {
            $method = DemoKit::weighted($this->paymentMethods);
            $payAt = $at->copy()->addDays(mt_rand(0, 3))->addHours(mt_rand(1, 8));
            $pid = DemoKit::insert('fee_payments', [
                'student_fee_id' => $feeId, 'student_id' => (int) $s->id, 'amount' => $amount, 'method' => $method,
                'reference' => $method === 'cash' ? 'CASH-' . $payAt->format('ymd') . '-' . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT) : strtoupper(substr($method, 0, 3)) . str_pad((string) mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT),
                'note' => 'سداد ' . $reasonName . ' كارت الهوية', 'status' => 'confirmed', 'recorded_by_user_id' => $f['user_id'],
                'decided_at' => $payAt->format('Y-m-d H:i:s'), 'created_at' => $payAt->format('Y-m-d H:i:s'), 'updated_at' => $payAt->format('Y-m-d H:i:s'),
            ]);
            if ($pid) {
                DB::table('fee_payments')->where('id', $pid)->update(['receipt_no' => 'RC-' . $payAt->format('Y') . '-' . str_pad((string) $pid, 6, '0', STR_PAD_LEFT)]);
            }
        }
        DB::table('student_id_cards')->where('id', $cardId)->update(['student_fee_id' => $feeId, 'fee_item_id' => $itemId]);
    }

    // ───────────────────────────── staff ─────────────────────────────

    private const LEAD = ['Dean', 'Vice Dean', 'Head of Department', 'University President', 'Vice President'];
    private const TA = ['Assistant Lecturer', 'Demonstrator', 'Teaching Assistant'];

    private function kindOf(string $rankEn, ?string $cat): string
    {
        if (in_array($rankEn, self::LEAD, true)) {
            return 'dean';
        }
        if (in_array($rankEn, self::TA, true)) {
            return 'ta';
        }
        if ($cat === 'administrative') {
            return 'employee';
        }

        return 'doctor';
    }

    private function seedStaff(int $fid, array $f): void
    {
        $rows = DB::table('academic_staff as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
            ->where('s.university_id', $this->uniId)->where('s.faculty_id', $fid)->orderBy('s.id')
            ->get(['s.id', 's.user_id', 's.faculty_id', 's.staff_number', 'u.avatar_path', 'r.name_en as rank_en', 'r.category as rank_cat']);
        $this->staffCards($rows, $fid, $f['user_id']);
    }

    /** أعضاء الجامعة اللي مالهمش كلية (رئيس الجامعة/إداريين على مستوى الجامعة). */
    private function seedUniversityStaff(): void
    {
        $rows = DB::table('academic_staff as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
            ->where('s.university_id', $this->uniId)->whereNull('s.faculty_id')->orderBy('s.id')
            ->get(['s.id', 's.user_id', 's.faculty_id', 's.staff_number', 'u.avatar_path', 'r.name_en as rank_en', 'r.category as rank_cat']);
        if ($rows->isNotEmpty()) {
            $this->staffCards($rows, null, $this->uniUserId);
        }
    }

    private function staffCards($rows, ?int $fid, int $managerUserId): void
    {
        $photos = [];
        $cards = [];
        $next = DemoKit::nextId('staff_id_cards');
        $prev = ($this->startYear() - 1) . '/' . $this->startYear();

        foreach ($rows as $s) {
            $this->photo((int) $s->user_id, $s->avatar_path, $photos);
            $kind = $this->kindOf((string) $s->rank_en, $s->rank_cat);
            $scenario = DemoKit::weighted(['printed' => 88, 'ready' => 6, 'lost' => 4, 'none' => 2]);
            if ($scenario === 'none') {
                continue;
            }
            $snap = json_encode(['staff_number' => $s->staff_number, 'kind' => $kind, 'rank' => $s->rank_en], JSON_UNESCAPED_UNICODE);
            $role = $fid ? 'faculty' : 'university';

            if ($scenario === 'lost') {
                $old = $this->now->copy()->subDays(mt_rand(40, 140));
                $cards[] = $this->staffRow($next++, $fid, (int) $s->id, 'initial', 'void', $kind, $this->label, $old, $snap, $managerUserId, $role, 'أُبلغ عن فقدان البطاقة');
                $this->st['staff_void']++;
                $at = $this->now->copy()->subDays(mt_rand(3, 30))->setTime(mt_rand(9, 15), mt_rand(0, 59));
                $cards[] = $this->staffRow($next++, $fid, (int) $s->id, 'lost', 'printed', $kind, $this->label, $at, $snap, $managerUserId, $role, null);
                $this->st['staff_printed']++;
                continue;
            }
            if ($scenario === 'ready') {
                $cards[] = $this->staffRow($next++, $fid, (int) $s->id, 'initial', 'ready', $kind, $this->label, $this->now->copy()->subDays(mt_rand(0, 5)), $snap, $managerUserId, $role, null);
                $this->st['staff_ready']++;
                continue;
            }
            if (DemoKit::chance(40)) {
                $old = $this->now->copy()->subMonths(mt_rand(12, 14));
                $cards[] = $this->staffRow($next++, $fid, (int) $s->id, 'initial', 'void', $kind, $prev, $old, $snap, $managerUserId, $role, 'حلّت محلها بطاقة جديدة');
                $this->st['staff_void']++;
            }
            $at = $this->now->copy()->subDays(mt_rand(3, 95))->setTime(mt_rand(9, 15), mt_rand(0, 59));
            $cards[] = $this->staffRow($next++, $fid, (int) $s->id, DemoKit::chance(50) ? 'new_year' : 'initial', 'printed', $kind, $this->label, $at, $snap, $managerUserId, $role, null);
            $this->st['staff_printed']++;
        }
        $this->upsertPhotos($photos);
        DemoKit::insertMany('staff_id_cards', $cards);
    }

    private function staffRow(int $id, ?int $fid, int $staffId, string $reason, string $status, string $kind, string $label, Carbon $at, string $snap, int $by, string $role, ?string $void): array
    {
        $printedLike = in_array($status, ['printed', 'void'], true);

        return [
            'id' => $id, 'university_id' => $this->uniId, 'faculty_id' => $fid, 'staff_id' => $staffId,
            'serial' => sprintf('IDF-%s-%06d', substr($label, 0, 4), $id),
            'qr_token' => substr(md5('uip-staff-card-' . $id), 0, 32),
            'reason' => $reason, 'status' => $status, 'kind' => $kind, 'study_year_label' => $label,
            'valid_until' => $printedLike ? $at->copy()->addYear()->format('Y-m-d') : null,
            'requested_by_user_id' => $by, 'requested_by_role' => $role,
            'printed_by_user_id' => $printedLike ? $by : null,
            'printed_at' => $printedLike ? $at->format('Y-m-d H:i:s') : null,
            'print_count' => $printedLike ? 1 : 0,
            'voided_at' => $status === 'void' ? $at->copy()->addDays(mt_rand(5, 60))->min($this->now)->format('Y-m-d H:i:s') : null,
            'void_reason' => $void, 'snapshot' => $printedLike ? $snap : null,
            'created_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => $at->format('Y-m-d H:i:s'),
        ];
    }

    // ───────────────────────────── helpers ─────────────────────────────

    /** user_profile_photos: user_id هو الـ primary، فلو فيه صف بنحدّثه بدل ما نكرّر. */
    private function upsertPhotos(array $photos): void
    {
        if (!$photos || !DemoKit::has('user_profile_photos')) {
            return;
        }
        $ids = array_column($photos, 'user_id');
        $exist = [];
        foreach (array_chunk($ids, 1000) as $part) {
            foreach (DB::table('user_profile_photos')->whereIn('user_id', $part)->pluck('user_id') as $u) {
                $exist[(int) $u] = true;
            }
        }
        $new = [];
        foreach ($photos as $p) {
            if (isset($exist[$p['user_id']])) {
                DB::table('user_profile_photos')->where('user_id', $p['user_id'])->update(DemoKit::filter('user_profile_photos', [
                    'id_photo_path' => $p['id_photo_path'], 'id_photo_src' => $p['id_photo_src'], 'updated_at' => $p['updated_at'],
                ]));
            } else {
                $new[] = $p;
            }
        }
        DemoKit::insertMany('user_profile_photos', $new);
    }
}
