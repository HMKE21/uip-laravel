# UIPull — الباك إند (بند 3 + بند 4)

فك الـ zip فوق جذر مشروع uip-laravel (نفس مسارات الملفات). مفيش migration جديد (جدول `uipull_jobs` من بند 1).

## متطلبات التشغيل
- لازم `php artisan queue:work --timeout=780` شغّال (نفس worker بتاع AI Insights). التحميل بيتنفّذ فيه.
- `DB_QUEUE_RETRY_AFTER` = 780 (الافتراضي) وأكبر من `UIPULL_DOWNLOAD_TIMEOUT` (700).
- الـ scheduler (`schedule:run` كل دقيقة) لازم شغّال عشان التنضيف.
- بعد النشر: `php artisan config:clear` و `php artisan route:clear` (لو الـ cache مفعّل) وإعادة تشغيل الـ queue worker.

## ملفات جديدة
- app/Services/UIPullDownloader.php (التحميل بـ yt-dlp + التقدّم + الإلغاء + حدود الحجم/الوقت)
- app/Services/UIPullJobService.php (إنشاء الطلب، التنفيذ، الحفظ في جهازي، الإشعار، الإلغاء، التنضيف)
- app/Jobs/UIPullDownloadJob.php

## ملفات متعدّلة
- config/uipull.php (UIPULL_DOWNLOAD_TIMEOUT=700, UIPULL_IDLE_TIMEOUT=90)
- routes/uipull.php
- routes/console.php (جدولة `uipull:sweep` كل 10 دقايق)
- app/Http/Controllers/Api/UIPullApiController.php

## API (كله تحت /api/uipull، محمي بـ uip.auth)
- GET    /jobs                 السجل + الحصة
- POST   /jobs                 {url, kind: video|audio|image, quality?, format?} -> 202
- GET    /jobs/{id}            حالة واحد
- POST   /jobs/{id}/cancel     إلغاء
- POST   /jobs/{id}/retry      إعادة محاولة (فاشل/ملغي)
- DELETE /jobs/{id}            مسح من السجل (الملف في جهازي بيفضل)
- DELETE /jobs                 مسح كل المنتهي

## البث اللحظي
topic `uipull` على الـ websocket: `{job_id, status, progress, title, node_id, size_bytes, error, error_code}`.
بعد الحفظ بيتبعت كمان topic `drive` عشان جهازي يتحدّث. الإشعار بيتسجّل بنوع `uipull_done` / `uipull_failed` ورابطه `/uipull`
(هنظبط الرابط الصح لكل بورتال مع صفحة الفرونت).

## ملاحظات
- الملف بيتحفظ في جهازي › UIPull، وبيخضع لحصة جهازي وحدّ الملف وامتدادات الأدمن الممنوعة.
- الإلغاء بيقتل yt-dlp خلال ~ثانية، وبيلغي كمان لو الـ job لسه في الطابور.
- لو الطالب بعت نفس الطلب وهو شغّال بيرجعله الموجود بدل ما يتكرر.
