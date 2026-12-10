"""
UIPE Whisper — خدمة تفريغ الصوت لنص (Speech-to-Text) بتاعتنا، من غير أي شركة خارجية.

متوافقة مع واجهة OpenAI (POST /v1/audio/transcriptions و /v1/audio/translations)، فالباك إند (SubtitleService)
بيتكلم معاها زي ما بيتكلم مع Whisper المستضاف: كل المطلوب إنك تضبط AI_TRANSCRIBE_BASE_URL.

الإعدادات (متغيّرات بيئة):
  WHISPER_MODEL        tiny | base | small | medium | large-v3 | large-v3-turbo | distil-large-v3 (الافتراضي small)
                       أو مسار/اسم موديل faster-whisper كامل (مثلًا Systran/faster-whisper-medium).
  WHISPER_COMPUTE      int8 (الافتراضي، أخف على الـ CPU) | int8_float16 | float16 (GPU) | float32
  WHISPER_DEVICE       cpu (الافتراضي) | cuda | auto
  WHISPER_THREADS      عدد خيوط الـ CPU (0 = تلقائي)
  WHISPER_BEAM         beam size (الافتراضي 2 — توازن بين الدقة والسرعة على CPU؛ 5 أدق وأبطأ)
  WHISPER_VAD          1 (الافتراضي) = يتجاهل الصمت والموسيقى (بيقلل الهلوسة بشكل كبير)
  WHISPER_API_KEY      لو متضبط، كل طلب لازم يبعت Authorization: Bearer <المفتاح>
  WHISPER_MODELS_DIR   مكان تخزين الموديلات (الافتراضي ./models) — حطه على Volume عشان ما يتنزّلش كل مرة
  WHISPER_MAX_MB       أكبر ملف مقبول (الافتراضي 30)
  WHISPER_MAX_PARALLEL كام طلب يتفرّغ في نفس الوقت (الافتراضي 1، لأن الـ CPU بيتقسم وكله بيبطّأ)
  PORT                 البورت (الافتراضي 9100)

كل الطلبات بتتنفّذ جوه threadpool، وطلب واحد بس بيشتغل فعليًا في المرة (الباقي بيستنى دوره) عشان السيرفر ما يتخنقش.
"""
from __future__ import annotations

import hmac
import os
import tempfile
import threading
import time
from typing import Optional

from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, UploadFile
from fastapi.responses import JSONResponse

MODEL_NAME = os.getenv("WHISPER_MODEL", "small").strip() or "small"
COMPUTE = os.getenv("WHISPER_COMPUTE", "int8").strip() or "int8"
DEVICE = os.getenv("WHISPER_DEVICE", "cpu").strip() or "cpu"
THREADS = int(os.getenv("WHISPER_THREADS", "0") or 0)
BEAM = max(1, int(os.getenv("WHISPER_BEAM", "2") or 2))
VAD = os.getenv("WHISPER_VAD", "1").strip() not in ("0", "false", "no", "")
API_KEY = os.getenv("WHISPER_API_KEY", "").strip()
MODELS_DIR = os.getenv("WHISPER_MODELS_DIR", os.path.join(os.path.dirname(os.path.abspath(__file__)), "models"))
MAX_BYTES = max(1, int(os.getenv("WHISPER_MAX_MB", "30") or 30)) * 1024 * 1024
MAX_PARALLEL = max(1, int(os.getenv("WHISPER_MAX_PARALLEL", "1") or 1))

# SubtitleService بيقارن لغة الكلام باسمها الإنجليزي (زي ما OpenAI بيرجّعه) أو بالكود — بنرجّع الاسم.
LANG_NAMES = {
    "ar": "arabic", "en": "english", "fr": "french", "de": "german", "es": "spanish", "it": "italian", "tr": "turkish",
    "ru": "russian", "pt": "portuguese", "zh": "chinese", "ja": "japanese", "ko": "korean", "hi": "hindi", "ur": "urdu",
    "fa": "persian", "nl": "dutch", "pl": "polish", "uk": "ukrainian", "id": "indonesian", "sv": "swedish",
}

app = FastAPI(title="UIPE Whisper", docs_url=None, redoc_url=None, openapi_url=None)

_model = None
_model_lock = threading.Lock()
_slots = threading.BoundedSemaphore(MAX_PARALLEL)
_loaded_at: Optional[float] = None


def _load_model():
    """بيحمّل الموديل أول طلب (أو عند /warmup). التحميل الأول بينزّل الموديل من الإنترنت مرة واحدة وبيتخزّن في MODELS_DIR."""
    global _model, _loaded_at
    if _model is not None:
        return _model
    with _model_lock:
        if _model is None:
            from faster_whisper import WhisperModel  # import متأخر: السيرفر يفتح بسرعة والخطأ يبان في اللوج بوضوح

            os.makedirs(MODELS_DIR, exist_ok=True)
            _model = WhisperModel(
                MODEL_NAME, device=DEVICE, compute_type=COMPUTE, cpu_threads=THREADS, download_root=MODELS_DIR
            )
            _loaded_at = time.time()
    return _model


