<?php

/**
 * التسجيل الأكاديمي — القيم الافتراضية (لو الجامعة/الكلية ما حدّدوش سياسة خاصة بيهم).
 * الأولوية: سياسة الكلية ← الجامعة ← القيم دي.
 *  - enforce_period        : التسجيل/الحذف مسموح بس خلال فترة مفتوحة (مقفول افتراضيًا عشان ما نوقّفش التسجيل الحالي).
 *  - enforce_prerequisites : لازم الطالب ناجح (نتيجة منشورة) في كل المتطلبات السابقة.
 *  - enforce_hours         : حد أقصى للساعات (المسجّل + الطلبات المعلّقة)، بيتغيّر مع المعدل التراكمي.
 *  - enforce_conflicts     : منع تعارض مواعيد المحاضرات مع مواد الطالب الحالية (بحسب مجموعته).
 *  - enforce_schedule      : منع التسجيل في مادة (أو مجموعة) لسه ملهاش جدول محاضرات.
 *  - enforce_payment       : ممنوع التسجيل في أي مادة قبل سداد الدفعة الأولى (القسط الأول) من المصروفات الدراسية، ولا مع قسط متأخر.
 * - enforce_same_group    : تسجيل الجدول بالجروبات — كل مواد الطالب لازم تبقى على نفس رقم الجروب (مثال: Group 1).
 * موافقة الجامعة/الكلية/مدرّس المادة على الطلب بتعدّي القواعد دي (استثناء مقصود).
 */
return [
    'enforce_period'        => false,
    'enforce_prerequisites' => true,
    'enforce_hours'         => true,
    'enforce_conflicts'     => true,
    'enforce_schedule'      => true,
    'enforce_payment'       => true,
    'enforce_same_group'    => true,
    'max_hours'             => 18,
    'low_gpa_threshold'     => 2.0,
    'low_gpa_max_hours'     => 12,
    'high_gpa_threshold'    => 3.0,
    'high_gpa_max_hours'    => 21,
];
