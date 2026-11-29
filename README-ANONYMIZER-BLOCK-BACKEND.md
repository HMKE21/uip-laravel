# حظر VPN / Proxy / Tor (الباك) — جزء 1 من 2 (الفرونت جاي)

فكّه فوق `uip-laravel-main` (بيستبدل الملفات المعدّلة). مفيش migration. بعد الرفع: `php artisan config:clear`.

## الجديد
- `app/Services/AnonymizerDetectionService.php` — كشف Tor (قائمة exit nodes الرسمية) + أعلام proxy/hosting من GeoIpService، كاش لكل IP، fail-open لو المزوّدين وقعوا.
- `app/Http/Middleware/UipAnonymizerBlockMiddleware.php` — 403 `errors.code = anonymizer_blocked` على كل /api/*.
- `app/Http/Controllers/Api/NetworkStatusController.php` — `GET /api/v1/network-status` → `{allowed, reasons[]}`.
- `app/Console/Commands/AnonymizerRefreshTor.php` — `php artisan anonymizer:refresh-tor` (مجدول كل 6 ساعات).
- معدّل: `config/security.php` (قسم anonymizer), `bootstrap/app.php`, `routes/api.php`, `routes/console.php`
- اختبار: `tests/Unit/AnonymizerDecisionTest.php`

## .env (كله اختياري)
ANONYMIZER_BLOCK_ENABLED=true (false = إيقاف كامل) · ANONYMIZER_BLOCK_TOR · ANONYMIZER_BLOCK_PROXY · ANONYMIZER_BLOCK_HOSTING ·
ANONYMIZER_FAIL_OPEN=true · ANONYMIZER_CACHE_MINUTES=360 · ANONYMIZER_ALLOW_IPS=ip1,cidr2

## مستثنى
OPTIONS، network-status، secure/*، mail/webhooks/*، api/dev/*، api/oauth/* (سيرفر-لسيرفر)، وقائمة الموثوقين في Network control.

## تنبيهات
- لازم UIP_PROXY_SECRET مضبوط على Vercel وRailway، وإلا الـ IP هيبقى IP سيرفر Vercel (داتا سنتر) والكل يتحظر.
- مزوّد ip-api المجاني HTTP وللاستخدام غير التجاري؛ للإنتاج الأفضل GEOIP_IPINFO_TOKEN أو GEOIP_IPAPI_KEY.
- الكشف بأفضل جهد: VPN على IP سكني مش هيتكشف.
