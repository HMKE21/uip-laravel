<?php

namespace App\Services;

use App\Models\SupervisorStudentNote;
use App\Repositories\SupervisorStudentNoteRepository;

/**
 * منطق الملاحظات الخاصة للمشرفين على الطالب — الدفعة 3.
 *
 * الكنترولر بيفحص النطاق (الطالب داخل نطاق المشرف) + صلاحية view_student_details قبل ما ينادي هنا؛
 * الخدمة بتفرض قواعد المحتوى والملكية:
 *   - body: مطلوب بعد trim، مش أطول من SupervisorStudentNote::MAX_BODY.
 *   - القراءة: أي مشرف نطاقه بيغطي الطالب (الملاحظات داخلية بين المشرفين).
 *   - التعديل والمسح والتثبيت: كاتب الملاحظة نفسه بس (غير كده 403).
 *   - التثبيت: أقصى MAX_PINNED ملاحظة مثبّتة للطالب الواحد.
 *   - ملاحظة طالب تاني، أو id مش موجود = 404 (الـ repository بيقيّد بـ student_user_id).
 * مفيش إشعار لأي حد، ومفيش طريق إن الملاحظة توصل للطالب أو الفريق.
 * الـ audit بيسجّل الإنشاء/المسح (id الملاحظة بس، من غير نصها).
 *
 * الأخطاء: \RuntimeException بكود HTTP (403/404/422) — الكنترولر بيحوّلها لـ apiError.
 */
class SupervisorStudentNoteService
{
    public const MAX_PINNED = 5;

    public function __construct(
        private SupervisorStudentNoteRepository $notes,
        private AuditLogService $audit
    ) {
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function list(int $studentUserId, int $viewerUserId, int $limit = 100): array
    {
        return array_map(
            fn (array $row) => $this->presentRow($row, $viewerUserId),
            $this->notes->forStudent($studentUserId, $limit)
        );
    }

    /** @return array<string,mixed> */
    public function add(int $studentUserId, int $authorUserId, string $body, bool $pinned = false): array
    {
        $body = $this->cleanBody($body);

        if ($pinned) {
            $this->assertCanPinMore($studentUserId);
        }

        $note = $this->notes->create([
            'student_user_id' => $studentUserId,
            'author_user_id'  => $authorUserId,
            'body'            => $body,
            'pinned'          => $pinned,
        ]);

        $this->audit->record($authorUserId, 'supervisor.student_note.created', 'user', $studentUserId, null, [
            'note_id' => (int) $note->id, 'pinned' => $pinned,
        ]);

        return $this->presentModel($note, $authorUserId);
    }

    /** @return array<string,mixed> */
    public function edit(int $studentUserId, int $userId, int $noteId, string $body): array
    {
        $note = $this->ownedNote($studentUserId, $userId, $noteId);
        $note = $this->notes->updateBody($note, $this->cleanBody($body));

        return $this->presentModel($note, $userId);
    }

    /** @return array<string,mixed> */
    public function setPinned(int $studentUserId, int $userId, int $noteId, bool $pinned): array
    {
        $note = $this->ownedNote($studentUserId, $userId, $noteId);

        if ($pinned && !$note->pinned) {
            $this->assertCanPinMore($studentUserId);
        }
        if ((bool) $note->pinned !== $pinned) {
            $note = $this->notes->setPinned($note, $pinned);
        }

        return $this->presentModel($note, $userId);
    }

    public function delete(int $studentUserId, int $userId, int $noteId): void
    {
        $note = $this->ownedNote($studentUserId, $userId, $noteId);
        $this->notes->delete($note);

        $this->audit->record($userId, 'supervisor.student_note.deleted', 'user', $studentUserId, null, [
            'note_id' => $noteId,
        ]);
    }

    /** @return array{total:int,pinned:int} */
    public function counts(int $studentUserId): array
    {
        return [
            'total'  => $this->notes->countForStudent($studentUserId),
            'pinned' => $this->notes->pinnedCountForStudent($studentUserId),
        ];
    }

    private function ownedNote(int $studentUserId, int $userId, int $noteId): SupervisorStudentNote
    {
        $note = $this->notes->findForStudent($noteId, $studentUserId);
        if (!$note) {
            throw new \RuntimeException('Note not found.', 404);
        }
        if ((int) $note->author_user_id !== $userId) {
            throw new \RuntimeException('Only the author can modify this note.', 403);
        }

        return $note;
    }

    private function cleanBody(string $body): string
    {
        $body = trim($body);
        if ($body === '') {
            throw new \RuntimeException('Note text is required.', 422);
        }
        if (mb_strlen($body) > SupervisorStudentNote::MAX_BODY) {
            throw new \RuntimeException('Note is too long (max ' . SupervisorStudentNote::MAX_BODY . ' characters).', 422);
        }

        return $body;
    }

    private function assertCanPinMore(int $studentUserId): void
    {
        if ($this->notes->pinnedCountForStudent($studentUserId) >= self::MAX_PINNED) {
            throw new \RuntimeException('You can pin at most ' . self::MAX_PINNED . ' notes per student.', 422);
        }
    }

    /** @param array<string,mixed> $row */
    private function presentRow(array $row, int $viewerUserId): array
    {
        return [
            'id'             => (int) $row['id'],
            'body'           => $row['body'],
            'pinned'         => (bool) $row['pinned'],
            'author_user_id' => (int) $row['author_user_id'],
            'author_name'    => $row['author_name'] ?? null,
            'is_mine'        => (int) $row['author_user_id'] === $viewerUserId,
            'created_at'     => $row['created_at'],
            'updated_at'     => $row['updated_at'],
        ];
    }

    private function presentModel(SupervisorStudentNote $note, int $viewerUserId): array
    {
        $authorName = \Illuminate\Support\Facades\DB::table('users')->where('id', $note->author_user_id)->value('full_name');

        return $this->presentRow([
            'id'             => $note->id,
            'body'           => $note->body,
            'pinned'         => $note->pinned,
            'author_user_id' => $note->author_user_id,
            'author_name'    => $authorName,
            'created_at'     => $note->created_at?->toDateTimeString(),
            'updated_at'     => $note->updated_at?->toDateTimeString(),
        ], $viewerUserId);
    }
}
