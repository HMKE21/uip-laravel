# قسم الدين — المرحلة 1 (باك اند) — مكتمل الكتابة، **غير مجرَّب** (PHP مش متاح وقت الكتابة)

## الخطوات على السيرفر
1. فكّ الـ zip فوق المشروع (نفس المسارات).
2. `php artisan config:clear && php artisan route:clear`
3. `php artisan deen:build-content`            ← يبني السبحة/المواقيت/المناسبات + قائمة القرّاء، ويسجّلهم في سجل المراجعة (مسودة)
4. `php artisan deen:import-adhkar`            ← (أو `--file=/path/adhkar.json` لو الرابط فشل)
5. `php artisan deen:audio verify`             ← أي قارئ يفشل: عدّل `folder` في config/deen_audio.php أو `enabled=false` ثم أعد خطوة 3
6. من لوحة الإدارة (F3): قدّم واعتمد المصادر الجديدة (audio-* / adhkar-* / tools-*) لو `DEEN_REQUIRE_APPROVAL=true`.
7. `php artisan test --filter=Deen` (اختبارات Unit جديدة: Adhkar, Home, Reminder).

## Endpoints الجديدة (كلها تحت /api/v1/deen، uip.auth + deen.use)
| Method | Path | الوصف |
|---|---|---|
| GET | /home[?date=YYYY-MM-DD] | الحالة العامة (modules) + آية اليوم + ذكر اليوم |
| GET | /audio/catalog | القرّاء المتاحين + السرعات + خيارات التكرار |
| GET | /audio/{reciter}/{s}/{a} | mp3 للآية (Range، من كاش السيرفر) |
| GET | /adhkar/catalog | مجموعات الأذكار المتاحة |
| GET | /adhkar/{code}/index · /category/{id} · /bundle | فهرس / فئة / كل شيء |
| GET | /tools/tasbih · /tools/prayer · /tools/occasions | معطيات السبحة والمواقيت والمناسبات |
| GET | /offline/manifest | بقت تشمل حزم: adhkar:{code} · tools · audio:{reciter} (+ القديمة) |
| GET | /reminders/catalog | schema=2، حقل smart، وعناصر schedule=prayer / hijri |

## ملاحظات تصميم
- **الموقع مبيتبعتش للسيرفر**: المواقيت والقبلة والهجري بتتحسب على الجهاز؛ السيرفر بيقدّم الزوايا والمناسبات بس.
- **التذكيرات الذكية** (`prayer_before`, `white_days`) مقفولة افتراضيًا: تظل «قريبًا» لحد `DEEN_REMINDERS_SMART=true`
  (فعّلها بعد نشر الفرونت اللي بيفهم `schedule`). نسخة فرونت قديمة مش هتتجدول غلط.
- **مجموعات المزامنة الجديدة** (غير حساسة): `audio`, `adhkar`, `prayer` (+ `tasbih` اتفعّلت). `prayer` مفيهاش موقع.
- حزم الصوت في الأوفلاين: `bytes=null` و`series.per_surah=true` — الفرونت يحمّل سورة سورة.
- `/offline/manifest` بقى مبيرجّعش 503 إلا لو مفيش أي مجال جاهز (قبل كده كان بيعتمد على المصحف بس).

## افتراضات لازم تتأكد منها
- مجلدات `deen_audio.reciters[*].folder` (من الذاكرة) — استخدم `deen:audio verify`.
- رابط/ترخيص rn0x/Adhkar-json غير مؤكد؛ المصدر بيدخل مسودة ومحتاج مراجعة شرعية.
- لا migration جديد (المراجعة بتستخدم جداول F3 الموجودة وعمود `domain` موجود فعلًا).
