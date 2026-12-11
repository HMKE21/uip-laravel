<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 10: حسابات العضو العام (دور member — مالهومش علاقة بالتعليم)
 *
 *  - 300 عضو عام بأسماء عربية وصور (الشات والمنشورات والريلز والـ UIPull والدرايف مفتوحة لهم مجانًا).
 *  - الخدمات اللي بالطلب: الاجتماعات (meetings) وأدوات المطوّر (devtools) — member_service_requests بكل حالاتها:
 *      pending (طلب جديد) · rejected · awaiting_payment (مطلوب دفع) · approved (شغّال) · approved قرب ينتهي · expired.
 *  - خطط الأسعار (member_plans) وطرق الدفع اليدوي (member_payment_methods) لو مش موجودة.
 *  - المدفوعات (member_payments): يدوي بصورة إيصال (فودافون كاش / إنستاباي / بنك) أو Paymob، مؤكَّدة بإيصال MR-YYYY-NNNNNN،
 *    ومعلّقة منتظرة المراجعة، ومرفوضة، وتجديدات الاشتراك الشهري (فترات متصلة period_start/period_end).
 *
 * المرجع الزمني ثابت 2026-12-11 12:00 UTC. كلمة السر: DEMO_ACCOUNTS_PASSWORD (الافتراضي Demo@12345678).
 * مستقل عن باقي الـ Demo seeders (مش محتاج غير الـ migrations).
 */
class DemoMembersSeeder extends Seeder
{
    private const REF = '2026-12-11 12:00:00';
    private const MEMBERS = 300;
    private const DOMAIN = 'members.uip.demo';

    private const SCENARIOS = [
        'pending' => 12, 'rejected' => 8, 'awaiting' => 8, 'awaiting_review' => 6, 'awaiting_rejected' => 3,
        'active' => 38, 'near_expiry' => 8, 'expired' => 17,
    ];

    private const REJECT_NOTES = ['الخدمة غير متاحة لنوع حسابك حاليًا.', 'برجاء استكمال بيانات الملف الشخصي ثم إعادة الطلب.', 'تم تجاوز الحد المسموح للطلبات هذا الشهر.'];
    private const PAY_REJECT = ['الإيصال غير واضح، برجاء رفع صورة أوضح.', 'المبلغ في الإيصال أقل من قيمة الاشتراك.', 'لم يصل التحويل لحسابنا حتى الآن.'];
    private const BIOS = [
        'مطوّر برمجيات مستقل.', 'مدرّب ومحاضر في التنمية البشرية.', 'مصمم جرافيك ومحب للتقنية.', 'صاحب مشروع صغير أستخدم المنصة للتواصل مع فريقي.',
        'مهندس شبكات، مهتم بالأمن السيبراني.', 'طالب حر وأتعلم البرمجة بنفسي.', null, null, null,
    ];

    private int $refTs = 0;
    private int $imgN = 400000;
    private int $reqId = 0;
    private int $payId = 0;
    private int $adminId = 0;

    /** @var array<string,array<int,object>> service => [plan rows] */
    private array $plans = [];
    /** @var array<int,object> */
    private array $methods = [];

    private array $reqs = [], $pays = [];
    private array $st = ['members' => 0, 'requests' => 0, 'active' => 0, 'expired' => 0, 'awaiting' => 0, 'pending' => 0, 'rejected' => 0,
        'payments' => 0, 'paid' => 0, 'proofs' => 0, 'collected' => 0];

