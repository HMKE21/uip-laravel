# UIPE Whisper — صورة جاهزة للتشغيل على Railway (أو أي Docker). CPU فقط.
FROM python:3.11-slim

ENV PYTHONUNBUFFERED=1 PIP_NO_CACHE_DIR=1 \
    HOST=0.0.0.0 PORT=9100 \
    WHISPER_MODEL=small WHISPER_COMPUTE=int8 \
    WHISPER_MODELS_DIR=/models

WORKDIR /app
COPY requirements.txt .
RUN pip install -r requirements.txt
COPY server.py .

# الموديلات بتتخزّن في /models: على Railway اربط Volume على المسار ده عشان الموديل ما يتنزّلش كل مرة.
VOLUME ["/models"]
EXPOSE 9100
CMD ["python", "server.py"]
