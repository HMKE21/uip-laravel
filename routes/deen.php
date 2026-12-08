<?php

use App\Http\Controllers\Api\DeenAdhkarController;
use App\Http\Controllers\Api\DeenAdminController;
use App\Http\Controllers\Api\DeenAudioController;
use App\Http\Controllers\Api\DeenContentAdminController;
use App\Http\Controllers\Api\DeenActivityController;
use App\Http\Controllers\Api\DeenAdminUsersController;
use App\Http\Controllers\Api\DeenComplaintAdminController;
use App\Http\Controllers\Api\DeenComplaintController;
use App\Http\Controllers\Api\DeenMaintenanceController;
use App\Http\Controllers\Api\DeenHadithController;
use App\Http\Controllers\Api\DeenHalaqatAdminController;
use App\Http\Controllers\Api\DeenHalaqatController;
use App\Http\Controllers\Api\DeenHomeController;
use App\Http\Controllers\Api\DeenKnowledgeController;
use App\Http\Controllers\Api\DeenOfflineController;
use App\Http\Controllers\Api\DeenLearnController;
use App\Http\Controllers\Api\DeenLibraryController;
use App\Http\Controllers\Api\DeenPrivacyController;
use App\Http\Controllers\Api\DeenRecordedAdminController;
use App\Http\Controllers\Api\DeenSettingsController;
use App\Http\Controllers\Api\DeenRecordedController;
use App\Http\Controllers\Api\DeenRecordedSocialController;
use App\Http\Controllers\Api\DeenQuizController;
use App\Http\Controllers\Api\DeenSeasonsController;
use App\Http\Controllers\Api\DeenQuranController;
use App\Http\Controllers\Api\DeenRecitationController;
use App\Http\Controllers\Api\DeenReminderController;
use App\Http\Controllers\Api\DeenSyncController;
use App\Http\Controllers\Api\DeenToolsController;
use App\Http\Middleware\DeenPublicAccess;
use Illuminate\Support\Facades\Route;

/**
 * قسم الدين — F1. بيتحمّل من routes/api.php (فبيورث prefix /api). كله قراءة من ملفات ثابتة (صفر استعلام داتا بيز في المحتوى).
 * المسارات تحت v1/deen → مربوطة بميزة 'deen' في config/tenant_features.php.
 * المحتوى مفتوح للزوار (DeenPublicAccess)، واللي بيخص حساب الشخص (مزامنة، خصوصية، حلقات مباشرة، تقدّم، إدارة) محتاج تسجيل دخول.
 */
// السورة كملف واحد (Range): بدون توكن لأن عنصر <audio> ما بيبعتش هيدر — الحماية بتوقيع HMAC وانتهاء (DeenAudioController::stream).
Route::get('v1/deen/audio-stream/{reciter}/{s}', [DeenAudioController::class, 'stream'])
    ->where(['reciter' => '[a-z0-9][a-z0-9-]{1,38}', 's' => '[0-9]{1,3}'])->middleware('throttle:900,1');