def _auth(authorization: Optional[str] = Header(default=None)) -> None:
    if not API_KEY:
        return
    token = (authorization or "")[7:].strip() if (authorization or "").lower().startswith("bearer ") else ""
    if not token or not hmac.compare_digest(token, API_KEY):
        raise HTTPException(status_code=401, detail="Invalid API key.")


def _err(status: int, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"message": message, "type": "invalid_request_error"}})


def _run(upload: UploadFile, language: Optional[str], prompt: Optional[str], task: str) -> dict:
    tmp = tempfile.NamedTemporaryFile(delete=False, suffix=os.path.splitext(upload.filename or "")[1] or ".wav")
    try:
        size = 0
        while True:
            chunk = upload.file.read(1024 * 1024)
            if not chunk:
                break
            size += len(chunk)
            if size > MAX_BYTES:
                raise HTTPException(status_code=413, detail=f"File is larger than {MAX_BYTES // (1024 * 1024)} MB.")
            tmp.write(chunk)
        tmp.close()
        if size == 0:
            raise HTTPException(status_code=400, detail="Empty file.")

        model = _load_model()
        lang = (language or "").strip().lower() or None
        with _slots:
            segments, info = model.transcribe(
                tmp.name,
                task=task,
                language=lang,
                beam_size=BEAM,
                temperature=0.0,
                vad_filter=VAD,
                vad_parameters={"min_silence_duration_ms": 500},
                condition_on_previous_text=False,  # بيمنع حلقات التكرار الشهيرة (نفس الجملة تتكرر)
                initial_prompt=(prompt or None),
            )
            out = []
            for i, s in enumerate(segments):  # generator: التفريغ الفعلي بيحصل هنا
                out.append({
                    "id": i,
                    "start": round(float(s.start), 2),
                    "end": round(float(s.end), 2),
                    "text": s.text,
                    "avg_logprob": round(float(getattr(s, "avg_logprob", 0.0) or 0.0), 3),
                    "no_speech_prob": round(float(getattr(s, "no_speech_prob", 0.0) or 0.0), 3),
                })
        code = (getattr(info, "language", None) or "").lower()
        return {
            "task": task,
            "language": "english" if task == "translate" else LANG_NAMES.get(code, code),
            "duration": round(float(getattr(info, "duration", 0.0) or 0.0), 2),
            "text": " ".join(x["text"].strip() for x in out).strip(),
            "segments": out,
        }
    finally:
        try:
            tmp.close()
        except Exception:
            pass
        try:
            os.unlink(tmp.name)
        except OSError:
            pass


@app.get("/health")
def health():
    return {"ok": True, "model": MODEL_NAME, "compute": COMPUTE, "device": DEVICE, "loaded": _model is not None}


@app.get("/v1/models", dependencies=[Depends(_auth)])
def models():
    return {"object": "list", "data": [{"id": MODEL_NAME, "object": "model", "owned_by": "local"}]}


@app.post("/warmup", dependencies=[Depends(_auth)])
def warmup():
    """بيحمّل الموديل مقدمًا (بعد أول تشغيل) عشان أول مستخدم ما يستناش التنزيل."""
    t = time.time()
    _load_model()
    return {"ok": True, "seconds": round(time.time() - t, 1)}


@app.post("/v1/audio/transcriptions", dependencies=[Depends(_auth)])
def transcriptions(
    file: UploadFile = File(...),
    model: Optional[str] = Form(default=None),  # بنتجاهله: الموديل بيتحدد من WHISPER_MODEL
    language: Optional[str] = Form(default=None),
    prompt: Optional[str] = Form(default=None),
    response_format: Optional[str] = Form(default="verbose_json"),
    temperature: Optional[str] = Form(default=None),
):
    try:
        return _run(file, language, prompt, "transcribe")
    except HTTPException as e:
        return _err(e.status_code, str(e.detail))
    except Exception as e:  # noqa: BLE001 — أي فشل بيتحوّل لرد خطأ واضح بدل 500 صامت
        return _err(500, f"Transcription failed: {e}")


@app.post("/v1/audio/translations", dependencies=[Depends(_auth)])
def translations(
    file: UploadFile = File(...),
    model: Optional[str] = Form(default=None),
    prompt: Optional[str] = Form(default=None),
    response_format: Optional[str] = Form(default="verbose_json"),
    temperature: Optional[str] = Form(default=None),
):
    """أي لغة → إنجليزي (Whisper بيترجم لوحده)."""
    try:
        return _run(file, None, prompt, "translate")
    except HTTPException as e:
        return _err(e.status_code, str(e.detail))
    except Exception as e:  # noqa: BLE001
        return _err(500, f"Translation failed: {e}")


if __name__ == "__main__":
    import uvicorn

    uvicorn.run(app, host=os.getenv("HOST", "127.0.0.1"), port=int(os.getenv("PORT", "9100")), workers=1)
