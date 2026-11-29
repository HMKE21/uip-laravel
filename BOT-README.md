# UIPE Bot — الباك اند (كامل: الأجزاء 1 + 2 + 3)

الـ zip ده **تراكمي**: فيه كل ملفات البوت (الأمان + المحادثة + قاعدة المعرفة)، فيكفي تفكّه فوق مشروع Laravel بنفس المسارات.
(لو كنت فكّيت الجزء الأول والتاني قبل كده، ده بيستبدلهم.)

## فيه بوتين منفصلين على تليجرام
| | بوت الأمان (`UIPE Security`) | بوت المحادثة (`UIPE Assistant`) |
|---|---|---|
| للمين | فريق الأمان والأدمن المصرّح لهم | أي حد (زائر أو مربوط بحساب) |
| بيعمل إيه | **قناة إشعارات فقط (مش شات)**: تنبيهات فورية، حظر IP، حوادث محتاجة تدخل، ملخص يومي + تقرير أسبوعي، وأوامر تقارير للمصرّح لهم (/status /alerts /threats /blocked ...) | بيجاوب عن المنصة بعربي/إنجليزي/فرانكو من قاعدة المعرفة + LLM |
| الربط بالحساب | كود من بورتال الأمان (`purpose=security`) | كود من إعدادات الحساب (`purpose=chat`) فيرد حسب دور المستخدم |
| الجلسات | `channel=telegram` | `channel=telegram_chat` |
| الـ webhook | `/api/v1/bot/telegram/webhook` | `/api/v1/bot/telegram/chat-webhook` |

شات الموقع (الويدجت) بيستخدم نفس العقل (`BotBrainService`) ونفس قاعدة المعرفة.

## UIPE Security Alerts Bot = قناة إشعارات أمنية فقط
- **مفيش شات**: أي كلام حر بيتجاهله البوت (بيرد بتنبيه قصير مرة كل 10 دقايق إنه للتنبيهات بس). اتشالت الـ LLM وقاعدة المعرفة وأزرار الأسئلة و`/ask /about /contact` من البوت ده. الأسئلة العامة لبوت `UIPE Assistant` بس.
- **اللي بيتبعت تلقائي** (لكل أدمن أمان مربوط + `TELEGRAM_ADMIN_CHAT_IDS`)، بمستويات خطورة **منخفض / متوسط / مرتفع / حرج** وتفاصيل (الوقت، نوع التهديد، المصدر + الدولة، الإجراء المتخذ، ومتى محتاج تدخل):
  - تنبيهات أمنية من `security_alerts` (محاولات اختراق/Injection، فحص مسارات، brute force، رفع صلاحيات ...). تنبيهات صحة السيرفر `health_*` مستبعدة.
  - حظر عنوان IP جديد (`blocked_ips`) يدوي أو تلقائي.
  - حادثة جديدة مرتفعة/حرجة (محتاجة تدخل) + حادثة عدّت موعد الـ SLA + إشعار "تم الحل".
  - ملخص يومي وتقرير أسبوعي (أعداد حسب الخطورة، أكتر التهديدات، أكتر مصادر الهجمات، الحوادث، الحظر).
- قبل كل إرسال بيتأكد إن الحساب المربوط لسه فعّال وعنده دور أمان؛ لو اتسحبت صلاحيته الإرسال بيقف عنه.
- إعدادات `.env` اختيارية: `TELEGRAM_PUSH_MIN_SEVERITY` (الافتراضي `medium`)، `TELEGRAM_PUSH_INCIDENT_MIN_SEVERITY` (`high`)، `TELEGRAM_PUSH_IP_BLOCKS` (`true`)، `TELEGRAM_PUSH_INCLUDE_HEALTH` (`false`)، `TELEGRAM_WEEKLY_REPORT_DAY` / `TELEGRAM_WEEKLY_REPORT_AT`.
- بعد النشر: `php artisan config:clear` ثم `php artisan bot:telegram-setup` (بيحدّث قايمة الأوامر ووصف البوت)، و`php artisan bot:kb-sync` لتحديث إجابات المساعد عن بوت الأمان.

## الجديد في الجزء 3
- `TelegramChatBotService` — بوت المحادثة: أوامر `/start /help /ask /topics /language /link /me /unlink /reset /privacy /contact /about`، أزرار سريعة، تصفّح مواضيع بتصنيفات وصفحات، 👍/👎 على الإجابات، دعم الجروبات (بالمنشن بس)، حد معدل لكل محادثة.
- `TelegramWebhookController` — webhook لكل بوت بسر مختلف، مقارنة ثابتة الزمن، منع تكرار التحديثات.
- `BotLinkController` — ربط حساب الموقع ببوت المحادثة (للمستخدمين المسجّلين).
- `BotChatController::topics` — `GET /api/v1/bot/topics` (للموقع).
- `BotAdminController` — `telegramStatus` و`telegramSetup` بيدعموا `?bot=security|chat`، وتسجيل أوامر ووصف البوت بالعربي والإنجليزي.
- `bot:telegram-setup --bot=chat`.
- `database/seeders/data/kb/07-…json` (20 موضوع) و`08-…json` (25 موضوع) — الإجمالي اليدوي **139 موضوع** + حوالي 450 موضوع بيتولدوا تلقائيًا من أدلة البوابات. (اتصلّح كمان تعريف مكرر لـ `fill()` في `BotKnowledgeImporter` كان هيوقع الـ seeder.)

