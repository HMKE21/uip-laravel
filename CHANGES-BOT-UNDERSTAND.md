# تغييرات: رد "مفهمتش" + إصلاح خطأ 502 القديم (backend فقط)

الملفات (انسخها فوق uip-laravel-main بنفس المسارات):
- app/Services/Bot/TelegramBotService.php  (بوت الأمان: رد "مفهمتش" + أزرار أوامر مقترحة، وإصلاح تسجيل اسم المستخدم عند الضغط على زر)
- app/Services/Bot/BotBrainService.php  (نص "مفهمتش" في المساعد/الشات أوضح)
- app/Services/Bot/TelegramChatBotService.php  (زرار تصفّح المواضيع مع رد "مفهمتش")
- app/Http/Controllers/Api/BotAdminController.php  (الخطأ القديم يتعلّم "قديم" لو البوت اشتغل بعده)
- app/Http/Controllers/Api/TelegramWebhookController.php  (لو الكاش وقع الـ webhook مايرجّعش 500)

بعد النسخ: php artisan config:clear ثم sudo systemctl reload php-fpm
مفيش تغيير في الفرونت.
