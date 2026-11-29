# UIPE Bot — الجزء الأول (Partial)

انسخ الملفات فوق مشروع Laravel بنفس المسارات.

## اللي جاهز
- config/bot.php
- migration: 2028_04_10_100000_create_uipe_bot_tables.php  (bot_knowledge, bot_sessions, bot_messages, bot_link_codes, bot_state)
- Models: BotKnowledge, BotSession, BotMessage
- app/Services/Bot/: BotText, KnowledgeRetriever, BotBrainService, TelegramApi, TelegramBotService, SecurityBotData, BotAlertFormatter, BotAlertBroadcaster
- Controllers: BotChatController (شات الموقع), TelegramWebhookController, BotAdminController
- routes/bot.php  -> ضيف في آخر routes/api.php سطر:  require __DIR__ . '/bot.php';
- Commands: bot:telegram-setup, bot:telegram-push, bot:telegram-daily-summary

## لسه ما اتكتبش (الخطوة الجاية)
- قاعدة المعرفة الضخمة (database/seeders/BotKnowledgeSeeder.php + data) — من غيرها البوت شغال بس هيرد على small-talk والـ LLM من نظرة المنصة العامة
- BOT-README.md (إعدادات .env، الجدولة، خطوات التشغيل)
- لم يتم تشغيل أو اختبار أي حاجة (مفيش PHP في بيئتي)، فممكن يكون فيه أخطاء syntax

## .env المطلوب
TELEGRAM_BOT_TOKEN=...
TELEGRAM_WEBHOOK_SECRET=...   (حروف/أرقام/_/- بس)
TELEGRAM_BOT_USERNAME=uipe_security_alerts_bot
BOT_SITE_URL=https://uip-nub.vercel.app
php artisan migrate
php artisan bot:telegram-setup --url=https://<api-domain>
