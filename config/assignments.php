<?php

/**
 * التكليفات والتسليمات. كل القيم قابلة للتعديل من الـ .env.
 */
return [
    // توقيت المؤسسة: بيتفسّر بيه أي موعد بيكتبه الدكتور (آخر موعد، وقت النشر…) وبيتعرض بيه للطلاب.
    // قاعدة البيانات بتخزّن بتوقيت التطبيق (UTC). الافتراضي نفس توقيت الحضور.
    'timezone'              => env('ASSIGNMENTS_TIMEZONE', env('ATTENDANCE_TIMEZONE', 'Africa/Cairo')),

    // سماح بالدقايق بعد آخر موعد قبل ما التسليم يتعلّم "متأخر" (مشاكل النت لحظة التسليم).
    'grace_minutes'         => (int) env('ASSIGNMENTS_GRACE_MINUTES', 2),

    // أقصى حجم لملف التسليم (ميجا) — الدكتور يقدر يحدّد أقل من كده لكل تكليف.
    'max_file_mb'           => (int) env('ASSIGNMENTS_MAX_FILE_MB', 20),

    // أقصى عدد محاولات مسموح للدكتور يحدّده (حماية من قيم مبالغ فيها).
    'max_attempts_cap'      => (int) env('ASSIGNMENTS_MAX_ATTEMPTS_CAP', 20),

    // تذكيرات الموعد النهائي للطلاب اللي لسه ما سلّموش (بالساعات قبل الموعد). الأمر: assignments:notify
    'reminder_hours'        => array_values(array_filter(array_map('intval', explode(',', (string) env('ASSIGNMENTS_REMINDER_HOURS', '24,3'))))),

    // أقصى عدد نسخ (محاولات) محفوظة في سجل الطالب للتكليف الواحد.
    'max_versions_kept'     => (int) env('ASSIGNMENTS_MAX_VERSIONS', 30),
];
