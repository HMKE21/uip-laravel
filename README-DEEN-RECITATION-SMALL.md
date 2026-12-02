# إضافة موديل quran-asr-small جنب quran-asr-tiny (الافتراضي = tiny، الأسرع)

## الملفات المتغيّرة
- `config/deen_recitation.php`: تعبئة بيانات `quran-asr-small` (الناشر، MIT، رابط الصفحة، الإسناد) + مفتاح `default_model`.
- `app/Http/Controllers/Api/DeenRecitationController.php`: الكتالوج بيرجّع `default: true` للموديل الافتراضي وبيرتّبه الأول.
- `src/pages/deen/DeenRecitationCheck.jsx`: اختيار بين الموديلين، وكل قياس متسجّل باسم موديله، والمتوسطات لكل موديل لوحده.

مفيش migration، ومفيش تغيير في `package.json`. الـ tiny مبيرجعش للمراجعة من جديد (البصمة بتاعته ما اتغيّرتش).

## على السيرفر
```bash
cd /var/www/uipe

# 1) انسخ ملفات الباك اند الاتنين فوق اللي عندك الأول (config + controller)

# 2) ملفات الموديل (نزّلتهم من صفحة Abdou/quran-asr-small على Hugging Face)
mkdir -p storage/app/deen-incoming/recitation/quran-asr-small
#    ارفع هنا: model.int8.onnx و tokens.txt  (الاتنين بس)

# 3) البصمات: احسبها من الملفات اللي نزّلتها بنفسك
sha256sum storage/app/deen-incoming/recitation/quran-asr-small/*
#    tokens.txt المفروض يطلع نفس بصمة الـ tiny: 75b53814499cee84a07c7b7a318524d30bcaf84273c0f8b28a04176023e8c74f
#    (لو طلع مختلف، وقّف وابعتلي الناتج)

# 4) .env (تحت)
nano .env

# 5) تسجيل + مراجعة
php artisan config:clear
php artisan deen:build-recitation --model=quran-asr-small
php artisan deen:review sync
php artisan deen:review submit  recitation-quran-asr-small --user=1 --note="MIT, checked license + training-data terms on the model page"
php artisan deen:review approve recitation-quran-asr-small --user=1 --note="..."
chown -R apache:apache storage/app/deen/recitation
php artisan deen:review list | grep -i recitation
```
**ما تستعملش `approve-all`.** واقرا بنفسك قسم الترخيص وبيانات التدريب في صفحة الموديل قبل `approve` (ده شغل المراجع).

## متغيرات `.env`
```
DEEN_ASR_SMALL_MODEL_SHA256=<بصمة model.int8.onnx من sha256sum>
DEEN_ASR_SMALL_TOKENS_SHA256=<بصمة tokens.txt من sha256sum>
# اختياري (الافتراضي أصلًا tiny): لتغيير الموديل الافتراضي بعد القياس من غير تعديل كود
DEEN_RECITATION_DEFAULT=quran-asr-tiny
```
باقي بيانات الـ small (الرابط، الترخيص، الإسناد) افتراضية في الـ config ومش محتاجة env.

## تحفظات
- **php -l ما اتعملش** (PHP مش موجود عندي)، والاختبارات ما اتشغّلتش. شغّل `php artisan test --filter=DeenRecitationTest` وابعتلي أي فشل.
- واجهة الـ small (أسماء الدخل والخرج والـ features) **متنسوخة من الـ tiny على افتراض إنها نفسها**، ما اتحققتش من الملف. صفحة الفحص بتعرض الأسماء الفعلية وبتحذّر لو حجم المخرجات مش مطابق لـ tokens.txt.
- "الأسرع = الافتراضي" معناها tiny لأنه أصغر (حوالي نص الحجم)، مش لأني قِستها. القياس على موبايلك هو اللي يحسم، ولو الـ small طلع أسرع غيّر `DEEN_RECITATION_DEFAULT`.
- بيانات التدريب ليها شروطها (الصفحة الرسمية بتقول إنها محتفظة بشروطها، ونسخة منقولة بتقول إن جزء منها غير تجاري). اتأكد قبل أي استخدام تجاري، خصوصًا مع الـ white-label.
