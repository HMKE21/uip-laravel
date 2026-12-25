<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 1: الهيكل الأكاديمي والأشخاص
 *   - الجامعة (University@uip.demo) + بياناتها وهويتها
 *   - 5 كليات + حساب دخول لكل كلية + أقسامها + رتب أكاديمية
 *   - هيئة التدريس: أساتذة / مدرسين / معيدين (حساب + بيانات شخصية + تعيينات عميد/رئيس قسم)
 *   - 2000 طالب لكل كلية (10,000 طالب): خريجين، جاهزين للتخرج، بيدرسوا (كل الفرق)،
 *     موقوفين، منسحبين، مفصولين — كل طالب له حساب + بيانات شخصية كاملة + رقم قومي + صورة
 *   - مجموعات الطلاب (فرقة/كلية)، سجل حالة الطالب، سجلات التخرج
 *
 * شغّله بـ:  php artisan db:seed --class="Database\Seeders\DemoMasterSeeder"
 * الإيميلات: دكاترة drcomputer1@uipe.com ... drmedicine1 ... / معيدين tacomputer1@uipe.com ... / طلاب studentcomputer1@uipe.com ...
 * كلمة السر لكل الحسابات: Passw0rd@2026
 * آمن للإعادة: لو الكليات موجودة بالفعل بيتخطّى (حذف الداتا القديمة يدويًا لو عايز تعيد).
 */
class DemoCoreSeeder extends Seeder
{
    private const GOV_WEIGHTS = ['01' => 14, '21' => 14, '02' => 8, '13' => 6, '12' => 6, '16' => 5, '14' => 5, '17' => 4, '18' => 4,
        '24' => 4, '25' => 4, '26' => 3, '27' => 3, '15' => 3, '11' => 2, '22' => 2, '23' => 2, '03' => 2, '04' => 2, '19' => 2, '28' => 1, '29' => 1];
    private const CHRISTIAN = ['مينا', 'بيشوي', 'مارك', 'جورج', 'مايكل', 'فادي', 'مارتينا', 'ماريان'];
    private const BIOS = [
        'طالب مجتهد أحب البحث والتعلم المستمر وأسعى للتميز الأكاديمي.',
        'مهتم بالأنشطة الطلابية والعمل التطوعي وخدمة المجتمع.',
        'أطمح للتخصص في مجال دراستي والمشاركة في مشاريع بحثية.',
        'أحب العمل الجماعي وتبادل الخبرات مع زملائي.',
        'شغوف بالتكنولوجيا وأتابع كل جديد في مجال تخصصي.',
        'عضو في فريق الجامعة الرياضي ومهتم بالتنمية الذاتية.',
    ];

    /** @var array<string,int> */
    private array $counters = [];
    private int $uniId = 0;
    private int $uniUserId = 0;

    public function run(): void
    {
        DemoKit::seed();
        DemoKit::flush();
        DemoKit::resetAccountSeq();
        $this->command?->info('▶ Demo Core: الجامعة والكليات والأقسام والهيئة التدريسية والطلاب');

        DB::transaction(function () {
            $this->bootstrapRoles();
            $this->seedUniversity();

            if (DB::table('faculties')->where('university_id', $this->uniId)->where('slug', 'faculty-of-computers-and-information')->exists()) {
                $this->command?->warn('الكليات الوهمية موجودة بالفعل — تم التخطي. (لو عايز الأعداد/الإيميلات الجديدة: اعمل migrate:fresh --seed الأول)');

                return;
            }

            $ranks = $this->seedRanks();
            $facs = $this->seedFaculties();
            $staffBy = $this->seedStaff($facs, $ranks);
            $this->seedStudents($facs);
            $this->flushCounters();
            $this->seedDeansAndHeads($facs, $staffBy, $ranks);
        });

        $this->command?->info('✔ تم. كلمة سر كل الحسابات الوهمية: ' . DemoKit::password());
        $this->command?->line('  حساب الجامعة: University@uip.demo | حسابات الكليات: <key>@faculty.uip.demo (cs, med, dent, pt, eng)');
        $this->command?->line('  دكاترة: drcomputer1@uipe.com ... | معيدين: tacomputer1@uipe.com ... | طلاب: studentcomputer1@uipe.com ... (computer / medicine / dentistry / physicaltherapy / engineering)');
    }

    // ───────────────────────────── roles / university ─────────────────────────────

    private function bootstrapRoles(): void
    {
        DemoKit::ensureRole('student', 'طالب', 'Student');
        DemoKit::ensureRole('university', 'جامعة', 'University');
        DemoKit::ensureRole('faculty', 'كلية', 'Faculty');
        DemoKit::ensureRole('academic_staff', 'عضو هيئة تدريس', 'Academic Staff');
    }

