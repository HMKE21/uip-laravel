# UIPE Bot — الجزء الثالث (جزئي، لسه ناقص)

انسخ الملفات فوق المشروع بنفس المسارات، وبعدين: `php artisan migrate`

## اللي جاهز في الدفعة دي
- migration جديدة: bot_link_codes.purpose (security | chat)
- BotAccountLinker: أكواد ربط حساب الموقع بتليجرام (للبوت العام)
- QueryUnderstanding: مرادفات عربي/إنجليزي/فرانكو + نوايا (تغيير اللغة، طلب بشر، "اشرح أكتر"، شكر/مجاملة/إحباط)
- KnowledgeRetriever: بيستخدم المرادفات
- BotBrainService: النوايا + سياق المتابعة ("وبعدين؟") + "قصدك…؟" + تثبيت لغة الرد + replyTopic
- BotTopicCatalog: تصنيفات ومواضيع للتصفّح حسب دور المستخدم
- TelegramApi: وضع بوت المحادثة (forChat)
- config/bot.php: chat_bot + nlu
- تعديل أكواد ربط بوت الأمان لتتحصر على purpose=security (TelegramBotService, BotAdminController)

## لسه ماتكتبش (الدفعة الجاية)
- TelegramChatBotService + webhook البوت التاني + routes
- endpoints ربط الحساب للمستخدمين (link-code / linked / unlink) و GET /bot/topics
- bot:telegram-setup --bot=chat
- توسعة قاعدة المعرفة + README النهائي

## ملاحظات
- لم يتم تشغيل أي كود PHP (مفيش PHP في بيئتي). لو ظهر خطأ ابعتهولي.
- لازم تشغّل migrate عشان عمود purpose، وإلا /link بتاع بوت الأمان هيفشل.
