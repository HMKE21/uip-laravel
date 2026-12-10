# UIPE Whisper — تفريغ الصوت لنص بخدمة بتاعتنا

بدل ما نعتمد على OpenAI/Groq، بنشغّل **faster-whisper** (مفتوح المصدر) على سيرفرنا. الخدمة بتتكلم بنفس واجهة OpenAI،
فالباك إند (`SubtitleService`) **مش محتاج أي تعديل كود** — بس متغيّرات بيئة.
الخدمة دي بتخدم: استخراج النص، الترجمة التلقائية في مشغّل الفيديو (CC)، ومشغّل الصوت.

## 1) اختار الموديل (حسب الرام المتاح)

| الموديل | RAM تقريبًا (int8) | الجودة بالعربي | السرعة على CPU |
|---|---|---|---|
| `base` | ~0.5 GB | ضعيفة | سريع جدًا |
| `small` (الافتراضي) | ~1 GB | مقبولة لكلام واضح | سريع |
| `medium` | ~2.5 GB | كويسة | متوسط |
| `large-v3-turbo` | ~3 GB | الأفضل نسبةً للسرعة | متوسط |
| `large-v3` | ~5 GB | الأدق | بطيء |

نصيحتي: ابدأ بـ `small` وجرّب. لو العربي (التلاوة/المحاضرات) غلطه كتير، ارفع لـ `medium` أو `large-v3-turbo`.
الأرقام تقريبية؛ ما قدرتش أقيسها على سيرفرك.

## 2) التشغيل — اختار طريقة واحدة

### الأسهل على Ubuntu / EC2: سكربت واحد
```bash
cd whisper && sudo bash install-ubuntu.sh
```
بيختار الموديل حسب الرام، وبيعمل swap لو الرام صغيرة، وبيركّب الخدمة، وبينزّل الموديل، وفي الآخر بيطبعلك سطور `.env` جاهزة. (لتحديد موديل: `sudo WHISPER_MODEL=medium bash install-ubuntu.sh`)

الطرق اللي تحت بديلة لو عايز تعمل الخطوات يدويًا.

### أ) على نفس السيرفر (VPS) بـ systemd
```bash
sudo mkdir -p /opt/uipe-whisper && sudo cp server.py requirements.txt /opt/uipe-whisper/
cd /opt/uipe-whisper && sudo python3 -m venv venv && sudo venv/bin/pip install -r requirements.txt
sudo cp uipe-whisper.service /etc/systemd/system/      # غيّر WHISPER_API_KEY جواه الأول
sudo systemctl daemon-reload && sudo systemctl enable --now uipe-whisper
curl -s http://127.0.0.1:9100/health
curl -s -X POST -H "Authorization: Bearer <المفتاح>" http://127.0.0.1:9100/warmup    # ينزّل الموديل مرة واحدة (محتاج إنترنت للسيرفر)
```
الخدمة بتسمع على `127.0.0.1` بس (مش مفتوحة للإنترنت).

### ب) على Railway (Docker)
1. اعمل Service جديدة من فولدر `whisper/` (فيه `Dockerfile`).
2. أضف **Volume** مربوط على المسار `/models`.
3. Variables: `WHISPER_MODEL=small`، `WHISPER_API_KEY=<مفتاح طويل عشوائي>`.
4. بعد النشر نادِ `POST /warmup` مرة واحدة.
5. لو الباك إند على Railway كمان، استخدم العنوان الداخلي (`http://<service>.railway.internal:9100`) بدل العنوان العام.

## 3) ربطها بـ Laravel (`.env` على السيرفر)
```
AI_TRANSCRIBE_BASE_URL=http://127.0.0.1:9100/v1
AI_TRANSCRIBE_API_KEY=<نفس WHISPER_API_KEY>
AI_TRANSCRIBE_MODEL=small
AI_TRANSCRIBE_TIMEOUT=230
AI_TRANSCRIBE_CHUNK_SECONDS=90
```
ثم:
```bash
php artisan config:clear
sudo systemctl reload php-fpm
```
(أو من لوحة الأدمن: الإعدادات ← الذكاء الاصطناعي ← تحويل الكلام لنص، بنفس القيم.)

**ملاحظات مهمة**
- `AI_TRANSCRIBE_CHUNK_SECONDS` صغّرها (90) على الـ CPU: كل قطعة بتتفرّغ في طلب منفصل، فمفيش طلب يتخطى المهلة.
- مهلة الويب سيرفر (nginx/apache/proxy) لازم تكون **240 ثانية أو أكتر** للمسار `/api/v1/subtitles/auto`، لأن الـ controller بيسمح بـ 240 ثانية للطلب.
- الخدمة بتفرّغ **طلب واحد في المرة** (`WHISPER_MAX_PARALLEL=1`)؛ لو كذا مستخدم طلبوا في نفس الوقت بيستنوا دورهم. ارفع الرقم بس لو عندك أنوية كتير.
- الترجمة لـ **الإنجليزي** بتتم جوه Whisper نفسه (أسرع). الترجمة لباقي اللغات بتحتاج مزوّد AI للنصوص (نفس مزوّد الشات عندك، أو المترجم الآلي) — ده منفصل عن التفريغ.
- `vad_filter` شغّال افتراضيًا: بيتجاهل الصمت والموسيقى وبيقلّل "الهلوسة" (جمل مش موجودة بتظهر في الصمت).

## 4) اختبار سريع
من صفحة المكتبة افتح أي ملف صوت واضغط **استخراج النص**. لو فشل، الرسالة الجديدة هتقولك السبب (مفيش مزوّد / مشكلة اتصال / الخدمة مردّتش).
وعلى السيرفر: `journalctl -u uipe-whisper -f` (systemd) أو لوج الـ Service على Railway.

## 5) أمان
- لا تفتح البورت 9100 للإنترنت؛ خلّيه على `127.0.0.1` أو الشبكة الداخلية، ودايمًا حط `WHISPER_API_KEY`.
- حد أقصى لحجم الملف: `WHISPER_MAX_MB` (الافتراضي 30 ميجا) — القطع اللي بيبعتها الموقع أصغر بكتير.
