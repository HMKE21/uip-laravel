<?php

/**
 * قسم الدين — بند 4: إدارة المحتوى (إعادة الاستيراد، مقارنة النسخ، تقرير المصادر، موديلات التسميع).
 *
 * كل القيم دي حدود تشغيل وأمان، مش إعدادات بتتغيّر من صفحة الأدمن (دي في deen_settings — بند 3).
 */
return [
    'reimport' => [
        /**
         * طريقة تشغيل إعادة الاستيراد:
         *   after_response (الافتراضي) = بيتنفّذ بعد ما الرد يتبعت لنفس الـ worker، من غير ما تحتاج queue worker شغّال.
         *   queue                      = بيتحط في الـ queue (لازم php artisan queue:work شغّال، وإلا هيفضل queued).
         */
        'mode' => env('DEEN_ADMIN_REIMPORT_MODE', 'after_response'),

        /**
         * استيرادات بتنزّل من النت (المصحف، الحديث، الأذكار). الروابط من الإعدادات مش من المستخدم.
         * false = الأدمن يقدر يعيد بناء المحتوى المحلي بس (أدوات، قرّاء، أدلة، اختبارات، معرفة، رفوف، موديلات).
         */
        'network' => (bool) env('DEEN_ADMIN_NETWORK_IMPORT', true),

        /** مدة قفل التشغيل (ثواني): مهمة واحدة بس في نفس الوقت، والقفل بينتهي لوحده لو العملية وقعت. */
        'lock_seconds' => (int) env('DEEN_ADMIN_REIMPORT_LOCK', 3600),

        /** أقصى مدة تنفيذ للمهمة (ثواني). */
        'timeout' => (int) env('DEEN_ADMIN_REIMPORT_TIMEOUT', 1800),

        /** أقصى حجم لمخرجات الأمر المحفوظة في سجل المهمة (بايت). */
        'output_bytes' => 20000,
    ],

    'versions' => [
        /** حفظ نسخة من ملفات المصدر قبل إعادة الاستيراد (عشان المقارنة تعرض الفرق الفعلي). false = بصمات بس. */
        'archive' => (bool) env('DEEN_VERSIONS_ARCHIVE', true),

        /** مكان الأرشيف: بره storage/app/deen عشان مفيش حاجة منه تتقدّم للمستخدمين. */
        'path' => env('DEEN_VERSIONS_PATH', storage_path('app/deen-versions')),

        /** ملف أكبر من كده بيتسجّل ببصمته بس (من غير نسخة)، زي ملفات ONNX. */
        'max_file_bytes' => 2 * 1024 * 1024,

        /** أقصى حجم لأرشيف نسخة واحدة (مضغوط)، وأقصى عدد ملفات بتتبصم لمصدر واحد. */
        'max_archive_bytes' => 40 * 1024 * 1024,
        'max_files' => 2000,

        /** عدد النسخ المؤرشفة اللي بتفضل لكل مصدر (الأقدم بيتمسح أرشيفه، وبصمته بتفضل في السجل). */
        'keep' => 6,

        /** أقصى عدد فروق بتتعرض في مقارنة ملف واحد، وأقصى عدد ملفات متغيّرة بتتفصّل. */
        'diff_max_changes' => 200,
        'diff_max_files' => 40,
    ],

    /** بند 5: المراقبة والصيانة — حدود التنبيهات (مش إعدادات بتتغيّر من الصفحة). */
    'maintenance' => [
        /** مهمة إعادة استيراد queued/running أقدم من كده (بالدقايق) تتعتبر عالقة. */
        'stuck_task_minutes' => (int) env('DEEN_MAINT_STUCK_MINUTES', 60),

        /** تنبيه لو المساحة الفاضية على ديسك المحتوى أقل من النسبة دي (%). تحت نصفها بيبقى critical. */
        'disk_free_min_pct' => (float) env('DEEN_MAINT_DISK_FREE_MIN_PCT', 10),

        /** أقصى عدد مفاتيح مصادر بتتعرض جوّه تنبيه واحد (العدد الكلي بيتبعت لوحده). */
        'alert_list_max' => 25,

        /** تنبيه لو فيه مستخدمين مزامنة ومفيش أي مزامنة من أكتر من العدد ده من الأيام. 0 = مقفول. */
        'sync_stale_days' => (int) env('DEEN_MAINT_SYNC_STALE_DAYS', 0),
    ],

    'report' => [
        /** كل أعمدة تقرير المصادر (بالترتيب). بتتطبّق على JSON وCSV. */
        'columns' => [
            'key', 'domain', 'type', 'name_ar', 'name_en', 'status', 'servable', 'in_manifest',
            'items', 'license', 'license_url', 'source_url', 'attribution',
            'sha256', 'approved_sha256', 'fetched_at',
            'submitted_by', 'submitted_at', 'reviewed_by', 'reviewed_at', 'approved_by', 'approved_at',
            'files_expected', 'files_found', 'review_note',
        ],
    ],
];
