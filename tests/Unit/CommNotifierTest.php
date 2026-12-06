<?php

namespace Tests\Unit;

use App\Services\Comms\CommNotifier;
use App\Services\Comms\CommUserPreferences;
use App\Services\Comms\SmsText;
use Tests\TestCase;

class CommNotifierTest extends TestCase
{
    public function test_sms_category_mapping(): void
    {
        $this->assertSame('exams', CommNotifier::smsCategoryFor('exam_starts_soon', 'general'));
        $this->assertSame('exams', CommNotifier::smsCategoryFor('exam_deadline_approaching', 'general'));
        $this->assertSame('fees', CommNotifier::smsCategoryFor('fee_overdue', 'general'));
        $this->assertSame('security', CommNotifier::smsCategoryFor('login_new_device', 'security'));
        $this->assertSame('projects', CommNotifier::smsCategoryFor('project_approved', 'projects'));
        $this->assertSame('projects', CommNotifier::smsCategoryFor('review_note', 'general'));
        $this->assertSame('university', CommNotifier::smsCategoryFor('announcement', 'university'));
        // مش مؤهّل للـ SMS: رسائل الشات وغيرها.
        $this->assertNull(CommNotifier::smsCategoryFor('message', 'messages'));
        $this->assertNull(CommNotifier::smsCategoryFor('feed_post', 'general'));
        $this->assertNull(CommNotifier::smsCategoryFor('feedback_received', 'general'));
        $this->assertNull(CommNotifier::smsCategoryFor('account_status', 'general'));
    }

    public function test_purpose_for_category(): void
    {
        $this->assertSame('security', CommNotifier::purposeFor('security'));
        $this->assertSame('exams', CommNotifier::purposeFor('exams'));
        $this->assertSame('fees', CommNotifier::purposeFor('fees'));
        $this->assertSame('notify', CommNotifier::purposeFor('projects'));
        $this->assertSame('notify', CommNotifier::purposeFor('university'));
    }

    public function test_sms_text_is_trimmed_and_short(): void
    {
        $long = str_repeat('كلمة طويلة جدا ', 60);
        $t = CommNotifier::smsTextFor('امتحان قريب', $long, 'ar');
        $this->assertStringStartsWith('UIPE: امتحان قريب', $t);
        $this->assertLessThanOrEqual((int) config('comms.notify.sms_max_chars', 200), mb_strlen($t));
        $this->assertLessThanOrEqual((int) config('comms.sms.max_segments', 4), SmsText::measure($t)['segments']);

        $this->assertSame('UIPE: Hello', CommNotifier::smsTextFor("Hello\n ", null, 'en'));
    }

    public function test_mode_has_sms(): void
    {
        $this->assertFalse(CommNotifier::modeHasSms('email'));
        foreach (['sms', 'both', 'email_then_sms', 'sms_then_email'] as $m) {
            $this->assertTrue(CommNotifier::modeHasSms($m));
        }
    }

    public function test_critical_purposes_default(): void
    {
        $this->assertTrue(CommNotifier::isCritical('security'));
        $this->assertTrue(CommNotifier::isCritical('account_lock'));
        $this->assertFalse(CommNotifier::isCritical('fees'));
    }

    public function test_priority_rank_ordering(): void
    {
        $this->assertLessThan(CommUserPreferences::priorityRank('high'), CommUserPreferences::priorityRank('normal'));
        $this->assertLessThan(CommUserPreferences::priorityRank('urgent'), CommUserPreferences::priorityRank('high'));
    }
}
