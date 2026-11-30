# قسم الدين — الباك اند (F1 + F2 + بند 1: قارئ المصحف)

## الملفات
- config/deen.php (جديد): مسار المحتوى، مصادر Tanzil، الترجمات والتفاسير وتراخيصها
- config/tenant_features.php: ميزة `deen` (العملاء المعزولين بيطلبوها زي باقي الميزات)
- routes/deen.php (جديد) + routes/api.php (سطر require واحد)
- database/migrations/2028_04_13_100000_seed_deen_permissions.php: صلاحيتي `deen.use` (كل الأدوار) و`deen.manage` (أدمن)
- app/Services/Deen/DeenStore.php, QuranImporter.php (جديد)
- app/Http/Controllers/Api/DeenQuranController.php (جديد)
- app/Console/Commands/DeenImportQuran.php (جديد)

## التشغيل (بالترتيب)
1. انسخ الملفات فوق uip-laravel-main
2. `php artisan migrate`  (بيضيف صلاحيتين بس، INSERT IGNORE)
3. `php artisan deen:import-quran`  (لازم السيرفر يوصل للنت مرة واحدة)
   - لو التحميل فشل: نزّل الملفات من tanzil.net بنفسك وشغّل
     `php artisan deen:import-quran --quran-file=quran-uthmani.txt --meta-file=quran-data.xml --no-tafsir`
     (من tanzil.net/download: Quran Text = Uthmani، Output = "Text (with aya numbers)" ← صيغة sura|aya|text؛ والفهرس من tanzil.net/res/text/metadata/quran-data.xml)
4. تأكد: `GET /api/v1/deen/meta` ← `ready: true`

## نقط مهمة
- مفيش أي استعلام داتا بيز في قراءة المحتوى: كله ملفات في storage/app/deen/quran بتتقدّم مباشرة مع ETag و Cache-Control (304 بدون قراءة).
  (uip.auth + uip.can بيشتغلوا زي باقي النظام.) الداتا بيز اتلمست مرة واحدة بس: migration الصلاحيات.
- الاستيراد بيتحقق: 114 سورة، 6236 آية، 604 صفحة، 30 جزء، وعدد آيات كل سورة = الفهرس، ولو أي شرط فشل بيرفض ومبيغيّرش الموجود (تبديل ذري).
- كل مصدر في manifest.json متسجّل بترخيصه وsha256 وحالته `pending_review`. دلوقتي `DEEN_REQUIRE_APPROVAL=false` فالمحتوى شغال؛ في F3 هنفعّل المراجعة الشرعية.
- ترخيص Tanzil يشترط: النص كما هو من غير تعديل + ظهور رابط tanzil.net (الفرونت هيعرض الإسناد من /deen/meta).
- التفسير الميسر والترجمة: ترخيصهم "لازم يتراجع" قبل الإنتاج. شيل `--tafsir`/استخدم `--no-tafsir` لو عايز النص بس.
- لم يتم php -l ولا اختبار (PHP والنت مش متاحين عندي)؛ وروابط التحميل الافتراضية في config/deen.php ما اتجرّبتش، فلو أي رابط فشل استخدم خيارات الملفات المحلية.

## الـ API (كلها GET تحت /api/v1/deen)
meta، quran/index، quran/surah/{1-114}، quran/page/{1-604}، quran/search?q=&limit=&offset=،
quran/catalog، quran/translation/{code}/{n}، quran/tafsir/{slug}/{n}، quran/bundle (للأوفلاين - F5)
