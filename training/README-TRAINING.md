# تدريب مساعد UIPE الصغير (QLoRA)

## 1) تصدير قاعدة المعرفة (على السيرفر)
```bash
php artisan bot:kb-sync
php artisan bot:training-export          # → storage/app/bot-training/kb.jsonl
```
نزّل `kb.jsonl` جنب `build_dataset.py`.

## 2) بناء الـ dataset (على جهازك)
```bash
python build_dataset.py --kb kb.jsonl --out data --email "<إيميل التواصل>" --phone "<رقم التواصل>"
```
بيطلّع `data/train.jsonl` و`data/val.jsonl` و`data/stats.json`.
(بديل من غير export: `--kb-dir database/seeders/data/kb` — المواضيع المكتوبة يدويًا بس، من غير أدلة البوابات.)

## 3) التدريب
افتح `train_uipe_qlora.ipynb` في Google Colab (T4 GPU)، ارفع الملفين، وشغّل الخلايا بالترتيب. الناتج `uipe-assistant-q8_0.gguf`.

## 4) التشغيل على السيرفر
```bash
llama-server -m uipe-assistant-q8_0.gguf -c 4096 --host 127.0.0.1 --port 9932 -t <cores>
```

## ملاحظات مهمة
- التدريب بيعلّم الموديل يجاوب **من المقتطفات اللي بتتبعتله** (نفس شكل `KNOWLEDGE BASE EXCERPTS` في BotBrainService) مش يحفظ المعلومات. فتعديل أي موضوع في القاعدة بيظهر فورًا من غير إعادة تدريب؛ أعد التدريب بس لما تضيف أنواع أسئلة/سلوك جديد.
- وقت التشغيل لازم تبعت نفس الـ system prompt المختصر الموجود في `build_dataset.py` (`SYSTEM`) — مش البرومبت الطويل.
- لو غيّرت `--context-chars` وقت البناء، لازم نفس القيمة تبقى `bot.context_chars` وقت التشغيل.
- قيّم النتيجة بقراءة ردود حقيقية على أسئلة من `val.jsonl` (مواضيع محجوزة ماتدرّبش عليها) قبل ما تعتمده.