    private function seedUniversity(): void
    {
        $email = DemoCatalog::UNIVERSITY_EMAIL;
        $user = DB::table('users')->where('email', $email)->first();
        if (!$user) {
            $id = DemoKit::insert('users', [
                'uuid' => DemoKit::uuid(), 'full_name' => 'جامعة UIP التجريبية', 'name_ar' => 'جامعة UIP التجريبية',
                'name_en' => 'UIP Demo University', 'email' => $email, 'password_hash' => DemoKit::passwordHash(),
                'status' => 'active', 'email_verified_at' => DemoKit::now(), 'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now(),
            ]);
            DB::table('user_roles')->insertOrIgnore(['user_id' => $id, 'role_id' => DemoKit::roleId('university')]);
            $user = DB::table('users')->where('id', $id)->first();
        } else {
            DB::table('users')->where('id', $user->id)->update(DemoKit::filter('users', [
                'password_hash' => DemoKit::passwordHash(), 'status' => 'active', 'avatar_path' => DemoAvatar::logo('university', 'book', [30, 64, 175]),
                'phone' => '0225123456', 'updated_at' => DemoKit::now(),
            ]));
        }
        $this->uniUserId = (int) $user->id;

        $uni = DB::table('universities')->where('user_id', $user->id)->first();
        $fields = DemoKit::filter('universities', [
            'country' => 'Egypt', 'city' => 'Cairo', 'website' => 'https://uip-demo-university.example.com',
            'logo_path' => DemoAvatar::logo('university', 'book', [30, 64, 175]),
            'verification_status' => 'verified', 'verified_at' => DemoKit::now(), 'is_public' => 1,
            'slug' => 'uip-demo-university', 'dean_name_ar' => 'أ.د. عبد الرحمن محمود السيد', 'dean_name_en' => 'Prof. Abdelrahman Mahmoud El-Sayed',
            'dean_title_ar' => 'رئيس الجامعة', 'dean_title_en' => 'University President',
            'email_domain' => DemoKit::UNIVERSITY_MAIL, 'email_pattern' => 'number',
            'student_id_pattern' => '{YY}{FAC}{SEQ:4}', 'staff_id_pattern' => 'T{YY}{SEQ:4}', 'id_auto_generate' => 1,
            'updated_at' => DemoKit::now(),
        ]);
        if ($uni) {
            DB::table('universities')->where('id', $uni->id)->update($fields);
            $this->uniId = (int) $uni->id;
        } else {
            $ar = 'جامعة UIP التجريبية';
            $en = 'UIP Demo University';
            $this->uniId = DemoKit::insert('universities', $fields + DemoKit::filter('universities', [
                'user_id' => $user->id, 'official_name_ar' => $ar, 'official_name_en' => $en,
                'name_key_ar' => \App\Support\UniversityName::normalize($ar), 'name_key_en' => \App\Support\UniversityName::normalize($en),
                'created_at' => DemoKit::now(),
            ]));
        }
    }

    /** @return array<string,int>  name_en => rank id */
    private function seedRanks(): array
    {
        $map = [];
        foreach (DemoCatalog::RANKS as [$en, $ar, $cat, $sort]) {
            $id = DB::table('academic_ranks')->whereNull('university_id')->where('name_en', $en)->value('id');
            if (!$id) {
                $id = DemoKit::insert('academic_ranks', [
                    'university_id' => null, 'name_ar' => $ar, 'name_en' => $en, 'category' => $cat,
                    'sort_order' => $sort, 'is_active' => 1,
                ]);
            }
            $map[$en] = (int) $id;
        }

        return $map;
    }

    // ───────────────────────────── faculties + departments ─────────────────────────────

