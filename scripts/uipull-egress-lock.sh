#!/usr/bin/env bash
# UIPull — منع عمليات التحميل من الوصول لـ AWS metadata (169.254.169.254) من السيرفر نفسه.
# شغّله مرة بصلاحيات root، واستبدل www-data بالمستخدم اللي بيشغّل php-fpm / queue worker.
#   sudo WEB_USER=www-data bash scripts/uipull-egress-lock.sh
# تحذير: لو التطبيق نفسه بيستخدم IAM role (S3 مثلًا) من الـ metadata، المنع ده هيوقّفه — استخدم IMDSv2 بدل كده (README-UIPULL-BACKEND-8.md).
set -euo pipefail
U="${WEB_USER:-www-data}"
iptables -C OUTPUT -m owner --uid-owner "$U" -d 169.254.169.254 -j REJECT 2>/dev/null \
  || iptables -I OUTPUT -m owner --uid-owner "$U" -d 169.254.169.254 -j REJECT
echo "blocked 169.254.169.254 for user $U"
