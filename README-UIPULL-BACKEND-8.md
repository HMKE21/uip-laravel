# UIPull — الباك إند (الجزء الجديد)
الملفات بمساراتها الصحيحة داخل uip-laravel-main (فكّ الـ zip فوق المشروع).

بعد الرفع: php artisan config:clear && php artisan route:clear  (ولا migrations جديدة)

الجديد:
- UIPullResolver: روابط المشاركة (Drive/Docs/Sheets/Slides/Dropbox/OneDrive/GitHub/GitLab/MediaFire/Pastebin/Wikimedia) تتحول لرابط تحميل مباشر.
- PDF/ZIP/Word وأي امتداد ملف معروف يُعرض كـ "ملف" (مش فيديو/صوت).
- قوائم التشغيل والقنوات + تحميل جماعي: POST /api/uipull/jobs/batch
- الترجمات (SRT)، صيغ الفيديو (mp4/mkv/webm)، صيغ الصوت (mp3/m4a/opus/flac/wav)، السرعة والوقت المتبقي في progress.
- magnet / .torrent مرفوضة برسالة واضحة.
- .env اختياري: UIPULL_RESOLVE_LINKS, UIPULL_PLAYLISTS, UIPULL_PLAYLIST_MAX, UIPULL_BATCH_MAX, UIPULL_MAX_QUEUED, UIPULL_QUEUE_STALL_MIN, UIPULL_SUBTITLES

## تصليحات مراجعة UIPullDownloader
1. تحويل الصور: الروابط النسبية (../x.jpg ، //cdn/x.jpg ، ?a=1) بتتحل بـ UIPullPageScraper::absolutize زي الملفات.
2. إلغاء تحميل الصورة المباشرة: بيتفحص كل ~ثانية وبيقطع التحميل. وفشل rename() بقى خطأ واضح مش "ملف فاضي".
3. SSRF مع yt-dlp: yt-dlp دلوقتي بيشتغل ببيئة نضيفة (من غير APP_KEY / DB_* / AWS_* ...). الفحص قبل التشغيل بيفضل كما هو،
   لكن ما بنقدرش من الكود نتحكم في روابط yt-dlp الداخلية (redirects / manifests)، فالحل الحقيقي على مستوى السيرفر:
   - AWS: فعّل IMDSv2 إجباري + hop limit = 1 (yt-dlp مبيقدرش يجيب token):
     aws ec2 modify-instance-metadata-options --instance-id <ID> --http-tokens required --http-put-response-hop-limit 1
   - ولو التطبيق مش محتاج metadata: scripts/uipull-egress-lock.sh (بيمنع 169.254.169.254 على مستخدم الويب).
   - ممكن تمرّر التحميل كله عبر UIPULL_PROXY لـ proxy بيمنع الشبكات الداخلية.
4. الأسرار المؤقتة (cookies / netrc) بتتمسح في finally مهما حصل.
5. سياسة أنواع الملفات: ناتج الفيديو/الصوت/الترجمة/الصورة لازم من قايمة سماح للنوع + نوع المحتوى الفعلي؛ والملفات العامة بتتفحص بالتوقيع
   (PDF / ZIP / Office / صور / mp3 / ...) على جانب قايمة الرفض الحالية.
6. حجم المجلد المؤقت بيتراقب (حد أقصى ضعف الحد لأن الصوت والفيديو بيتدمجوا) مش بس --max-filesize.
7. الجودة بتتطبّع جوه الـ Downloader كمان (مش بس وقت إنشاء الـ job).
8. اختبارات: tests/Unit/UIPullDownloaderHelpersTest.php (php artisan test --filter=UIPullDownloaderHelpers). اختبار "تحميل بيقف من غير progress" محتاج yt-dlp وهمي فمش مضاف.

## بعد الرفع (مهم)
- php artisan optimize:clear && php artisan queue:restart ، وأعد تشغيل php-fpm (opcache) وإلا السيرفر يفضل يشغّل الكود القديم.
- نتايج التحليل القديمة كانت متخزّنة 30 دقيقة، ومفتاح الكاش اتغيّر لـ v2 فبتتجاهل أوتوماتيك.
- لينك PDF سليم لازم يظهر مصدره "DirectFile" وفيه تبويب "ملف". لو لسه ظاهر "Generic" فالكود القديم هو اللي شغّال.
