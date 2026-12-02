# كتب تتقرا جوّه التطبيق

1) انسخ الملفات الجديدة (نفس المسارات).
2) تأكد إن مجموعات الحديث مثبّتة:   php artisan deen:review list   (لازم hadith-bukhari ... موجودين)
3) شغّل:
   php artisan deen:import-library-books --approve --user=1
   php artisan cache:clear
4) المتصفح: Ctrl+Shift+R

أوامر إضافية:
   php artisan deen:import-library-books --only=nawawi,bukhari
   php artisan deen:import-library-books --no-build      # يكتب ملف المصدر بس

لو ظهر "chapters is over the limit" لمجموعة: ارفع library.limits.max_chapters في config/deen.php (مثلًا 400) وأعد الأمر.
