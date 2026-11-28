<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Export\ExportFileBuilder;
use App\Services\FileUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/v1/stored-files/reports/{name} — تحميل ملف تقرير/تصدير مولَّد.
 *
 * ملفات التقارير والتصديرات بقت في تخزين خاص (storage/app/private/uploads/reports) فمفيش رابط مباشر ليها على السيرفر.
 * الملف بيتسلّم بس لمستخدم مسجّل دخول وهو صاحبه (اللي ولّده)، أو أدمن. أي حد معاه الاسم بس من غير حساب بياخد 404.
 */
class StoredReportFileApiController extends Controller
{
    public function show(Request $request, string $name)
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,200}$/', $name) || str_contains($name, '..')) {
            return $this->apiError('File not found.', null, 404);
        }

        $dir = trim((string) config('upload.paths.reports', 'uploads/reports'), '/');
        $rel = $dir . '/' . $name;
        $userId = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');

        $owned = DB::table('data_exports')->where('file_path', $rel)->where('user_id', $userId)->exists()
            || DB::table('reports')->where('file_path', $rel)->where('generated_by', $userId)->exists();
        if (!$owned && $role !== 'admin') {
            return $this->apiError('File not found.', null, 404); // 404 مش 403: منكشفش وجود الملف
        }

        $full = FileUploadService::absolutePath($rel);
        if (!is_file($full)) {
            return $this->apiError('File not found.', null, 404);
        }

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        try {
            $mime = ExportFileBuilder::mime($ext);
        } catch (\Throwable $e) {
            $mime = 'application/octet-stream';
        }

        return response()->file($full, [
            'Content-Type'           => $mime,
            'Content-Disposition'    => 'attachment; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }
}
