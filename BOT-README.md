# UIPE Bot — الجزء الثاني (قاعدة المعرفة)

انسخ الملفات فوق المشروع بنفس المسارات (فوق الجزء الأول). `KnowledgeRetriever.php` معدّل (بيفضّل أدلة بوابة المستخدم بنسبة بسيطة).

## الجديد
- `app/Services/Bot/BotKnowledgeImporter.php` — بيبني القاعدة من: (1) ملفات JSON يدوية عربي/إنجليزي، (2) أدلة البوابات `database/data/guides/*.php` (حوالي 450 موضوع تلقائيًا، أدلة admin/security/data-analysis محصورة على أدوارها).
- `database/seeders/BotKnowledgeSeeder.php`
- `app/Console/Commands/BotKnowledgeSync.php` (`bot:kb-sync`)
- `database/seeders/data/kb/*.json` — 94 موضوع يدوي (المنصة، الحساب، الطالب، الامتحانات، التخرج، الجامعة والكلية، هيئة التدريس، المشرف، الأدمن، الأمان، تحليل البيانات، تليجرام، حل المشاكل).

## التشغيل
```
php artisan migrate
php artisan db:seed --class=BotKnowledgeSeeder     # أو: php artisan bot:kb-sync
php artisan bot:telegram-setup --url=https://<api-domain>
```
- `bot:kb-sync --only-new` يضيف الجديد بس ويحافظ على تعديلات الأدمن. `--prune` يمسح مواضيع الأدلة المحذوفة. `--no-guides` من غير الأدلة.
- بيانات التواصل بتتاخد من `config('ai.founder')`؛ أعد التشغيل بعد تغيير `.env`.
- بعد أي تعديل في ملفات JSON شغّل `bot:kb-sync` (الكاش بيتمسح تلقائيًا).

## تنبيه
لم يتم تشغيل أي كود PHP (مفيش PHP في بيئتي). لو ظهر خطأ ابعتهولي.