## الـ Endpoints
شات الموقع (`uip.auth.optional` — زوار ومسجّلين):
`GET /api/v1/bot/welcome` · `POST /bot/chat {message, session_id?, language?}` · `GET /bot/history` · `POST /bot/feedback` · `POST /bot/reset` · `GET /bot/topics?lang=&category=&page=`

ربط تليجرام (أي مستخدم مسجّل `uip.auth`):
- `POST /api/v1/bot/telegram/link-code` ← `{code, expires_in_minutes, bot_username, deep_link, instruction}` (5 طلبات/دقيقة)
- `GET /api/v1/bot/telegram/linked` ← `{bot:{configured,username,url}, chats:[...]}`
- `POST /api/v1/bot/telegram/unlink {session_id?}`

أدمن المنصة (`/api/v1/admin/bot/*`): `stats` · `unmatched` · `test` · `telegram?bot=security|chat` · `telegram/setup {bot?, base_url?}` · `knowledge` (CRUD + `active`).
فريق الأمان: `POST /api/v1/security/bot/link-code`.
Telegram: `POST /bot/telegram/webhook` و`/bot/telegram/chat-webhook` (بالسر في الهيدر مش بتوكن).

## التشغيل (بالترتيب)
1. فك الـ zip فوق المشروع.
2. ضيف في **آخر** `routes/api.php`:
   ```php
   require __DIR__ . '/bot.php';
   ```
3. `.env`:
   ```
   BOT_SITE_URL=https://uip-nub.vercel.app

   # بوت الأمان (الموجود)
   TELEGRAM_BOT_TOKEN=...
   TELEGRAM_WEBHOOK_SECRET=...            # حروف/أرقام/_/- بس
   TELEGRAM_BOT_USERNAME=uipe_security_alerts_bot

   # بوت المحادثة (الجديد — اعمله من BotFather)
   TELEGRAM_CHAT_BOT_TOKEN=...
   TELEGRAM_CHAT_WEBHOOK_SECRET=...       # لازم مختلف عن سر بوت الأمان
   TELEGRAM_CHAT_BOT_USERNAME=UIPE_Assistant_bot   # من غير @
   ```
   لو الاستضافة مش بتدعم after-response (FrankenPHP/Octane): `TELEGRAM_SYNC=true`.
   عشان البوت يرد بالـ LLM محتاج إعدادات الـ AI الموجودة (`AI_API_KEY`...)، ولو مش متظبّطة بيكمّل من قاعدة المعرفة لوحدها.
4. ```
   php artisan migrate
   php artisan config:clear
   php artisan db:seed --class=BotKnowledgeSeeder      # أو: php artisan bot:kb-sync
   php artisan bot:telegram-setup --url=https://<api-domain>               # بوت الأمان
   php artisan bot:telegram-setup --url=https://<api-domain> --bot=chat    # بوت المحادثة
   ```
   (الأمرين الأخيرين بيسجّلوا الـ webhook والأوامر والوصف. لو الـ secret فاضي الأمر بيطبعلك سطر `.env` جاهز.)
5. الجدولة (متضافة في `routes/console.php`، ولازم cron السيرفر `schedule:run` كل دقيقة):
   ```php
   Schedule::command('bot:telegram-push')->everyMinute()->withoutOverlapping();          // تنبيهات + حظر IP + حوادث
   Schedule::command('bot:telegram-daily-summary')->dailyAt(...);                        // TELEGRAM_DAILY_SUMMARY_AT (08:00)
   Schedule::command('bot:telegram-weekly-report')->weeklyOn(...);                       // TELEGRAM_WEEKLY_REPORT_DAY (6=السبت) / _AT (09:00)
   ```

## قاعدة المعرفة
- `bot:kb-sync --only-new` يضيف الجديد بس ويحافظ على تعديلات الأدمن. `--prune` يمسح مواضيع الأدلة المحذوفة. `--no-guides` من غير الأدلة.
- لو غيّرت `.env` (بيانات التواصل) أو ملفات JSON، شغّل `bot:kb-sync` تاني (الكاش بيتمسح تلقائيًا).
- قائمة الأسئلة اللي ماتجاوبتش (`/admin/bot/unmatched`) هي أحسن مصدر للدفعة الجاية من المواضيع.

## تجربة سريعة بعد التشغيل
- ابعت للبوتين `/start` — الأمان هيقفل أوامره لحد ما تربط حساب أمان، والمحادثة هترد فورًا.
- اسأل بوت المحادثة بالعربي، بالإنجليزي، وبفرانكو ("ezay a3mel project?")، وجرّب `/topics` و`/language`.
- من الموقع (بعد الفرونت) اطلب كود ربط وابعته `/link CODE`، وبعدها `/me`.

## ملاحظات
- ما اتشغّلش أي كود Laravel عندي (مفيش vendor/DB/إنترنت)؛ اتعمل `php -l` على كل ملفات PHP وفحص تلقائي للـ JSON (الروابط موجودة في الفرونت، والـ slugs المرتبطة موجودة، وطول الإجابات). لو ظهر أي خطأ ابعتهولي.
- بوت المحادثة بيشرح ويوجّه بس، ومبيعملش أي إجراء على حساب المستخدم، ومبيطلبش كلمة سر أو أكواد تحقق.
- محتوى الأمان والأدمن وتحليل البيانات محصور على أدواره حتى في بوت المحادثة.
