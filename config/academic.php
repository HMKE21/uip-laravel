<?php

/**
 * دورة حياة الطالب الأكاديمية — القيم الافتراضية لشروط التخرج والمدة والإنذار.
 * الأولوية (الأدق يكسب): القسم ← الكلية ← الجامعة ← global ← القيم دي.
 * أي عمود فاضي (null) في جدول graduation_requirements بيرجع للمستوى الأعلى منه.
 */
return [
    // مدة الدراسة (سنين) والحد الأقصى المسموح قبل الفصل الأكاديمي (افتراضي = المدة × 1.5).
    'duration_years'        => 4,
    'max_years_factor'      => 1.5,
    'terms_per_year'        => 2,

    // الساعات المعتمدة المطلوبة للتخرج + أقل معدل تراكمي.
    'min_total_hours'       => 132,
    'min_cgpa'              => 2.0,

    // الإنذار الأكاديمي: معدل تراكمي أقل من الحد = إنذار، وعدد فصول إنذار متتالية يوصّل لخطر الفصل.
    'probation_cgpa'        => 2.0,
    'max_probation_terms'   => 3,

    // شروط التخرج الإضافية.
    'require_project'            => true,   // مشروع التخرج بتقدير نهائي ناجح
    'require_required_courses'   => true,   // كل المواد الإجبارية (courses.is_required) ناجح فيها
    'require_no_failed_courses'  => true,   // مفيش مادة راسب فيها لسه (لازم يعيدها وينجح)
    'require_fees_cleared'       => false,  // مفيش مستحقات مالية متأخرة

    // الفصل الصيفي.
    'summer_allowed'        => true,
    'max_summer_hours'      => 9,

    // مرتبة الشرف (معدل تراكمي).
    'honors_cgpa'           => 3.0,
    'high_honors_cgpa'      => 3.5,

    // تحديث students.academic_year من الساعات المنجزة بعد كل نشر نتيجة.
    'sync_level'            => true,
];