    /** @return array<string,array<string,mixed>> */
    private function seedFaculties(): array
    {
        $out = [];
        $facRole = DemoKit::roleId('faculty');
        foreach (DemoCatalog::faculties() as $key => $f) {
            $uid = DemoKit::insert('users', [
                'uuid' => DemoKit::uuid(), 'full_name' => $f['ar'], 'name_ar' => $f['ar'], 'name_en' => $f['en'],
                'email' => $key . '@faculty.uip.demo', 'phone' => '02251' . mt_rand(10000, 99999),
                'password_hash' => DemoKit::passwordHash(), 'status' => 'active', 'preferred_language' => 'ar',
                'avatar_path' => DemoAvatar::logo('fac_' . $key, $f['logo'][0], $f['logo'][1]),
                'email_verified_at' => DemoKit::now(), 'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now(),
            ]);
            DB::table('user_roles')->insertOrIgnore(['user_id' => $uid, 'role_id' => $facRole]);

            $slug = \Illuminate\Support\Str::slug($f['en']);
            $fid = DemoKit::insert('faculties', [
                'university_id' => $this->uniId, 'user_id' => $uid, 'name_ar' => $f['ar'], 'name_en' => $f['en'], 'slug' => $slug, 'code' => $f['code'],
                'description' => 'تقدّم ' . $f['ar'] . ' برامج أكاديمية متميزة وفق أحدث المعايير الدولية للجودة والاعتماد الأكاديمي، مع ربط الدراسة بسوق العمل والبحث العلمي.',
                'mission' => 'إعداد خريجين مؤهلين علميًا ومهنيًا قادرين على المنافسة محليًا ودوليًا وخدمة المجتمع في مجال ' . $f['short_ar'] . '.',
                'vision' => 'الريادة إقليميًا في التعليم والبحث العلمي وخدمة المجتمع في مجال ' . $f['short_ar'] . '.',
                'logo_path' => DemoAvatar::logo('fac_' . $key, $f['logo'][0], $f['logo'][1]),
                'website' => 'https://uip-demo-university.example.com/' . $key, 'contact_email' => $key . '@faculty.uip.demo',
                'contact_phone' => '02251' . mt_rand(10000, 99999), 'location' => 'المبنى ' . ['أ', 'ب', 'ج', 'د', 'هـ'][count($out)] . ' - الحرم الجامعي الرئيسي، القاهرة',
                'status' => 'active', 'is_public' => 1, 'dean_name_ar' => $f['dean_ar'], 'dean_name_en' => $f['dean_en'],
                'dean_title_ar' => 'عميد الكلية', 'dean_title_en' => 'Dean of the Faculty',
                'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now(),
            ]);

            $depts = [];
            foreach ($f['depts'] as [$ar, $en, $code]) {
                $did = DemoKit::insert('departments', [
                    'faculty_id' => $fid, 'name_ar' => 'قسم ' . $ar, 'name_en' => $en . ' Department', 'slug' => \Illuminate\Support\Str::slug($en),
                    'code' => $code, 'description' => 'قسم ' . $ar . ' بكلية ' . $f['short_ar'] . ' — تدريس وبحث علمي وخدمة مجتمعية.',
                    'status' => 'active', 'is_public' => 1, 'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now(),
                ]);
                $depts[] = ['id' => $did, 'ar' => 'قسم ' . $ar, 'en' => $en . ' Department'];
            }

            // مجموعات الطلاب: مجموعة لكل فرقة
            $groups = [];
            for ($y = 1; $y <= $f['years']; $y++) {
                $groups[$y] = DemoKit::insert('student_groups', [
                    'university_id' => $this->uniId, 'name' => $f['ar'] . ' - الفرقة ' . $this->ordinal($y),
                    'description' => 'طلاب الفرقة ' . $this->ordinal($y) . ' - ' . $f['ar'], 'max_members' => 800,
                    'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now(),
                ]);
            }

            $out[$key] = array_merge($f, ['id' => $fid, 'user_id' => $uid, 'depts' => $depts, 'groups' => $groups]);
        }

        return $out;
    }

    private function ordinal(int $n): string
    {
        return ['', 'الأولى', 'الثانية', 'الثالثة', 'الرابعة', 'الخامسة', 'السادسة'][$n] ?? (string) $n;
    }

    // ───────────────────────────── academic staff ─────────────────────────────

