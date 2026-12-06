# Timetable Planner — ملفات التغيير

## Backend (انسخ فوق مشروع uip-laravel بنفس المسارات)
- database/migrations/2028_12_27_100000_create_timetable_planner.php   (جديد — شغّل `php artisan migrate`)
- app/Support/Timetable/{TtSession,TtRoom,TtViolation,TtRuleSet,TtContext,TtEngine,TtScheduler}.php   (جديد — منطق نقي)
- app/Services/TimetablePlannerService.php   (جديد)
- app/Http/Controllers/Api/TimetablePlannerApiController.php   (جديد)
- routes/api.php   (معدّل: use + مجموعة /timetable-planner)
- tests/timetable_engine_test.php   (جديد — `php tests/timetable_engine_test.php`)

## Frontend (انسخ فوق UIP-React)
- src/components/courses/TimetablePlanner.jsx, src/pages/{university,faculty}/…TimetablePlanner.jsx   (جديد)
- src/App.jsx, src/config/navConfig.js, src/config/tenantFeatureMap.js   (معدّلة: route + قايمة + feature)

الصفحات: /university/timetable-planner  و  /faculty/timetable-planner

## إصلاح في الملفات المرفوعة
TtRoom/TtViolation كانوا بيبدأوا بسطر فاضي قبل `<?php` (بيكسر الـ namespace) + CRLF — اتصلّحوا (كل Tt* دلوقتي LF من غير BOM).
