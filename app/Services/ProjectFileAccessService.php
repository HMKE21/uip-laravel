<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectFile;
use App\Repositories\ProjectFileRepository;
use App\Repositories\ProjectRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * حماية ملفات المشروع: مستوى الوصول (everyone|team|staff) + باسورد اختياري + تخزين خاص.
 * الملف المقيّد (مستوى غير everyone أو عليه باسورد) بيتخزّن تحت storage/app/private
 * وبيتحمّل بس من GET /projects/{id}/files/{fileId}/download بعد فحص الصلاحية والباسورد.
 */
class ProjectFileAccessService
{
    public const PUBLIC_CATEGORY  = 'research-projects';
    public const PRIVATE_CATEGORY = 'research-projects-private';

    public function __construct(
        private ProjectRepository $projects,
        private ProjectFileRepository $files,
        private ProjectPermissionService $perm,
        private AuditLogService $auditLog
    ) {
    }

    /** @return array{access_level:string,password_hash:?string,password_hint:?string,is_private:bool} */
    public function normalize(array $opts): array
    {
        $level = (string) ($opts['access_level'] ?? 'everyone');
        if (!in_array($level, ProjectPermissionService::FILE_LEVELS, true)) {
            $level = 'everyone';
        }
        $password = trim((string) ($opts['password'] ?? ''));
        if ($password !== '' && mb_strlen($password) < 4) {
            throw new \RuntimeException('File password must be at least 4 characters.');
        }
        return [
            'access_level'  => $level,
            'password_hash' => $password !== '' ? Hash::make($password) : null,
            'password_hint' => $password !== '' ? mb_substr(trim((string) ($opts['password_hint'] ?? '')), 0, 190) ?: null : null,
            'is_private'    => $level !== 'everyone' || $password !== '',
        ];
    }

    public function categoryFor(bool $isPrivate): string
    {
        return $isPrivate ? self::PRIVATE_CATEGORY : self::PUBLIC_CATEGORY;
    }

    /**
     * تغيير مستوى/باسورد ملف (كل نسخ العائلة). المالك أو رافع الملف أو مشرف رسمي.
     * $password: null = سيبه زي ما هو، '' مع $clearPassword=true = شيل الباسورد، نص = ضبط باسورد جديد.
     */
    public function updateAccess(string $uuid, int $userId, $fileId, string $level, ?string $password, ?string $hint, bool $clearPassword): ProjectFile
    {
        $project = $this->projects->findByUuid($uuid);
        $file = $project ? $this->files->findForProject($fileId, $project->id) : null;
        if (!$project || !$file) {
            throw new \RuntimeException('File not found.');
        }
        if (!$this->perm->canManageFile($project, $file, $userId)) {
            throw new \RuntimeException('Only the owner, the uploader or the supervisor can change file access.');
        }
        if (!in_array($level, ProjectPermissionService::FILE_LEVELS, true)) {
            throw new \RuntimeException('Invalid access level.');
        }
        if ($password !== null && $password !== '' && mb_strlen($password) < 4) {
            throw new \RuntimeException('File password must be at least 4 characters.');
        }

        $rootId = $file->root_file_id ?: $file->id;
        $family = ProjectFile::where('project_id', $project->id)
            ->where(function ($q) use ($rootId) {
                $q->where('id', $rootId)->orWhere('root_file_id', $rootId);
            })->get();

        $hash = $file->password_hash;
        $newHint = $file->password_hint;
        if ($clearPassword) {
            $hash = null;
            $newHint = null;
        } elseif ($password !== null && $password !== '') {
            $hash = Hash::make($password);
            $newHint = $hint !== null ? (mb_substr(trim($hint), 0, 190) ?: null) : $newHint;
        } elseif ($hint !== null && $hash) {
            $newHint = mb_substr(trim($hint), 0, 190) ?: null;
        }
        $makePrivate = $level !== 'everyone' || $hash !== null;

        DB::transaction(function () use ($family, $level, $hash, $newHint, $makePrivate) {
            foreach ($family as $row) {
                if ((bool) $row->is_private !== $makePrivate && $row->file_path) {
                    $row->file_path = $this->moveStored((string) $row->file_path, $makePrivate);
                }
                $row->access_level = $level;
                $row->password_hash = $hash;
                $row->password_hint = $newHint;
                $row->is_private = $makePrivate;
                $row->save();
            }
        });

        $this->auditLog->record($userId, 'project.file_access', 'Project', $project->id, null, ['file_id' => $file->id, 'level' => $level, 'password' => $hash !== null]);

        return $this->files->findForProject($file->id, $project->id);
    }

    /**
     * فحص التحميل. بيرجّع [file, absolutePath] أو بيرمي RuntimeException:
     * code 404 مش موجود/مش مسموح، 401 محتاج باسورد، 403 باسورد غلط.
     * @return array{0:ProjectFile,1:string}
     */
    public function authorizeDownload(string $uuid, $fileId, int $userId, string $role, ?string $password): array
    {
        $project = $this->projects->findByUuid($uuid);
        $file = $project ? $this->files->findForProject($fileId, $project->id) : null;
        // مفيش تفرقة بين "مش موجود" و"مش مسموح" عشان مانكشفش وجود الملف.
        if (!$project || !$file || !$this->perm->canAccessFile($project, $file, $userId, $role)) {
            throw new \RuntimeException('File not found.', 404);
        }
        if (!empty($file->password_hash)) {
            $bypass = (int) $project->owner_id === $userId || (int) $file->uploaded_by === $userId;
            if (!$bypass) {
                if ($password === null || $password === '') {
                    throw new \RuntimeException('This file is password protected.', 401);
                }
                if (!Hash::check($password, (string) $file->password_hash)) {
                    $this->auditLog->record($userId, 'project.file_bad_password', 'Project', $project->id, null, ['file_id' => $file->id]);
                    throw new \RuntimeException('Wrong file password.', 403);
                }
            }
        }
        $abs = FileUploadService::absolutePath((string) $file->file_path);
        $this->auditLog->record($userId, 'project.file_download', 'Project', $project->id, null, ['file_id' => $file->id]);

        return [$file, $abs];
    }

    /** ينقل الملف فعليًا بين public/ و storage/app/private ويرجّع المسار النسبي الجديد. */
    private function moveStored(string $relative, bool $toPrivate): string
    {
        $from = $toPrivate ? 'uploads/' . self::PUBLIC_CATEGORY . '/' : 'uploads/' . self::PRIVATE_CATEGORY . '/';
        $to   = $toPrivate ? 'uploads/' . self::PRIVATE_CATEGORY . '/' : 'uploads/' . self::PUBLIC_CATEGORY . '/';
        $rel = ltrim($relative, '/');
        if (strpos($rel, $from) !== 0) {
            return $relative; // مسار قديم مش بنمط المشروع: منلمسوش
        }
        $newRel = $to . substr($rel, strlen($from));
        $src = FileUploadService::absolutePath($rel);
        $dstDir = FileUploadService::diskDir(dirname($newRel));
        if (!is_file($src)) {
            throw new \RuntimeException('Stored file is missing on the server.');
        }
        if (!is_dir($dstDir) && !@mkdir($dstDir, 0775, true) && !is_dir($dstDir)) {
            throw new \RuntimeException('Could not prepare the file destination.');
        }
        $dst = $dstDir . '/' . basename($newRel);
        if (!@copy($src, $dst)) {
            throw new \RuntimeException('Could not move the file.');
        }
        \App\Support\UploadMirror::push($newRel, $dst);
        app(FileUploadService::class)->delete($rel);

        return $newRel;
    }
}
