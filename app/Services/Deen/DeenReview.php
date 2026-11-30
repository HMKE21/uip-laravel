<?php

namespace App\Services\Deen;

/** حالات المراجعة الشرعية وقواعد الانتقال بينها. مكان واحد للقواعد عشان الخدمة والأمر والكنترولر يمشوا على نفس الشيء. */
final class DeenReview
{
    public const DRAFT = 'draft';
    public const IN_REVIEW = 'in_review';
    public const APPROVED = 'approved';
    public const SUSPENDED = 'suspended';

    public const ALL = [self::DRAFT, self::IN_REVIEW, self::APPROVED, self::SUSPENDED];

    /**
     * الإجراء => from (الحالات المسموحة)، to (الحالة الجديدة)، perm (الصلاحية المطلوبة على الـ route)، note (الملاحظة إجبارية؟)
     *
     * submit  : مسودة → قيد المراجعة (deen.manage)
     * approve : قيد المراجعة → معتمد (deen.review)
     * reject  : قيد المراجعة → مسودة، مع سبب (deen.review)
     * suspend : أي حالة غير موقوفة → موقوف، مع سبب (deen.review) — إيقاف طارئ
     * reopen  : موقوف → قيد المراجعة (deen.manage)
     */
    public const ACTIONS = [
        'submit'  => ['from' => [self::DRAFT], 'to' => self::IN_REVIEW, 'perm' => 'deen.manage', 'note' => false],
        'approve' => ['from' => [self::IN_REVIEW], 'to' => self::APPROVED, 'perm' => 'deen.review', 'note' => false],
        'reject'  => ['from' => [self::IN_REVIEW], 'to' => self::DRAFT, 'perm' => 'deen.review', 'note' => true],
        'suspend' => ['from' => [self::DRAFT, self::IN_REVIEW, self::APPROVED], 'to' => self::SUSPENDED, 'perm' => 'deen.review', 'note' => true],
        'reopen'  => ['from' => [self::SUSPENDED], 'to' => self::IN_REVIEW, 'perm' => 'deen.manage', 'note' => false],
    ];

    /** يوحّد أي قيمة قديمة (pending_review من F2) أو غريبة على حالة صحيحة. */
    public static function normalize(?string $status): string
    {
        $s = strtolower(trim((string) $status));

        return in_array($s, self::ALL, true) ? $s : self::DRAFT;
    }
}
