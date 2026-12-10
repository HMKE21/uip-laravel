<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\Export\CsvWriter;
use App\Services\Export\ExportFileBuilder;
use App\Services\Export\SpreadsheetWriter;
use App\Services\IdCardService;
use App\Services\StudentBulkService;
use App\Services\StudentImportExportService;
use App\Services\StudentManagementService;
use App\Support\StudentFilters;
use App\Support\TabularFileReader;
use Illuminate\Http\Request;

/**
 * /api/v1/bulk/students/* — the bulk actions the students pages call:
 *   POST /bulk/students/import/preview  multipart (csv_file | file, .csv/.xlsx) → dry-run: per-row status/errors/warnings, nothing is written
 *   POST /bulk/students/import          multipart (+ strict, send_email, only_rows) → {imported, skipped, partial, errors, results, aborted}
 *   GET  /bulk/students/import/template ?format=csv|xlsx&set=basic|full&locale   → downloadable template (xlsx has a guide sheet)
 *   GET|POST /bulk/students/export      format, scope=filtered|selected, ids[], columns[]|preset, filters → file download (pdf/docx/xlsx/csv/json/html/md/txt/xml)
 *   GET  /bulk/students/columns         ?locale                                  → column catalog (labels, groups, required)
 *   POST /bulk/students/update  {ids:[], group_id|null}                  → move students to a group
 * University accounts act on the whole university; faculty accounts only on their own faculty.
 */
class BulkApiController extends Controller
{
    public function __construct(
        private StudentManagementService $management,
        private StudentImportExportService $io,
        private StudentRepository $students,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private StudentBulkService $bulk,
        private IdCardService $idCards
    ) {
    }

    private function scope(Request $request): ?array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');