    public function run(): void
    {
        DemoKit::seed(20261224);
        DemoKit::flush();
        $this->command?->info('▶ Demo Members: حسابات العضو العام + الخدمات + الاشتراكات + المدفوعات');

        foreach (['member_plans', 'member_payment_methods', 'member_service_requests', 'member_payments'] as $t) {
            if (!DemoKit::has($t)) {
                $this->command?->error("جدول {$t} غير موجود — شغّل php artisan migrate الأول.");

                return;
            }
        }
        if (DB::table('users')->where('email', 'like', '%@' . self::DOMAIN)->exists()) {
            $this->command?->warn('حسابات الأعضاء الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }
        $this->refTs = (int) strtotime(self::REF . ' UTC');

        DB::transaction(function () {
            $this->seedCatalog();
            $this->loadCatalog();

            $roleId = DemoKit::ensureRole('member', 'عضو عام', 'Member');
            $this->adminId = (int) (DB::table('users')->orderBy('id')->value('id') ?: 0);
            $uid = DemoKit::nextId('users');
            $this->reqId = DemoKit::nextId('member_service_requests') - 1;
            $this->payId = DemoKit::nextId('member_payments') - 1;
            $now = DemoKit::now();
            $users = $roles = [];

            for ($i = 0; $i < self::MEMBERS; $i++) {
                $gender = DemoKit::gender(48);
                $p = DemoKit::person($gender);
                $email = DemoKit::accountEmail('member', '');   // member1@uipe.com ...
                $joined = Carbon::now()->subDays(mt_rand(10, 520))->subMinutes(mt_rand(0, 1400));
                $users[] = [
                    'id' => $uid, 'uuid' => DemoKit::uuid(), 'full_name' => $p['full_ar'], 'name_ar' => $p['full_ar'], 'name_en' => $p['full_en'],
                    'username' => substr(DemoKit::username($email), 0, 24) . $uid, 'email' => $email, 'phone' => DemoKit::mobile(),
                    'password_hash' => DemoKit::passwordHash(), 'avatar_path' => DemoAvatar::random($gender), 'preferred_language' => 'ar',
                    'theme_preference' => DemoKit::chance(40) ? 'dark' : 'light', 'status' => 'active', 'email_verified_at' => $now,
                    'bio' => DemoKit::pick(self::BIOS),
                    'last_login_at' => Carbon::now()->subDays(mt_rand(0, 30))->subMinutes(mt_rand(0, 1400))->format('Y-m-d H:i:s'),
                    'created_at' => $joined->format('Y-m-d H:i:s'), 'updated_at' => $now,
                ];
                $roles[] = ['user_id' => $uid, 'role_id' => $roleId, 'assigned_at' => $joined->format('Y-m-d H:i:s')];

                // طلبات الخدمات: 0 / 1 / 2 (اجتماعات + أدوات مطوّر)
                $n = DemoKit::weighted([0 => 35, 1 => 40, 2 => 25]);
                $services = ['meetings', 'devtools'];
                shuffle($services);
                $startIdx = count($this->reqs);
                for ($k = 0; $k < $n; $k++) {
                    $this->buildRequest($uid, $services[$k], DemoKit::weighted(self::SCENARIOS), $joined->getTimestamp());
                }
                // لو اشتراك أقدم من تاريخ التسجيل، نقدّم تاريخ تسجيل العضو عليه
                $minCreated = null;
                foreach (array_slice($this->reqs, $startIdx) as $r) {
                    if ($minCreated === null || $r['created_at'] < $minCreated) {
                        $minCreated = $r['created_at'];
                    }
                }
                if ($minCreated !== null && $minCreated < $joined->format('Y-m-d H:i:s')) {
                    $newJoin = Carbon::parse($minCreated, 'UTC')->subDays(mt_rand(1, 10))->format('Y-m-d H:i:s');
                    $users[count($users) - 1]['created_at'] = $newJoin;
                    $roles[count($roles) - 1]['assigned_at'] = $newJoin;
                }
                $uid++;
                $this->st['members']++;
            }

            DemoKit::insertMany('users', $users);
            DemoKit::insertMany('user_roles', $roles);
            DemoKit::insertMany('member_service_requests', $this->reqs);
            DemoKit::insertMany('member_payments', $this->pays);
        });

        $s = $this->st;
        $this->command?->info(sprintf(
            '✓ أعضاء: %d | طلبات خدمات: %d (شغّال %d · منتهي %d · مطلوب دفع %d · جديد %d · مرفوض %d) | دفعات: %d (مؤكدة %d) · صور إيصالات: %d | محصّل: %s ج | الباسورد: %s',
            $s['members'], $s['requests'], $s['active'], $s['expired'], $s['awaiting'], $s['pending'], $s['rejected'],
            $s['payments'], $s['paid'], $s['proofs'], number_format($s['collected']), DemoKit::password()
        ));
    }

    // ───────────────────────────── catalog ─────────────────────────────

    private function seedCatalog(): void
    {
        $now = DemoKit::now();
        if (!DB::table('member_plans')->exists()) {
            $rows = [
                ['service' => 'meetings', 'name_ar' => 'الاجتماعات — شهري', 'name_en' => 'Meetings — Monthly', 'billing' => 'monthly', 'price' => 99, 'duration_days' => 30, 'sort' => 1],
                ['service' => 'meetings', 'name_ar' => 'الاجتماعات — سنوي', 'name_en' => 'Meetings — Yearly', 'billing' => 'monthly', 'price' => 990, 'duration_days' => 365, 'sort' => 2],
                ['service' => 'meetings', 'name_ar' => 'الاجتماعات — مدى الحياة', 'name_en' => 'Meetings — Lifetime', 'billing' => 'once', 'price' => 2499, 'duration_days' => null, 'sort' => 3],
                ['service' => 'devtools', 'name_ar' => 'أدوات المطوّر — شهري', 'name_en' => 'Dev Tools — Monthly', 'billing' => 'monthly', 'price' => 149, 'duration_days' => 30, 'sort' => 1],
                ['service' => 'devtools', 'name_ar' => 'أدوات المطوّر — سنوي', 'name_en' => 'Dev Tools — Yearly', 'billing' => 'monthly', 'price' => 1490, 'duration_days' => 365, 'sort' => 2],
                ['service' => 'devtools', 'name_ar' => 'أدوات المطوّر — مدى الحياة', 'name_en' => 'Dev Tools — Lifetime', 'billing' => 'once', 'price' => 3999, 'duration_days' => null, 'sort' => 3],
            ];
            DemoKit::insertMany('member_plans', array_map(fn ($r) => $r + ['active' => 1, 'created_at' => $now, 'updated_at' => $now], $rows));
        }
        if (!DB::table('member_payment_methods')->exists()) {
            $rows = [
                ['kind' => 'vodafone_cash', 'label' => 'فودافون كاش', 'account' => '01012345678', 'holder_name' => 'منصة UIP للخدمات', 'instructions' => 'حوّل المبلغ ثم ارفع صورة الإيصال مع رقم العملية.', 'sort' => 1],
                ['kind' => 'instapay', 'label' => 'إنستاباي', 'account' => 'uip.payments@instapay', 'holder_name' => 'منصة UIP للخدمات', 'instructions' => 'استخدم عنوان الدفع اللحظي ثم ارفع لقطة شاشة التحويل.', 'sort' => 2],
                ['kind' => 'bank', 'label' => 'تحويل بنكي — البنك التجاري الدولي', 'account' => 'EG380010001234567890123456789', 'holder_name' => 'UIP Platform Services', 'instructions' => 'اكتب اسمك ورقم هاتفك في خانة الملاحظات.', 'sort' => 3],
            ];
            DemoKit::insertMany('member_payment_methods', array_map(fn ($r) => $r + ['active' => 1, 'created_at' => $now, 'updated_at' => $now], $rows));
        }
    }

    private function loadCatalog(): void
    {
        foreach (DB::table('member_plans')->where('active', 1)->orderBy('sort')->get() as $p) {
            $this->plans[(string) $p->service][] = $p;
        }
        $this->methods = DB::table('member_payment_methods')->where('active', 1)->orderBy('sort')->get()->all();
    }

    // ───────────────────────────── one request ─────────────────────────────

    private function buildRequest(int $userId, string $service, string $sc, int $joinedTs): void
    {
        $day = 86400;
        $hour = 3600;
        $plans = $this->plans[$service] ?? [];
        if ($plans === []) {
            return;
        }
        $ts = fn (?int $t) => $t ? gmdate('Y-m-d H:i:s', $t) : null;
        $id = ++$this->reqId;

        $plan = null;
        $row = [
            'id' => $id, 'user_id' => $userId, 'service' => $service, 'status' => 'pending', 'price' => null, 'note' => null,
            'plan_id' => null, 'billing' => null, 'duration_days' => null, 'activated_at' => null, 'expires_at' => null, 'reminded_at' => null,
        ];
        $created = max($joinedTs + $hour, $this->refTs - mt_rand(2, 200) * $day);
        $created = min($created, $this->refTs - 6 * $hour);
        $updated = $created;

        $withPlan = function () use (&$plan, &$row, $plans) {
            $plan = $plans[mt_rand(0, count($plans) - 1)];
            $row['plan_id'] = (int) $plan->id;
            $row['billing'] = $plan->billing;
            $row['duration_days'] = $plan->duration_days ? (int) $plan->duration_days : null;
            $row['price'] = (float) $plan->price;
        };

        switch ($sc) {
            case 'pending':
                $created = $this->refTs - mt_rand(2, 72) * $hour;
                $updated = $created;
                $this->st['pending']++;
                break;
            case 'rejected':
                $row['status'] = 'rejected';
                $row['note'] = DemoKit::pick(self::REJECT_NOTES);
                $updated = min($this->refTs - $hour, $created + mt_rand(2, 48) * $hour);
                $this->st['rejected']++;
                break;
            case 'awaiting':
            case 'awaiting_review':
            case 'awaiting_rejected':
                $created = $this->refTs - mt_rand(6, 10 * 24) * $hour;
                $withPlan();
                $row['status'] = 'awaiting_payment';
                $updated = min($this->refTs - 2 * $hour, $created + mt_rand(2, 24) * $hour);
                $this->st['awaiting']++;
                if ($sc === 'awaiting_review') {
                    $this->addPayment($userId, $id, $plan, 'pending', min($this->refTs - $hour, $updated + mt_rand(1, 20) * $hour), null, null, null);
                    $updated = $this->refTs - $hour;
                } elseif ($sc === 'awaiting_rejected') {
                    $at = min($this->refTs - 3 * $hour, $updated + mt_rand(1, 10) * $hour);
                    $this->addPayment($userId, $id, $plan, 'rejected', $at, null, null, null, DemoKit::pick(self::PAY_REJECT));
                    $updated = $at + 2 * $hour;
                }
                break;
            default:   // active | near_expiry | expired
                $withPlan();
                $this->buildSubscription($userId, $id, $plan, $row, $sc, $created, $updated);
        }

        $row['created_at'] = $ts($created);
        $row['updated_at'] = $ts(max($created, $updated));
        $this->reqs[] = $row;
        $this->st['requests']++;
    }

    /** اشتراك شغّال / قرب ينتهي / منتهي — بدفعات مؤكَّدة وفترات متصلة. */
    private function buildSubscription(int $userId, int $reqId, object $plan, array &$row, string $sc, int &$created, int &$updated): void
    {
        $day = 86400;
        $hour = 3600;
        $monthly = $plan->billing === 'monthly' && $plan->duration_days;
        $days = $monthly ? (int) $plan->duration_days : 0;

        if (!$monthly) {   // once: من غير انتهاء
            $paidTs = $this->refTs - mt_rand(5, 220) * $day - mt_rand(0, 20) * $hour;
            if ($sc === 'expired') {
                $sc = 'active';   // مفيش «منتهي» لاشتراك مرة واحدة
            }
            $created = $paidTs - mt_rand(1, 5) * $day;
            $this->addPayment($userId, $reqId, $plan, 'paid', $paidTs - mt_rand(1, 20) * $hour, $paidTs, null, null);
            $row['status'] = 'approved';
            $row['activated_at'] = gmdate('Y-m-d H:i:s', $paidTs);
            $row['expires_at'] = null;
            $updated = $paidTs;
            $this->st['active']++;

            return;
        }

        $renewals = $days >= 365 ? 1 : mt_rand(1, 3);
        $endLast = match ($sc) {
            'near_expiry' => $this->refTs + mt_rand(1, 6) * $day,
            'expired' => $this->refTs - mt_rand(1, 60) * $day,
            default => $this->refTs + mt_rand(8, $days) * $day,
        };
        $first = $endLast - $renewals * $days * $day;
        $created = $first - mt_rand(1, 5) * $day;
        for ($k = 0; $k < $renewals; $k++) {
            $start = $first + $k * $days * $day;
            $end = $start + $days * $day;
            $paidAt = $k === 0 ? $start : max($created, $start - mt_rand(0, 5) * $day);
            $this->addPayment($userId, $reqId, $plan, 'paid', $paidAt - mt_rand(1, 20) * $hour, $paidAt, $start, $end);
        }
        $row['status'] = $sc === 'expired' ? 'expired' : 'approved';
        $row['activated_at'] = gmdate('Y-m-d H:i:s', $first);
        $row['expires_at'] = gmdate('Y-m-d H:i:s', $endLast);
        $row['reminded_at'] = $sc === 'near_expiry' ? gmdate('Y-m-d H:i:s', min($this->refTs - $hour, $endLast - 3 * $day)) : null;
        $updated = $sc === 'expired' ? $endLast : min($this->refTs - $hour, $first + ($renewals - 1) * $days * $day);
        $this->st[$sc === 'expired' ? 'expired' : 'active']++;
    }

    // ───────────────────────────── payment row ─────────────────────────────

    private function addPayment(int $userId, int $reqId, object $plan, string $status, int $createdTs, ?int $paidTs, ?int $periodStart, ?int $periodEnd, ?string $reject = null): void
    {
        $id = ++$this->payId;
        $amount = (float) $plan->price;
        $gateway = $status === 'paid' && DemoKit::chance(25) ? 'paymob' : 'manual';
        $m = $this->methods ? $this->methods[mt_rand(0, count($this->methods) - 1)] : null;

        $row = [
            'id' => $id, 'user_id' => $userId, 'request_id' => $reqId, 'service' => $plan->service, 'plan_id' => (int) $plan->id, 'billing' => $plan->billing,
            'amount' => $amount, 'currency' => 'EGP', 'gateway' => $gateway, 'status' => $status,
            'created_at' => gmdate('Y-m-d H:i:s', $createdTs), 'updated_at' => gmdate('Y-m-d H:i:s', $paidTs ?? $createdTs),
        ];

        if ($gateway === 'paymob') {
            $row += ['method_label' => 'Paymob', 'gateway_ref' => 'mp-' . $reqId . '-' . substr(md5('uip-mp-' . $id), 0, 10),
                'gateway_order_id' => (string) (700000000 + $id * 7), 'gateway_txn_id' => (string) (900000000 + $id * 13), 'reference' => null];
        } else {
            $reference = match ($m->kind ?? 'other') {
                'vodafone_cash' => 'VC' . str_pad((string) mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT),
                'instapay' => 'IPN' . str_pad((string) mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT),
                default => 'TRX' . str_pad((string) mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT),
            };
            $row += ['method_id' => $m ? (int) $m->id : null, 'method_label' => $m ? mb_substr($m->label, 0, 120) : null, 'reference' => $reference];
            $imgMethod = match ($m->kind ?? 'other') {
                'vodafone_cash' => 'wallet', 'instapay' => 'instapay', 'bank' => 'bank_transfer', default => 'other',
            };
            $img = DemoReceiptImage::make([
                'method' => $imgMethod, 'amount' => $amount, 'reference' => $reference, 'date' => gmdate('Y-m-d H:i', $createdTs),
                'student' => 'MEMBER-' . $userId, 'to' => $m ? ($m->account ?? $m->label) : 'UIP Platform',
            ], ++$this->imgN);
            if ($img) {
                $row += ['proof_path' => $img['path'], 'proof_name' => $img['name'], 'proof_mime' => $img['mime'], 'proof_size' => $img['size']];
                $this->st['proofs']++;
            }
        }

        if ($status === 'paid') {
            $row += ['paid_at' => gmdate('Y-m-d H:i:s', (int) $paidTs), 'receipt_no' => 'MR-' . gmdate('Y', (int) $paidTs) . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT),
                'period_start' => $periodStart ? gmdate('Y-m-d H:i:s', $periodStart) : null, 'period_end' => $periodEnd ? gmdate('Y-m-d H:i:s', $periodEnd) : null,
                'confirmed_by' => $gateway === 'manual' && $this->adminId ? $this->adminId : null];
            $this->st['paid']++;
            $this->st['collected'] += (int) $amount;
        }
        if ($status === 'rejected') {
            $row['reject_reason'] = $reject;
        }
        $this->pays[] = $row;
        $this->st['payments']++;
    }
}
