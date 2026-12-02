# قسم الدين — بند 14: الحلقات التعليمية المباشرة (الباك اند)

## التشغيل
1. فك الـ zip فوق مشروع `uip-laravel-main` (المسارات نفسها).
2. `php artisan migrate` (بينشئ 6 جداول `deen_halaqat_*`، مفيش صلاحيات جديدة: `deen.use` / `deen.manage` / `deen.review` موجودين).
3. اختياري في `.env`: `DEEN_HALAQAT_ENABLED` و `DEEN_HALAQAT_REQUIRE_REVIEW` و `DEEN_HALAQAT_TEACHER_APPROVAL` (الافتراضي كلها true).

## الفكرة
الحلقة = معلّم معتمد + منهج + جلسات. كل جلسة اجتماع حقيقي في `meetings` (`attachable_type = deen_halaqa`)، فالغرفة والـ SFU والحضور والتذكيرات من نظام الاجتماعات.
الدخول للجلسة: المعلّم المعتمد أو طالب مسجّل بس (بوابة في `MeetingLobbyService`، الضيوف ممنوعين).

## الـ API (تحت /api/v1/deen — deen.use)
المستخدم: `halaqat/meta` · `halaqat/teacher` (GET/POST) · `halaqat` (GET قائمة، POST إنشاء) · `halaqat/mine` · `halaqat/teaching`
`halaqat/{id}` (GET/PATCH/DELETE=أرشفة) · `/submit` `/pause` `/resume` `/enroll` `/leave` · `/members` (GET) · `/members/{userId}` (DELETE)
`/sessions` (GET `?scope=upcoming|past`، POST جلسة أو متكررة `repeat_weeks`) · `/sessions/{sid}` (DELETE إلغاء) · `/sessions/{sid}/join` (بيرجع `meeting_uuid` + `join_token`)
`halaqat/reports` (POST بلاغ)

الإدارة (`halaqat-admin/*` — قراءة: deen.manage أو deen.review):
`overview` · `teachers` · `teachers/{id}` · `list` · `list/{id}` · `revisions` · `reports`
`teachers/{id}/{approve|reject|suspend}` و `list/{id}/{approve|reject|suspend}` و `reports/{id}/close` → deen.review
`teachers/{id}/reopen` و `list/{id}/reopen` → deen.manage
(`filter` للقوائم: pending | edits | approved/published/... | all)

## قواعد مهمة
- تعديل ملف المعلّم أو الحلقة بعد الاعتماد بيستنى المراجع (`pending_profile` / `pending_content`) والمنشور مبيتغيّرش قبل كده.
- رفض حلقة بترجع مسودة + ملاحظة المراجع. إيقاف معلّم أو حلقة بيلغي الجلسات الجاية (مش الشغّالة) وبيبعت إشعار.
- الخصوصية: التصدير بيشمل بيانات الحلقات، "حذف الكل" بيمسح تسجيلاته وبلاغاته، وحذف الحساب بيأرشف حلقات المعلّم.
- مفيش تعديل ولا مسح في `deen_halaqat_revisions` من الكود.

## الملفات
جديدة: `config/deen_halaqat.php` · migration `2028_04_20_100000` · `Services/Deen/DeenHalaqat.php` · `DeenHalaqatService.php` · `DeenHalaqatReviewService.php` · `Controllers/Api/DeenHalaqatController.php` · `DeenHalaqatAdminController.php`
معدّلة: `routes/deen.php` · `Services/MeetingLobbyService.php` (بوابة الدخول) · `Controllers/Api/MeetingsApiController.php` (مينفعش يتفكّ ربط اجتماع الحلقة) · `Services/Deen/DeenPrivacyService.php`
