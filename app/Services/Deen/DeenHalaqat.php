<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 14: ثوابت الحلقات وقواعد انتقال الحالات (مكان واحد للخدمة والكنترولرات).
 *
 * حالة المعلّم : pending → approved | rejected ، approved ↔ suspended ، rejected/suspended → pending (إعادة تقديم / إعادة فتح)
 * حالة الحلقة  : draft → pending → published ↔ paused ، أي حالة → suspended (إيقاف طارئ من المراجع) ، archived نهائية.
 */
final class DeenHalaqat
{
    public const ATTACHABLE_TYPE = 'deen_halaqa';

    public const T_PENDING = 'pending';
    public const T_APPROVED = 'approved';
    public const T_REJECTED = 'rejected';
    public const T_SUSPENDED = 'suspended';
    public const TEACHER_STATUSES = [self::T_PENDING, self::T_APPROVED, self::T_REJECTED, self::T_SUSPENDED];

    public const H_DRAFT = 'draft';
    public const H_PENDING = 'pending';
    public const H_PUBLISHED = 'published';
    public const H_PAUSED = 'paused';
    public const H_SUSPENDED = 'suspended';
    public const H_ARCHIVED = 'archived';
    public const HALAQA_STATUSES = [self::H_DRAFT, self::H_PENDING, self::H_PUBLISHED, self::H_PAUSED, self::H_SUSPENDED, self::H_ARCHIVED];

    /** الحلقات اللي بتتحسب على حد المعلّم (مش المؤرشفة). */
    public const ACTIVE_FOR_TEACHER = [self::H_DRAFT, self::H_PENDING, self::H_PUBLISHED, self::H_PAUSED];

    /** الحقول الخاضعة للمراجعة الشرعية. تعديلها بعد النشر بيتخزّن في pending_content لحد الاعتماد. */
    public const REVIEWED_FIELDS = ['title', 'description', 'syllabus', 'sources', 'category', 'level', 'language'];

    public const TEACHER_REVIEWED_FIELDS = ['display_name', 'bio', 'qualifications'];

    /**
     * إجراءات المراجع. subject = teacher|halaqa. perm = الصلاحية على الـ route. note = السبب إجباري؟
     * (منطق الانتقال نفسه في DeenHalaqatReviewService لأن approve/reject بتتصرف مختلف لو في تعديل معلّق.)
     */
    public const REVIEW_ACTIONS = [
        'approve' => ['perm' => 'deen.review', 'note' => false],
        'reject'  => ['perm' => 'deen.review', 'note' => true],
        'suspend' => ['perm' => 'deen.review', 'note' => true],
        'reopen'  => ['perm' => 'deen.manage', 'note' => false],
    ];

    private static ?bool $ready = null;

    public static function enabled(): bool
    {
        return (bool) config('deen_halaqat.enabled', true);
    }

    public static function tablesReady(): bool
    {
        if (self::$ready === true) {
            return true;
        }
        $ok = Schema::hasTable('deen_halaqat') && Schema::hasTable('deen_halaqat_teachers')
            && Schema::hasTable('deen_halaqat_sessions') && Schema::hasTable('deen_halaqat_members')
            && Schema::hasTable('deen_halaqat_reports') && Schema::hasTable('deen_halaqat_revisions');
        if ($ok) {
            self::$ready = true; // مبنخزّنش false: الـ migration ممكن تشتغل بعدين في نفس الـ worker
        }

        return $ok;
    }

    /** نص من المستخدم: من غير وسوم HTML، مسافات متظبطة، بحد أقصى للطول. null لو فاضي. */
    public static function clean(?string $s, int $max): ?string
    {
        if ($s === null) {
            return null;
        }
        $s = str_replace(["\r\n", "\r"], "\n", strip_tags($s));
        $s = preg_replace("/[ \t]+/u", ' ', $s) ?? $s;
        $s = preg_replace("/\n{3,}/u", "\n\n", $s) ?? $s;
        $s = trim($s);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    /** escape لـ LIKE عشان % و _ في البحث يتعاملوا كحروف عادية. */
    public static function likeEscape(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    /** @return array<string,array{order:int,name_ar:string,name_en:string}> */
    public static function categories(): array
    {
        return (array) config('deen_halaqat.categories', []);
    }

    public static function limit(string $key, $default = null)
    {
        return config('deen_halaqat.limits.' . $key, $default);
    }
}
