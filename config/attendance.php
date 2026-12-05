<?php

/**
 * الحضور والغياب (QR + موقع جغرافي + جدول المحاضرات). كل القيم قابلة للتعديل من الـ .env.
 */
return [
    // نسبة الغياب (من الحصص المسجّلة) اللي عندها الطالب بيتحرم من المادة / بيتنبّه.
    'max_absence_percent'   => (float) env('ATTENDANCE_MAX_ABSENCE_PERCENT', 25),
    'warn_absence_percent'  => (float) env('ATTENDANCE_WARN_ABSENCE_PERCENT', 15),

    // مدة فتح التحضير (دقايق) وبعد كام دقيقة من بداية الحصة الطالب يتحسب "متأخر".
    'default_minutes'       => (int) env('ATTENDANCE_DEFAULT_MINUTES', 15),
    'max_minutes'           => (int) env('ATTENDANCE_MAX_MINUTES', 120),
    'late_after_minutes'    => (int) env('ATTENDANCE_LATE_AFTER_MINUTES', 10),

    // الـ QR بيتغيّر كل qr_step ثانية، والمقبول الحالي + السابق بس (يعني صورة مسرّبة بتموت في ≤ 2×step).
    'qr_step_seconds'       => (int) env('ATTENDANCE_QR_STEP', 30),

    // الجيوفنس: نصف قطر الكلية الافتراضي، ونصف قطر حوالين مكان الدكتور وقت فتح التحضير،
    // وأقصى دقة GPS مقبولة (أكبر من كده الموقع مش موثوق).
    'default_campus_radius_m' => (int) env('ATTENDANCE_CAMPUS_RADIUS_M', 300),
    'doctor_radius_m'         => (int) env('ATTENDANCE_DOCTOR_RADIUS_M', 150),
    'max_accuracy_m'          => (int) env('ATTENDANCE_MAX_ACCURACY_M', 100),

    // مفاتيح تشغيل (الأدمن يقدر يغيّرها من بوابته).
    'geofence_enabled'        => (bool) env('ATTENDANCE_GEOFENCE_ENABLED', true),
    'one_device_per_student'  => (bool) env('ATTENDANCE_ONE_DEVICE', true),

    // ---- الجدول الزمني (المحاضرات)
    // التوقيت المحلي للمؤسسة: بيتقارن بيه أوقات الحصص (09:00 …). قاعدة البيانات بتخزّن بتوقيت التطبيق (UTC).
    'timezone'                => env('ATTENDANCE_TIMEZONE', 'Africa/Cairo'),
    // يُسمح بفتح التحضير قبل بداية الحصة بكام دقيقة (قبل كده مينفعش).
    'early_open_minutes'      => (int) env('ATTENDANCE_EARLY_OPEN_MINUTES', 10),
    // بعد نهاية الحصة بكام دقيقة يفضل التحضير ينفع يتفتح/يتمدد (مفيش فتح جديد بعد كده).
    'grace_after_end_minutes' => (int) env('ATTENDANCE_GRACE_AFTER_END', 10),
    // لازم يكون للمادة جدول محاضرات عشان التحضير يتفتح (غير كده بس حصة تعويضية بسبب مكتوب).
    'require_schedule'        => (bool) env('ATTENDANCE_REQUIRE_SCHEDULE', true),
    // التحضير اللي اتقفل من غير ولا حضور/عذر → بيتعتبر "لم تُعقد" ومبيتسجّلش غياب على حد.
    'void_if_empty'           => (bool) env('ATTENDANCE_VOID_IF_EMPTY', true),

    // ---- الحماية والتدقيق
    // عدد محاولات التسجيل المرفوضة للطالب الواحد في نفس التحضير قبل ما يتقفل عليه مؤقتًا (10 دقايق).
    'max_failed_attempts'     => (int) env('ATTENDANCE_MAX_FAILED_ATTEMPTS', 8),
    // بعد كام ساعة من نهاية التحضير يتقفل التعديل اليدوي على المدرّس (الكلية/الجامعة تقدر دايمًا).
    'edit_window_hours'       => (int) env('ATTENDANCE_EDIT_WINDOW_HOURS', 72),
    // مهلة الطالب لتقديم عذر عن غياب (أيام من تاريخ الحصة). 0 = بدون حد.
    'excuse_window_days'      => (int) env('ATTENDANCE_EXCUSE_WINDOW_DAYS', 7),
];
