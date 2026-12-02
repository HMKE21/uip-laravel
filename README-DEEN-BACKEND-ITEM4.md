# قسم الدين — بند 4 (الباك اند): إدارة المحتوى

## اللي اتعمل
1. **معاينة أي مصدر**: موجودة من F3 (`GET /admin/sources/{key}/preview?n=`) وبتغطي كل المجالات، ومفيش تعديل عليها. الفرونت هيستخدمها.
2. **إعادة الاستيراد** من الصفحة، كمهمة في الخلفية (حالتها ومخرجاتها بتتسجّل).
3. **مقارنة النسخ**: لقطات للمحتوى (بصمات + ترخيص + بصمة كل ملف + نسخة مضغوطة للملفات الصغيرة) وفرق فعلي بين نسختين أو بين نسخة والمحتوى الحالي.
4. **تقرير المصادر**: JSON أو CSV (UTF-8 بـ BOM عشان Excel يقرا العربي).
5. **موديلات التسميع**: الإصدار والبصمة والترخيص والإسناد والمشاكل، وإعادة حساب البصمات من الديسك.

## الملفات
جديد:
- config/deen_admin.php
- database/migrations/2028_04_26_100000_create_deen_content_tools_tables.php  (`deen_content_versions` و`deen_admin_tasks`)
- app/Services/Deen/DeenContentVersions.php
- app/Services/Deen/DeenReimport.php
- app/Jobs/DeenReimportJob.php
- app/Services/Deen/DeenSourcesReport.php
- app/Services/Deen/DeenRecitationModels.php
- app/Http/Controllers/Api/DeenContentAdminController.php
- tests/Feature/DeenContentAdminTest.php (17 اختبار)

معدّل (تعديل صغير): `routes/deen.php` (use + 11 route جوّه مجموعة `admin`، بعد routes الإعدادات).

مفيش صلاحية جديدة: القراءة `deen.manage` أو `deen.review`، والتنفيذ `deen.manage`.

## الـ API (تحت /api/v1/deen/admin، الرد apiSuccess، no-store)
| Method | المسار | صلاحية | الوصف |
|---|---|---|---|
| GET | `sources/{key}/versions` | manage/review | `{items:[{id,sha256,short,items,files_count,files_bytes,archived,origin,created_at,source:'snapshot'\|'history',current,approved,comparable}], current_sha256, approved_sha256}` |
| GET | `sources/{key}/compare?a=&b=` | manage/review | `a` و`b` = أول 8 حروف (أو أكتر) من البصمة أو `current`. الافتراضي لـ b هو current |
| POST | `sources/{key}/snapshot` | manage | لقطة من المحتوى الحالي (استخدمها قبل أي استيراد من الطرفية) |
| GET | `sources/{key}/reimport-plan` | manage/review | `{supported,command,scope:'source'\|'domain',network,network_allowed,mode,tasks_ready,running}` من غير تنفيذ |
| POST | `sources/{key}/reimport` | manage | 202 + المهمة. 409 لو فيه مهمة شغّالة، 403 لو الشبكة مقفولة، 422 لو المصدر مش مدعوم |
| GET | `content/tasks?source=&limit=` | manage/review | آخر المهام |
| GET | `content/tasks/{id}` | manage/review | المهمة بمخرجات الأمر |
| GET | `content/report?format=json\|csv&domain=&status=` | manage/review | التقرير (الـ CSV بيتحمّل كملف) |
| GET | `recitation-models` | manage/review | كل الموديلات + الافتراضي + المشاكل |
| GET | `recitation-models/{code}` | manage/review | موديل واحد |
| POST | `recitation-models/{code}/verify` | manage | بيعيد حساب sha256 لكل ملف من الديسك |

شكل المقارنة: `{a,b,identical,items_delta,meta_changes:[{field,from,to}],files:{added,removed,changed,*_count,unchanged_count},details:[{path,kind:'json'|'text'|'binary',available,changes:[{path,op:'added'|'removed'|'changed',from,to}],truncated}],details_truncated}`.

أكواد الأخطاء المهمة: `bad_version` (422) | `version_unavailable` (404، بصمة في السجل من غير لقطة) | `ambiguous_version` (422) | `task_in_progress` (409) | `network_import_disabled` (403) | `reimport_unsupported` (422) | `deen_versions_not_ready` (503، لسه ما عملتش migrate).

مشاكل الموديل (`issues`، أكواد ثابتة للترجمة): `disabled` `not_registered` `not_in_config` `license_changed` `unpinned_fingerprint` `files_missing` `files_size_mismatch` `fingerprint_not_expected` `not_approved` `default_not_servable` `license_info_missing`.

## التشغيل
1. انسخ الملفات فوق uip-laravel-main (وراجع `routes/deen.php` لو عدّلت عليه محليًا).
2. `php artisan migrate`
3. `php artisan config:clear`
4. `php artisan test --filter=DeenContentAdminTest`

