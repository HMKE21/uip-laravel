# قسم الدين — الباك اند F3: لوحة الإدارة وسير المراجعة الشرعية وسجل التعديلات

## الملفات
جديد:
- database/migrations/2028_04_14_100000_create_deen_review_tables.php (جدولين + صلاحية deen.review للأدمن)
- app/Services/Deen/DeenReview.php (الحالات وقواعد الانتقال)
- app/Services/Deen/DeenReviewException.php
- app/Services/Deen/DeenReviewService.php (السجل + الانتقالات + سجل التعديلات + الـ audit)
- app/Services/Deen/DeenQuranKeys.php
- app/Http/Controllers/Api/DeenAdminController.php
- app/Console/Commands/DeenReviewCommand.php (php artisan deen:review)

معدّل:
- app/Services/Deen/DeenStore.php, QuranImporter.php
- app/Http/Controllers/Api/DeenQuranController.php
- routes/deen.php, config/deen.php

## التشغيل (بالترتيب)
1. انسخ الملفات فوق uip-laravel-main
2. `php artisan migrate`
3. `php artisan deen:review sync`  ← يسجّل المحتوى المستورد في F2 (كله بيبقى draft)
4. جرّب سير المراجعة: `php artisan deen:review approve-all --user=1` أو من الـ API تحت
5. لما تتأكد: ضيف في .env  `DEEN_REQUIRE_APPROVAL=true`  ← من بعدها المصحف بيتقدّم من المصادر المعتمدة بس
   (دلوقتي القيمة false، فالقارئ شغّال زي ما هو لحد ما تفعّلها)

## الحالات
draft ← submit ← in_review ← approve ← approved
- reject (سبب إجباري): in_review → draft
- suspend (سبب إجباري، من أي حالة غير موقوفة): → suspended
- reopen: suspended → in_review
- لو الاستيراد جاب محتوى ببصمة sha256 مختلفة: المصدر يرجع draft والاعتماد يتمسح (الموقوف يفضل موقوف). نفس المحتوى بيحتفظ بحالته.
- الاعتماد بيترفض لو ملفات المصدر ناقصة على الديسك.

## الصلاحيات
- deen.manage: قراءة اللوحة + submit + reopen (الأدمن)
- deen.review: approve / reject / suspend (الأدمن تلقائيًا؛ ممكن تدّيها لمراجع شرعي من /admin/roles من غير deen.manage)
- DEEN_ALLOW_SELF_APPROVE=false لو عايز مراجع تاني غير اللي قدّم (الافتراضي true عشان أدمن واحد)

## الـ API (كلها تحت /api/v1/deen/admin، الرد بنفس شكل apiSuccess)
GET  overview | sources | sources/{key} | sources/{key}/preview?n=1 | revisions?source=&action=&actor_id=&from=&to=&page=&per_page=
POST sources/{key}/submit | approve | reject | suspend | reopen   (body: {"note": "..."})
أكواد الأخطاء: deen_review_not_ready (503، شغّل migrate)، invalid_transition (409)، note_required (422)، content_missing (422)، self_approval (403)، source_not_found (404)

## نقط مهمة
- مصدر الحقيقة للحالة هو الداتا بيز، وبتتنسخ في manifest.json (كتابة ذرية) فتقديم المحتوى لسه من غير أي استعلام داتا بيز.
- كل انتقال بيتسجّل في deen_content_revisions (إضافة بس) وفي audit_logs بالأكشن deen.source.<action>.
- الكاش عند المتصفح بقى ساعة (DEEN_CACHE_TTL) بدل يوم، والـ ETag بيتغيّر مع أي تغيير حالة، فالإيقاف بيوصل خلال المدة دي.
- النص والفهرس لازم يكونوا معتمدين مع بعض عشان المصحف يتقدّم (الصفحات والبحث مبنيين من الاتنين).
- كتالوج الترجمات/التفاسير (quran/catalog) بقى بيعرض المتاح بس.
- ما فيش تعديل يدوي على نص المصحف عمدًا (ترخيص Tanzil يمنع التعديل)؛ سجل التعديلات يغطي الاستيراد والاعتماد والإيقاف.
- لم يتم php -l ولا اختبار (PHP مش متاح عندي)، فلو ظهر أي خطأ ابعتهولي.