    /**
     * @param array<string,array<string,mixed>> $facs
     * @param array<string,int> $ranks
     * @return array<string,array<int,array<int,array{staff_id:int,user_id:int,rank:string}>>> [facKey][deptIndex][] = staff
     */
    private function seedStaff(array $facs, array $ranks): array
    {
        $roleId = DemoKit::roleId('academic_staff');
        $uid = DemoKit::nextId('users');
        $sid = DemoKit::nextId('academic_staff');
        $users = $staff = $personal = $roles = [];
        $result = [];
        $now = DemoKit::now();

        foreach ($facs as $key => $f) {
            foreach ($f['depts'] as $di => $d) {
                foreach (DemoCatalog::STAFF_MIX as $rankEn => $count) {
                    for ($i = 0; $i < $count; $i++) {
                        $gender = DemoKit::gender($rankEn === 'Professor' ? 22 : 42);
                        $p = DemoKit::person($gender);
                        [$minA, $maxA] = DemoCatalog::STAFF_AGES[$rankEn];
                        $birth = DemoKit::birthDate($minA, $maxA);
                        $gov = DemoKit::weighted(self::GOV_WEIGHTS);
                        $govName = DemoKit::GOVS[$gov];
                        $email = DemoKit::accountEmail(in_array($rankEn, ['Professor', 'Associate Professor', 'Assistant Professor', 'Lecturer'], true) ? 'dr' : 'ta', $key);
                        $hire = Carbon::now()->subYears(max(1, (int) $birth->diffInYears(Carbon::now()) - mt_rand(26, 32)))->setMonth(mt_rand(1, 12))->setDay(mt_rand(1, 27))->startOfDay();
                        $yy = $hire->format('y');
                        $this->counters['staff|T' . $yy . '#'] = ($this->counters['staff|T' . $yy . '#'] ?? 0) + 1;
                        $staffNo = 'T' . $yy . str_pad((string) $this->counters['staff|T' . $yy . '#'], 4, '0', STR_PAD_LEFT);
                        [$addr, $city] = DemoKit::address($govName[0]);
                        $rankAr = collect(DemoCatalog::RANKS)->firstWhere(0, $rankEn)[1];
                        $isDoc = in_array($rankEn, ['Professor', 'Associate Professor', 'Assistant Professor', 'Lecturer'], true);
                        $deg = DemoKit::pick(DemoCatalog::DEGREE_UNIS);

                        $users[] = [
                            'id' => $uid, 'uuid' => DemoKit::uuid(), 'full_name' => $p['full_ar'], 'name_ar' => $p['full_ar'], 'name_en' => $p['full_en'],
                            'username' => substr(DemoKit::username($email), 0, 24) . $uid, 'email' => $email, 'phone' => DemoKit::mobile(),
                            'password_hash' => DemoKit::passwordHash(), 'avatar_path' => DemoAvatar::random($gender), 'preferred_language' => 'ar',
                            'theme_preference' => DemoKit::chance(25) ? 'dark' : 'light', 'status' => 'active', 'email_verified_at' => $now,
                            'last_login_at' => Carbon::now()->subDays(mt_rand(0, 14))->subMinutes(mt_rand(0, 1400))->format('Y-m-d H:i:s'),
                            'created_at' => $hire->format('Y-m-d H:i:s'), 'updated_at' => $now,
                        ];
                        $roles[] = ['user_id' => $uid, 'role_id' => $roleId, 'assigned_at' => $now];
                        $staff[] = [
                            'id' => $sid, 'user_id' => $uid, 'university_id' => $this->uniId, 'faculty_id' => $f['id'], 'department_id' => $d['id'],
                            'academic_rank_id' => $ranks[$rankEn], 'staff_number' => $staffNo,
                            'bio' => 'عضو هيئة تدريس بـ' . $d['ar'] . ' — ' . $f['interests'] . '.',
                            'status' => 'active', 'invitation_status' => 'accepted', 'invited_at' => $hire->format('Y-m-d H:i:s'),
                            'accepted_at' => $hire->format('Y-m-d H:i:s'), 'specialization' => trim(DemoKit::pick(explode('،', $f['interests']))),
                            'office_location' => 'مبنى ' . $f['short_ar'] . ' - الدور ' . mt_rand(1, 5) . ' - مكتب ' . mt_rand(101, 540),
                            'office_hours' => DemoKit::pick(['الأحد والثلاثاء 10:00 - 12:00', 'الاثنين والأربعاء 11:00 - 13:00', 'الخميس 09:00 - 12:00', 'السبت والاثنين 12:00 - 14:00']),
                            'employment_type' => DemoKit::weighted(['full_time' => 85, 'part_time' => 10, 'visiting' => 5]),
                            'created_at' => $hire->format('Y-m-d H:i:s'), 'updated_at' => $now,
                        ];
                        $personal[] = [
                            'staff_id' => $sid, 'national_id' => DemoKit::nationalId($birth, $gov, $gender), 'nationality' => 'مصري',
                            'religion' => in_array($p['first_ar'], self::CHRISTIAN, true) ? 'مسيحي' : 'مسلم', 'gender' => $gender,
                            'birth_date' => $birth->format('Y-m-d'), 'birth_place' => $govName[0], 'governorate_code' => $gov, 'governorate' => $govName[0],
                            'marital_status' => DemoKit::weighted(['married' => 80, 'single' => 14, 'divorced' => 4, 'widowed' => 2]),
                            'military_status' => $gender === 'male' ? 'completed' : 'not_required', 'alt_phone' => DemoKit::mobile(),
                            'personal_email' => strtolower($p['first_en'] . $p['father_en'] . mt_rand(10, 99)) . '@mail.example.com',
                            'address' => $addr, 'city' => $city, 'residence_governorate' => $govName[0],
                            'emergency_name' => DemoKit::pick(DemoKit::MALE)[0] . ' ' . $p['father_ar'], 'emergency_relation' => $gender === 'male' ? 'زوجة' : 'زوج',
                            'emergency_phone' => DemoKit::mobile(),
                            'highest_degree' => $isDoc ? 'phd' : ($rankEn === 'Assistant Lecturer' ? 'master' : 'bachelor'),
                            'degree_major' => $d['ar'], 'degree_university' => $deg[0], 'degree_country' => $deg[1],
                            'degree_year' => (int) $hire->format('Y') - mt_rand(0, 3),
                            'job_title' => $rankAr . ' بـ' . $d['ar'], 'hire_date' => $hire->format('Y-m-d'),
                            'contract_end_date' => $rankEn === 'Demonstrator' || $rankEn === 'Teaching Assistant' ? Carbon::now()->addYears(mt_rand(1, 3))->format('Y-m-d') : null,
                            'appointment_decision_no' => 'ق/' . $hire->format('Y') . '/' . mt_rand(100, 9999),
                            'research_interests' => $f['interests'],
                            'orcid' => sprintf('0000-000%d-%04d-%04d', mt_rand(1, 3), mt_rand(0, 9999), mt_rand(0, 9999)),
                            'google_scholar_url' => $isDoc ? 'https://scholar.google.com/citations?user=' . strtoupper(substr(md5($email), 0, 12)) : null,
                            'linkedin_url' => 'https://www.linkedin.com/in/' . strtolower($p['first_en'] . '-' . $p['father_en'] . '-' . $sid),
                            'created_at' => $now, 'updated_at' => $now,
                        ];
                        $result[$key][$di][] = ['staff_id' => $sid, 'user_id' => $uid, 'rank' => $rankEn];
                        $uid++;
                        $sid++;
                    }
                }
            }
        }

        DemoKit::insertMany('users', $users);
        DemoKit::insertMany('user_roles', $roles);
        DemoKit::insertMany('academic_staff', $staff);
        DemoKit::insertMany('academic_staff_personal_data', $personal);
        $this->command?->line('  • هيئة التدريس والمعيدين: ' . count($staff));

        return $result;
    }

