# قسم الدين — الحلقات المسجّلة (سلاسل دروس من يوتيوب) — الباك إند

الأدمن بيضيف سلسلة (حلقة مسجّلة) ويحط فيها دروس من لينكات يوتيوب (أو يستورد قائمة تشغيل كاملة)، والمستخدمين بيشوفوها جوه المنصة
بنفس شكل باقي القسم: غلاف، اسم الشيخ، تصنيف/مستوى/لغة، عدد الدروس والمدة، "كمّل من حيث وقفت"، وتقدّم المشاهدة. منفصلة تمامًا عن الحلقات المباشرة.

## الملفات
جديدة:
- `database/migrations/2028_04_22_100000_create_deen_recorded_halaqat_tables.php` — 4 جداول: `deen_recorded_series` / `_lessons` / `_progress` / `_revisions`
- `app/Services/Deen/DeenRecorded.php` — ثوابت + تحليل روابط يوتيوب (فيديو / قائمة تشغيل) + رابط التضمين والصورة
- `app/Services/Deen/DeenRecordedService.php` — كل المنطق
- `app/Http/Controllers/Api/DeenRecordedAdminController.php` — الأدمن
- `app/Http/Controllers/Api/DeenRecordedController.php` — المستخدم

معدّلة:
- `routes/deen.php` — مجموعتان: `recorded` و `recorded-admin`
- `config/deen_halaqat.php` — قسم `recorded` (حدود + مفاتيح التشغيل)
- `app/Services/Deen/DeenPrivacyService.php` — تقدّم المشاهدة داخل تصدير/مسح بيانات المستخدم

## التشغيل
1. `php artisan migrate` (بيعمل الجداول بس، مفيش صلاحيات جديدة: القراءة `deen.use`، الإدارة `deen.manage`).
2. اختياري في `.env`:
   - `DEEN_YOUTUBE_API_KEY=` — YouTube Data API v3. **بدونه** إضافة روابط فيديوهات فردية شغّالة (العنوان واسم القناة من oEmbed)،
     لكن **استيراد قائمة تشغيل كاملة** ومدة كل درس بيحتاجوه (من غيره الرد `youtube_api_key_missing`).
   - `DEEN_RECORDED_ENABLED=true` — مفتاح تشغيل للعرض للمستخدمين (الأدمن يقدر يجهّز المحتوى حتى لو مقفول).
   - `DEEN_RECORDED_NOCOOKIE=true` — المشغّل بيستخدم `youtube-nocookie.com`.
3. الـ CSP في `vercel.json` بتسمح أصلًا بـ `youtube.com` و `youtube-nocookie.com` في `frame-src` و `https:` في `img-src` — مفيش تعديل مطلوب.

## الـ API
كلها تحت `/api/v1/deen`، والرد `{success,message,data,errors,meta}` و `Cache-Control: no-store`.

### المستخدم (`deen.use`) — `/recorded`
| | |
|---|---|
| `GET /meta` | التصنيفات والمستويات واللغات |
| `GET /` | القائمة المنشورة (`q, category, level, language, page, per_page`) مع تقدّم المستخدم في كل سلسلة |
| `GET /continue` | آخر سلاسل بدأها ولسه ما خلّصهاش + الدرس اللي يكمّل منه |
| `GET /{id}` | السلسلة + دروسها المنشورة + `progress` لكل درس + `resume` |
| `POST /lessons/{lessonId}/progress` | `{position, duration?, completed?}` — حفظ التقدّم (الاكتمال عند 92% وبيفضل مكتمل) |

### الأدمن (`deen.manage`، القراءة كمان `deen.review`) — `/recorded-admin`
| | |
|---|---|
| `GET /overview` | أعداد السلاسل بالحالة، الدروس، المتعلّمين |
| `GET /series` | `filter=all\|draft\|published\|archived\|featured`, `q`, `category` |
| `POST /series` | إنشاء سلسلة (draft) |
| `GET/PATCH /series/{id}` | عرض كامل (بكل الدروس والمخفي + سجل التغييرات) / تعديل |
| `POST /series/{id}/{publish\|unpublish\|archive\|restore}` | النشر يحتاج درس ظاهر واحد على الأقل |
| `POST /preview` | `{urls:[...], series_id?}` معاينة: صالح؟ العنوان؟ القناة؟ اتضاف قبل كده؟ التضمين مقفول؟ |
| `POST /series/{id}/lessons` | `{urls:[...]}` أو `{items:[{url,title?,description?,start_seconds?,end_seconds?,status?}]}` — بيضيف الصالح ويرجّع `skipped` بالأسباب |
| `POST /series/import-playlist` | `{playlist_url, ...حقول السلسلة}` — سلسلة جديدة (draft) من قائمة تشغيل |
| `POST /series/{id}/import-playlist` | `{playlist_url}` — استيراد لسلسلة موجودة |
| `PATCH /series/{id}/lessons/{lessonId}` | عنوان/وصف/إخفاء/مدة/بداية/نهاية (قص جزء من فيديو) |
| `DELETE /series/{id}/lessons/{lessonId}` | حذف درس (وتقدّم الطلاب فيه) وإعادة ترقيم |
| `PUT /series/{id}/lessons/order` | `{order:[lessonId,...]}` ترتيب جديد (لازم كل الدروس) |

## قرارات تصميم
- **التحقق من يوتيوب**: السيرفر بيتكلّم مع عناوين ثابتة بس (`youtube.com/oembed`، `googleapis.com/youtube/v3`) ومعرّف الفيديو بيتحقق منه (11 حرف) قبل أي طلب. أي دومين تاني في اللينك بيترفض.
- فيديو محذوف/خاص أو التضمين مقفول من صاحبه بيتجاوز مع سبب واضح (`not_found` / `not_embeddable`) بدل ما يتضاف ومبيشتغلش. لو يوتيوب مردّش مؤقتًا بيتضاف بس لو الأدمن كتب العنوان بنفسه.
- بدون مراجعة شرعية على الخطوتين: المحتوى بيضيفه الأدمن نفسه. كل تغيير في `deen_recorded_revisions` (append-only) وفي `audit_logs`.
- الغلاف: `cover_url` (https فقط) لو الأدمن حدّده، وإلا صورة أول درس من يوتيوب.
- المستخدم مبياخدش رابط يوتيوب الأصلي في الرد، بياخد `embed_url` (nocookie، بدون فيديوهات مقترحة من قنوات تانية) للمشغّل.
- الدرس بيقبل `start_seconds` / `end_seconds` لقص جزء من فيديو طويل (مثلًا محاضرة فيها كذا درس).

## ملاحظة
مفيش حاجة اتشغّلت أو اتجرّبت من ناحيتي (حسب طلبك)؛ اتعمل فحص syntax لكل ملف PHP بس.
