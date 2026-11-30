# قسم الدين — الباك اند F4: التذكيرات والإشعارات المحلية

## القرار المعماري
التذكيرات **محلية على الجهاز** (Capacitor LocalNotifications): اللي اتفعّل وإمتى بيتخزّن ويتجدول على الجهاز بس، والسيرفر
**مبيخزّنش ولا بيعرف** أي تذكير لأي مستخدم (يخدم F6: سجل العبادات مخفي). مفيش جداول ولا migration.
دور السيرفر الوحيد: يقدّم **كتالوج التذكيرات** (الأنواع، المواعيد الافتراضية، نصوص الإشعار عربي/إنجليزي، الحدود) كملف ثابت،
فتعدّل الصياغة من غير نسخة تطبيق جديدة.

## الملفات
جديد:
- config/deen_reminders.php (الكتالوج + الحدود + قناة الإشعارات + مفتاح DEEN_REMINDERS_ENABLED)
- app/Services/Deen/DeenReminderCatalog.php (تحقق من كل عنصر؛ العنصر الغلط بيتشال بدل ما يبوّظ الرد)
- app/Http/Controllers/Api/DeenReminderController.php
- tests/Unit/DeenReminderCatalogTest.php (6 اختبارات)
- README-DEEN-BACKEND-F4.md

معدّل:
- routes/deen.php (سطر route واحد + use)

## التشغيل
1. انسخ الملفات فوق uip-laravel-main (نفس المسارات)
2. `php artisan config:clear`  (لو الكونفيج متخزّن)
3. مفيش migrate ولا أوامر أخرى.
4. جرّب: `GET /api/v1/deen/reminders/catalog` ← `data.items` فيها 9 عناصر (7 متاحة + 2 "قريبًا": prayer_before و white_days مربوطين ببند 5)
5. اختبار: `php artisan test --filter=DeenReminderCatalogTest`

## الـ API
GET /api/v1/deen/reminders/catalog  (uip.auth + deen.use، throttle 60/دقيقة، ETag + Cache-Control)
الرد: { enabled, version, limits{max_custom,max_title,min_gap_minutes}, channel{id,name_ar,name_en,...}, items[ {id,group,kind(daily|weekly),icon,time,days(0=الأحد),link,requires,available,title_ar,title_en,body_ar,body_en} ] }

## نقط مهمة
- تغيير الصياغة/المواعيد الافتراضية: عدّل config/deen_reminders.php وزوّد `revision` (الـ ETag بيتغيّر والفرونت بياخد التحديث).
- DEEN_REMINDERS_ENABLED=false بيوقف الميزة (الكتالوج بيرجع فاضي والفرونت بيعرض "غير متاحة").
- `link` مسار نسبي جوّه /deen/ (فاضي = الرئيسية، resume = آخر موضع قراءة)؛ التحقق بيمنع أي مسار خارجي أو فيه `..`.
- نصوص الإشعار تنبيهات عامة من غير آيات/أحاديث، فمش بتحتاج مسار المراجعة الشرعية (F3). لما نضيف نص ديني في إشعار هيدخل المراجعة.
- php -l اتعمل على كل الملفات، والاختبارات الستة اشتغلت بنجاح (بشيم PHPUnit بسيط لأن vendor مش متاح عندي)؛ لكن route/الكنترولر نفسهم ما اتجرّبوش على لارافيل شغّال.
