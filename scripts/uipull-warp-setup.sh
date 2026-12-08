#!/usr/bin/env bash
# UIPull — Cloudflare WARP كـ SOCKS5 proxy محلي (مجاني) عشان يوتيوب مايحظرش IP الـ AWS.
#
# مهم: بيشتغل في وضع "proxy" يعني بيفتح 127.0.0.1:40000 بس، ومبيغيّرش routing السيرفر نفسه
#      (فـ SSH والموقع والداتابيز مش بيتأثروا خالص).
# التشغيل:  sudo bash scripts/uipull-warp-setup.sh
# للإزالة:  sudo bash scripts/uipull-warp-setup.sh remove
set -euo pipefail

PORT=40000

if [[ $EUID -ne 0 ]]; then
  echo "شغّله بـ sudo: sudo bash $0" >&2
  exit 1
fi

if [[ "${1:-}" == "remove" ]]; then
  warp-cli disconnect >/dev/null 2>&1 || true
  apt-get remove -y cloudflare-warp || true
  rm -f /etc/apt/sources.list.d/cloudflare-client.list /usr/share/keyrings/cloudflare-warp-archive-keyring.gpg
  echo "اتشال WARP. شيل UIPULL_PROXY من .env."
  exit 0
fi

. /etc/os-release
CODENAME="${VERSION_CODENAME:-$(lsb_release -cs)}"
if [[ "$(uname -m)" != "x86_64" ]]; then
  echo "WARP الرسمي بيدعم x86_64 بس. المعمارية عندك: $(uname -m) — استخدم cookies أو proxy مدفوع." >&2
  exit 1
fi

apt-get update -y
apt-get install -y curl gnupg lsb-release ca-certificates

curl -fsSL https://pkg.cloudflareclient.com/pubkey.gpg | gpg --yes --dearmor -o /usr/share/keyrings/cloudflare-warp-archive-keyring.gpg
echo "deb [arch=amd64 signed-by=/usr/share/keyrings/cloudflare-warp-archive-keyring.gpg] https://pkg.cloudflareclient.com/ ${CODENAME} main" \
  > /etc/apt/sources.list.d/cloudflare-client.list

apt-get update -y
apt-get install -y cloudflare-warp

systemctl enable --now warp-svc
for _ in $(seq 1 20); do
  warp-cli --accept-tos status >/dev/null 2>&1 && break
  sleep 1
done

# الأمر اتغيّر اسمه بين النسخ: registration new (الجديد) / register (القديم)
if ! warp-cli --accept-tos registration show >/dev/null 2>&1; then
  warp-cli --accept-tos registration new || warp-cli --accept-tos register
fi

# الترتيب مهم: وضع proxy الأول وبعدين connect (وإلا السيرفر كله هيعدّي من WARP وSSH ممكن يقع).
warp-cli --accept-tos mode proxy || warp-cli --accept-tos set-mode proxy
warp-cli --accept-tos proxy port "$PORT" || warp-cli --accept-tos set-proxy-port "$PORT" || true
warp-cli --accept-tos connect

sleep 4
echo "----"
warp-cli --accept-tos status || true
echo "IP عبر WARP:"
curl -fsS --max-time 15 -x "socks5h://127.0.0.1:${PORT}" https://api.ipify.org || echo "(فشل — شغّل: warp-cli status)"
echo
echo "----"
echo "جرّب من غير ما تعدّل .env:"
echo "  php artisan uipull:probe --proxy=socks5h://127.0.0.1:${PORT}"
echo "ولو نجح، ضيف في .env:"
echo "  UIPULL_PROXY=socks5h://127.0.0.1:${PORT}"
echo "  UIPULL_PROXY_HOSTS=youtube.com,youtu.be,vimeo.com   # اختياري: الـ proxy لليوتيوب/فيميو بس"
echo "وبعدها: php artisan config:clear && php artisan queue:restart"
