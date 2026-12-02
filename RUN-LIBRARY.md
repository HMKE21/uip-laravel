# تحديث رف الكتب (بدون ما نمسح كتبك الحالية)

1) رجّع books.php بتاعك الأصلي (لو بتستخدم git):
   git checkout -- database/deen/library/books.php

2) ضيف الملف الإضافي في config/deen.php:
   sed -i "s#'books' => \['database/deen/library/books.php'\]#'books' => ['database/deen/library/books.php', 'database/deen/library/books-sunnah.php']#" config/deen.php
   grep -n "books-sunnah" config/deen.php   # لازم يظهر سطر

3) ابني وراجع:
   php artisan deen:build-library --shelf=books
   php artisan deen:review sync
   php artisan deen:review approve library-books --user=1
   php artisan cache:clear

4) في المتصفح: Ctrl+Shift+R (الكاش بتاع المتصفح بيحتفظ بصفحات الرفوف ساعة).
