# قسم الدين — الباك اند F5: الأوفلاين والمزامنة بين الأجهزة

## القرار المعماري
- **المزامنة اختيارية (opt-in)**: السيرفر مبيخزّن أي حاجة لأي مستخدم قبل ما هو يفعّلها (`POST /sync/settings`).
- البيانات مستندات JSON **مشفّرة** (Laravel Crypt/APP_KEY) لكل (مستخدم، مجموعة، مفتاح)، والسيرفر مبيحلّلش محتواها. مقصورة على صاحب الحساب (حتى الأدمن مبيقراهاش).
- **المجموعات الحساسة** (سجل العبادات/الأهداف/الختمات — محجوزة لبند 7) محتاجة موافقة منفصلة `sensitive=true`، ولو اتلغت بتتمسح من السيرفر فورًا. (يخدم F6)
- `DELETE /sync` بيمسح نسخة السيرفر كلها ويقفل المزامنة.
- **الأوفلاين**: قائمة حزم قابلة للتحميل (نص المصحف، كل ترجمة، كل تفسير) بحجمها ونسختها؛ الفرونت بيحمّلها من endpoints القراءة الموجودة ويخزّنها على الجهاز ويعرف لو فيه تحديث أو إيقاف.

## الملفات
جديد:
- config/deen_sync.php (المجموعات، الحدود، DEEN_SYNC_ENABLED)
- database/migrations/2028_04_16_100000_create_deen_sync_tables.php (جدولين: deen_sync_state, deen_sync_docs)
- app/Services/Deen/DeenSyncService.php, DeenSyncException.php
- app/Http/Controllers/Api/DeenSyncController.php, DeenOfflineController.php
- app/Console/Commands/DeenSyncPrune.php
- tests/Feature/DeenSyncTest.php (9 اختبارات)
معدّل:
- routes/deen.php (route الأوفلاين + مجموعة sync)

## التشغيل
1. انسخ الملفات فوق uip-laravel-main
2. `php artisan migrate`
3. `php artisan config:clear`
4. جدولة التنضيف اليومي (مرة): `Schedule::command('deen:sync-prune')->daily();` في routes/console.php
5. اختبار: `php artisan test --filter=DeenSyncTest`
6. جرّب: `GET /api/v1/deen/offline/manifest` ← `packs` فيها quran-text (+ الترجمة/التفسير المتاحين)

## الـ API (تحت /api/v1/deen، uip.auth + deen.use، الرد بشكل apiSuccess)
- GET  offline/manifest ← { version, packs:[ {id,type,code,name_ar,name_en,version,bytes,files:[{path,bytes}],series:{template,from,to}} ] }  (المسارات نسبية لـ /api/v1/deen/ و {n} = 1..114)
- GET  sync/status ← { available, enabled, sensitive, seq, epoch, last_sync_at, docs, limits, collections[] }
- POST sync/settings  {enabled, sensitive?}
- GET  sync/changes?since=0&limit=200&collections=marks,prefs ← { epoch, seq, next, has_more, items:[{collection,key,rev,seq,deleted,payload,client_updated_at,device_id}] }
- POST sync/push  {device_id, changes:[{collection,key,base_rev,deleted?,payload?,client_updated_at?}]} ← { epoch, seq, results:[{collection,key,status: ok|conflict|rejected, rev,seq,unchanged?,code?,server?}] }
- DELETE sync  ← يمسح نسخة السيرفر

## قواعد المزامنة (للفرونت)
- مستند جديد: base_rev=0. تعديل: base_rev = آخر rev عرفه الجهاز. حذف: deleted=true.
- conflict ← الرد فيه server (نسخة السيرفر)؛ الجهاز يدمج ويعيد الرفع بـ base_rev=server.rev.
- نفس المحتوى مرتين = ok من غير زيادة rev (إعادة المحاولة آمنة بعد انقطاع الشبكة).
- pull بالمؤشر: كرر `since=next` لحد has_more=false. لو epoch اتغيّر عن المحفوظ عند الجهاز ← السيرفر اتمسح: الجهاز يصفّر المؤشر ويسأل المستخدم يعيد الرفع.
- أخطاء: sync_disabled (403) | sync_unavailable (503) | no_changes / too_many_changes (422)؛ والرفض لكل عنصر: unknown_collection, invalid_key, invalid_base_rev, invalid_payload, payload_too_large, consent_required, quota_exceeded.
- الحدود: 100 تغيير في الطلب، 3000 مستند للمستخدم، حجم المستند حسب المجموعة (config/deen_sync.php).

## نقط مهمة
- seq بيتخصص تحت قفل صف حالة المستخدم داخل transaction، فالمؤشر متصل ومفيش تغيير بيفلت من الـ pull.
- المحذوفات (tombstones) بتتشال بعد 90 يوم (DEEN_SYNC_TOMBSTONE_DAYS) بأمر deen:sync-prune؛ جهاز غاب أكتر من كده لازم يعمل مزامنة كاملة.
- لو APP_KEY اتغيّر المستندات القديمة بتبقى payload=null والجهاز بيرفع نسخته.
- php -l اتعمل على كل الملفات. **الخدمة والاختبارات ما اتشغّلتش** (Packagist محجوب في بيئتي فمقدرتش أركّب لارافيل)، فشغّل DeenSyncTest الأول وابعتلي أي فشل.
