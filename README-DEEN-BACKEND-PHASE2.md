# قسم الدين — المرحلة 2 (باك اند) — بند 7: متابعة العبادات + الأهداف + خطط الختمة + الإحصائيات — **غير مجرَّب**

## القرار المعماري (الخصوصية أولًا — F6)
سجل العبادات هو أحسّ بيانات في القسم، فالسيرفر **مبيشوفوش ولا بيحسبه**:
- **الكتالوج (هيكل فقط)** بيتقدّم من السيرفر كمصدر ثابت `tools-worship` ويمشي على المراجعة الشرعية (F3) زي السبحة والمواقيت.
- **السجل/الأهداف/الختمات** بتتخزّن **على الجهاز**، ومزامنتها اختيارية في المجموعات الحساسة اللي كانت محجوزة من F5 (`ibadah` / `goals` / `khatma`): مشفّرة، بموافقة منفصلة، بتتمسح من السيرفر لو الموافقة اتلغت، وداخلة في التصدير والحذف (F6) من غير أي تعديل.
- **الإحصائيات الشخصية بتتحسب على الجهاز** من السجل المحلي (مفيش endpoint إحصائيات: أي تجميع على السيرفر معناه إنه يقرأ السجل). السيرفر بيقدّم بس عتبات التتابع وفترات العرض.
- **مفيش migration جديد.**

## الملفات
**جديد:** app/Services/Deen/DeenWorshipCatalog.php (التحقق من الكتالوج) · tests/Unit/DeenWorshipCatalogTest.php · README-DEEN-BACKEND-PHASE2.md
**معدّل:** config/deen_content.php (+ قسم `worship`) · config/deen_reminders.php (تذكيرين، revision=3) · config/deen_sync.php (تعليقات + max_docs=5000) · routes/deen.php · app/Services/Deen/{DeenDomains, DeenContentBuilder, DeenHomeService}.php · app/Http/Controllers/Api/{DeenToolsController, DeenOfflineController}.php

## الخطوات على السيرفر
1. فكّ الـ zip فوق المشروع (نفس المسارات). الملفات المعدّلة كلها من نسخة المرحلة 1 اللي عندك.
2. `php artisan config:clear && php artisan route:clear`
3. `php artisan deen:build-content`   ← بيبني `tools/worship.json` ويسجّل المصدر `tools-worship` كمسودة (لو الـ config مش صحيح بيقف برسالة واضحة).
4. `php artisan deen:review sync` ثم اعتمد `tools-worship` من لوحة الإدارة (أو `deen:review approve tools-worship --user=1 --note="..."`).
5. `php artisan test --filter=DeenWorshipCatalogTest` (اختبارات Unit). وبالمرّة `--filter=Deen` عشان تتأكد إن مفيش حاجة اتكسرت.
6. تأكيد سريع: `GET /api/v1/deen/tools/worship` ← عناصر + أهداف مقترحة + قوالب ختمة. و`GET /api/v1/deen/home` فيه `modules.worship.available=true`.

## الـ API الجديد
| Method | Path | الوصف |
|---|---|---|
| GET | /api/v1/deen/tools/worship | كتالوج العبادات: `groups` · `items` · `goals{periods,max_goals,suggestions}` · `khatma{total_pages,juz,min_days,max_days,max_active,presets}` · `stats{streak_milestones,windows}` · `log{backfill_days}` |
- كتالوج `items`: `kind=check` (تمّت/لا، ومعاها `jamaa:true` لعلامة الجماعة في الفرائض) أو `kind=count` (`max` + `unit` = page|ayah|count|minute). `days` = أيام الأسبوع اللي بتظهر فيها (الكهف الجمعة بس). `default=false` = مش بتظهر إلا لو المستخدم أضافها.
- الأهداف: `item` + `period` (daily|weekly|monthly) + `target`. للـ check الهدف ≤ عدد أيام الفترة، وللـ count ≤ max × الأيام (بيتأكد منه الباك اند وقت البناء).
- الختمة: `presets[].days` (فيها preset رمضان `season:'ramadan'`). عدد صفحات المصحف 604؛ **التوزيع اليومي بيتحسب على الجهاز**.
- بيدخل في حزمة الأوفلاين `tools` (الكتالوج يشتغل بدون نت)، وفي ETag/نسخة الرئيسية تلقائيًا.

## عقد التخزين (للفرونت — مستندات المزامنة الحساسة)
| المجموعة | المفتاح | المحتوى (مقترح) | الحد |
|---|---|---|---|
| `ibadah` | `YYYY-MM-DD` (يوم محلي) | `{ fajr: 1, "quran-pages": 7, … }` (+ علامة جماعة للفرائض) | 2 KB |
| `goals` | معرّف الهدف | `{ item, period, target, start, ... }` | 2 KB |
| `khatma` | معرّف الخطة | `{ days, start, done: [نطاقات صفحات], ... }` | 4 KB |
السيرفر بيقبل أي JSON object في الحدود دي (مبيفهمش محتواه). tombstone الحساس بيتشال بعد 14 يوم (F6). `max_docs` اتزوّد من 3000 لـ 5000 (مستند لكل يوم ≈ 13 سنة).

## التذكيرات الجديدة (كتالوج `schema=2`، group=`worship`)
- `worship_log` — يوميًا 21:30 («سجّل عباداتك اليوم») → رابط `worship`
- `goals_review` — الجمعة 17:00 («راجع أهدافك») → رابط `worship/goals`
نص عام فقط. **الفرونت الحالي مبيعرضش group جديد** (الصفوف مخفية لحد ما نضيف `worship` في GROUPS — ده جزء شغل فرونت البند 7).

## نقط مراجعة
- قائمة العبادات والأهداف المقترحة من عندي (تتبّع فقط، من غير أحكام أو أدلة). راجعها شرعيًا قبل الاعتماد؛ أي تعديل في `config/deen_content.php['worship']` بيرجّع المصدر مسودة.
- **php -l اتعمل على كل الملفات، ومنطق التحقق اتجرّب بسكربت مستقل، لكن PHPUnit/الاختبارات الكاملة ما اتشغّلتش عندي** (مفيش vendor). شغّل الاختبارات وابعتلي أي فشل.
