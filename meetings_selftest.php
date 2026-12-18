<?php
/**
 * اختبار اجتماعات/SFU على السيرفر الحقيقي.
 *
 * مكان الملف: جذر مشروع لارافيل (جنب artisan).   التشغيل:
 *     cd ~/uipe-laravel && php meetings_selftest.php
 *     php meetings_selftest.php --burst=20      # عدد طلبات الـ SFU المتتالية (الافتراضي 10، أقصى 50)
 *     php meetings_selftest.php --burst=0       # من غير ما يكلّم المزوّد خالص (قراءة فقط)
 *
 * بيعمل إيه:
 *   1) يتأكد إن الملفات المعدّلة هي اللي على السيرفر فعلًا.
 *   2) يقرأ الإعدادات الفعلية (لوحة الأدمن بتغلب الـ env) ويقولك لو فيها حاجة هتمنع 20 واحد.
 *   3) يحاكي قرار mesh/SFU بالإعدادات دي من 1 لـ 25 مشارك.
 *   4) يفحص المزوّد (Cloudflare / mediasoup) وبعدين يبعتله burst طلبات ويقيس الزمن.
 *
 * تنبيه: الـ burst بيفتح sessions حقيقية على Cloudflare (بتنتهي لوحدها لو ماتستخدمتش). لو فشلت كام طلب ورا بعض
 * ممكن دايرة الـ failover تتفتح مؤقتًا (SFU_FAIL_THRESHOLD)، فشغّله في وقت مفيهوش اجتماعات شغالة.
 * الملف مابيكتبش في الداتابيز ومابيغيّرش أي إعداد.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\CloudflareSfuService;
use App\Services\MeetingAdminSettings as S;
use App\Services\MeetingTransportService as T;
use App\Services\SelfHostedSfuService;
use App\Services\SfuHealth;
use App\Services\SfuManager;

$burst = 10;
foreach ($argv as $a) {
    if (preg_match('/^--burst=(\d+)$/', $a, $m)) {
        $burst = max(0, min(50, (int) $m[1]));
    }
}

$pass = 0; $warn = 0; $fail = 0;
function out(string $lvl, string $msg): void
{
    global $pass, $warn, $fail;
    if ($lvl === 'PASS') $pass++;
    if ($lvl === 'WARN') $warn++;
    if ($lvl === 'FAIL') $fail++;
    echo sprintf("[%s] %s\n", $lvl, $msg);
}
function head(string $t): void { echo "\n=== {$t} ===\n"; }
function mask(string $s): string { return $s === '' ? '(فاضي)' : substr($s, 0, 3) . '***(' . strlen($s) . ')'; }

// ---------------------------------------------------------------- 1) الملفات
head('1) النسخة اللي على السيرفر');
$base = __DIR__;
$checks = [
    ['app/Services/MeetingTransportService.php', 'max(5, min($in', 'حد التحويل الأدنى 5'],
    ['app/Http/Controllers/Api/MeetingsSfuApiController.php', 'preferredRid', 'دعم اختيار طبقة simulcast'],
    ['config/webrtc.php', "'MEETINGS_SFU_MIN_PARTICIPANTS', 5", 'الافتراضي 5 في config'],
];
foreach ($checks as [$f, $needle, $what]) {
    $p = "{$base}/{$f}";
    if (!is_file($p)) { out('FAIL', "{$f} مش موجود"); continue; }
    str_contains((string) file_get_contents($p), $needle)
        ? out('PASS', "{$what} ({$f})")
        : out('FAIL', "{$f} لسه النسخة القديمة — {$what} مش موجود. ارفع الملف تاني وشغّل: php artisan config:clear && php artisan optimize");
}
$cfgMin = (int) config('webrtc.sfu.min_participants');
$cfgMin === 5 ? out('PASS', 'config(webrtc.sfu.min_participants)=5') : out('WARN', "config(webrtc.sfu.min_participants)={$cfgMin} (غالبًا MEETINGS_SFU_MIN_PARTICIPANTS في .env، أو الـ config cache قديم)");

// ---------------------------------------------------------------- 2) الإعدادات
head('2) الإعدادات الفعلية (اللوحة تغلب الـ env)');
$cfg = S::sfu();
$maxMesh = (int) S::get('max_mesh_participants');
echo "  sfu_enabled            : " . ($cfg['enabled'] ? 'yes' : 'NO') . "\n";
echo "  provider (المفضّل)      : {$cfg['provider']}   failover: " . ($cfg['failover'] ? 'on' : 'off') . "   selfhosted%: {$cfg['selfhosted_percent']}\n";
echo "  mode                   : {$cfg['mode']}\n";
echo "  sfu_min_participants   : {$cfg['min_participants']}" . (S::isOverridden('sfu_min_participants') ? '  (متخزّن من اللوحة)' : '') . "\n";
echo "  max_mesh_participants  : {$maxMesh}" . (S::isOverridden('max_mesh_participants') ? '  (متخزّن من اللوحة)' : '') . "\n";
echo "  max_video_subscriptions: {$cfg['max_video_subscriptions']}\n";
echo "  min_dwell / block (s)  : {$cfg['min_dwell_seconds']} / {$cfg['block_seconds']}\n";
echo "  cloudflare app_id      : " . mask($cfg['app_id']) . "   secret: " . mask($cfg['app_secret']) . "\n";
echo "  selfhosted url         : " . ($cfg['selfhosted_url'] ?: '(فاضي)') . "   secret: " . mask($cfg['selfhosted_secret']) . "\n";

$cfg['enabled'] ? out('PASS', 'الـ SFU مفعّل') : out('FAIL', 'الـ SFU مقفول من اللوحة → كل الاجتماعات mesh (مستحيل مع 20)');
$maxMesh >= 20
    ? out('PASS', "max_mesh_participants={$maxMesh} يسمح بـ 20+ في الاجتماع")
    : out('FAIL', "max_mesh_participants={$maxMesh}: أي اجتماع بيتقصّ عند إنشائه على {$maxMesh} مشارك. ارفعه لـ 25 على الأقل من لوحة الأدمن");
$cfg['min_participants'] <= 5
    ? out('PASS', "sfu_min_participants={$cfg['min_participants']}")
    : out('WARN', "sfu_min_participants={$cfg['min_participants']}: الغرفة هتفضل mesh لحد {$cfg['min_participants']} ناس (أو max_mesh+1 أيهم أقل)");
$cfg['max_video_subscriptions'] >= 19
    ? out('PASS', 'max_video_subscriptions يكفي 19 مشاهدة')
    : out('WARN', "max_video_subscriptions={$cfg['max_video_subscriptions']} أقل من 19: ناس هتشوف جزء من الغرفة بس");
$cfg['mode'] === 'auto' ? out('PASS', 'mode=auto') : out('WARN', "mode={$cfg['mode']} (force) — القرار مش تلقائي");

$turn = (array) config('webrtc.turn_urls', []);
$turn ? out('PASS', 'TURN متظبط (' . count($turn) . ' url)') : out('WARN', 'TURN_URLS فاضي: ناس ورا NAT صارم/شبكات شركات مش هتتوصل (بند مهم في الإنتاج)');
config('webrtc.turn_secret') || !$turn ? null : out('FAIL', 'TURN_URLS موجود بس TURN_SECRET فاضي');

// ---------------------------------------------------------------- 3) محاكاة القرار
head('3) محاكاة mesh/SFU بالإعدادات الفعلية (1 → 25 مشارك)');
$cur = 'mesh'; $changedAt = 0; $now = 10000; $switches = [];
$row = [];
for ($n = 1; $n <= 25; $n++) {
    $now += 60;
    $r = T::decide([
        'current' => $cur, 'changed_at' => $changedAt, 'now' => $now, 'count' => $n,
        'sfu_available' => $cfg['enabled'], 'blocked' => false, 'force' => $cfg['mode'],
        'min_participants' => $cfg['min_participants'], 'max_mesh' => max(2, $maxMesh),
        'min_dwell' => $cfg['min_dwell_seconds'], 'mesh_poor_ratio' => 0.0, 'sfu_sample_ok' => true,
    ]);
    if ($r['mode'] !== $cur) { $switches[] = "{$n}: {$cur}→{$r['mode']} ({$r['reason']})"; $cur = $r['mode']; $changedAt = $now; }
    $row[] = $n . ':' . $r['mode'][0];
}
echo '  ' . implode(' ', $row) . "   (m=mesh, s=sfu)\n";
echo '  التحويلات: ' . ($switches ? implode(' | ', $switches) : 'ولا واحد') . "\n";
$cur === 'sfu' ? out('PASS', 'الغرفة بتنتهي SFU عند 20+') : out('FAIL', 'الغرفة لسه mesh عند 25 مشارك!');
count($switches) <= 1 ? out('PASS', 'تحويل واحد بس أثناء النمو (مفيش تذبذب)') : out('WARN', 'أكتر من تحويل أثناء النمو');

// ---------------------------------------------------------------- 4) المزوّد
head('4) صحة المزوّد');
/** @var SfuManager $mgr */
$mgr = $app->make(SfuManager::class);
foreach (['cloudflare', 'selfhosted'] as $prov) {
    $svc = $mgr->service($prov);
    $en = $svc->enabled();
    $snap = SfuHealth::snapshot($prov);
    echo "  {$prov}: enabled=" . ($en ? 'yes' : 'no') . '  isDown=' . (SfuHealth::isDown($prov) ? 'YES' : 'no') . '  ' . json_encode($snap, JSON_UNESCAPED_UNICODE) . "\n";
}
$pref = $mgr->preferred();
$prefSvc = $mgr->service($pref);
if (!$prefSvc->enabled()) {
    out('FAIL', "المزوّد المفضّل ({$pref}) مش مفعّل أو بياناته ناقصة");
} elseif (SfuHealth::isDown($pref)) {
    out('WARN', "دايرة {$pref} مفتوحة دلوقتي (الغرف بتتحول للمزوّد التاني لو متاح)");
} else {
    out('PASS', "المزوّد المفضّل {$pref} مفعّل وسليم");
}

