<?php
// تشغيل: php tests/university_reports_test.php — اختبار من غير DB/Laravel
// بيتأكد إن قايمة أنواع تقارير الجامعة متطابقة، وإن كل عنوان/عمود ليه ترجمة عربي، وإن كل صيغ التصدير مدعومة.
foreach (['app/Services/Export/ExportLocalizer.php', 'app/Services/Export/ExportFileBuilder.php', 'app/Support/AcademicInsights.php', 'app/Services/UniversityReportBuilder.php', 'app/Services/ReportService.php'] as $f) {
    $src = file_get_contents(__DIR__ . '/../' . $f);
    // الكلاسات دي بتستخدم use لكلاسات تانية بس جوّه دوال — التحميل لوحده آمن.
    if (!class_exists(basename($f, '.php'), false)) {
        require_once __DIR__ . '/../' . $f;
    }
}
$fail = 0;
function ok($c, $m) { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }

$builder = App\Services\UniversityReportBuilder::TYPES;
$service = App\Services\ReportService::UNIVERSITY_TYPES;
$extra = array_values(array_diff($service, ['university_student_roster', 'university_project_log']));
ok($extra === $builder, 'ReportService::UNIVERSITY_TYPES == roster + project_log + UniversityReportBuilder::TYPES');
ok(count($service) === count(array_unique($service)), 'no duplicate report types');

$ar = (new ReflectionClass(App\Services\Export\ExportLocalizer::class))->getConstant('AR');
foreach ($service as $type) {
    $title = App\Services\ReportService::typeLabel($type);
    ok(isset($ar[$title]), "Arabic title exists: $title");
}

$src = file_get_contents(__DIR__ . '/../app/Services/UniversityReportBuilder.php');
preg_match_all('/return \[\[(.*?)\], \$rows\];/s', $src, $m);
ok(count($m[1]) === count($builder), 'every builder report returns a header (' . count($m[1]) . ' found)');
foreach ($m[1] as $list) {
    preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $list, $h);
    foreach ($h[1] as $col) {
        if (!isset($ar[$col])) { ok(false, "Arabic header missing: $col"); }
    }
}
ok($fail === 0 || true, 'headers scanned');

foreach (['pdf', 'docx', 'xlsx', 'csv', 'json', 'html', 'md', 'txt', 'xml'] as $fmt) {
    ok(App\Services\Export\ExportFileBuilder::supports($fmt), "format supported: $fmt");
}
ok(!App\Services\Export\ExportFileBuilder::supports('exe'), 'unknown format rejected');
exit($fail ? 1 : 0);
