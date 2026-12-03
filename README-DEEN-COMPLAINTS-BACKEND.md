# قسم الدين — نظام الشكاوى والبلاغات (Backend)

شخص (زائر من غير حساب أو مسجّل) يلاقي غلط في آية/حديث/معلومة أو مشكلة تقنية → يختار قالب جاهز، يوضّح المشكلة (نص + صور + فيديو + ملفات + لينكات) ويحدد **عاجلة / عادية** → ياخد رقم تتبع → الشكوى توصل **لكل الأدمن لحظيًا** → الأدمن يراجع ويرد ويغيّر الحالة → المشتكي يتابع من رقم التتبع.

> الكود ما اتجرّبش على سيرفر حقيقي (مفيش PHP/MySQL عندي)، وكل ملف اتراجع بالقراءة بس. جرّبه على staging الأول.

## ملفات جديدة
| الملف | الغرض |
|---|---|
| `database/migrations/2028_05_01_100000_create_deen_complaints_tables.php` | 4 جداول: `deen_complaints` / `_attachments` / `_events` (تايم لاين) / `_replies` |
| `config/deen_complaints.php` | القوالب وحقولها، الحالات، SLA، حدود المرفقات، منع الإساءة، الردود الجاهزة |
| `app/Services/Deen/DeenComplaintService.php` | كل المنطق (تقديم، متابعة، صندوق الأدمن، تغيير حالة، رد، لحظي، حماية) |
| `app/Http/Controllers/Api/DeenComplaintController.php` | جهة المشتكي (مفتوح للزوار) |
| `app/Http/Controllers/Api/DeenComplaintAdminController.php` | جهة الأدمن |

## ملفات معدّلة
- `routes/deen.php` — routes الشكاوى (عام + أدمن) + 2 import.
- `app/Services/Deen/DeenActivityLog.php` — مجموعة "الشكاوى" في سجل نشاط الأدمن (`deen.complaints.*`).

## التشغيل
```
php artisan migrate
php artisan config:clear
```
مفيش صلاحيات جديدة: الأدمن بـ `deen.manage` أو `deen.review` (الأدمن بياخدهم تلقائيًا).

## Endpoints

### المشتكي — `/api/v1/deen/complaints` (من غير تسجيل دخول)
| Method | Path | الوصف |
|---|---|---|
| GET | `/meta` | القوالب + حقولها + الحالات + الحدود |
| POST | `/` | تقديم شكوى (multipart) — throttle 8/دقيقة |
| GET | `/track/{code}` | حالة الشكوى + الردود العامة + التايم لاين العام |
| POST | `/track/{code}/reply` | رد المشتكي (نص + مرفقات) — بيرجع الشكوى "قيد المراجعة" لو كانت "محتاجة توضيح" |

