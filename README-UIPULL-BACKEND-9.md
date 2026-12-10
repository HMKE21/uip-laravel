# UIPull — الباك إند (البند 9): منصة تحميل متكاملة

انسخ الملفات فوق مشروع uip-laravel بنفس المسارات. مفيش migration ولا مفاتيح .env جديدة ولا package جديد.

## اللي اتصلّح (من السكرين شوتس)
1. **w3.org / dummy.pdf → "الموقع رفض تحميل الملف (403)"**
   سلّم هويات جديد (`app/Support/UIPullHttp.php`): لو الموقع رد 403/406/429/503 بنجرّب تلقائيًا هوية متصفح تانية
   (Chrome + Referer الموقع، Chrome + Referer جوجل، Firefox، wget، curl، موبايل، مع HTTP/1.1) قبل ما نفشل.
   متطبّق على التحليل (`UIPullPageScraper::fetch`) وعلى تحميل الملف والصورة (`UIPullDownloader`).
   ورسائل الفشل بقت دقيقة (404 محذوف / 401 محتاج دخول / 403 محمي / 429 ضغط / 5xx مشكلة عندهم).
2. **github.com/…/quran.git → "هذا الملف ليس من الملفات التي وجدناها"**
   السبب: الواجهة كانت بتبعت رابط الـ ZIP كـ url، والتحليل التاني كان بيطلع الرابط بعد الـ redirect فبيختلف.
   الإصلاح من الناحيتين: `itemsResult` بيرجّع الرابط الأصلي، و`resolveItem` بيقبل العنصر لو اتفحص أمنيًا وبيتبع نفس منصة التحليل.

## الجديد
- **GitHub**: جذر الريبو (ZIP + tar.gz + أحدث release)، `/tree/<فرع>`، `/commit/<sha>`، `/releases` و`/releases/tag/X` و`/releases/latest` (ملفات الإصدار نفسها).
- **GitLab** (مشروع / فرع)، **Bitbucket**، **Hugging Face** (ملف أو ريبو/مجلد: models / datasets / spaces)،
  **Archive.org** (كل ملفات العنصر)، **arXiv** (→ PDF)، **Zenodo**، **SourceForge**، **Pixeldrain** (ملف وقايمة)،
  **Yandex Disk**، **PyPI**، **npm**.
- **مجلدات Google Drive** (كانت مرفوضة): بتتعرض ملفاتها ويختار منها (لازم المجلد مشارَك).
- **RSS / Atom / بودكاست**: كل حلقة/ملف مرفق بيظهر كعنصر.
- **صفحات الويب**: روابط بث HLS/DASH (m3u8/mpd) ومقاطع جوه سكريبتات الصفحة، `citation_pdf_url`، `<embed>/<object>` لملفات PDF،
  قوايم "Index of /" لحد 50 ملف، والحد الأقصى للعناصر بقى 60.
- **فيديو مضمّن (iframe)**: لو الصفحة فيها يوتيوب/فيميو/داي موشن... مضمّن ومفيهاش فيديو مباشر، بنحلله بـ yt-dlp ونعرضه.
- **روابط البث m3u8/mpd** بتتحمّل فيديو mp4 كامل عبر yt-dlp + ffmpeg (مش ملف playlist نصي).
- **امتداد غير معروف**: لو الرابط من غير اسم ملف، الامتداد بيتحدد من محتوى الملف الفعلي.
- **منصات DRM** (Spotify / Netflix / Shahid ...): رسالة صريحة بدل تحليل فاشل.

## الملفات
- `app/Support/UIPullHttp.php` (جديد)
- `app/Support/UIPullResolver.php`
- `app/Services/UIPullPageScraper.php`
- `app/Services/UIPullService.php`
- `app/Services/UIPullJobService.php`
- `app/Services/UIPullDownloader.php`

## للتجربة بعد النسخ
`php artisan optimize:clear` وبعدين أعد تشغيل الـ queue worker (`php artisan queue:restart`).
جرّب: dummy.pdf من w3.org، رابط ريبو GitHub بـ `.git`، صفحة releases، مجلد Drive مشارَك، رابط archive.org/details/…، فيد RSS.