    /** عميد + وكيل لكل كلية، ورئيس قسم لكل قسم (تعيينات staff_assignments). */
    private function seedDeansAndHeads(array $facs, array $staffBy, array $ranks): void
    {
        $rows = [];
        $start = Carbon::now()->subYears(2)->format('Y-m-d');
        foreach ($facs as $key => $f) {
            foreach ($f['depts'] as $di => $d) {
                $list = $staffBy[$key][$di] ?? [];
                $profs = array_values(array_filter($list, fn ($s) => $s['rank'] === 'Professor'));
                if ($profs) {
                    $rows[] = $this->assign($profs[0]['staff_id'], $ranks['Head of Department'], 'department', $d['id'], $start);
                }
                if ($di === 0 && $profs) {
                    $rows[] = $this->assign($profs[1]['staff_id'] ?? $profs[0]['staff_id'], $ranks['Dean'], 'faculty', $f['id'], $start);
                }
                if ($di === 1 && $profs) {
                    $rows[] = $this->assign($profs[0]['staff_id'], $ranks['Vice Dean'], 'faculty', $f['id'], $start);
                }
            }
        }
        DemoKit::insertMany('staff_assignments', $rows);
    }

    private function assign(int $staffId, int $rankId, string $scope, int $scopeId, string $start): array
    {
        return [
            'academic_staff_id' => $staffId, 'academic_rank_id' => $rankId, 'scope_type' => $scope, 'scope_id' => $scopeId,
            'start_date' => $start, 'is_active' => 1, 'assigned_by' => $this->uniUserId, 'notes' => 'تعيين بقرار من رئيس الجامعة',
            'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now(),
        ];
    }

    // ───────────────────────────── students ─────────────────────────────

