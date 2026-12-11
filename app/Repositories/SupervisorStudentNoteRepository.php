<?php

namespace App\Repositories;

use App\Models\SupervisorStudentNote;
use Illuminate\Support\Facades\DB;

/**
 * Data access لجدول `supervisor_student_notes` — الدفعة 3.
 *
 * كل الدوال بتتحدد بـ student_user_id (users.id بتاع الطالب)، فمفيش طريق لقراءة/تعديل ملاحظة
 * طالب تاني بمجرد تخمين id الملاحظة. فحص النطاق والصلاحية بيحصل في الكنترولر قبل ما نوصل هنا.
 */
class SupervisorStudentNoteRepository
{
    /**
     * ملاحظات الطالب: المثبّتة الأول، وبعدها الأحدث. مدموجة مع اسم الكاتب.
     * @return array<int,array<string,mixed>>
     */
    public function forStudent(int $studentUserId, int $limit = 100): array
    {
        return DB::table('supervisor_student_notes as n')
            ->leftJoin('users as u', 'u.id', '=', 'n.author_user_id')
            ->where('n.student_user_id', $studentUserId)
            ->select('n.id', 'n.student_user_id', 'n.author_user_id', 'n.body', 'n.pinned', 'n.created_at', 'n.updated_at', 'u.full_name as author_name')
            ->orderByDesc('n.pinned')
            ->orderByDesc('n.created_at')
            ->orderByDesc('n.id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    public function findForStudent(int $id, int $studentUserId): ?SupervisorStudentNote
    {
        return SupervisorStudentNote::where('id', $id)->where('student_user_id', $studentUserId)->first();
    }

    public function create(array $data): SupervisorStudentNote
    {
        return SupervisorStudentNote::create($data);
    }

    public function updateBody(SupervisorStudentNote $note, string $body): SupervisorStudentNote
    {
        $note->body = $body;
        $note->save();

        return $note;
    }

    public function setPinned(SupervisorStudentNote $note, bool $pinned): SupervisorStudentNote
    {
        $note->pinned = $pinned;
        $note->save();

        return $note;
    }

    public function delete(SupervisorStudentNote $note): void
    {
        $note->delete();
    }

    public function countForStudent(int $studentUserId): int
    {
        return SupervisorStudentNote::where('student_user_id', $studentUserId)->count();
    }

    public function pinnedCountForStudent(int $studentUserId): int
    {
        return SupervisorStudentNote::where('student_user_id', $studentUserId)->where('pinned', true)->count();
    }
}
