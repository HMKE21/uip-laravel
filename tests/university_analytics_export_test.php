<?php
// تشغيل: php tests/university_analytics_export_test.php — من غير DB/Laravel.
// بيبني كل أقسام التصدير من بيانات تجريبية، بالعربي والإنجليزي، ويكتبها فعليًا بكل الـ 9 صيغ ويتأكد إن الملف اتكتب.
$GLOBALS['__loc'] = 'en';
function app() { return new class { public function getLocale() { return $GLOBALS['__loc']; } }; }
function storage_path($p = '') { return sys_get_temp_dir() . '/' . ltrim($p, '/'); }

foreach (glob(__DIR__ . '/../app/Services/Export/*.php') as $f) { require_once $f; }
require_once __DIR__ . '/../app/Support/AcademicInsights.php';
require_once __DIR__ . '/../app/Services/UniversityAcademicAnalyticsService.php';
use App\Services\UniversityAcademicAnalyticsService as Svc;
use App\Services\Export\ExportFileBuilder as B;
use App\Services\Export\ExportLocalizer as Loc;

$fail = 0;
function ok($c, $m) { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }

$data = [
    'summary' => ['students' => 8, 'avg_gpa' => 3.1, 'probation' => 1, 'probation_pct' => 12.5, 'honors' => 2, 'courses' => 4, 'enrollments' => 20, 'coverage_rate' => 75.0,
        'courses_without_timetable' => 1, 'courses_without_students' => 0, 'attendance_rate' => 82.5, 'collection_rate' => null, 'overdue_pct' => null, 'billed' => 1000, 'collected' => 500, 'overdue' => 100,
        'pending_schedules' => 2, 'pending_old' => 1, 'exam_pass_rate' => 70.0, 'exam_avg_score' => 66.5],
    'gpa' => ['buckets' => [['key' => 'lt1', 'count' => 0], ['key' => '1_2', 'count' => 1], ['key' => '2_25', 'count' => 2], ['key' => '25_3', 'count' => 1], ['key' => '3_35', 'count' => 3], ['key' => 'gte35', 'count' => 1]], 'count' => 8, 'avg' => 3.1, 'probation' => 1, 'honors' => 1],
    'fees' => ['billed' => 1000, 'collected' => 500, 'collection_rate' => 50.0, 'by_kind' => [['kind' => 'tuition', 'billed' => 900, 'paid' => 450, 'collection_rate' => 50.0]]],
    'schedule_requests' => ['by_status' => ['pending' => 2, 'approved' => 3, 'rejected' => 0, 'cancelled' => 1], 'total' => 6],
    'trends' => [['month' => '2026-11', 'enrollments' => 3, 'attendance_rate' => null], ['month' => '2026-12', 'enrollments' => 5, 'attendance_rate' => 80.0]],
    'faculty_rows' => [['id' => 1, 'name_ar' => 'هندسة', 'name_en' => 'Engineering', 'students' => 8, 'avg_gpa' => 3.1, 'probation' => 1, 'courses' => 4, 'enrollments' => 20, 'coverage_rate' => 75.0, 'attendance_rate' => 82.5, 'collection_rate' => 50.0, 'overdue_pct' => 10.0, 'pending_schedules' => 2, 'exam_pass_rate' => 70.0, 'health' => 71]],
    'alerts' => [['code' => 'x', 'severity' => 'warn', 'ar' => 'تنبيه', 'en' => 'Alert text', 'meta' => []]],
];

$svc = new Svc();
$ar = (new ReflectionClass(Loc::class))->getConstant('AR');

foreach (['en', 'ar'] as $lang) {
    $GLOBALS['__loc'] = $lang;
    foreach (Svc::EXPORT_DATASETS as $ds) {
        [$title, $header, $rows] = $svc->exportDataset($data, $ds);
        $okShape = $rows !== [] || $ds === 'alerts';
        foreach ($rows as $r) { if (count($r) !== count($header)) { $okShape = false; } }
        ok($okShape, "$lang/$ds: rows non-empty and match header width (" . count($rows) . ' rows)');
        if ($lang === 'en') {
            ok(isset($ar[$title]), "title translated: $title");
            foreach ($header as $h) { isset($ar[$h]) || ok(false, "header not translated: $h"); }
        }
    }
}

$dir = sys_get_temp_dir() . '/uae_' . bin2hex(random_bytes(3));
mkdir($dir);
foreach (['en', 'ar'] as $lang) {
    $GLOBALS['__loc'] = $lang;
    [$title, $header, $rows] = $svc->exportDataset($data, 'faculties');
    if ($lang === 'ar') { $title = Loc::text($title); $header = Loc::headers($header); }
    foreach (B::FORMATS as $fmt) {
        $path = "$dir/$lang.$fmt";
        try { B::write($fmt, $path, $title, $header, $rows, $lang === 'ar'); $good = is_file($path) && filesize($path) > 20; }
        catch (\Throwable $e) { $good = false; echo "   ERR {$fmt}: " . $e->getMessage() . "\n"; }
        ok($good, "wrote $lang.$fmt");
    }
}
$unknown = false;
try { $svc->exportDataset($data, 'nope'); } catch (\InvalidArgumentException $e) { $unknown = true; }
ok($unknown, 'unknown dataset rejected');
exec('rm -rf ' . escapeshellarg($dir));
exit($fail ? 1 : 0);