// محتوى القسم المفتوح للزوار (DEEN_PUBLIC=true في config/deen.php): كله قراءة من ملفات ثابتة، من غير أي بيانات مستخدم.
// DeenPublicAccess بيرجّع شرط الحساب + صلاحية deen.use لو الأدمن قفل الوضع العام.
Route::prefix('v1/deen')->middleware([DeenPublicAccess::class])->group(function () {
    Route::get('/meta', [DeenQuranController::class, 'meta'])->middleware('throttle:120,1');

    Route::prefix('quran')->group(function () {
        Route::get('/index', [DeenQuranController::class, 'index'])->middleware('throttle:240,1');
        Route::get('/surah/{n}', [DeenQuranController::class, 'surah'])->whereNumber('n')->middleware('throttle:300,1');
        Route::get('/page/{p}', [DeenQuranController::class, 'page'])->whereNumber('p')->middleware('throttle:300,1');
        Route::get('/search', [DeenQuranController::class, 'search'])->middleware('throttle:60,1');
        Route::get('/catalog', [DeenQuranController::class, 'catalog'])->middleware('throttle:120,1');
        Route::get('/translation/{code}/{n}', [DeenQuranController::class, 'translation'])
            ->where(['code' => '[A-Za-z0-9._-]{2,40}', 'n' => '[0-9]{1,3}'])->middleware('throttle:300,1');
        Route::get('/tafsir/{slug}/{n}', [DeenQuranController::class, 'tafsir'])
            ->where(['slug' => '[A-Za-z0-9._-]{2,40}', 'n' => '[0-9]{1,3}'])->middleware('throttle:300,1');
        Route::get('/bundle', [DeenQuranController::class, 'bundle'])->middleware('throttle:20,1');
    });

    // بند 6 — الرئيسية: إيه المتاح في القسم + آية اليوم وذكر اليوم (من غير بيانات مستخدم).
    Route::get('/home', [DeenHomeController::class, 'show'])->middleware('throttle:120,1');

    // بند 2 — التلاوات الصوتية: كتالوج القرّاء + ملف الآية (من كاش السيرفر، بيدعم Range). الحد عالي عشان التكرار والتشغيل المتتابع.
    Route::prefix('audio')->group(function () {
        Route::get('/catalog', [DeenAudioController::class, 'catalog'])->middleware('throttle:60,1');
        Route::get('/{reciter}/{s}/timeline', [DeenAudioController::class, 'timeline'])
            ->where(['reciter' => '[a-z0-9][a-z0-9-]{1,38}', 's' => '[0-9]{1,3}'])->middleware('throttle:60,1');
        Route::get('/{reciter}/{s}/surah', [DeenAudioController::class, 'surah'])
            ->where(['reciter' => '[a-z0-9][a-z0-9-]{1,38}', 's' => '[0-9]{1,3}'])->middleware('throttle:120,1');
        Route::get('/{reciter}/{s}/{a}', [DeenAudioController::class, 'ayah'])
            ->where(['reciter' => '[a-z0-9][a-z0-9-]{1,38}', 's' => '[0-9]{1,3}', 'a' => '[0-9]{1,3}'])->middleware('throttle:600,1');
    });

    // بند 13 — مساعد التسميع والحفظ: موديلات التعرف على التلاوة (بتشتغل على الجهاز). السيرفر بيقدّم الموديل بس: مفيش أي endpoint بيستقبل صوت أو نتايج.
    // المسارات الثابتة (catalog) قبل /{code}. الملف بيدعم Range عشان التحميل يتكمّل لو اتقطع، وبنفس بوابة المراجعة (الموقوف/غير المعتمد = 404).
    Route::prefix('recitation')->group(function () {
        Route::get('/catalog', [DeenRecitationController::class, 'catalog'])->middleware('throttle:60,1');
        Route::get('/{code}', [DeenRecitationController::class, 'card'])
            ->where('code', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:60,1');
        Route::get('/{code}/files/{name}', [DeenRecitationController::class, 'file'])
            ->where(['code' => '[a-z0-9][a-z0-9-]{1,38}', 'name' => '[A-Za-z0-9][A-Za-z0-9._-]{0,79}'])->middleware('throttle:120,1');
    });

    // بند 3 — الأذكار والأدعية.
    Route::prefix('adhkar')->group(function () {
        Route::get('/catalog', [DeenAdhkarController::class, 'catalog'])->middleware('throttle:60,1');
        Route::get('/{code}/index', [DeenAdhkarController::class, 'index'])->where('code', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:120,1');
        Route::get('/{code}/category/{id}', [DeenAdhkarController::class, 'category'])
            ->where(['code' => '[a-z0-9][a-z0-9-]{1,38}', 'id' => '[a-z0-9][a-z0-9-]{0,39}'])->middleware('throttle:240,1');
        Route::get('/{code}/bundle', [DeenAdhkarController::class, 'bundle'])->where('code', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:20,1');
    });

    // بند 8 — مكتبة الحديث (كتب بمصدرها ودرجة كل حديث وتخريجه). ثابتة: صفر استعلام داتا بيز.
    Route::prefix('hadith')->group(function () {
        Route::get('/catalog', [DeenHadithController::class, 'catalog'])->middleware('throttle:60,1');
        Route::get('/search', [DeenHadithController::class, 'search'])->middleware('throttle:40,1');
        Route::get('/{code}/index', [DeenHadithController::class, 'index'])->where('code', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:120,1');
        Route::get('/{code}/book/{i}', [DeenHadithController::class, 'book'])
            ->where(['code' => '[a-z0-9][a-z0-9-]{1,38}', 'i' => '[0-9]{1,4}'])->middleware('throttle:300,1');
        Route::get('/{code}/n/{n}', [DeenHadithController::class, 'number'])
            ->where(['code' => '[a-z0-9][a-z0-9-]{1,38}', 'n' => '[0-9A-Za-z.]{1,12}'])->middleware('throttle:300,1');
    });

    // بند 9 — المعرفة الإسلامية (فقه، سيرة، قصص الأنبياء، تاريخ) كنظام محتوى واحد؛ كل قسم له مراجعته.
    Route::prefix('knowledge')->group(function () {
        Route::get('/catalog', [DeenKnowledgeController::class, 'catalog'])->middleware('throttle:60,1');
        Route::get('/search', [DeenKnowledgeController::class, 'search'])->middleware('throttle:40,1');
        Route::get('/{section}/index', [DeenKnowledgeController::class, 'index'])->where('section', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:120,1');
        Route::get('/{section}/bundle', [DeenKnowledgeController::class, 'bundle'])->where('section', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:20,1');
        Route::get('/{section}/entry/{id}', [DeenKnowledgeController::class, 'entry'])
            ->where(['section' => '[a-z0-9][a-z0-9-]{1,38}', 'id' => '[a-z0-9][a-z0-9-]{1,59}'])->middleware('throttle:300,1');
    });

    // بند 10 و11 — أدلة المحتوى: المواسم (الزكاة، الصيام، رمضان، الحج والعمرة) ودروس التعلم (التجويد). نفس الـ endpoints والبحث لكل دليل؛ كل دليل مصدر مراجعة مستقل.
    foreach (['seasons' => DeenSeasonsController::class, 'learn' => DeenLearnController::class] as $guidePrefix => $guideController) {
        Route::prefix($guidePrefix)->group(function () use ($guideController) {
            $code = '[a-z0-9][a-z0-9-]{1,38}';
            Route::get('/catalog', [$guideController, 'catalog'])->middleware('throttle:60,1');
            Route::get('/search', [$guideController, 'search'])->middleware('throttle:40,1');
            Route::get('/{code}/index', [$guideController, 'index'])->where('code', $code)->middleware('throttle:120,1');
            Route::get('/{code}/data', [$guideController, 'data'])->where('code', $code)->middleware('throttle:120,1');
            Route::get('/{code}/bundle', [$guideController, 'bundle'])->where('code', $code)->middleware('throttle:20,1');
            Route::get('/{code}/section/{id}', [$guideController, 'section'])
                ->where(['code' => $code, 'id' => '[a-z0-9][a-z0-9-]{1,59}'])->middleware('throttle:300,1');
        });
    }

    // بند 11 — الاختبارات والسؤال اليومي (التصحيح على الجهاز، مفيش نتائج بتتخزّن على السيرفر).
    Route::prefix('quiz')->group(function () {
        Route::get('/catalog', [DeenQuizController::class, 'catalog'])->middleware('throttle:60,1');
        Route::get('/daily', [DeenQuizController::class, 'daily'])->middleware('throttle:60,1');
        Route::get('/{set}', [DeenQuizController::class, 'set'])->where('set', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:120,1');
    });

    // بند 12 — المكتبة الإسلامية: كتب (نص أو روابط) + صوتيات (روابط مباشرة) + إذاعات (بث مباشر). كل رف مصدر مراجعة مستقل. /search قبل /{shelf}/catalog.
    Route::prefix('library')->group(function () {
        $id = '[a-z0-9][a-z0-9-]{1,38}';
        Route::get('/catalog', [DeenLibraryController::class, 'catalog'])->middleware('throttle:60,1');
        Route::get('/search', [DeenLibraryController::class, 'search'])->middleware('throttle:40,1');
        Route::get('/{shelf}/catalog', [DeenLibraryController::class, 'shelfCatalog'])->where('shelf', 'books|audio|radio')->middleware('throttle:60,1');
        Route::get('/books/{id}/index', [DeenLibraryController::class, 'bookIndex'])->where('id', $id)->middleware('throttle:120,1');
        Route::get('/books/{id}/bundle', [DeenLibraryController::class, 'bookBundle'])->where('id', $id)->middleware('throttle:20,1');
        Route::get('/books/{id}/chapter/{cid}', [DeenLibraryController::class, 'bookChapter'])
            ->where(['id' => $id, 'cid' => '[a-z0-9][a-z0-9-]{1,59}'])->middleware('throttle:300,1');
        Route::get('/audio/{id}', [DeenLibraryController::class, 'series'])->where('id', $id)->middleware('throttle:120,1');
    });

    // بند 4 و5 و7 — الأدوات: السبحة، معطيات حساب المواقيت والقبلة والهجري، المناسبات (الحساب نفسه على الجهاز).
    Route::prefix('tools')->group(function () {
        Route::get('/tasbih', [DeenToolsController::class, 'tasbih'])->middleware('throttle:60,1');
        Route::get('/prayer', [DeenToolsController::class, 'prayer'])->middleware('throttle:60,1');
        Route::get('/occasions', [DeenToolsController::class, 'occasions'])->middleware('throttle:60,1');
        Route::get('/worship', [DeenToolsController::class, 'worship'])->middleware('throttle:60,1');   // بند 7: كتالوج العبادات (من غير بيانات مستخدم)
    });

    // F4 — التذكيرات والإشعارات المحلية: كتالوج ثابت فقط (جدولة المستخدم على جهازه بس، مفيش تخزين على السيرفر).
    Route::get('/reminders/catalog', [DeenReminderController::class, 'catalog'])->middleware('throttle:60,1');

    // F5 — الأوفلاين: قائمة الحزم القابلة للتحميل (من ملفات المحتوى، من غير بيانات مستخدم).
    Route::get('/offline/manifest', [DeenOfflineController::class, 'manifest'])->middleware('throttle:30,1');

    // الحلقات المسجّلة — المشاهدة مفتوحة للزوار (من غير تقدّم محفوظ). المسارات الثابتة قبل /{id}.
    Route::prefix('recorded')->group(function () {
        Route::get('/meta', [DeenRecordedController::class, 'meta'])->middleware('throttle:60,1');
        Route::get('/', [DeenRecordedController::class, 'index'])->middleware('throttle:120,1');
        Route::get('/{id}', [DeenRecordedController::class, 'show'])->whereNumber('id')->middleware('throttle:120,1');
        // إعجابات وتعليقات الدرس (قراءة مفتوحة للزوار؛ الكتابة في المجموعة المسجّلة تحت)
        Route::get('/lessons/{lessonId}/social', [DeenRecordedSocialController::class, 'show'])->whereNumber('lessonId')->middleware('throttle:120,1');
    });

    // الشكاوى والبلاغات — مفتوحة للزوار من غير حساب (مجهولة أو بهوية اختيارية). الحماية: throttle هنا + بصمة/حد يومي + honeypot في السيرفس والكنترولر.
    // المسارات الثابتة (meta / track) قبل أي مسار بمتغيّر.
    Route::prefix('complaints')->group(function () {
        Route::get('/meta', [DeenComplaintController::class, 'meta'])->middleware('throttle:60,1');
        Route::post('/', [DeenComplaintController::class, 'store'])->middleware('throttle:8,1');
        Route::get('/track/{code}', [DeenComplaintController::class, 'track'])->where('code', 'DC-[A-Za-z0-9]{8}')->middleware('throttle:60,1');
        Route::post('/track/{code}/reply', [DeenComplaintController::class, 'reply'])->where('code', 'DC-[A-Za-z0-9]{8}')->middleware('throttle:10,1');
    });
});

// اللي بيخص حساب الشخص: المزامنة، الخصوصية، الحلقات المباشرة، تقدّم المشاهدة، المراجعة والإدارة. لازم تسجيل دخول + deen.use.
Route::prefix('v1/deen')->middleware(['uip.auth', 'uip.can:deen.use'])->group(function () {
    // F5 — المزامنة بين الأجهزة (اختيارية، لصاحب الحساب فقط). السيرفر مبيخزّنش حاجة قبل ما المستخدم يفعّلها.
    Route::prefix('sync')->group(function () {
        Route::get('/status', [DeenSyncController::class, 'status'])->middleware('throttle:60,1');
        Route::post('/settings', [DeenSyncController::class, 'settings'])->middleware('throttle:20,1');
        Route::get('/changes', [DeenSyncController::class, 'changes'])->middleware('throttle:120,1');
        Route::post('/push', [DeenSyncController::class, 'push'])->middleware('throttle:120,1');
        Route::delete('/', [DeenSyncController::class, 'wipe'])->middleware('throttle:10,1');
    });

    // F6 — الخصوصية: ملخص اللي متخزّن، تصدير بيانات المستخدم، وحذف (سجل العبادات بس / كل حاجة). لصاحب الحساب فقط.
    Route::prefix('privacy')->group(function () {
        Route::get('/overview', [DeenPrivacyController::class, 'overview'])->middleware('throttle:60,1');
        Route::get('/export', [DeenPrivacyController::class, 'export'])->middleware('throttle:6,1');
        Route::post('/erase', [DeenPrivacyController::class, 'erase'])->middleware('throttle:10,1');
    });

    // بند 14 — الحلقات التعليمية المباشرة (كل جلسة اجتماع حقيقي في نظام الاجتماعات). المسارات الثابتة قبل /{id}.
    Route::prefix('halaqat')->group(function () {
        Route::get('/meta', [DeenHalaqatController::class, 'meta'])->middleware('throttle:60,1');
        Route::get('/teacher', [DeenHalaqatController::class, 'teacherMe'])->middleware('throttle:60,1');
        Route::post('/teacher', [DeenHalaqatController::class, 'applyTeacher'])->middleware('throttle:10,1');
        Route::get('/mine', [DeenHalaqatController::class, 'mine'])->middleware('throttle:60,1');
        Route::get('/teaching', [DeenHalaqatController::class, 'teaching'])->middleware('throttle:60,1');
        Route::post('/reports', [DeenHalaqatController::class, 'report'])->middleware('throttle:10,1');
        Route::get('/', [DeenHalaqatController::class, 'index'])->middleware('throttle:120,1');
        Route::post('/', [DeenHalaqatController::class, 'store'])->middleware('throttle:20,1');

        Route::get('/{id}', [DeenHalaqatController::class, 'show'])->whereNumber('id')->middleware('throttle:120,1');
        Route::patch('/{id}', [DeenHalaqatController::class, 'update'])->whereNumber('id')->middleware('throttle:30,1');
        Route::delete('/{id}', [DeenHalaqatController::class, 'archive'])->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/{id}/submit', [DeenHalaqatController::class, 'submit'])->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/{id}/pause', [DeenHalaqatController::class, 'pause'])->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/{id}/resume', [DeenHalaqatController::class, 'resume'])->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/{id}/enroll', [DeenHalaqatController::class, 'enroll'])->whereNumber('id')->middleware('throttle:30,1');
        Route::post('/{id}/leave', [DeenHalaqatController::class, 'leave'])->whereNumber('id')->middleware('throttle:30,1');
        Route::get('/{id}/members', [DeenHalaqatController::class, 'members'])->whereNumber('id')->middleware('throttle:60,1');
        Route::delete('/{id}/members/{userId}', [DeenHalaqatController::class, 'removeMember'])->whereNumber(['id', 'userId'])->middleware('throttle:30,1');
        Route::get('/{id}/sessions', [DeenHalaqatController::class, 'sessions'])->whereNumber('id')->middleware('throttle:120,1');
        Route::post('/{id}/sessions', [DeenHalaqatController::class, 'createSessions'])->whereNumber('id')->middleware('throttle:20,1');
        Route::delete('/{id}/sessions/{sessionId}', [DeenHalaqatController::class, 'cancelSession'])->whereNumber(['id', 'sessionId'])->middleware('throttle:30,1');
        Route::get('/{id}/sessions/{sessionId}/join', [DeenHalaqatController::class, 'joinSession'])->whereNumber(['id', 'sessionId'])->middleware('throttle:60,1');
    });

    // F3 — لوحة الإدارة والمراجعة الشرعية. القراءة: deen.manage أو deen.review. التقديم/إعادة الفتح: deen.manage. الاعتماد/الرفض/الإيقاف: deen.review.
    Route::prefix('admin')->middleware('uip.can:deen.manage,deen.review')->group(function () {
        $key = '[a-z0-9._-]{3,80}';
        Route::get('/dashboard', [DeenAdminController::class, 'dashboard'])->middleware('throttle:60,1');   // بند 1: أرقام مجمّعة فقط
        Route::get('/overview', [DeenAdminController::class, 'overview'])->middleware('throttle:60,1');
        Route::get('/sources', [DeenAdminController::class, 'sources'])->middleware('throttle:60,1');
        Route::get('/sources/{key}', [DeenAdminController::class, 'show'])->where('key', $key)->middleware('throttle:60,1');
        Route::get('/sources/{key}/preview', [DeenAdminController::class, 'preview'])->where('key', $key)->middleware('throttle:60,1');
        Route::get('/revisions', [DeenAdminController::class, 'revisions'])->middleware('throttle:60,1');

        // بند 3 — التحكم في الأقسام والإعدادات (مخزّنة في DB فوق .env). القراءة: manage أو review. general: deen.manage. review: deen.review.
        Route::get('/settings', [DeenSettingsController::class, 'show'])->middleware('throttle:60,1');
        Route::put('/settings/general', [DeenSettingsController::class, 'updateGeneral'])->middleware(['uip.can:deen.manage', 'throttle:20,1']);
        Route::put('/settings/review', [DeenSettingsController::class, 'updateReview'])->middleware(['uip.can:deen.review', 'throttle:20,1']);

        // بند 4 — إدارة المحتوى: نسخ المصدر والمقارنة، إعادة الاستيراد (مهمة في الخلفية)، تقرير المصادر، وموديلات التسميع.
        // المعاينة (sources/{key}/preview) موجودة فوق من F3. القراءة: manage أو review. التنفيذ: deen.manage.
        Route::get('/sources/{key}/versions', [DeenContentAdminController::class, 'versions'])->where('key', $key)->middleware('throttle:60,1');
        Route::get('/sources/{key}/compare', [DeenContentAdminController::class, 'compare'])->where('key', $key)->middleware('throttle:30,1');
        Route::get('/sources/{key}/reimport-plan', [DeenContentAdminController::class, 'reimportPlan'])->where('key', $key)->middleware('throttle:60,1');
        Route::post('/sources/{key}/snapshot', [DeenContentAdminController::class, 'snapshot'])->where('key', $key)->middleware(['uip.can:deen.manage', 'throttle:20,1']);
        Route::post('/sources/{key}/reimport', [DeenContentAdminController::class, 'reimport'])->where('key', $key)->middleware(['uip.can:deen.manage', 'throttle:6,1']);
        Route::get('/content/tasks', [DeenContentAdminController::class, 'tasks'])->middleware('throttle:120,1');
        Route::get('/content/tasks/{id}', [DeenContentAdminController::class, 'task'])->whereNumber('id')->middleware('throttle:240,1');
        Route::get('/content/report', [DeenContentAdminController::class, 'report'])->middleware('throttle:10,1');
        Route::get('/recitation-models', [DeenContentAdminController::class, 'models'])->middleware('throttle:60,1');
        Route::get('/recitation-models/{code}', [DeenContentAdminController::class, 'model'])->where('code', '[a-z0-9][a-z0-9-]{1,38}')->middleware('throttle:60,1');
        Route::post('/recitation-models/{code}/verify', [DeenContentAdminController::class, 'verifyModel'])->where('code', '[a-z0-9][a-z0-9-]{1,38}')->middleware(['uip.can:deen.manage', 'throttle:6,1']);

        // بند 6 — سجل نشاط الأدمن (قراءة بس): إجراءات الأدمن من audit_logs. القراءة: manage أو review.
        Route::get('/activity', [DeenActivityController::class, 'index'])->middleware('throttle:60,1');

        // بند 6 (إضافة) — تفاصيل المستخدمين وراء أرقام الداش بورد (IP / جلسات / مزامنة). deen.manage فقط، وفتح مستخدم بيتسجّل في سجل النشاط.
        Route::get('/users', [DeenAdminUsersController::class, 'index'])->middleware(['uip.can:deen.manage', 'throttle:60,1']);
        Route::get('/users/{id}', [DeenAdminUsersController::class, 'show'])->whereNumber('id')->middleware(['uip.can:deen.manage', 'throttle:60,1']);

        // بند 5 — المراقبة والصيانة. القراءة: manage أو review. مسح الكاش وتنظيف الصوت: deen.manage.
        Route::get('/maintenance', [DeenMaintenanceController::class, 'status'])->middleware('throttle:30,1');
        Route::get('/maintenance/alerts', [DeenMaintenanceController::class, 'alerts'])->middleware('throttle:60,1');
        Route::post('/maintenance/clear-cache', [DeenMaintenanceController::class, 'clearCache'])->middleware(['uip.can:deen.manage', 'throttle:10,1']);
        Route::post('/maintenance/prune-audio', [DeenMaintenanceController::class, 'pruneAudio'])->middleware(['uip.can:deen.manage', 'throttle:4,1']);

        Route::post('/sources/{key}/submit', [DeenAdminController::class, 'submit'])->where('key', $key)->middleware(['uip.can:deen.manage', 'throttle:30,1']);
        Route::post('/sources/{key}/reopen', [DeenAdminController::class, 'reopen'])->where('key', $key)->middleware(['uip.can:deen.manage', 'throttle:30,1']);
        Route::post('/sources/{key}/approve', [DeenAdminController::class, 'approve'])->where('key', $key)->middleware(['uip.can:deen.review', 'throttle:30,1']);
        Route::post('/sources/{key}/reject', [DeenAdminController::class, 'reject'])->where('key', $key)->middleware(['uip.can:deen.review', 'throttle:30,1']);
        Route::post('/sources/{key}/suspend', [DeenAdminController::class, 'suspend'])->where('key', $key)->middleware(['uip.can:deen.review', 'throttle:30,1']);

        // الشكاوى والبلاغات — صندوق الوارد، التفاصيل، تغيير الحالة/الأولوية/التعيين، الرد، والمرفقات. القراءة والإجراءات: deen.manage أو deen.review.
        Route::prefix('complaints')->group(function () {
            Route::get('/meta', [DeenComplaintAdminController::class, 'meta'])->middleware('throttle:60,1');
            Route::get('/stats', [DeenComplaintAdminController::class, 'stats'])->middleware('throttle:120,1');
            Route::get('/', [DeenComplaintAdminController::class, 'index'])->middleware('throttle:240,1');
            Route::get('/{id}', [DeenComplaintAdminController::class, 'show'])->whereNumber('id')->middleware('throttle:240,1');
            Route::patch('/{id}', [DeenComplaintAdminController::class, 'update'])->whereNumber('id')->middleware('throttle:60,1');
            Route::post('/{id}/replies', [DeenComplaintAdminController::class, 'reply'])->whereNumber('id')->middleware('throttle:60,1');
            Route::get('/{id}/attachments/{aid}', [DeenComplaintAdminController::class, 'attachment'])->whereNumber(['id', 'aid'])->middleware('throttle:240,1');
        });
    });

    // بند 14 — إدارة ومراجعة الحلقات. القراءة: deen.manage أو deen.review. الاعتماد/الرفض/الإيقاف: deen.review. إعادة الفتح: deen.manage.
    Route::prefix('halaqat-admin')->middleware('uip.can:deen.manage,deen.review')->group(function () {
        Route::get('/overview', [DeenHalaqatAdminController::class, 'overview'])->middleware('throttle:60,1');
        Route::get('/teachers', [DeenHalaqatAdminController::class, 'teachers'])->middleware('throttle:60,1');
        Route::get('/teachers/{id}', [DeenHalaqatAdminController::class, 'teacher'])->whereNumber('id')->middleware('throttle:60,1');
        Route::get('/list', [DeenHalaqatAdminController::class, 'halaqat'])->middleware('throttle:60,1');
        Route::get('/list/{id}', [DeenHalaqatAdminController::class, 'halaqa'])->whereNumber('id')->middleware('throttle:60,1');
        Route::get('/revisions', [DeenHalaqatAdminController::class, 'revisions'])->middleware('throttle:60,1');
        Route::get('/reports', [DeenHalaqatAdminController::class, 'reports'])->middleware('throttle:60,1');
        Route::post('/reports/{id}/close', [DeenHalaqatAdminController::class, 'closeReport'])->whereNumber('id')->middleware(['uip.can:deen.review', 'throttle:30,1']);

        Route::post('/teachers/{id}/{action}', [DeenHalaqatAdminController::class, 'teacherAction'])
            ->whereNumber('id')->where('action', 'approve|reject|suspend')->middleware(['uip.can:deen.review', 'throttle:30,1']);
        Route::post('/teachers/{id}/{action}', [DeenHalaqatAdminController::class, 'teacherAction'])
            ->whereNumber('id')->where('action', 'reopen')->middleware(['uip.can:deen.manage', 'throttle:30,1']);
        Route::post('/list/{id}/{action}', [DeenHalaqatAdminController::class, 'halaqaAction'])
            ->whereNumber('id')->where('action', 'approve|reject|suspend')->middleware(['uip.can:deen.review', 'throttle:30,1']);
        Route::post('/list/{id}/{action}', [DeenHalaqatAdminController::class, 'halaqaAction'])
            ->whereNumber('id')->where('action', 'reopen')->middleware(['uip.can:deen.manage', 'throttle:30,1']);
    });

    // الحلقات المسجّلة — اللي بيخص حساب الشخص بس (كمّل من حيث وقفت + حفظ التقدّم). المشاهدة نفسها في المجموعة المفتوحة فوق.
    Route::prefix('recorded')->group(function () {
        Route::get('/continue', [DeenRecordedController::class, 'continueWatching'])->middleware('throttle:60,1');
        Route::post('/lessons/{lessonId}/progress', [DeenRecordedController::class, 'progress'])->whereNumber('lessonId')->middleware('throttle:240,1');
        // التفاعل: إعجاب بالدرس، تعليق / رد، حذف تعليقي، إعجاب بتعليق
        Route::post('/lessons/{lessonId}/like', [DeenRecordedSocialController::class, 'like'])->whereNumber('lessonId')->middleware('throttle:60,1');
        Route::post('/lessons/{lessonId}/comments', [DeenRecordedSocialController::class, 'comment'])->whereNumber('lessonId')->middleware('throttle:20,1');
        Route::delete('/comments/{commentId}', [DeenRecordedSocialController::class, 'deleteComment'])->whereNumber('commentId')->middleware('throttle:30,1');
        Route::post('/comments/{commentId}/like', [DeenRecordedSocialController::class, 'likeComment'])->whereNumber('commentId')->middleware('throttle:60,1');
    });

    // إدارة الحلقات المسجّلة. القراءة: deen.manage أو deen.review. أي تعديل: deen.manage. المسارات الثابتة قبل /{id}.
    Route::prefix('recorded-admin')->middleware('uip.can:deen.manage,deen.review')->group(function () {
        $w = fn (int $n) => ['uip.can:deen.manage', 'throttle:' . $n . ',1'];
        Route::get('/overview', [DeenRecordedAdminController::class, 'overview'])->middleware('throttle:60,1');
        Route::get('/series', [DeenRecordedAdminController::class, 'index'])->middleware('throttle:60,1');
        Route::post('/series', [DeenRecordedAdminController::class, 'store'])->middleware($w(30));
        Route::post('/series/import-playlist', [DeenRecordedAdminController::class, 'importNewSeries'])->middleware($w(6));
        Route::post('/preview', [DeenRecordedAdminController::class, 'preview'])->middleware($w(20));
        Route::post('/quick-lesson', [DeenRecordedAdminController::class, 'quickAdd'])->middleware($w(20));   // حلقة واحدة من غير سلسلة جاهزة

        Route::get('/series/{id}', [DeenRecordedAdminController::class, 'show'])->whereNumber('id')->middleware('throttle:60,1');
        Route::patch('/series/{id}', [DeenRecordedAdminController::class, 'update'])->whereNumber('id')->middleware($w(60));
        Route::post('/series/{id}/lessons', [DeenRecordedAdminController::class, 'addLessons'])->whereNumber('id')->middleware($w(20));
        Route::put('/series/{id}/lessons/order', [DeenRecordedAdminController::class, 'reorder'])->whereNumber('id')->middleware($w(60));
        Route::post('/series/{id}/import-playlist', [DeenRecordedAdminController::class, 'importIntoSeries'])->whereNumber('id')->middleware($w(6));
        Route::patch('/series/{id}/lessons/{lessonId}', [DeenRecordedAdminController::class, 'updateLesson'])->whereNumber(['id', 'lessonId'])->middleware($w(120));
        Route::delete('/series/{id}/lessons/{lessonId}', [DeenRecordedAdminController::class, 'removeLesson'])->whereNumber(['id', 'lessonId'])->middleware($w(60));
        Route::post('/series/{id}/{action}', [DeenRecordedAdminController::class, 'action'])
            ->whereNumber('id')->where('action', 'publish|unpublish|archive|restore')->middleware($w(30));

        // التفاعلات (إعجابات وتعليقات المستخدمين): المتابعة والإشراف لمن عنده deen.manage أو deen.review (من الـ group)
        Route::get('/interactions/overview', [DeenRecordedSocialController::class, 'overview'])->middleware('throttle:60,1');
        Route::get('/interactions/comments', [DeenRecordedSocialController::class, 'comments'])->middleware('throttle:60,1');
        Route::get('/interactions/likes', [DeenRecordedSocialController::class, 'likes'])->middleware('throttle:60,1');
        Route::post('/interactions/comments/{commentId}/{action}', [DeenRecordedSocialController::class, 'moderate'])
            ->whereNumber('commentId')->where('action', 'hide|delete|restore')->middleware('throttle:60,1');
    });
});
