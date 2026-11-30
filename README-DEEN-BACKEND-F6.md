# قسم الدين — الباك اند F6: الخصوصية (سجل العبادات مخفي، حذف وتصدير)

## القرار المعماري
F4 (التذكيرات محلية) وF5 (المزامنة opt-in، مشفّرة، الحساس بموافقة منفصلة) غطّوا جزء كبير. F6 بيقفل الباقي:
1. **تصدير**: المستخدم ينزّل كل بياناته اللي على السيرفر (متفكّة التشفير) JSON.
2. **حذف**: (أ) سجل العبادات بس (العبادات/الأهداف/الختمات) أو (ب) كل بيانات القسم من السيرفر.
3. **إخفاء فعلي**: سجل العبادات مبقاش ظاهر في أي مكان تاني:
   - **سجل النشاط** (`user_activity_events`): نشاط القسم الديني (صفحات + API، من السيرفر ومن المتصفح) مبيتسجّلش خالص (نقطة واحدة في `UserActivityService::normalise`).
   - **مدير داتا الـ tenant**: `deen_sync_*` أضيفت لـ `hidden_tables` في config/tenancy.php.
   - **الـ audit**: بيسجّل "حصل تصدير/حذف/تغيير موافقة" وأعداد بس، من غير أي محتوى. (سلسلة الـ audit مختومة فمينفعش تتمسح، ومفيهاش محتوى أصلًا.)
   - مفيش أي endpoint لأدمن يقرأ/يصدّر/يمسح بيانات مستخدم؛ كله `user_id` من الـ token.
4. **حذف الحساب**: `AccountLifecycleService::delete` بيمسح حالة ومستندات المزامنة (والأحداث القديمة) ومبترجعش مع الاسترجاع.
5. **tombstones الحساسة** بتتشال بعد 14 يوم (DEEN_SYNC_SENSITIVE_TOMBSTONE_DAYS) بدل 90، لأن مفتاح المستند ممكن يحمل تاريخ.

## الملفات
جديد:
- app/Services/Deen/DeenPrivacyService.php
- app/Http/Controllers/Api/DeenPrivacyController.php
- tests/Feature/DeenPrivacyTest.php (9 اختبارات)
- README-DEEN-BACKEND-F6.md
معدّل (تعديلات صغيرة):
- routes/deen.php (مجموعة privacy + use)
- config/deen_sync.php (`sensitive_tombstone_days`)
- config/tenancy.php (`deen_sync_*` في hidden_tables)
- app/Services/Deen/DeenSyncService.php (limits + prune للحساس)
- app/Services/UserActivityService.php (`isDeenActivity` + شرط في normalise)
- app/Services/AccountLifecycleService.php (سطر واحد في delete)

**مفيش migration جديد.**

## التشغيل
1. انسخ الملفات فوق uip-laravel-main (الملفات المعدّلة فيها تعديلات صغيرة، لو عدّلت عليها محليًا بعد الزيب القديم قارنها).
2. `php artisan config:clear`
3. اختبار: `php artisan test --filter=DeenPrivacyTest` (و `DeenSyncTest` لسه لازم يعدّي).
4. جرّب (بعد تسجيل الدخول): `GET /api/v1/deen/privacy/overview`

## الـ API (تحت /api/v1/deen/privacy، uip.auth + deen.use، الرد apiSuccess، no-store)
- GET  overview ← { sync_available, sync_enabled, sensitive_consent, last_sync_at, server_docs, worship_docs, collections:[{name,sensitive,active,docs}], guarantees:{...}, retention:{tombstone_days,sensitive_tombstone_days} }
- GET  export ← { format:'uipe-deen-export', version:1, exported_at, sync:{...}, counts:{collection:n}, unreadable, collections:{ name:[{key,rev,client_updated_at,payload}] }, note }  (throttle 6/دقيقة؛ الفرونت يحوّله لملف تحميل)
- POST erase {scope:'worship'|'all', confirm:true, revoke?:bool} ← 
  - worship: { scope, deleted, revoked }. من غير revoke: المستندات بتتحوّل tombstones (باقي الأجهزة تمسح عندها) والموافقة تفضل. مع revoke=true أو لو المزامنة مقفولة: مسح نهائي فوري والموافقة بتتلغي.
  - all: { scope, deleted, activity_events }. مسح نهائي + قفل المزامنة + epoch+1 (نفس DELETE /sync) + مسح أحداث النشاط القديمة عن القسم.
  - `confirm` إجباري (422 لو ناقص).

## نقط للفرونت (لما نوصله)
- التصدير والحذف **على السيرفر بس**؛ اللي متخزّن محليًا على الجهاز (تذكيرات، بيانات أوفلاين، سجل لو المزامنة مقفولة) الفرونت يمسحه بنفسه مع الحذف.
- بعد erase scope=all الأجهزة هتلاقي epoch اتغيّر (نفس سلوك F5).
- المستندات اللي payload بتاعها null في التصدير = مبقتش قابلة للفك (APP_KEY اتغيّر) وبتتعدّ في `unreadable`.

## تنبيه صريح
- **php مش متركّب عندي**: ما شغّلتش `php -l` ولا الاختبارات (وPackagist محجوب). راجعت توازن الأقواس بس. شغّل DeenPrivacyTest الأول وابعتلي أي فشل.
- أحداث النشاط القديمة بيتمسح منها بنمط LIKE على path/url/endpoint (`%/deen/%` و `%/deen`)؛ لو عندك مسارات فرونت للقسم مش بتحتوي `/deen` قولي.
