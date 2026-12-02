# قسم الدين — بند 3 (الباك اند): التحكم في الأقسام والإعدادات من قاعدة البيانات

## الفكرة
الإعدادات (تشغيل/إيقاف الأقسام، اشتراط الاعتماد، مراجعة الحلقات، الموديل الافتراضي للتسميع) كانت في .env بس.
دلوقتي بتتخزّن في جدول `deen_settings` وبتتطبّق فوق الـ config وقت الإقلاع، فالكود القديم (config('deen_*...')) شغال زي ما هو من غير تعديل.
لو مفيش صف للمفتاح، القيمة بتفضل من .env (fallback). لو الجدول لسه مش موجود، كل حاجة بتشتغل زي الأول.

## الملفات
جديد:
- database/migrations/2028_04_24_100000_create_deen_settings_table.php
- app/Services/Deen/DeenSettings.php
- app/Http/Controllers/Api/DeenSettingsController.php
- tests/Feature/DeenSettingsTest.php (10 اختبارات)
معدّل (تعديلات صغيرة):
- routes/deen.php (3 routes + use)
- app/Providers/AppServiceProvider.php (سطر واحد: DeenSettings::apply() في boot)
- app/Services/Deen/DeenStore.php (domainReviewRev/reviewRev بتضيف لاحقة من تعديلات الإعدادات عشان الـ ETag مايرجعش 304 قديم)

## الـ API (تحت /api/v1/deen/admin)
- GET  /settings           ← manage أو review. { ready, items:[{key,group,section,type,label_ar,label_en,hint_ar,hint_en,value,default,source:'db'|'env',updated_by,updated_at,options?}], rev }
- PUT  /settings/general   ← deen.manage. body { settings: { audio_enabled, recitation_enabled, halaqat_enabled, recorded_enabled, sync_enabled, recitation_default_model } }
- PUT  /settings/review    ← deen.review. body { settings: { require_approval, allow_self_approve, halaqat_require_review, halaqat_teacher_approval } }
- القيمة null لمفتاح = رجوع لقيمة .env. مفتاح من المجموعة التانية = 422. موديل مش في config = 422.

## التشغيل
1. انسخ الملفات فوق uip-laravel-main (راجع الملفات المعدّلة لو عدّلت عليها محليًا).
2. `php artisan migrate`
3. `php artisan config:clear`
4. `php artisan test --filter=DeenSettingsTest`

## تنبيهات صريحة
- php مش متركّب عندي: ما شغّلتش `php -l` ولا الاختبارات. شغّل DeenSettingsTest الأول وابعتلي أي فشل.
- الكاش 60 ثانية: لو عندك أكتر من سيرفر بكاش محلي لكل واحد، التعديل ممكن ياخد لحد دقيقة يوصل للباقي.
- مفاتيح مقصودة برّه الصفحة: DEEN_PUBLIC (الوصول العام)، مفتاح يوتيوب، مسارات التخزين، مهلات الشبكة. فضلت في .env.
- تسجيل التغييرات حاليًا في اللوج (deen.settings.changed)؛ هيتربط بسجل نشاط الأدمن في بند 6.
