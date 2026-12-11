<?php

namespace Database\Seeders;

use Database\Seeders\Demo\DemoAdminRequestsSeeder;
use Database\Seeders\Demo\DemoAttendanceSeeder;
use Database\Seeders\Demo\DemoChatSeeder;
use Database\Seeders\Demo\DemoCoreSeeder;
use Database\Seeders\Demo\DemoDocBrandingSeeder;
use Database\Seeders\Demo\DemoCoursesSeeder;
use Database\Seeders\Demo\DemoFeesSeeder;
use Database\Seeders\Demo\DemoGradesSeeder;
use Database\Seeders\Demo\DemoIdCardsSeeder;
use Database\Seeders\Demo\DemoMembersSeeder;
use Database\Seeders\Demo\DemoPaymentsSeeder;
use Database\Seeders\Demo\DemoPostsSeeder;
use Database\Seeders\Demo\DemoReelsSeeder;
use Database\Seeders\Demo\DemoRegistrationSeeder;
use Database\Seeders\Demo\DemoStaffSeeder;
use Illuminate\Database\Seeder;

/**
 * نقطة الدخول الوحيدة لكل الداتا الوهمية للمنصة.
 *
 *   php artisan db:seed --class="Database\Seeders\DemoMasterSeeder"
 *
 * متطلبات قبل التشغيل: php artisan migrate  ثم  php artisan db:seed  (الأدوار والصلاحيات + حساب university@uip.demo).
 * كلمة السر لكل الحسابات الوهمية: Passw0rd@2026
 *   دكاترة: drcomputer1@uipe.com ... | معيدين: tacomputer1@uipe.com ... | طلاب: studentcomputer1@uipe.com ... | موظفين: staffcomputer1@uipe.com ... | أعضاء: member1@uipe.com ...
 *   (computer / medicine / dentistry / physicaltherapy / engineering) — 10,000 طالب (2000 لكل كلية).
 * مهم: الأعداد والإيميلات الجديدة محتاجة داتابيز فاضية: php artisan migrate:fresh --seed قبل الـ DemoMasterSeeder.
 *
 * الترتيب مهم (كل seeder بيعتمد على اللي قبله)، وكلهم آمنين للإعادة (بيتخطّوا لو الداتا موجودة).
 */
class DemoMasterSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            DemoCoreSeeder::class,           // 1) الجامعة + الكليات + الأقسام + هيئة التدريس + الطلاب + الخريجين
            DemoCoursesSeeder::class,        // 2) المواد + الجداول الدراسية + التكليفات + مكوّنات الدرجات + التقويم
            DemoRegistrationSeeder::class,   // 3) تسجيل المواد + طلبات الحذف/الإضافة + الإرشاد + الفصل الصيفي
            DemoAttendanceSeeder::class,     // 4) التحضير والغياب والأعذار
            DemoGradesSeeder::class,         // 5) التسليمات + الميدتيرم + السجل الأكاديمي والـ GPA
            DemoFeesSeeder::class,           // 6) طرق الدفع + الخصومات + بنود الرسوم + خطط الأقساط
            DemoPaymentsSeeder::class,       // 7) إصدار المصاريف على الطلاب + الأقساط + الدفعات + الإيصالات + الغرامات
            DemoAdminRequestsSeeder::class,  // 8) الطلبات الإدارية (إثبات قيد/بيان درجات/إفادات...) + رسومها وإيصالاتها + المستندات الصادرة
            DemoStaffSeeder::class,          // 9) الموظفين (جامعة + كليات) + الوظائف + النطاقات + طلبات الصلاحيات
            DemoMembersSeeder::class,        // 10) حسابات العضو العام + الخدمات + الاشتراكات + المدفوعات
            DemoDocBrandingSeeder::class,    // 11) أختام وسيلات وتوقيعات الكليات والجامعة على المستندات الصادرة وشهادات التخرج
            DemoIdCardsSeeder::class,        // 12) كروت الهوية (طلاب + هيئة) + صور 4×6 + إعدادات التصميم + بدل الفاقد ورسومه
            DemoPostsSeeder::class,          // 13) المنشورات + الشبكة (متابعات/اتصالات) + التفاعل + البلاغات
            DemoChatSeeder::class,           // 14) المحادثات الخاصة + الجروبات + الرسائل + المكالمات + الحظر والبلاغات
            DemoReelsSeeder::class,          // 15) الريلز + التفاعل + التعليقات + البلاغات
        ]);
    }
}
