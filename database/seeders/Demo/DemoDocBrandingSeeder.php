<?php

namespace Database\Seeders\Demo;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * هوية المستندات الصادرة: ختم + سيل + توقيع (مسؤول شؤون الطلبة) + توقيع العميد لكل كلية،
 * وختم وسيل وتوقيعات رئيس الجامعة للجامعة نفسها.
 *
 * الصور بتتولّد بـ GD (من غير خطوط أو إنترنت) في public/uploads/branding/demo/ وبتتسجّل في:
 *   faculties:    stamp_path, seal_path, signature_path, dean_signature_path (+ بيانات العميد لو فاضية)
 *   universities: stamp_path, seal_path, signature_path, dean_signature_path (+ بيانات رئيس الجامعة لو فاضية)
 *
 * المنصة بتقرأها وقت توليد PDF المستند (AdminRequestDocumentService) وشهادات التخرج (GraduationCertificateService)،
 * فالمستندات الصادرة والمُصدَرة مستقبلًا هتظهر بالختم والتوقيع من غير أي تعديل في الكود.
 *
 * آمن للإعادة: بيحدّث نفس الأعمدة بنفس المسارات (الصور بتتولّد مرة واحدة). بيتخطى أي عمود مش موجود في الجدول.
 */
class DemoDocBrandingSeeder extends Seeder
{
    /** لون ختم/سيل كل كلية (حبر مميّز) */
    private const COLORS = [
        'cs'   => [[24, 62, 160], [190, 150, 40]],
        'med'  => [[170, 30, 50], [120, 20, 40]],
        'dent' => [[10, 120, 110], [30, 90, 100]],
        'pt'   => [[100, 48, 200], [70, 40, 140]],
        'eng'  => [[200, 80, 10], [150, 60, 10]],
    ];

    public function run(): void
    {
        DemoKit::flush();
        $this->command?->info('▶ هوية المستندات: أختام وتوقيعات الكليات والجامعة');

        if (!function_exists('imagecreatetruecolor')) {
            $this->command?->warn('ext-gd مش متاحة — مش هينفع أولّد صور الأختام والتوقيعات. فعّل gd وأعد التشغيل.');

            return;
        }

        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        $uniId = $uni ? (int) DB::table('universities')->where('user_id', $uni->id)->value('id') : 0;
        if (!$uniId) {
            $this->command?->warn('الجامعة الوهمية مش موجودة — شغّل DemoCoreSeeder الأول.');

            return;
        }

        $nFac = 0;
        foreach (DemoCatalog::faculties() as $key => $f) {
            $id = DB::table('faculties')->where('university_id', $uniId)->where('code', $f['code'])->value('id');
            if (!$id) {
                continue;
            }
            [$ink, $sealCol] = self::COLORS[$key] ?? [[24, 62, 160], [120, 90, 20]];
            $cur = DB::table('faculties')->where('id', $id)->first();
            $fields = [
                'stamp_path'          => DemoAvatar::stamp('fac_' . $key, $ink),
                'seal_path'           => DemoAvatar::seal('fac_' . $key, $sealCol),
                'signature_path'      => DemoAvatar::signature('fac_reg_' . $key, [22, 38, 120]),
                'dean_signature_path' => DemoAvatar::signature('fac_dean_' . $key, [12, 24, 80]),
                'updated_at'          => DemoKit::now(),
            ];
            // بيانات العميد: بنكمّل بس لو فاضية (Core بيحطها أصلًا)
            foreach (['dean_name_ar' => $f['dean_ar'], 'dean_name_en' => $f['dean_en'], 'dean_title_ar' => 'عميد الكلية', 'dean_title_en' => 'Dean of the Faculty'] as $col => $val) {
                if (empty($cur->{$col} ?? null)) {
                    $fields[$col] = $val;
                }
            }
            DB::table('faculties')->where('id', $id)->update(DemoKit::filter('faculties', $fields));
            $nFac++;
        }

        // الجامعة نفسها (بتتستخدم لو الكلية مرفعتش هويتها، وفي المستندات اللي بتحتاج اعتماد الجامعة)
        $cur = DB::table('universities')->where('id', $uniId)->first();
        $fields = [
            'stamp_path'          => DemoAvatar::stamp('university', [20, 54, 140]),
            'seal_path'           => DemoAvatar::seal('university', [160, 120, 20]),
            'signature_path'      => DemoAvatar::signature('uni_reg', [22, 38, 120]),
            'dean_signature_path' => DemoAvatar::signature('uni_president', [12, 24, 80]),
            'updated_at'          => DemoKit::now(),
        ];
        foreach (['dean_name_ar' => 'أ.د. عبد الرحمن محمود السيد', 'dean_name_en' => 'Prof. Abdelrahman Mahmoud El-Sayed', 'dean_title_ar' => 'رئيس الجامعة', 'dean_title_en' => 'University President'] as $col => $val) {
            if (empty($cur->{$col} ?? null)) {
                $fields[$col] = $val;
            }
        }
        DB::table('universities')->where('id', $uniId)->update(DemoKit::filter('universities', $fields));

        $this->command?->info('✔ تم: أختام وتوقيعات ' . $nFac . ' كليات + الجامعة (public/uploads/branding/demo/).');
        $this->command?->line('  المستندات الصادرة (بيان درجات/إفادة/إخلاء طرف...) وشهادات التخرج هتظهر بالختم والتوقيع عند التحميل. «ختم فعلي» (wet_stamp) بيتحدد من إعدادات كل نوع طلب.');
    }
}
