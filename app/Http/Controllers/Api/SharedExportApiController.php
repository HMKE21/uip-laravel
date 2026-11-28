<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DataExport;
use App\Services\DataExportShareLink;
use App\Services\Export\ExportFileBuilder;
use App\Services\FileUploadService;
use Illuminate\Http\Request;

/**
 * الرابط العام لملف تصدير اتبعت بالإيميل (من غير تسجيل دخول) — شوف DataExportShareLink.
 *
 *   GET /api/v1/shared-exports/{token}        → بيانات الملف (الاسم/الصيغة/الحجم/تاريخ الانتهاء)
 *   GET /api/v1/shared-exports/{token}/file   → الملف نفسه (الفرونت بيعرضه أو بينزّله)
 *
 * أي خطأ (توكن غلط/منتهي/تصدير اتمسح/ملف مش موجود) بيرجّع نفس الـ 404 عشان منكشفش أي حاجة.
 */
class SharedExportApiController extends Controller
{
    public function show(Request $request, string $token)
    {
        $found = $this->resolve($token);
        if (!$found) {
            return $this->apiError('This link is invalid or has expired.', null, 404);
        }
        [$export, $full, $exp] = $found;

        return $this->apiSuccess([
            'filename'   => $this->downloadName($export),
            'label'      => $this->label($export),
            'format'     => strtolower((string) $export->format),
            'size'       => (int) @filesize($full),
            'expires_at' => date('c', $exp),
        ], 'OK');
    }

    public function file(Request $request, string $token)
    {
        $found = $this->resolve($token);
        if (!$found) {
            return $this->apiError('This link is invalid or has expired.', null, 404);
        }
        [$export, $full] = $found;

        $ext = strtolower((string) $export->format);
        try {
            $mime = ExportFileBuilder::mime($ext);
        } catch (\Throwable $e) {
            $mime = 'application/octet-stream';
        }
        $name = $this->downloadName($export);

        return response()->file($full, [
            'Content-Type'           => $mime,
            'Content-Disposition'    => 'attachment; filename="export.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }

    /** @return array{0:DataExport,1:string,2:int}|null */
    private function resolve(string $token): ?array
    {
        $v = DataExportShareLink::verify($token);
        if (!$v) {
            return null;
        }
        $export = DataExport::find($v['id']);
        if (!$export || $export->status !== 'completed' || !$export->file_path) {
            return null;
        }
        $full = FileUploadService::absolutePath((string) $export->file_path);
        if (!is_file($full)) {
            return null;
        }

        return [$export, $full, $v['exp']];
    }

    private function label(DataExport $export): string
    {
        $t = (string) $export->export_type;

        return $t === 'combined' ? 'Combined Export' : (DataAnalysisExportsApiController::TYPE_LABELS[$t] ?? \App\Services\DataExportService::TYPE_LABELS[$t] ?? $t);
    }

    private function downloadName(DataExport $export): string
    {
        $base = trim((string) preg_replace('~[\\\\/:*?"<>|\x00-\x1f]+~u', ' ', $this->label($export))) ?: 'export';

        return $base . '.' . strtolower((string) $export->format);
    }
}
