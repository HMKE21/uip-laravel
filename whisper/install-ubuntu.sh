#!/usr/bin/env bash
# UIPE Whisper — تركيب على Ubuntu (EC2) بأمر واحد.
#   cd <فولدر whisper>   (فيه server.py و requirements.txt و uipe-whisper.service)
#   sudo bash install-ubuntu.sh            # بيختار الموديل حسب الرام
#   sudo WHISPER_MODEL=medium bash install-ubuntu.sh   # أو حدد موديل بنفسك
# آمن لو اتشغّل تاني (بيحدّث الملفات ويفضل على نفس المفتاح).
set -euo pipefail

if [ "$(id -u)" -ne 0 ]; then echo "شغّله بـ sudo: sudo bash install-ubuntu.sh"; exit 1; fi
SRC="$(cd "$(dirname "$0")" && pwd)"
for f in server.py requirements.txt uipe-whisper.service; do
  [ -f "$SRC/$f" ] || { echo "ناقص الملف: $f (شغّل السكربت من جوه فولدر whisper)"; exit 1; }
done

DIR=/opt/uipe-whisper
MEM_MB=$(awk '/MemTotal/ {printf "%d", $2/1024}' /proc/meminfo)
FREE_GB=$(df -BG --output=avail /opt | tail -1 | tr -dc '0-9')
echo "الرام: ${MEM_MB} MB — المساحة الفاضية: ${FREE_GB} GB"

# الموديل حسب الرام (لازم يفضل مكان للـ PHP وقاعدة البيانات والموديل المحلي للبوت لو شغّال)
if [ -z "${WHISPER_MODEL:-}" ]; then
  if   [ "$MEM_MB" -ge 7500 ]; then WHISPER_MODEL=large-v3-turbo
  elif [ "$MEM_MB" -ge 3500 ]; then WHISPER_MODEL=medium
  elif [ "$MEM_MB" -ge 1700 ]; then WHISPER_MODEL=small
  else WHISPER_MODEL=base; fi
fi
echo "الموديل المختار: $WHISPER_MODEL"
[ "${FREE_GB:-0}" -ge 4 ] || echo "تحذير: المساحة الفاضية قليلة (الموديل + المكتبات محتاجين 2-4 GB)."

# swap لو الرام صغيرة (يمنع قتل العملية لو الرام خلصت)
if [ "$MEM_MB" -lt 3000 ] && ! swapon --show | grep -q .; then
  echo "بعمل swap 2GB…"
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile
  grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

apt-get update -y >/dev/null
apt-get install -y python3 python3-venv python3-pip >/dev/null

mkdir -p "$DIR"
cp "$SRC/server.py" "$SRC/requirements.txt" "$DIR/"
[ -d "$DIR/venv" ] || python3 -m venv "$DIR/venv"
"$DIR/venv/bin/pip" install -q --upgrade pip
"$DIR/venv/bin/pip" install -q -r "$DIR/requirements.txt"

# مفتاح: نفس القديم لو موجود، وإلا بنولّد واحد
UNIT=/etc/systemd/system/uipe-whisper.service
KEY=""
[ -f "$UNIT" ] && KEY=$(grep -oP '(?<=WHISPER_API_KEY=).+' "$UNIT" | head -1 || true)
if [ -z "$KEY" ] || [ "$KEY" = "CHANGE-ME-LONG-RANDOM-KEY" ]; then KEY=$(head -c 32 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 40); fi

cp "$SRC/uipe-whisper.service" "$UNIT"
sed -i "s|^Environment=WHISPER_API_KEY=.*|Environment=WHISPER_API_KEY=$KEY|; s|^Environment=WHISPER_MODEL=.*|Environment=WHISPER_MODEL=$WHISPER_MODEL|" "$UNIT"
chmod 600 "$UNIT"   # فيه المفتاح

systemctl daemon-reload
systemctl enable --now uipe-whisper >/dev/null
systemctl restart uipe-whisper

echo "استنى الخدمة تقوم…"
for i in $(seq 1 30); do curl -fs http://127.0.0.1:9100/health >/dev/null 2>&1 && break; sleep 1; done
curl -fs http://127.0.0.1:9100/health >/dev/null || { echo "الخدمة ما قامتش. شوف: journalctl -u uipe-whisper -n 50"; exit 1; }

echo "بنزّل الموديل ($WHISPER_MODEL) مرة واحدة… (ممكن ياخد دقايق)"
curl -fs -X POST -H "Authorization: Bearer $KEY" http://127.0.0.1:9100/warmup && echo

cat <<EOF

✅ تمام. حط السطور دي في .env بتاع Laravel (/home/ubuntu/uipe-laravel/.env):

AI_TRANSCRIBE_BASE_URL=http://127.0.0.1:9100/v1
AI_TRANSCRIBE_API_KEY=$KEY
AI_TRANSCRIBE_MODEL=$WHISPER_MODEL
AI_TRANSCRIBE_TIMEOUT=230
AI_TRANSCRIBE_CHUNK_SECONDS=90

بعدها:
  cd /home/ubuntu/uipe-laravel && php artisan config:clear && bash deploy.sh
ولو PHP-FPM عندك: sudo systemctl reload php*-fpm

ملاحظة: مش محتاج تفتح البورت 9100 في الـ Security Group — الخدمة بتسمع على 127.0.0.1 بس.
EOF