        if ($role === 'university') {
            $user = User::find($userId);
            $university = $this->universities->getOrCreate($userId, (string) ($user->full_name ?? ''));
            return ['universityId' => $university->id, 'facultyId' => null, 'userId' => $userId];
        }
        if ($role === 'faculty') {
            $faculty = $this->faculties->findByUserId($userId);
            return $faculty ? ['universityId' => $faculty->university_id, 'facultyId' => (int) $faculty->id, 'userId' => $userId] : null;
        }
        return null;
    }

    private function locale(Request $request): string
    {
        return strtolower(substr((string) ($request->input('locale') ?: $request->input('lang') ?: 'ar'), 0, 2)) === 'en' ? 'en' : 'ar';
    }

    /** @return array<int,array<string,string>>|\Illuminate\Http\JsonResponse */
    private function readRows(Request $request)
    {
        $file = $request->file('csv_file') ?: $request->file('file');
        if (!$file || !$file->isValid()) {
            return $this->apiError('Validation failed.', ['file' => 'A .csv or .xlsx file is required.'], 422);
        }

        try {
            $rows = TabularFileReader::readAssoc($file->getRealPath(), strtolower($file->getClientOriginalExtension()));
        } catch (\Throwable $e) {
            return $this->apiError($e->getMessage() ?: 'Could not read the uploaded file.', null, 422);
        }
        if (empty($rows)) {
            return $this->apiError('The file has no data rows.', null, 422);
        }
        if (count($rows) > StudentImportExportService::MAX_IMPORT_ROWS) {
            return $this->apiError('Please import at most ' . StudentImportExportService::MAX_IMPORT_ROWS . ' rows at a time.', null, 422);
        }

        return $rows;
    }

    /** مصفوفة أرقام جاية كـ array أو JSON أو "1,2,3" (multipart). @return int[] */
    private function intList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }
        return array_values(array_unique(array_filter(array_map('intval', (array) $value))));
    }

    /** POST /bulk/students/import/preview — معاينة بدون كتابة أي حاجة. */
    public function studentsImportPreview(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can import students.', null, 403);
        }
        $rows = $this->readRows($request);
        if (!is_array($rows)) {
            return $rows;
        }
        @set_time_limit(120);

        return $this->apiSuccess($this->io->analyze($rows, $scope, $this->locale($request)), 'Import preview ready.');
    }

    public function studentsImport(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can import students.', null, 403);
        }
        $rows = $this->readRows($request);
        if (!is_array($rows)) {
            return $rows;
        }
        @set_time_limit(300);

        $summary = $this->io->import($rows, $scope, $this->locale($request), [
            'strict' => $request->boolean('strict', false),
            'send_email' => $request->boolean('send_email', false),
            'only_rows' => $this->intList($request->input('only_rows')),
        ]);

        return $this->apiSuccess($summary, $summary['aborted'] ? 'Nothing was imported — fix the rows with errors first.' : 'Import finished.');
    }

    /** GET /bulk/students/columns — كتالوج الأعمدة (للقالب واختيار أعمدة التصدير). */
    public function studentsColumns(Request $request)
    {
        if (!$this->scope($request)) {
            return $this->apiError('Only university or faculty accounts can use this.', null, 403);
        }

        return $this->apiSuccess($this->io->columnCatalog($this->locale($request)), 'Columns retrieved.');
    }

    private function tempPath(string $ext): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'uipe_students_' . bin2hex(random_bytes(8)) . '.' . $ext;
    }

    /** GET /bulk/students/import/template */
    public function studentsImportTemplate(Request $request)
    {
        if (!$this->scope($request)) {
            return $this->apiError('Only university or faculty accounts can import students.', null, 403);
        }
        $format = strtolower((string) $request->input('format', 'xlsx'));
        if (!in_array($format, ['csv', 'xlsx'], true)) {
            return $this->apiError('Validation failed.', ['format' => 'csv or xlsx'], 422);
        }
        $set = $request->input('set') === 'basic' ? 'basic' : 'full';
        $l = $this->locale($request);
        $d = $this->io->templateData($set, $l);

        $path = $this->tempPath($format);
        if ($format === 'csv') {
            CsvWriter::writeTable($path, $d['header'], $d['rows']);
        } else {
            SpreadsheetWriter::writeSheets($path, [
                ['name' => 'Students', 'header' => $d['header'], 'rows' => $d['rows']],
                ['name' => $l === 'ar' ? 'الإرشادات' : 'Guide', 'header' => $d['guide']['header'], 'rows' => $d['guide']['rows']],
            ], false);
        }

        return response()->download($path, 'students-import-template.' . $format, ['Content-Type' => ExportFileBuilder::mime($format)])->deleteFileAfterSend(true);
    }

    /** GET|POST /bulk/students/export */
    public function studentsExport(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can export students.', null, 403);
        }
        $format = strtolower((string) $request->input('format', 'xlsx'));
        if (!ExportFileBuilder::supports($format)) {
            return $this->apiError('Validation failed.', ['format' => 'Unsupported export format.'], 422);
        }
        $l = $this->locale($request);

        $ids = null;
        $exclude = StudentFilters::ints($request->input('exclude_ids'));
        if ($request->input('scope') === 'selected') {
            $ids = $this->intList($request->input('ids'));
            if (!$ids) {
                return $this->apiError('Validation failed.', ['ids' => 'Select at least one student.'], 422);
            }
        }

        $columns = $request->input('columns');
        if (is_string($columns)) {
            $columns = preg_split('/[\s,]+/', $columns, -1, PREG_SPLIT_NO_EMPTY);
        }
        $keys = $this->io->exportKeys(is_array($columns) ? $columns : null, $request->input('preset') === 'full' ? 'full' : 'basic');
        // PDF/DOCX صفحة ضيقة: أكتر من 10 أعمدة بتبقى غير مقروءة — الأعمدة الكاملة للـ xlsx/csv/json.
        if (in_array($format, ['pdf', 'docx'], true) && count($keys) > 10) {
            $keys = array_slice($keys, 0, 10);
        }

        // نفس فلاتر الشاشة بالظبط (قوائم + ناقص + كارنيه + GPA…) — ملف التصدير = اللي ظاهر قدامك.
        $filters = StudentFilters::fromRequest($request);

        @set_time_limit(300);
        try {
            if ($ids === null && $exclude) {
                $filters['exclude_ids'] = $exclude;
            }
            [$header, $rows, $count] = $this->io->exportData($scope, $filters, $ids, $keys, $l);
        } catch (\RuntimeException $e) {
            return $this->apiError($e->getMessage(), null, 422);
        }
        if ($count === 0) {
            return $this->apiError($l === 'ar' ? 'لا يوجد طلاب مطابقون للتصدير.' : 'No students match the export.', null, 404);
        }

        app()->setLocale($l);
        $path = $this->tempPath($format);
        try {
            ExportFileBuilder::write($format, $path, $l === 'ar' ? 'بيانات الطلاب' : 'Students', $header, $rows, $l === 'ar');
        } catch (\Throwable $e) {
            report($e);
            @unlink($path);
            return $this->apiError('Could not build the export file.', null, 500);
        }

        return response()->download($path, 'students-' . date('Ymd-His') . '.' . $format, ['Content-Type' => ExportFileBuilder::mime($format)])->deleteFileAfterSend(true);
    }

    public function studentsUpdate(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can update students.', null, 403);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('ids', [])))));
        if (!$ids) {
            return $this->apiError('Validation failed.', ['ids' => 'Select at least one student.'], 422);
        }
        // Faculty accounts can only touch students of their own faculty.
        $ids = array_values(array_filter($ids, fn ($id) => $this->students->findOwned($id, $scope['universityId'], $scope['facultyId'])));
        if (!$ids) {
            return $this->apiError('No matching students.', null, 404);
        }

        $groupId = $request->input('group_id');
        $groupId = ($groupId !== null && $groupId !== '') ? (int) $groupId : null;

        $result = $this->management->moveStudents($ids, $scope['universityId'], $scope['userId'], $groupId, (string) $request->input('locale', 'ar'));

        return $result['success']
            ? $this->apiSuccess(['moved' => count($ids)], $result['message'])
            : $this->apiError($result['message'], null, 422);
    }

    /** الهدف: ids صريحة أو «كل المطابقين للفلاتر ما عدا exclude_ids». */
    private function target(Request $request): array
    {
        $mode = $request->input('mode') === 'filter' ? 'filter' : 'ids';

        return $this->bulk->resolveTarget($this->scope($request) ?? [], [
            'mode' => $mode,
            'ids' => StudentFilters::ints($request->input('ids')),
            'filters' => $mode === 'filter' ? StudentFilters::fromRequest($request) : [],
            'exclude_ids' => StudentFilters::ints($request->input('exclude_ids')),
        ]);
    }

    /**
     * POST /bulk/students/apply — تعديل جماعي على المحدد أو كل المطابقين للفلاتر.
     * body: {mode:ids|filter, ids[], filters{}, exclude_ids[], changes{status,group_id,academic_year,current_semester,promote,faculty_id,department_id}, dry_run}
     * dry_run=true بيرجّع المعاينة (كام هيتغيّر) من غير كتابة.
     */
    public function studentsApply(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can update students.', null, 403);
        }
        $changes = $request->input('changes');
        if (!is_array($changes) || !$changes) {
            return $this->apiError('Validation failed.', ['changes' => 'Choose at least one change.'], 422);
        }
        $t = $this->target($request);
        if (!$t['ids']) {
            return $this->apiError('No matching students.', null, 404);
        }
        if ($t['capped']) {
            return $this->apiError('Too many students — narrow the filters (max ' . StudentBulkService::MAX_TARGET . ').', null, 422);
        }
        @set_time_limit(300);
        $res = $this->bulk->apply($scope, $t['ids'], $changes, $request->boolean('dry_run', true), $this->locale($request));

        return $res['success']
            ? $this->apiSuccess(($res['data'] ?? []) + ['targeted' => count($t['ids'])], $res['message'])
            : $this->apiError($res['message'], null, $res['code'] ?? 422);
    }

    /**
     * POST /bulk/students/id-cards — طلاب (محددين أو كل المطابقين للفلاتر) → إصدار الكروت الناقصة + IDs الجاهز للطباعة.
     * الواجهة بعدها بتبعت card_ids لـ POST /id-cards/print.
     */
    public function studentsIdCards(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can issue ID cards.', null, 403);
        }
        $t = $this->target($request);
        if (!$t['ids']) {
            return $this->apiError('No matching students.', null, 404);
        }
        $ids = array_slice($t['ids'], 0, 2000);
        $scope['role'] = $scope['facultyId'] !== null ? 'faculty' : 'university';
        @set_time_limit(300);
        $res = $this->idCards->prepare($scope, $ids, (string) $request->input('reason', 'new_year'), $request->boolean('include_printed'), $this->locale($request));

        if (!$res['success']) {
            return $this->apiError($res['message'] ?? 'Error', null, $res['code'] ?? 422);
        }
        $res['data']['targeted'] = count($t['ids']);
        $res['data']['truncated'] = count($t['ids']) > 2000;

        return $this->apiSuccess($res['data'], $res['message']);
    }
}