if ($burst > 0 && $prefSvc->enabled()) {
    head("5) burst: {$burst} طلب ping متتالي على {$pref}");
    $times = []; $ok = 0; $errs = [];
    for ($i = 0; $i < $burst; $i++) {
        $t0 = microtime(true);
        try {
            $r = $prefSvc->ping();
            $good = (bool) ($r['ok'] ?? false);
            if (!$good) { $errs[] = ($r['status'] ?? '?') . ':' . substr((string) json_encode($r['data'] ?? []), 0, 90); }
        } catch (\Throwable $e) {
            $good = false; $errs[] = 'EXC:' . substr($e->getMessage(), 0, 90);
        }
        $times[] = (microtime(true) - $t0) * 1000;
        $ok += $good ? 1 : 0;
        usleep(100000);
    }
    sort($times);
    $pc = fn(float $p) => $times[(int) min(count($times) - 1, floor($p * count($times)))];
    printf("  نجح %d/%d   min %.0f ms   p50 %.0f ms   p95 %.0f ms   max %.0f ms\n", $ok, $burst, $times[0], $pc(.5), $pc(.95), end($times));
    foreach (array_slice(array_unique($errs), 0, 5) as $e) echo "  خطأ: {$e}\n";
    $ok === $burst ? out('PASS', 'كل الطلبات نجحت') : out('FAIL', ($burst - $ok) . ' طلب فشل');
    $pc(.95) < 1500 ? out('PASS', 'p95 أقل من 1.5 ثانية') : out('WARN', 'p95 بطيء — دخول 20 واحد مع بعض هيتأخر');
} elseif ($burst === 0) {
    echo "\n(الـ burst اتلغى --burst=0)\n";
}

// ---------------------------------------------------------------- ملخص
head('الملخص');
echo "  PASS={$pass}  WARN={$warn}  FAIL={$fail}\n";
echo $fail ? "  ← صلّح الـ FAIL الأول وشغّله تاني.\n" : "  ← مفيش FAIL. الخطوة الجاية: جرّب غرفة حقيقية 5 → 10 → 20.\n";
exit($fail ? 1 : 0);
