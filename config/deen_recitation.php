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
 * quran-asr-tiny و quran-asr-small: الناشر والترخيص (MIT) من صفحة كل موديل على Hugging Face. شروط بيانات التدريب لازم تتقري من الصفحة قبل الاعتماد.
 *   نسبة الخطأ (WER) المنشورة رقم الناشر نفسه، مش قياس مستقل.
 */
return [
    /** مفتاح عام: false = المجال مبيتبنيش ولا بيتقدّم. */
    'enabled' => (bool) env('DEEN_RECITATION_ENABLED', true),

    /**
     * الموديل الافتراضي، وهو الوحيد اللي بيظهر للناس. الموديل التاني (الأصغر) بيتقدّم احتياطي بس:
     * لو الافتراضي مش متاح (مش معتمد / موقوف / مش مبني) الكتالوج بيرجّع الباقي بدله. تغييره = متغير env واحد من غير تعديل كود.
     */
    'default_model' => env('DEEN_RECITATION_DEFAULT', 'quran-asr-small'),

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
            // من صفحة الموديل على Hugging Face (اتأكدت منها): الناشر Abdou = Abdeladim Fadheli، الترخيص MIT للكود والأوزان.
            'source_url'  => env('DEEN_ASR_TINY_SOURCE_URL', 'https://huggingface.co/Abdou/quran-asr-tiny'),
            'license'     => env('DEEN_ASR_TINY_LICENSE', 'MIT'),
            'license_url' => env('DEEN_ASR_TINY_LICENSE_URL', 'https://opensource.org/license/mit'),
            'attribution' => env('DEEN_ASR_TINY_ATTRIBUTION', 'quran-asr-tiny © Abdeladim Fadheli (Hugging Face: Abdou), MIT License — huggingface.co/Abdou/quran-asr-tiny'),
            'notice'      => 'Code and weights are MIT; the training data keeps its own terms. Runs on the user device only. Output is a suggestion, not a ruling, and does not replace a teacher.',
            'files'       => [
                // الملفات اللي بنحتاجها بس من الريبو: model.int8.onnx (≈19MB) و tokens.txt. حط بصماتها هنا بعد ما تنزّلهم (sha256sum) لو عايز البناء يتحقق منها:
                'model.int8.onnx' => ['sha256' => '58de6db034bb4f6516b3bc1c68e7a0ac4e77abffe603a550ee87b39dcd0c7ac6'],
                'tokens.txt'      => ['sha256' => '75b53814499cee84a07c7b7a318524d30bcaf84273c0f8b28a04176023e8c74f'],
            ],
            'runtime' => [
                'engine'        => 'onnxruntime-web',
                'format'        => 'onnx',
                'quantization'  => 'int8',
                'model_file'    => 'model.int8.onnx',
                'vocab_file'    => 'tokens.txt',        // سطر لكل توكن بصيغة "<رمز> <رقم>" (الصفر = <blk>)
                'sample_rate'   => 16000,
                'language'      => 'ar',
                'riwaya'        => 'hafs',
                // واجهة الموديل (حسب كود التصدير في الريبو): دخل x [N,T,80] float32 + x_lens int64، خرج log_probs + log_probs_len، greedy CTC.
                'io' => ['input' => 'x', 'input_lens' => 'x_lens', 'output' => 'log_probs', 'output_lens' => 'log_probs_len', 'decoder' => 'ctc-greedy', 'blank_id' => 0, 'word_token' => '▁', 'subsampling' => 4],
                // وصفة الـ features (Kaldi fbank): الموديل بياخد features مش صوت خام، والفرونت بيحسبها على الجهاز.
                'features' => ['type' => 'kaldi-fbank', 'num_bins' => 80, 'frame_length' => 400, 'frame_shift' => 160, 'fft' => 512, 'window' => 'povey', 'preemphasis' => 0.97, 'dither' => 0, 'snip_edges' => false, 'low_freq' => 20, 'high_freq' => 7600, 'samples' => 'float[-1,1]', 'cmvn' => false],
            ],
            'published_wer' => 0.0708,   // int8 على benchmark الناشر (600 مقطع): WER 7.08% / CER 2.86% — رقم الناشر مش قياس مستقل
            'limitations'   => [
                'ar' => 'نسبة الخطأ مش صفر: ممكن تظهر علامات غلط أو صح بالغلط. النتيجة اقتراح مش حكم، والموديل مبيتحقق من التجويد ولا الحركات، وأضعف مع تسجيلات الموبايل المزعجة (الناشر نفسه نشر WER أعلى لها: ≈18%).',
                'en' => 'The error rate is not zero. Results are suggestions, not rulings. The model does not check tajweed or vowel marks, and is weaker on noisy phone recordings (the publisher reports about 18% WER on them).',
            ],
        ],
        'quran-asr-small' => [
            'name_ar'     => 'موديل التعرف على التلاوة (أدق)',
            'name_en'     => 'Quran recitation recognition model (small)',
            // من صفحة الموديل على Hugging Face: الناشر Abdou (Abdeladim Fadheli)، الترخيص MIT. بيانات التدريب ليها شروطها الخاصة (tlog: CC-BY-4.0 حسب الصفحة)،
            // وفيه بيانات تانية لازم تتقري من قسم الـ datasets في الصفحة قبل أي استخدام تجاري: اتأكد منها بنفسك قبل ما تعتمد المصدر.
            'source_url'  => env('DEEN_ASR_SMALL_SOURCE_URL', 'https://huggingface.co/Abdou/quran-asr-small'),
            'license'     => env('DEEN_ASR_SMALL_LICENSE', 'MIT'),
            'license_url' => env('DEEN_ASR_SMALL_LICENSE_URL', 'https://opensource.org/license/mit'),
            'attribution' => env('DEEN_ASR_SMALL_ATTRIBUTION', 'quran-asr-small © Abdeladim Fadheli (Hugging Face: Abdou), MIT License — huggingface.co/Abdou/quran-asr-small'),
            'notice'      => 'Code and weights are MIT; the training data keeps its own terms (see the model page). Runs on the user device only. Output is a suggestion, not a ruling, and does not replace a teacher.',
            'files'       => [
                // البصمات اختيارية: بعد ما تنزّل الملفين من الصفحة الأصلية احسبهم بـ sha256sum وحطهم في .env (أو هنا) عشان أي ملف غلط أو تالف يتكشف.
                // ما تاخدش البصمة من نسخة منقولة (mirror): خدها من الملف اللي نزّلته من صفحة الناشر.
                'model.int8.onnx' => ['sha256' => env('DEEN_ASR_SMALL_MODEL_SHA256', '')],
                'tokens.txt'      => ['sha256' => env('DEEN_ASR_SMALL_TOKENS_SHA256', '')],
            ],
            'runtime' => [
                'engine'        => 'onnxruntime-web',
                'format'        => 'onnx',
                'quantization'  => 'int8',
                'model_file'    => 'model.int8.onnx',
                'vocab_file'    => 'tokens.txt',
                'sample_rate'   => 16000,
                'language'      => 'ar',
                'riwaya'        => 'hafs',
                // [غير مؤكد] نفس واجهة وfeatures الـ tiny (نفس عائلة الموديل ونفس tokens.txt). مش متحقق منها من الملف نفسه:
                // صفحة الفحص بتعرض أسماء الدخل والخرج الفعلية لما المحرك يشتغل، وبتحذّر لو حجم المخرجات مش مطابق للرموز.
                'io' => ['input' => 'x', 'input_lens' => 'x_lens', 'output' => 'log_probs', 'output_lens' => 'log_probs_len', 'decoder' => 'ctc-greedy', 'blank_id' => 0, 'word_token' => '▁', 'subsampling' => 4],
                'features' => ['type' => 'kaldi-fbank', 'num_bins' => 80, 'frame_length' => 400, 'frame_shift' => 160, 'fft' => 512, 'window' => 'povey', 'preemphasis' => 0.97, 'dither' => 0, 'snip_edges' => false, 'low_freq' => 20, 'high_freq' => 7600, 'samples' => 'float[-1,1]', 'cmvn' => false],
            ],
            'published_wer' => 0.0449,   // رقم الناشر نفسه على benchmark الناشر: WER 4.49% / CER 2.17% (وعلى تسجيلات الموبايل ≈10.45%). مش قياس مستقل
            'limitations'   => [
                'ar' => 'نسبة الخطأ مش صفر: ممكن تظهر علامات غلط أو صح بالغلط. النتيجة اقتراح مش حكم، والموديل مبيتحقق من التجويد ولا الحركات، وأتقل وأبطأ من الموديل الصغير على الموبايلات الضعيفة.',
                'en' => 'The error rate is not zero. Results are suggestions, not rulings. The model does not check tajweed or vowel marks, and it is heavier and slower than the tiny model on weak phones.',
            ],
        ],
    ],
];
