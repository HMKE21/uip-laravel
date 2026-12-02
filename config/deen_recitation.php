<?php

/**
 * قسم الدين — بند 13: مساعد التسميع والحفظ (على الجهاز).
 *
 * المجال ده بيسجّل موديلات التعرف على التلاوة كمصادر مراجعة (ترخيص + إسناد + بصمة) وبيقدّمها كحزم أوفلاين.
 * الموديل بيشتغل بالكامل على جهاز المستخدم (onnxruntime-web داخل Web Worker). السيرفر:
 *   - مبيستقبلش أي صوت ولا نتيجة تعرّف (مفيش endpoint بيقبل رفع صوت).
 *   - مبيسجّلش مين نزّل الموديل (المسار تحت /v1/deen/ مستبعد من سجل النشاط).
 *
 * طريقة التسجيل:
 *   1. حط ملفات الموديل في  storage/app/deen-incoming/recitation/<code>/  (أو مسار تاني بـ --dir).
 *   2. php artisan deen:build-recitation --model=<code>
 *   3. php artisan deen:review sync  ← وبعدين المراجع الشرعي/التقني يعتمده من صفحة الأدمن.
 * الأمر بيرفض التسجيل لو الترخيص أو الإسناد أو رابط المصدر فاضي، أو لو بصمة ملف مش مطابقة للمتوقع (لو اتحددت).
 *
 * ⚠ مهم: القيم الافتراضية للإسناد ورابط المصدر فاضية عمدًا. لازم تتملا من صفحة المصدر الأصلية (اسم الناشر بالظبط ورابط الموديل)
 *   من خلال متغيرات البيئة تحت أو تعديل الملف ده. نسبة الخطأ (WER) المنشورة رقم الناشر نفسه، مش قياس مستقل.
 */
return [
    /** مفتاح عام: false = المجال مبيتبنيش ولا بيتقدّم. */
    'enabled' => (bool) env('DEEN_RECITATION_ENABLED', true),

    /** مجلد استلام ملفات الموديلات قبل التسجيل (بره storage/app/deen عشان مفيش حاجة تتقدّم قبل الاعتماد). */
    'incoming_path' => env('DEEN_RECITATION_INCOMING', storage_path('app/deen-incoming/recitation')),

    /** حدود أمان. */
    'limits' => [
        'max_file_bytes'  => (int) env('DEEN_RECITATION_MAX_FILE_BYTES', 150 * 1024 * 1024),
        'max_total_bytes' => (int) env('DEEN_RECITATION_MAX_TOTAL_BYTES', 250 * 1024 * 1024),
        'max_files'       => 12,
    ],

    /** أنواع الملفات المسموحة (الامتداد => Content-Type). أي امتداد تاني بيترفض وقت البناء. */
    'allowed_extensions' => [
        'onnx' => 'application/octet-stream',
        'json' => 'application/json',
        'txt'  => 'text/plain; charset=utf-8',
    ],

    /**
     * الموديلات. المفتاح = كود الموديل (حروف صغيرة وأرقام وشرطات، 2–39).
     *
     * files: اسم الملف => ['sha256' => بصمة متوقعة (اختياري لكن موصى بيه — لو حطيتها وملف مختلف جه، البناء بيفشل)]
     * runtime: بيانات بيحتاجها الفرونت وبتتنشر زي ما هي في بطاقة الموديل (من غير أي أسرار).
     * published_wer: نسبة الخطأ اللي نشرها صاحب الموديل (رقم الناشر، مش قياس مستقل). بتظهر للمراجع والمستخدم كـ "منشورة من الناشر".
     */
    'models' => [
        'quran-asr-tiny' => [
            'name_ar'     => 'موديل التعرف على التلاوة (صغير)',
            'name_en'     => 'Quran recitation recognition model (tiny)',
            'source_url'  => env('DEEN_ASR_TINY_SOURCE_URL', ''),
            'license'     => env('DEEN_ASR_TINY_LICENSE', 'CC BY 4.0'),   // حسب ما نُشر عن الموديل؛ المراجع يتأكد من صفحة الناشر
            'license_url' => env('DEEN_ASR_TINY_LICENSE_URL', 'https://creativecommons.org/licenses/by/4.0/'),
            'attribution' => env('DEEN_ASR_TINY_ATTRIBUTION', ''),         // لازم تتملا باسم الناشر/المصدر الأصلي
            'notice'      => 'Runs on the user device only. Output is a suggestion, not a ruling, and does not replace a teacher.',
            'files'       => [
                // 'model.int8.onnx' => ['sha256' => '...'],
            ],
            'runtime' => [
                'engine'        => 'onnxruntime-web',
                'format'        => 'onnx',
                'quantization'  => 'int8',
                'model_file'    => 'model.int8.onnx',   // الملف اللي الفرونت بيحمّله للـ Worker (لازم يكون ضمن files)
                'vocab_file'    => 'vocab.json',        // قاموس الحروف (لو الموديل محتاجه)
                'sample_rate'   => 16000,
                'language'      => 'ar',
                'riwaya'        => 'hafs',
            ],
            'published_wer' => 0.07,
            'limitations'   => [
                'ar' => 'نسبة الخطأ مش صفر: ممكن تظهر علامات غلط أو صح بالغلط. النتيجة اقتراح مش حكم، والموديل مبيتحقق من التجويد ولا الحركات.',
                'en' => 'The error rate is not zero. Results are suggestions, not rulings. The model does not check tajweed or vowel marks.',
            ],
        ],
        'quran-asr-small' => [
            'name_ar'     => 'موديل التعرف على التلاوة (أدق)',
            'name_en'     => 'Quran recitation recognition model (small)',
            'source_url'  => env('DEEN_ASR_SMALL_SOURCE_URL', ''),
            'license'     => env('DEEN_ASR_SMALL_LICENSE', ''),            // مش متأكد من ترخيصه: لازم تتحقق من صفحة الناشر قبل التسجيل
            'license_url' => env('DEEN_ASR_SMALL_LICENSE_URL', ''),
            'attribution' => env('DEEN_ASR_SMALL_ATTRIBUTION', ''),
            'notice'      => 'Runs on the user device only. Output is a suggestion, not a ruling, and does not replace a teacher.',
            'files'       => [],
            'runtime' => [
                'engine'        => 'onnxruntime-web',
                'format'        => 'onnx',
                'quantization'  => 'int8',
                'model_file'    => 'model.int8.onnx',
                'vocab_file'    => 'vocab.json',
                'sample_rate'   => 16000,
                'language'      => 'ar',
                'riwaya'        => 'hafs',
            ],
            'published_wer' => 0.045,
            'limitations'   => [
                'ar' => 'نسبة الخطأ مش صفر: ممكن تظهر علامات غلط أو صح بالغلط. النتيجة اقتراح مش حكم، والموديل مبيتحقق من التجويد ولا الحركات.',
                'en' => 'The error rate is not zero. Results are suggestions, not rulings. The model does not check tajweed or vowel marks.',
            ],
        ],
    ],
];