**شكل POST /** (multipart/form-data): `template`, `priority` (`normal|urgent`), `title`, `description`, `fields[surah]=2` …, `links[]=https://…`, `files[]=…`,
`page_url` (مسار داخلي), `locale`, `reporter_name`, `reporter_email`, `reporter_contact` (كلهم اختياري)، `identify=1` (لو مسجّل دخول وعايز هويته تظهر)،
`website` (honeypot — لازم يفضل فاضي)، `started_at` (= `Date.now()` وقت فتح الفورم).
الرد: `{ code: "DC-XXXXXXXX", status, priority, anonymous }`.

**الهوية:** مفيش اسم/إيميل/تواصل/حساب → `anonymous=true`. حساب المشتكي بيتحفظ **بس لو** بعت `identify=1`.

### الأدمن — `/api/v1/deen/admin/complaints` (deen.manage أو deen.review)
| Method | Path | الوصف |
|---|---|---|
| GET | `/meta` | القوالب + الحالات + الردود الجاهزة + قايمة الأدمن (للتعيين) |
| GET | `/stats` | الأرقام (مفتوحة / عاجلة / متأخرة / رد جديد / غير معيّنة) + إحصائيات 30 يوم + أكتر المواضع تكرارًا |
| GET | `/` | صندوق الوارد. فلاتر: `status` (`open|closed|<status>`) `priority` `template` `assigned` (`me|none|<id>`) `overdue=1` `unread=1` `q` `page` `per_page` |
| GET | `/{id}` | التفاصيل كاملة (بيصفّر علامة "رد جديد من المشتكي") |
| PATCH | `/{id}` | `status` و/أو `priority` و/أو `assigned_to` (null لإلغاء التعيين) |
| POST | `/{id}/replies` | `body` + `visibility` (`public` للمشتكي | `internal` ملاحظة للأدمن) + `set_status` اختياري |
| GET | `/{id}/attachments/{aid}` | المرفق (صور/فيديو inline بدعم Range، PDF/نص تنزيل). `?download=1` يجبر التنزيل |

> المرفقات بتتحمّل بتوكن الأدمن (Bearer) — يعني الفرونت لازم يجيبها بـ `api.blob` ويعمل object URL، مش `<img src>` مباشر.

## المسار (Workflow)
`new` → `acknowledged` → `in_review` ⇄ `needs_info` → `resolved` | `rejected` | `duplicate`
- أول رد عام من الأدمن على شكوى `new` بيحوّلها `acknowledged` تلقائيًا.
- الحالات المقفولة (`resolved/rejected/duplicate`) مينفعش المشتكي يرد عليها.
- **SLA:** عاجلة 24 ساعة، عادية 120 ساعة لأول رد (من `config`). بعدها `overdue=true` في اللوحة.
- كل خطوة بتتسجل في التايم لاين (`public=1` يظهر للمشتكي، وغيره للأدمن بس) وفي `audit_logs`.

## اللحظي (لكل الأدمن)
- كل شكوى جديدة / رد من المشتكي / تعديل من أدمن تاني = `Realtime::toUsers(<كل الأدمن>, 'deen_complaint', {kind,id,code,priority,status,title})`.
  `kind` = `created | reporter_reply | updated`. الأدمن اللي عمل الإجراء مبيتبعتلهوش ping على تعديله هو.
- + إشعار في الجرس لكل أدمن (العاجلة `urgent`) برابط `/admin/deen/admin/complaints/{id}` (وبيوصل push للموبايل زي باقي النظام).
- "كل الأدمن" = أي مستخدم دوره `admin` أو معاه `deen.manage`/`deen.review` (دور أو منح خاص)، فعّال، ومتكاشّة دقيقة.
- ده بيشتغل فعلاً بس لو Reverb مظبوط (`BROADCAST_CONNECTION=reverb` — شوف `README-REALTIME.md`). من غيره الجرس يشتغل والفرونت هيعمل polling احتياطي.

## الحماية (الفورم مفتوح للزوار)
- throttle على الـ routes + **بصمة** = HMAC(IP + المتصفح + اللغة) — مفيش IP خام بيتخزّن. (لو `UIP_PROXY_SECRET` مش مضبوط وكل الزوار بيوصلوا بنفس IP، البصمة بتفرّقهم زي `AppServiceProvider`.)
- حد في الساعة (6) واليوم (20) لكل بصمة، ومنع نفس النص من نفس البصمة خلال 30 دقيقة — من `config/deen_complaints.php → abuse`.
- honeypot (`website`) + أقل وقت تعبئة 4 ثواني (`started_at`).
- نصوص بتتنضّف (`strip_tags` + حروف التحكم)، واللينكات `http/https` بس، و`page_url` مسار داخلي بس.
- المرفقات: النوع من **المحتوى الفعلي** للملف (مش الامتداد)، حدود الحجم والعدد، وبتتخزّن على disk خاص (`storage/app/private/deen-complaints/<uuid>/`) باسم عشوائي ومبتتقدّمش غير للأدمن عبر `SafeFile` مع `nosniff` + CSP sandbox.
- **مفيش captcha** (محتاج مفاتيح خدمة خارجية زي Cloudflare Turnstile). لو الإساءة زادت نضيفه بسهولة قبل `submit`.

## لازم تظبطه على السيرفر (رفع الفيديو)
الحد الافتراضي للفيديو 40MB والإجمالي 80MB (قابل للتعديل في config). عشان يشتغل لازم الطبقات كلها تسمح:
1. `php.ini`: `upload_max_filesize` و`post_max_size` ≥ 90M (و`max_file_uploads` ≥ 20).
2. nginx: `client_max_body_size 90m;`
3. **Vercel**: الطلب بيعدّي من rewrite لـ `/api/*`. لو ظهر 413 على ملفات كبيرة يبقى فيه حد على طبقة Vercel — وقتها نصغّر حد الفيديو في config (مثلاً 4MB) أو نعمل رفع مباشر للسيرفر. ده لازم تجرّبه بفيديو حقيقي.

## ENV اختياري
```
DEEN_COMPLAINTS_GUESTS=true     # false = لازم تسجيل دخول لتقديم شكوى
DEEN_COMPLAINTS_ACCEPTING=true  # false = وقف استقبال الجديد مؤقتًا (المتابعة تفضل شغّالة)
```

## ملاحظات
- **الخصوصية:** بيانات المشتكي (اسم/إيميل/تواصل) بتظهر لأدمن القسم بس. المشتكي مبيشوفش أي اسم أدمن ولا الملاحظات الداخلية.
- **تنضيف قديم:** مفيش حذف تلقائي للشكاوى أو المرفقات حاليًا (ممكن نضيف retention بعدين).
- **إيميل للمشتكي:** مش مبعوت إيميل تلقائي. الإشعار للمسجّلين بس (جرس). لو عايز إيميل لغير المسجّلين نربطه بـ Brevo بعدين.
- ping اللحظي topic جديد `deen_complaint` — الفرونت لازم يسمع له (هيتعمل في مرحلة الفرونت).

## اختبار سريع بعد التشغيل
1. `GET /api/v1/deen/complaints/meta` من غير توكن → القوالب.
2. `POST /api/v1/deen/complaints` (form-data: template=quran_text, title, description، fields[surah]=2, fields[ayah]=255) → `code`.
3. `GET /api/v1/deen/complaints/track/<code>` → حالة `new`.
4. بتوكن أدمن: `GET /api/v1/deen/admin/complaints` → الشكوى ظاهرة، `PATCH /{id}` `{status:'needs_info'}`، `POST /{id}/replies` `{body:'…'}`.
5. تاني `GET track/<code>` → الرد والتايم لاين ظاهرين، و`POST track/<code>/reply` → الحالة ترجع `in_review`.
6. افتح حسابين أدمن: شكوى جديدة لازم تيجي للاتنين (ping + جرس) لو Reverb شغّال.
