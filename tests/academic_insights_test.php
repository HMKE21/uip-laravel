<?php
// تشغيل: php tests/academic_insights_test.php — اختبار نقي من غير DB
require __DIR__ . '/../app/Support/AcademicInsights.php';
use App\Support\AcademicInsights as A;
$fail = 0;
function ok($c, $m) { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }

ok(A::pct(1, 0) === null, 'pct: zero denominator = null (not 0%)');
ok(A::pct(1, 3) === 33.3, 'pct rounding');
ok(A::delta(15, 10) === 50 && A::delta(5, 0) === null, 'delta');

$d = A::gpaDistribution([1.5, 2.0, 3.6, '3.9', null, '', 'x', 5.0, -1, 2.7]);
ok($d['count'] === 5, 'gpa: invalid/out-of-range ignored');
ok($d['probation'] === 1 && $d['honors'] === 2, 'gpa: probation (<2) and honors (>=3.5)');
ok($d['avg'] === 2.74, 'gpa avg = ' . $d['avg']);
ok(array_sum(array_column($d['buckets'], 'count')) === 5, 'gpa: every valid gpa lands in exactly one bucket');
ok(A::gpaDistribution([4.0])['buckets'][5]['count'] === 1, 'gpa 4.0 is in top bucket');
ok(A::gpaDistribution([])['avg'] === null, 'gpa empty = null avg');

ok(A::healthScore(['attendance' => 100, 'collection' => 100, 'coverage' => 100, 'gpa' => 4.0, 'approval' => 100]) === 100, 'health perfect = 100');
ok(A::healthScore([]) === null, 'health no data = null');
ok(A::healthScore(['attendance' => 80, 'collection' => null]) === 80, 'health renormalises missing metrics');
ok(A::healthTone(85) === 'success' && A::healthTone(65) === 'warning' && A::healthTone(10) === 'danger' && A::healthTone(null) === 'neutral', 'health tone');

$al = A::alerts(['attendance_rate' => 60.0, 'collection_rate' => 50.0, 'overdue_pct' => 30.0, 'coverage_rate' => 95.0, 'probation_pct' => 2.0, 'pending_old' => 3],
    [['id' => 1, 'name_ar' => 'هندسة', 'name_en' => 'Eng', 'students' => 100, 'courses' => 10, 'attendance_rate' => 50.0, 'collection_rate' => 90.0, 'coverage_rate' => 50.0]]);
$codes = array_column($al, 'code');
ok(in_array('overdue_high', $codes) && in_array('attendance_low', $codes) && in_array('pending_old', $codes), 'alerts: summary alerts raised');
ok(!in_array('coverage_low', $codes) && !in_array('probation_high', $codes), 'alerts: healthy metrics not flagged');
ok(in_array('faculty_attendance', $codes) && in_array('faculty_coverage', $codes) && !in_array('faculty_collection', $codes), 'alerts: per-faculty');
ok($al[0]['severity'] === 'block', 'alerts: sorted by severity');
ok(A::alerts(['attendance_rate' => null, 'collection_rate' => null], []) === [], 'alerts: no data = no alerts');

$csv = A::csv(['a', 'b'], [['=cmd', 'x"y'], ['-5', 'ok']]);
ok(str_contains($csv, "\"'=cmd\"") && str_contains($csv, '"x""y"') && str_contains($csv, '"-5"'), 'csv: formula injection guarded, numbers kept');
exit($fail ? 1 : 0);
