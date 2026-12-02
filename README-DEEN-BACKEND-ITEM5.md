# قسم الدين — بند 5: المراقبة والصيانة (Backend)

كل الـ endpoints تحت `/api/v1/deen/admin/maintenance`. من غير migration جديدة (بتقرا من الجداول والملفات الموجودة).

## الصلاحيات
| Endpoint | الصلاحية |
|---|---|
| `GET /maintenance` | deen.manage أو deen.review |
| `GET /maintenance/alerts` | deen.manage أو deen.review |
| `POST /maintenance/clear-cache` `{scope}` | deen.manage |
| `POST /maintenance/prune-audio` | deen.manage |

## GET /maintenance
بيرجّع `tables` و`files` و`cache` و`sync` و`tasks` و`alerts`. كل جزء بيتحسب لوحده: لو وقع بيرجع `{ready:false,error:true}` والباقي يشتغل.

- **tables**: لكل جدول `exists` و`rows` (COUNT بس)، مجمّعة (review, sync, halaqat, recorded, settings, content).
- **files**: لكل مجال: وجود المانيفست، النسخة، عدد المصادر، الملفات المتوقعة/الموجودة، المصادر الناقصة. + حجم المحتوى، المساحة الفاضية، حجم أرشيف النسخ.
- **cache**: الدرايفر، `settings_rev`، كاش الصوت (ملفات، بايتات، السقف، نسبة الاستخدام)، ونطاقات المسح المسموحة.
- **sync**: الميزة شغالة؟ عدد المفعّلين، النشطين آخر 24 ساعة، آخر مزامنة (تاريخ فقط).
- **tasks**: مهام إعادة الاستيراد بالحالة، العالقة، الفاشلة آخر 24 ساعة.

## التنبيهات (`alerts`)
مرتبة بالخطورة. كل تنبيه `code` ثابت (للترجمة في الفرونت) + `severity` + أرقام/مفاتيح مصادر:

| code | الخطورة | الشرط |
|---|---|---|
| `tables_missing` | critical | جدول من جداول القسم ناقص (شغّل migrate) |
| `content_root_missing` | critical | مجلد المحتوى مش موجود |
| `content_root_not_writable` | warning | المجلد مش قابل للكتابة |
| `files_missing` | critical | مصدر ملفاته ناقصة أو قائمة ملفاته فاضية |
| `domain_no_manifest` | info | مجال لسه مستوردش حاجة |
| `sources_unapproved` | warning لو `require_approval` شغّال (المصدر مخفي)، **critical** لو مقفول (محتوى غير معتمد بيتقدّم) | مصادر draft / in_review |
| `sources_suspended` | info | مصادر موقوفة |
| `license_info_missing` | warning | ترخيص/رابط/إسناد فاضي |
| `tasks_stuck` / `tasks_failed` | warning | مهام عالقة / فاشلة |
| `disk_low` | warning/critical | المساحة الفاضية أقل من `disk_free_min_pct` (critical تحت نصفها) |
| `audio_cache_over_limit` | warning | كاش الصوت فوق `cache_max_mb` |
| `sync_stale` | warning | اختياري (`sync_stale_days` > 0) |

الحدود في `config/deen_admin.php → maintenance` (أو env: `DEEN_MAINT_STUCK_MINUTES`, `DEEN_MAINT_DISK_FREE_MIN_PCT`, `DEEN_MAINT_SYNC_STALE_DAYS`).

## مسح الكاش
`POST /maintenance/clear-cache` بـ `scope` واحد من: `settings` (كاش إعدادات القسم) · `store` (نسخة المانيفست في الـ process) · `daily` (آية/ذكر/حديث اليوم) · `all` (الثلاثة).
- نطاق غير معروف ← 422 `invalid_scope`.
- **مبيمسحش كاش التطبيق كله** (فيه جلسات وأقفال إعادة الاستيراد).
- كاش ملفات الصوت على الديسك مش جزء منه: `POST /maintenance/prune-audio` بيمسح الأقدم لحد سقف `deen_audio.cache_max_mb` (422 `no_limit` لو السقف 0).
- كل عملية بتتسجّل في سجل التدقيق: `deen.maintenance.clear_cache` و`deen.maintenance.prune_audio`.

## الخصوصية
أعداد وأحجام وتواريخ بس؛ مفيش أسماء ولا معرّفات مستخدمين ولا محتوى مزامنة (مغطّى باختبار `sync_status_exposes_only_aggregates`).

## الملفات
- جديد: `app/Services/Deen/DeenMaintenance.php`, `app/Http/Controllers/Api/DeenMaintenanceController.php`, `tests/Feature/DeenMaintenanceTest.php`, `README-DEEN-BACKEND-ITEM5.md`
- معدّل: `routes/deen.php`, `config/deen_admin.php`

## تشغيل الاختبار
`php artisan test tests/Feature/DeenMaintenanceTest.php`
