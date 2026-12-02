# قسم الدين — بند 13 (تسليم 1): الباك اند لمساعد التسميع والحفظ

## القرار المعماري
- الموديل بيشتغل **على جهاز المستخدم** (onnxruntime-web في Web Worker). السيرفر بيسجّله ويقدّمه كحزمة أوفلاين بس.
- **مفيش أي endpoint بيستقبل صوت أو نتيجة تعرّف**، ومفيش تسجيل لمين نزّل الموديل (المسار تحت `/deen/` مستبعد من سجل النشاط أصلًا).
- مجال جديد `recitation` جنب المجالات الموجودة. كل موديل = مصدر مراجعة مستقل (`recitation-<code>`) بنفس سير F3: مسودة ← قيد المراجعة ← معتمد، وبصمة sha256 على (الترخيص + الإسناد + بصمات الملفات + إعدادات التشغيل): أي تغيير يرجّعه مسودة.
- ملفات الموديل بتتقدّم بنفس بوابة المراجعة (`sourceServable`): الموقوف أو غير المعتمد (لو `DEEN_REQUIRE_APPROVAL=true`) = 404.

## الملفات
جديد:
- config/deen_recitation.php (الموديلات، الحدود، الامتدادات المسموحة)
- app/Services/Deen/DeenRecitationBuilder.php
- app/Console/Commands/DeenBuildRecitation.php
- app/Http/Controllers/Api/DeenRecitationController.php
- tests/Feature/DeenRecitationTest.php (9 اختبارات)
معدّل (تعديلات صغيرة):
- app/Services/Deen/DeenDomains.php (ثابت RECITATION + recitationKey + إضافته لـ ALL)
- routes/deen.php (مجموعة `recitation`)
- app/Http/Controllers/Api/DeenOfflineController.php (حزم الموديلات + نسخة الـ ETag بقت 6)
- app/Services/Deen/DeenPrivacyService.php (ضمانات الصوت + ملخص `recitation`)
- app/Services/Deen/DeenHomeService.php (`modules.recitation.available`)

**مفيش migration جديد.**

## التشغيل
1. انسخ الملفات فوق uip-laravel-main (الملفات المعدّلة: قارنها لو عدّلت عليها محليًا).
2. `php artisan config:clear`
3. بيانات `quran-asr-tiny` (الناشر Abdou/Abdeladim Fadheli، الترخيص **MIT**، رابط الصفحة) اتأكدت منها من صفحة الموديل على Hugging Face وهي الافتراضية في config. لو غيّرت المصدر عدّلها بـ `DEEN_ASR_TINY_*` في `.env`. **الأمر بيرفض التسجيل لو الترخيص/الإسناد/الرابط فاضيين.**
4. نزّل ملفات الموديل بنفسك من المصدر الأصلي (السيرفر مبينزّلش من النت) وحطها في
   `storage/app/deen-incoming/recitation/quran-asr-tiny/` (الاتنين: `model.int8.onnx` حوالي 19MB و`tokens.txt` من نفس الريبو).
   موصى بيه: حط بصمة sha256 المتوقعة في `files` في config عشان أي ملف غلط أو تالف يتكشف.
5. `php artisan deen:build-recitation --model=quran-asr-tiny` ثم `php artisan deen:review sync`
6. من صفحة الأدمن (`/admin/deen`) المصدر هيظهر في المجال `recitation`: المراجع يفتح الترخيص والإسناد من الصفحة الأصلية ويعتمد.
7. اختبار: `php artisan test --filter=DeenRecitationTest` (و DeenPrivacyTest / DeenSyncTest ما اتأثروش).

## الـ API (تحت /api/v1/deen، uip.auth + deen.use)
- GET `recitation/catalog` ← { ready, items:[{id,name_ar,name_en,version,bytes,files:[{name,bytes,sha256,path}],runtime,license,license_url,attribution,source_url,notice,published_wer,wer_source:'publisher',on_device:true}] } (المعتمد فقط)
- GET `recitation/{code}` ← بطاقة الموديل (model-card.json)
- GET `recitation/{code}/files/{name}` ← الملف نفسه، بيدعم Range، و ETag = sha256 الملف. الفرونت لازم يتحقق من البصمة بعد التحميل قبل التشغيل.
- GET `offline/manifest` ← فيه حزمة `recitation:<code>` (type=recitation): files فيها path وbytes وsha256، ومعاها runtime والترخيص والإسناد (لصفحة «عن» أوفلاين).
- GET `home` ← `modules.recitation = { available, models[] }`
- GET `privacy/overview` ← `guarantees.audio_recordings_stored=false` و`audio_sent_to_server=false` و`recitation_processed_on_device=true` + كتلة `recitation`.

## تحفظات صريحة
- **نسبة الخطأ (7% / 4.5%) رقم الناشر نفسه**، بتتنشر بـ `wer_source: 'publisher'`. التسليم 2 (صفحة الفحص) هو اللي بيقيس على جهازك.
- **تصحيح:** ترخيص `quran-asr-tiny` الفعلي **MIT** (الكود والأوزان) مش CC BY 4.0 اللي اتقال في البحث الأول؛ بيانات التدريب ليها شروطها الخاصة (مكتوبة في `notice`). المراجع لسه لازم يفتح الصفحة ويتأكد قبل الاعتماد. `quran-asr-small` ما اتفحصش، بياناته فاضية عمدًا.
- **php -l اتعمل على كل الملفات والاختبارات ما اتشغّلتش** (مفيش vendor عندي)، فشغّل DeenRecitationTest الأول وابعتلي أي فشل.
- الفرونت (التسليم 2) لازم يتعامل مع `files[].sha256` ويكمّل التحميل بـ Range، ويمسح الموديل من الجهاز لو اختفى من الكتالوج (إيقاف).
- مجموعة مزامنة سجل الحفظ (`hifz`) مش في التسليم ده؛ هتتضاف في التسليم 4 (تعديل صغير في config/deen_sync.php).