    private function seedStudents(array $facs): void
    {
        $roleId = DemoKit::roleId('student');
        $uid = DemoKit::nextId('users');
        $stid = DemoKit::nextId('students');
        $now = DemoKit::now();
        $curYear = (int) Carbon::now()->format('Y');   // 2026
        $total = 0;
        $users = $roles = $students = $personal = $logs = $grads = [];

        foreach ($facs as $key => $f) {
            $years = $f['years'];
            // خطة الحالات: STUDENTS_PER_FACULTY طالب بالظبط (النِّسَب ثابتة: خريجين 15% / جاهزين للتخرج 9% / موقوفين 3% / منسحبين 2.5% / مفصولين 1.5%)
            $perFac = DemoCatalog::STUDENTS_PER_FACULTY;
            $k = $perFac / 200;
            $plan = [];
            for ($i = 0; $i < (int) (30 * $k); $i++) { $plan[] = ['graduated', $years]; }
            for ($i = 0; $i < (int) (18 * $k); $i++) { $plan[] = ['ready', $years]; }
            for ($i = 0; $i < (int) (6 * $k); $i++) { $plan[] = ['suspended', mt_rand(1, max(1, $years - 1))]; }
            for ($i = 0; $i < (int) (5 * $k); $i++) { $plan[] = ['withdrawn', mt_rand(1, max(1, $years - 1))]; }
            for ($i = 0; $i < (int) (3 * $k); $i++) { $plan[] = ['dismissed', mt_rand(1, max(1, $years - 1))]; }
            $w = array_slice([30, 26, 22, 14, 10, 8], 0, $years);
            $need = $perFac - count($plan);
            for ($i = 0; $i < $need; $i++) {
                $yr = DemoKit::weighted(array_combine(range(1, $years), $w));
                $plan[] = ['studying', (int) $yr];
            }
            shuffle($plan);

            foreach ($plan as [$state, $yr]) {
                $gender = DemoKit::gender($f['female_pct']);
                $p = DemoKit::person($gender);
                $gov = DemoKit::weighted(self::GOV_WEIGHTS);
                $govName = DemoKit::GOVS[$gov];

                // سنة بداية الدراسة وحالة الطالب
                if ($state === 'graduated') {
                    $gradYear = mt_rand($curYear - 3, $curYear);
                    $startYear = $gradYear - $years;
                    $gradDate = Carbon::create($gradYear, 6, mt_rand(20, 30))->startOfDay();
                } else {
                    $startYear = $curYear - ($yr - 1);
                    $gradDate = null;
                }
                $startDate = Carbon::create($startYear, 9, mt_rand(15, 28))->startOfDay();
                $birth = Carbon::create($startYear - 18 - mt_rand(0, 1), mt_rand(1, 12), mt_rand(1, 28))->startOfDay();

                $di = mt_rand(0, count($f['depts']) - 1);
                $yy = substr((string) $startYear, -2);
                $ck = 'student|' . $yy . $f['code'] . '#';
                $this->counters[$ck] = ($this->counters[$ck] ?? 0) + 1;
                $number = $yy . $f['code'] . str_pad((string) $this->counters[$ck], 4, '0', STR_PAD_LEFT);

                $email = DemoKit::accountEmail('student', $key);

                // الأداء الأكاديمي
                $perYear = $f['hours'] / $years;
                $gpa = max(1.0, min(3.95, round(2.7 + (mt_rand(-100, 100) + mt_rand(-100, 100)) / 150, 2)));
                $acStatus = 'active';
                $standing = 'good';
                if ($state === 'graduated') {
                    $gpa = max(2.0, $gpa);
                    $acStatus = 'graduated';
                    $earned = $f['hours'];
                    $sem = $years * 2;
                    $acYear = $years;
                } elseif ($state === 'ready') {
                    $gpa = max(2.0, $gpa);
                    $earned = $f['hours'];
                    $sem = $years * 2 - 1;
                    $acYear = $years;
                } else {
                    $earned = (int) round(($yr - 1) * $perYear * (mt_rand(88, 100) / 100));
                    $sem = ($yr - 1) * 2 + 1;
                    $acYear = $yr;
                    if ($state === 'suspended') { $acStatus = 'suspended'; }
                    if ($state === 'withdrawn') { $acStatus = 'withdrawn'; }
                    if ($state === 'dismissed') { $acStatus = 'dismissed'; $gpa = min($gpa, 1.3); }
                }
                if ($gpa < 1.5) { $standing = 'dismissal_risk'; } elseif ($gpa < 2.0) { $standing = 'probation'; }
                if ($yr === 1 && $state === 'studying') { $gpa = null; $earned = 0; $standing = null; }
                $attempted = (int) min($f['hours'], $earned + (int) round($earned * mt_rand(0, 8) / 100));

                [$addr, $city] = DemoKit::address($govName[0]);
                $skills = $f['skills'];
                shuffle($skills);

                $users[] = [
                    'id' => $uid, 'uuid' => DemoKit::uuid(), 'full_name' => $p['full_ar'], 'name_ar' => $p['full_ar'], 'name_en' => $p['full_en'],
                    'username' => substr(DemoKit::username($email), 0, 24) . $uid, 'email' => $email, 'phone' => DemoKit::mobile(),
                    'password_hash' => DemoKit::passwordHash(), 'avatar_path' => DemoAvatar::random($gender), 'preferred_language' => 'ar',
                    'theme_preference' => DemoKit::chance(35) ? 'dark' : 'light',
                    'status' => $acStatus === 'dismissed' ? 'suspended' : 'active', 'email_verified_at' => $now,
                    'last_login_at' => $state === 'studying' ? Carbon::now()->subDays(mt_rand(0, 20))->subMinutes(mt_rand(0, 1400))->format('Y-m-d H:i:s') : null,
                    'created_at' => $startDate->format('Y-m-d H:i:s'), 'updated_at' => $now,
                ];
                $roles[] = ['user_id' => $uid, 'role_id' => $roleId, 'assigned_at' => $now];

                $students[] = [
                    'id' => $stid, 'user_id' => $uid, 'university_id' => $this->uniId, 'student_number' => $number,
                    'faculty' => $f['ar'], 'department' => $f['depts'][$di]['ar'], 'academic_year' => $acYear, 'gpa' => $gpa,
                    'bio' => DemoKit::chance(55) ? DemoKit::pick(self::BIOS) : null,
                    'skills' => json_encode(array_slice($skills, 0, mt_rand(2, 4)), JSON_UNESCAPED_UNICODE),
                    'social_links' => DemoKit::chance(40) ? json_encode(['linkedin' => 'https://www.linkedin.com/in/' . strtolower($p['first_en'] . '-' . $p['father_en'] . '-' . $stid)], JSON_UNESCAPED_UNICODE) : null,
                    'current_semester' => min($sem, $years * 2), 'group_id' => $f['groups'][min($yr, $years)],
                    'invitation_status' => 'accepted', 'invited_at' => $startDate->format('Y-m-d H:i:s'), 'accepted_at' => $startDate->format('Y-m-d H:i:s'),
                    'faculty_id' => $f['id'], 'department_id' => $f['depts'][$di]['id'],
                    'study_start_date' => $startDate->format('Y-m-d'),
                    'expected_graduation_date' => Carbon::create($startYear + $years, 6, 30)->format('Y-m-d'),
                    'university_email' => $number . '@' . DemoKit::UNIVERSITY_MAIL,
                    'academic_status' => $acStatus, 'academic_standing' => $standing, 'earned_hours' => $earned, 'attempted_hours' => $attempted,
                    'suspended_terms' => $acStatus === 'suspended' ? mt_rand(1, 2) : 0, 'academic_synced_at' => $now,
                    'created_at' => $startDate->format('Y-m-d H:i:s'), 'updated_at' => $now,
                ];

                $isChristian = in_array($p['first_ar'], self::CHRISTIAN, true);
                [$secMin, $secMax] = $f['secondary_pct'];
                $secPct = round(mt_rand($secMin * 100, $secMax * 100) / 100, 2);
                $father = DemoKit::person('male');
                $personal[] = [
                    'student_id' => $stid, 'national_id' => DemoKit::nationalId($birth, $gov, $gender), 'nationality' => 'مصري',
                    'religion' => $isChristian ? 'مسيحي' : 'مسلم', 'gender' => $gender, 'birth_date' => $birth->format('Y-m-d'),
                    'birth_place' => $govName[0], 'governorate_code' => $gov, 'governorate' => $govName[0],
                    'father_name' => $p['father_ar'] . ' ' . $p['grand_ar'] . ' ' . $father['grand_ar'], 'father_job' => DemoKit::pick(DemoCatalog::JOBS_FATHER),
                    'father_phone' => DemoKit::mobile(), 'father_national_id' => DemoKit::nationalId(Carbon::now()->subYears(mt_rand(42, 62))->startOfDay(), $gov, 'male'),
                    'mother_name' => $p['mother_ar'], 'mother_phone' => DemoKit::mobile(),
                    'guardian_name' => $p['father_ar'] . ' ' . $p['grand_ar'], 'guardian_relation' => 'الأب', 'guardian_phone' => DemoKit::mobile(),
                    'emergency_name' => $p['mother_ar'], 'emergency_phone' => DemoKit::mobile(),
                    'address' => $addr, 'city' => $city, 'residence_governorate' => $govName[0], 'alt_phone' => DemoKit::mobile(),
                    'military_status' => $gender === 'female' ? 'not_required' : ($state === 'graduated' ? DemoKit::pick(['completed', 'exempted', 'postponed']) : 'postponed'),
                    'marital_status' => $state === 'graduated' && DemoKit::chance(10) ? 'married' : 'single',
                    'admission_type' => DemoKit::weighted(['الثانوية العامة' => 82, 'الثانوية الأزهرية' => 8, 'شهادة معادلة' => 6, 'نظام أمريكي (Diploma)' => 4]),
                    'secondary_certificate' => 'الثانوية العامة - ' . DemoKit::pick(['علمي علوم', 'علمي رياضة']),
                    'secondary_year' => $startYear - 1, 'secondary_score' => round($secPct / 100 * 410, 2), 'secondary_percentage' => $secPct,
                    'secondary_school' => DemoKit::pick(DemoKit::SCHOOLS), 'created_at' => $now, 'updated_at' => $now,
                ];

                // سجل الحالة
                $logs[] = ['student_id' => $stid, 'event' => 'admitted', 'from_status' => null, 'to_status' => 'active',
                    'term_label' => $startYear . '/' . ($startYear + 1) . ' - الفصل الأول', 'reason' => 'قبول جديد', 'by_user_id' => $this->uniUserId,
                    'created_at' => $startDate->format('Y-m-d H:i:s')];
                if (in_array($acStatus, ['suspended', 'withdrawn', 'dismissed'], true)) {
                    $evt = ['suspended' => 'suspended', 'withdrawn' => 'withdrawn', 'dismissed' => 'dismissed'][$acStatus];
                    $reasons = ['suspended' => 'إيقاف قيد بناءً على طلب الطالب', 'withdrawn' => 'سحب ملف الطالب لظروف شخصية', 'dismissed' => 'فصل لتجاوز الحد الأقصى للإنذارات الأكاديمية'];
                    $logs[] = ['student_id' => $stid, 'event' => $evt, 'from_status' => 'active', 'to_status' => $acStatus,
                        'term_label' => $curYear . '/' . ($curYear + 1) . ' - الفصل الأول', 'reason' => $reasons[$acStatus], 'by_user_id' => $this->uniUserId,
                        'created_at' => Carbon::now()->subDays(mt_rand(10, 120))->format('Y-m-d H:i:s')];
                }
                if ($state === 'graduated') {
                    $logs[] = ['student_id' => $stid, 'event' => 'graduated', 'from_status' => 'active', 'to_status' => 'graduated',
                        'term_label' => ($gradYear - 1) . '/' . $gradYear . ' - الفصل الثاني', 'reason' => 'استيفاء متطلبات التخرج', 'by_user_id' => $this->uniUserId,
                        'created_at' => $gradDate->format('Y-m-d H:i:s')];
                    $grads[] = [
                        'student_id' => $stid, 'university_id' => $this->uniId, 'status' => 'graduated', 'graduation_date' => $gradDate->format('Y-m-d'),
                        'final_gpa' => $gpa, 'degree_title_ar' => $f['degree_ar'], 'degree_title_en' => $f['degree_en'],
                        'faculty_name_ar' => $f['ar'], 'faculty_name_en' => $f['en'],
                        'department_name_ar' => $f['depts'][$di]['ar'], 'department_name_en' => $f['depts'][$di]['en'],
                        'certificate_number' => 'UIP-' . $gradYear . '-' . $f['code'] . '-' . str_pad((string) (count($grads) + 1), 5, '0', STR_PAD_LEFT),
                        'notes' => $gpa >= 3.5 ? 'تقدير امتياز مع مرتبة الشرف' : null, 'approved_by' => $this->uniUserId,
                        'approved_at' => $gradDate->copy()->addDays(mt_rand(3, 15))->format('Y-m-d H:i:s'),
                        'created_at' => $gradDate->format('Y-m-d H:i:s'), 'updated_at' => $now,
                    ];
                }

                $uid++;
                $stid++;
                $total++;
            }
            $this->command?->line('  • ' . $f['ar'] . ': ' . $perFac . ' طالب');
        }

        DemoKit::insertMany('users', $users);
        DemoKit::insertMany('user_roles', $roles);
        DemoKit::insertMany('students', $students);
        DemoKit::insertMany('student_personal_data', $personal);
        DemoKit::insertMany('student_status_log', $logs);
        DemoKit::insertMany('graduation_records', $grads);
        $this->command?->line('  • إجمالي الطلاب: ' . $total . ' | خريجين: ' . count($grads));
    }

    /** يحدّث عدّادات الأرقام الأكاديمية (id_counters) عشان الأرقام الجديدة تكمل من بعد الأرقام الوهمية. */
    private function flushCounters(): void
    {
        $rows = [];
        foreach ($this->counters as $k => $last) {
            [$kind, $scope] = explode('|', $k, 2);
            $rows[] = ['university_id' => $this->uniId, 'kind' => $kind, 'scope_key' => $scope, 'last_value' => $last,
                'created_at' => DemoKit::now(), 'updated_at' => DemoKit::now()];
        }
        DemoKit::insertMany('id_counters', $rows);
    }
}
