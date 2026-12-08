# UIPull — بند 7: الأمان والتشغيل

فك الـ zip فوق جذر المشروعين (`uip-laravel/` و `UIP-React/` بنفس المسارات). بعدها على الباك:

1. `php artisan migrate`  (جدول `uipull_user_limits` الجديد)
2. `php artisan config:clear && php artisan route:clear` (لو الـ cache مفعّل) وإعادة تشغيل الـ queue worker.

## اللي اتضاف
- **حصة يومية لكل طالب** بالأولوية: تخصيص المستخدم > حد الدور > الحد العام. `0` = بلا حد. (قبل كده كان حد عام واحد من `.env` بس.)
- **صلاحية من الأدمن** (`Admin → التحكم في UIPull`، `/admin/uipull-control`): تشغيل/إيقاف مع رسالة صيانة، الأدوار المسموح لها، الحد العام وحد كل دور، أقصى تحميلات شغّالة، أكبر ملف، أطول مدة، مواقع ممنوعة، ومنع مستخدم بعينه (والسبب بيظهر له). كلها تتغيّر من غير `.env` ولا deploy، و`.env` بيفضل هو الافتراضي.
- لو الأدمن قفل UIPull أو منع مستخدم **بعد** ما طلبه دخل الطابور، الطلب بيتقفل بكود `denied_*` ومش بيتحمّل.
- **audit logs:**
  - `uipull.queue` (دلوقتي فيه الرابط)، `uipull.done`، `uipull.failed`
  - `uipull.limit_hit`: لما طالب يخبط في الحصة اليومية أو حد التحميلات الشغّالة
  - `admin.uipull.settings_updated` / `settings_reset` / `limits_updated` / `limits_reset`: بالقيمة القديمة والجديدة
- **مؤشر حظر IP** في نظرة الأدمن العامة: نسبة فشل آخر 24 ساعة بسبب `login_required` / `rate_limited`، وتنبيه لما تعدّي 30%.

## الاختبار على روابط حقيقية من السيرفر
```
php artisan uipull:probe
php artisan uipull:probe --url="https://www.amazon.com/..." --url="https://www.tiktok.com/@x/video/1"
php artisan uipull:probe --only-extra --url="https://..."
php artisan uipull:probe --json
```
بيجرّب YouTube و Vimeo وصورة مباشرة افتراضيًا (+ أي `--url` تحطه) بنفس تحليل الطالب ومن غير كاش، ويطبع IP السيرفر والنتيجة لكل رابط: `OK / BLOCKED / TIMEOUT / CONTENT / UNSUPPORTED / ERROR`.
لو طلع `BLOCKED`: `UIPULL_COOKIES_FILE` أو `UIPULL_PROXY`، وبعدها `php artisan uipull:update --force`. كود الخروج 1 لو رابط افتراضي فشل.
مفيش تحميل فعلي ولا كتابة في الداتابيز.

## API جديد (admin فقط، تحت /api/v1/admin/uipull/control)
GET overview · GET/PUT/DELETE settings · GET users?q= (أو only=blocked|overrides|heavy) · GET users/{id} · PUT/DELETE users/{id}/limits · GET jobs

## ملفات
جديد: migration `2029_06_02_100000_create_uipull_user_limits_table`، `app/Models/UIPullUserLimit.php`، `app/Services/UIPullAdminSettings.php`، `app/Http/Controllers/Api/AdminUIPullControlApiController.php`، `app/Console/Commands/UIPullProbe.php`
معدّل: `routes/uipull.php`، `app/Services/UIPullService.php`، `UIPullJobService.php`، `UIPullDownloader.php`، `app/Http/Controllers/Api/UIPullApiController.php`