## متغيرات .env اختيارية
`DEEN_ADMIN_REIMPORT_MODE` (after_response | queue) · `DEEN_ADMIN_NETWORK_IMPORT` (true) · `DEEN_ADMIN_REIMPORT_LOCK` · `DEEN_ADMIN_REIMPORT_TIMEOUT` · `DEEN_VERSIONS_ARCHIVE` (true) · `DEEN_VERSIONS_PATH`.

## لازم تعرفه (سلوك مقصود)
- **المصحف بيتعاد كله**: `QuranImporter` بيبني مجلد `quran/` من الأول ويبدّله ذريًا (نص + فهرس + كل الترجمات + كل التفاسير)، فأي مصدر `quran-*` إعادة استيراده = المجال كله، وبينزّل من النت (114 طلب لكل تفسير). الـ plan بيرجّع `scope:'domain'` والفرونت لازم يحذّر قبل التأكيد. استيراد جزئي كان هيمسح التفاسير التانية.
- **أوامر مسموحة بس**: الأمر والخيارات بتتبني من مفتاح المصدر (بعد التحقق منه) من قائمة ثابتة في `DeenReimport::plan()`؛ مفيش مسار ولا رابط ولا اسم أمر بييجي من الطلب. الاستيرادات اللي بتنزّل من النت (المصحف، الحديث، الأذكار) بتتقفل بـ `DEEN_ADMIN_NETWORK_IMPORT=false`.
- **مهمة واحدة في نفس الوقت** (فحص في DB + قفل كاش). مهمة فضلت queued/running أكتر من ساعة (القفل) بتتحوّل failed تلقائيًا عشان الباب ما يفضلش مقفول.
- **تشغيل بعد الرد**: الافتراضي بيشتغل في نفس الـ worker بعد ما الرد يتبعت (من غير queue worker). لو الاستيراد طويل وعندك مهلة PHP/Nginx قصيرة، شغّل `queue` + `queue:work`.
- **لو المحتوى اتغيّر بعد الاستيراد** حالة المصدر بترجع مسودة والاعتماد بيتمسح (قاعدة F3). ده بيظهر في المهمة (`changed` و`status_after`).
- **النسخ القديمة**: اللقطة بتتاخد قبل وبعد أي إعادة استيراد من الصفحة، وعند الطلب (`snapshot`). استيراد من الطرفية مبيتأرشفش لوحده: لو عايز تقارن بعده، اعمل `snapshot` قبله. بصمات النسخ القديمة بتفضل ظاهرة في القائمة (`source:'history'`) بس مبتتقارنش من غير لقطة.
- **الفرق التفصيلي** بيتعرض بس للملفات اللي اتنسخت (<= 2MB، وإجمالي 40MB مضغوط للنسخة، وأحدث 6 نسخ لكل مصدر). الملفات الكبيرة (زي ONNX) بتتقارن بالبصمة بس. المصفوفات بتتقارن بالفهرس، فإضافة عنصر في النص بتزحزح اللي بعده وبتظهر كتغييرات متتالية.
- **أرشيف النسخ** في `storage/app/deen-versions` (بره `storage/app/deen`، فمفيش حاجة منه بتتقدّم للمستخدمين).
- **الموديل الافتراضي**: بيتغيّر من إعدادات بند 3 (`PUT /settings/general` → `recitation_default_model`)؛ الـ API هنا بيعرضه بس (`default` و`default_servable`).
- **تسجيل موديل جديد**: بيفضل بالأمر `deen:build-recitation` أو زر إعادة الاستيراد (ملفات الموديل لازم تكون في مجلد `deen-incoming/recitation/<code>/`)؛ مفيش رفع ملفات من الصفحة.
- **سجل نشاط الأدمن**: بيتسجّل `deen.source.snapshot` و`deen.source.reimport_requested` و`deen.source.reimport` (النتيجة) و`deen.report.export` و`deen.model.verify`. ربطه بصفحة سجل النشاط في بند 6.
- مفيش بيانات مستخدمين في أي حاجة هنا. التقرير فيه أسماء المراجعين/المقدّمين اللي بتظهر أصلًا في شاشة المصدر.

## تنبيهات صريحة
- **الاختبارات ما اتشغّلتش**: مفيش `vendor/` في الزيب ومحتاج composer. اللي اتعمل: `php -l` على كل الملفات (PHP 8.3) نضيف، وشغّلت بره Laravel منطق `DeenReimport::plan()` و`DeenSourcesReport::csv()` ومقارنة JSON. شغّل `DeenContentAdminTest` وابعتلي أي فشل.
- اختبار `run_executes_the_local_build…` بيشغّل أمر `deen:build-content` فعليًا جوّه الاختبار؛ لو فشل عندك ابعتلي رسالة الفشل (فيها مخرجات الأمر).
