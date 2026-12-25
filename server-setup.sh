#!/usr/bin/env bash
# تجهيز أول مرة لباك إند UIPE (Docker). شغّله من جدر المشروع:  bash server-setup.sh
set -uo pipefail
cd "$(dirname "$0")"
FAILED=()
art()  { docker compose exec -T app php artisan "$@"; }
step() { echo; echo "==> php artisan $*"; art "$@" || FAILED+=("$*"); }
must() { echo; echo "==> php artisan $*"; art "$@" || { echo "وقفت هنا: الأمر ده لازم ينجح الأول."; exit 1; }; }

# 1) قاعدة البيانات
must migrate --force

# 2) كل السيدرز: الأدوار والصلاحيات + الحسابات + بوابة الأمن + كل الداتا الوهمية
PASS=""
while [ ${#PASS} -lt 10 ]; do
  read -rsp "اكتب باسورد قوي (10 حروف على الأقل) لكل الحسابات ومنها الأدمن: " PASS || exit 1; echo
done
seed() {
  echo; echo "==> db:seed $*"
  docker compose exec -T -e DEMO_ACCOUNTS_PASSWORD="$PASS" app php -d memory_limit=-1 artisan db:seed --force "$@" \
    || { echo "وقفت هنا: السيدر ده فشل واللي بعده بيعتمد عليه."; exit 1; }
}
# الترتيب مهم: UsersSeeder بينشئ الأدوار الأساسية قبل ما RolesSeeder يربط بيها الصلاحيات
seed --class=UsersSeeder
seed                              # DatabaseSeeder: الصلاحيات، الرتب، الجامعة، المشاريع، التحليلات، الأمن
seed --class=DemoMasterSeeder     # الكليات والطلاب والمواد والمصاريف والشات... (بياخد وقت طويل)

# 3) البوت وأدلة البوابات
step bot:kb-sync --only-new
step guides:sync

# 4) المصحف وباقي القسم الديني (بياخد وقت لأنه بينزّل من النت)
step deen:import-quran
step deen:import-adhkar
step deen:import-hadith --all
step deen:import-knowledge
step deen:build-content
step deen:build-guides
step deen:build-quiz
step deen:build-library
step deen:import-library-books
step deen:import-mp3quran

# 5) موديل التسميع
DEST=storage/app/deen-incoming/recitation/quran-asr-small
mkdir -p "$DEST"
for f in model.int8.onnx tokens.txt; do
  if [ -f "$f" ]; then mv "$f" "$DEST/$f"; fi
done
if [ -f "$DEST/model.int8.onnx" ] && [ -f "$DEST/tokens.txt" ]; then
  sha256sum "$DEST"/*
  step deen:build-recitation --model=quran-asr-small
else
  FAILED+=("الموديل: model.int8.onnx أو tokens.txt مش موجودين")
fi

step deen:review sync
step config:clear

echo
if [ ${#FAILED[@]} -eq 0 ]; then echo "تمام، كله نجح."; else echo "الخطوات دي فشلت:"; printf ' - %s\n' "${FAILED[@]}"; fi
