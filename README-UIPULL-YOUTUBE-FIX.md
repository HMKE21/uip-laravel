# UIPull — حل حظر يوتيوب لـ IP السيرفر (AWS)

## الملفات (كلها بمساراتها الصح جوه المشروع)
- `app/Support/UIPullException.php` — بيشيل رسالة yt-dlp الأصلية (raw) للتشخيص.
- `app/Services/UIPullService.php` — cookies بنسخة لكل تشغيل، proxy (أكتر من واحد + حسب الدومين)، اكتشاف deno/node تلقائي، تصنيف أخطاء أدق + لوج.
- `app/Services/UIPullDownloader.php` — سطر واحد: بيمرّر الرابط لـ commonArgs.
- `app/Console/Commands/UIPullCookies.php` — جديد: `uipull:cookies import|status|clear`.
- `app/Console/Commands/UIPullProbe.php` — بيطبع raw، ويقبل `--proxy=` و`--cookies=` للتجربة.
- `config/uipull.php` — `UIPULL_PROXY_HOSTS` + مسار الـ cookies المحفوظة.
- `scripts/uipull-warp-setup.sh` — جديد: Cloudflare WARP كـ SOCKS5 محلي (مجاني).

## الخطوات
1. فك الـ zip فوق المشروع، وبعدين: `php artisan config:clear && php artisan queue:restart`
2. شخّص: `php artisan uipull:probe` ← بص على سطر `raw:` تحت يوتيوب وVimeo.
3. جرّب WARP (مجاني، بيشتغل في أغلب الحالات):
   `sudo bash scripts/uipull-warp-setup.sh`
   `php artisan uipull:probe --proxy=socks5h://127.0.0.1:40000`
   لو نجح ضيف في `.env`: `UIPULL_PROXY=socks5h://127.0.0.1:40000` (و`UIPULL_PROXY_HOSTS=youtube.com,youtu.be,vimeo.com` اختياري).
4. لو WARP اتحظر برضه: cookies من حساب مخصص (من نافذة Incognito، اقفلها بعد التصدير):
   `php artisan uipull:cookies import /path/cookies.txt` ثم `php artisan uipull:probe`
5. لو محتاج ثبات كامل: proxy residential مدفوع في `UIPULL_PROXY`.
6. لو deno/node مش موجودين، ركّب واحد (مثلًا `sudo apt install -y nodejs`) — الكود بيكتشفه لوحده.
