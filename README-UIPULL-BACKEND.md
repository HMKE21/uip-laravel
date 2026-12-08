# UIPull — الباك إند (بند 1 + بند 2)

فك الـ zip فوق جذر مشروع uip-laravel (نفس مسارات الملفات). بعدها:

1. `php artisan migrate`
2. أعد النشر (railpack.json اتغيّر: python3 + ca-certificates).
3. `php artisan uipull:update --force` مرة بعد أول نشر (ينزّل yt-dlp ويتحقق من SHA-256).
4. `php artisan uipull:update --status` للتأكد.

## ملفات متعدّلة (موجودة قبل كده)
- railpack.json
- routes/api.php  (سطر require في الآخر)
- routes/console.php  (جدولة uipull:update يوميًا 03:30)

## ملفات جديدة
- config/uipull.php
- database/migrations/2029_06_01_100000_create_uipull_jobs_table.php
- app/Models/UIPullJob.php
- app/Support/UIPullUrl.php · app/Support/UIPullException.php
- app/Services/UIPullBinary.php · app/Services/UIPullService.php
- app/Http/Controllers/Api/UIPullApiController.php
- app/Console/Commands/UIPullUpdate.php
- routes/uipull.php

## API
- GET  /api/uipull/config
- POST /api/uipull/analyze   {"url": "..."}

## .env (كلها اختيارية)
UIPULL_ENABLED, UIPULL_DAILY_LIMIT=20, UIPULL_MAX_MB=500, UIPULL_MAX_MINUTES=180,
UIPULL_COOKIES_FILE, UIPULL_PROXY, UIPULL_JS_RUNTIME, UIPULL_BLOCKED_HOSTS — الشرح الكامل في أول config/uipull.php.
