# Atlas Collector — تركيب الخطوة 6 (Laravel + الواجهة)

بيبعت **Metadata فقط** للـ Collector اللي على نفس السيرفر (`scanner/collector`). مطفي افتراضيًا: من غير `ATLAS_COLLECTOR_ENABLED=true` مفيش حاجة بتتغيّر في سلوك التطبيق (غير إن الـ CORS بيسمح بهيدرين جداد).

## التشغيل (staging)
**Laravel `.env`**
```
ATLAS_COLLECTOR_ENABLED=true
ATLAS_COLLECTOR_URL=http://127.0.0.1:8787
ATLAS_COLLECTOR_SECRET=<نفس ATLAS_INGEST_SECRET في collector/.env>
ATLAS_COLLECTOR_ENV=staging
ATLAS_USER_SALT=<قيمة عشوائية طويلة، تفضل ثابتة>
```
بعدها: `php artisan config:clear` (أو `config:cache`) وإعادة تشغيل الـ queue worker (`php artisan queue:restart`).

**الواجهة (build الـ staging بس):** `VITE_ATLAS_TRACE=1`.
**ترتيب النشر مهم:** انشر الباك الأول (عشان الـ CORS يقبل `X-Trace-Id`)، وبعدين الواجهة. لو الواجهة سبقت، الطلبات عبر origin تاني (تطبيق الموبايل) هتفشل في الـ preflight.

## بيتسجّل إيه
| من | Span | اللي بيتبعت |
|---|---|---|
| المتصفح | `fe.request` | method، status، المدة، أول قسمين من مسار الصفحة، فشل الشبكة |
| Laravel | `http` | قالب الـ route (`/x/{id}`)، method، status، المدة، الدور، pseudonym المستخدم، الـ controller@action، رقم العميل `t<id>` |
| Laravel | `db` | اسم الجدول + العملية (C/R/U/D) + عدد الاستعلامات والمدة |
| Laravel | `event` | اسم الـ Event (App\Events\* وأي Broadcast) |
| Laravel/Worker | `job` | اسم الـ Job، الـ queue، المحاولة، النتيجة (queued/ok/failed) — والـ Worker يكمّل نفس الـ Trace |
| Laravel | `notify` | الباب (`inapp`) ونوع الإشعار — من `NotificationService::notify` |
| Laravel | `error` | اسم الاستثناء وملفه وسطره (من غير الرسالة) |

**مستحيل يتبعت:** Body، Headers، Tokens، Cookies، نص الـ SQL والـ bindings، رسائل الاستثناءات، الـ IP، الـ user id الخام، الـ query string. قسم الدين (F6) مستثنى بالكامل (واجهة وباك وJobs).

## ازاي بيشتغل
- المتصفح بيولّد `X-Trace-Id` و`X-Span-Id` لكل طلب. `AtlasTraceMiddleware` (أول واحد في مجموعة api) بيقرأهم (أو بيعمل Trace جديد لو ناقصين أو غلط) ويرجّع `X-Trace-Id` في الرد.
- الإرسال للـ Collector بيحصل بعد الرد (`terminate`) بتوقيع HMAC، مهلة 0.8 ثانية، ولو فشل بيوقف المحاولات 30 ثانية (`storage/framework/atlas.down`). التطبيق عمره ما بيستنى الـ Collector ولا بيتأثر بغيابه.
- الـ Jobs: الطلب بيحط الـ trace id جوه payload الجوب، والـ worker بيكمّل نفس الـ Trace. الجوبز المجدولة (من غير طلب) مش بتتسجّل إلا لو `ATLAS_TRACE_ALL_JOBS=true`.
- المتصفح مبيكلمش الـ Collector ولا يعرف سرّه: بيبعت للـ API (`POST /api/v1/atlas/beacon`، مسجّلين دخول بس، `throttle:60,1`) اللي بيوقّع ويحوّل.

## ملفات الخطوة
جديد: `config/atlas.php` · `app/Services/Atlas/AtlasTracer.php` · `app/Services/Atlas/Atlas.php` · `app/Http/Middleware/AtlasTraceMiddleware.php` · `app/Providers/AtlasServiceProvider.php` · `app/Http/Controllers/Api/AtlasBeaconApiController.php`.
معدّل (الخطوة 8: `Atlas.php` سطر `svc` + سطر واحد في `AuditLogService` و`PushNotificationService` و`Realtime`): `bootstrap/app.php` (الميدلوير + تقرير الاستثناءات) · `bootstrap/providers.php` · `app/Http/Middleware/UipCorsMiddleware.php` (X-Trace-Id و X-Span-Id) · `routes/api.php` (route الـ beacon) · `app/Services/NotificationService.php` (سطر واحد).
الواجهة: `src/lib/atlasTrace.js` (جديد) · `src/api/client.js` (4 تعديلات صغيرة).

## للإيقاف
`ATLAS_COLLECTOR_ENABLED=false` (الباك) و`VITE_ATLAS_TRACE` يتشال (الواجهة).

## لسه مش مغطّى (الخطوات الجاية)
- بوابات الإشعار التانية (push وemail وtelegram) ظاهرة كـ `job` مش كـ `notify`.
- Spans للـ Services (`svc`) مش مولّدة تلقائيًا. تتضاف بسطر واحد في أول الميثود: `\App\Services\Atlas\Atlas::svc(self::class, __FUNCTION__);` (الاسم بس، من غير أي بيانات). اتركّبت في 3 أماكن في الخطوة 8: `AuditLogService::record` و`PushNotificationService::sendForNotification` و`Realtime::toUsers`. زوّد أي مكان تحب تراقبه لو احتجت صفحة "تنفيذ مكرر" في Atlas تشوف Service تاني. الـ Collector بيحسب كام مرة اتنفذ في نفس الطلب.
- رفع الملفات (XHR) مش متتبّع.
