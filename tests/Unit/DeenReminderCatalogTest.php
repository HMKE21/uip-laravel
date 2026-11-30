<?php

namespace Tests\Unit;

use App\Services\Deen\DeenReminderCatalog;
use PHPUnit\Framework\TestCase;

class DeenReminderCatalogTest extends TestCase
{
    private function item(array $o = []): array
    {
        return $o + ['id' => 'adhkar_morning', 'group' => 'adhkar', 'kind' => 'daily', 'icon' => 'sun', 'time' => '05:30',
            'days' => [0, 1, 2, 3, 4, 5, 6], 'link' => '', 'requires' => null, 'available' => true,
            'title_ar' => 'أ', 'title_en' => 'A', 'body_ar' => 'ب', 'body_en' => 'B'];
    }

    public function test_valid_item_passes_and_daily_gets_all_days(): void
    {
        $c = new DeenReminderCatalog(['enabled' => true, 'items' => [$this->item(['days' => []])]]);
        $this->assertCount(1, $c->items());
        $this->assertSame([0, 1, 2, 3, 4, 5, 6], $c->items()[0]['days']);
    }

    public function test_invalid_items_are_dropped_not_fatal(): void
    {
        $c = new DeenReminderCatalog(['enabled' => true, 'items' => [
            $this->item(['id' => 'Bad Id']),
            $this->item(['id' => 'bad_time', 'time' => '25:99']),
            $this->item(['id' => 'bad_link', 'link' => '../../admin']),
            $this->item(['id' => 'bad_link2', 'link' => 'https://evil.test']),
            $this->item(['id' => 'weekly_no_days', 'kind' => 'weekly', 'days' => []]),
            $this->item(['id' => 'no_title', 'title_en' => '']),
            $this->item(['id' => 'ok_one', 'kind' => 'weekly', 'days' => [5, 5, 9, -1], 'link' => 'quran/surah/18']),
            'junk',
        ]]);
        $ids = array_column($c->items(), 'id');
        $this->assertSame(['ok_one'], $ids);
        $this->assertSame([5], $c->items()[0]['days']);
    }

    public function test_duplicate_ids_keep_the_first(): void
    {
        $c = new DeenReminderCatalog(['enabled' => true, 'items' => [$this->item(['title_en' => 'First']), $this->item(['title_en' => 'Second'])]]);
        $this->assertCount(1, $c->items());
        $this->assertSame('First', $c->items()[0]['title_en']);
    }

    public function test_requires_marks_item_unavailable(): void
    {
        $c = new DeenReminderCatalog(['enabled' => true, 'items' => [$this->item(['id' => 'prayer_before', 'requires' => 'prayer_times', 'available' => true])]]);
        $this->assertFalse($c->items()[0]['available']);
        $this->assertSame('prayer_times', $c->items()[0]['requires']);
    }

    public function test_disabled_returns_no_items(): void
    {
        $c = new DeenReminderCatalog(['enabled' => false, 'items' => [$this->item()]]);
        $this->assertSame([], $c->items());
        $this->assertFalse($c->toArray()['enabled']);
    }

    public function test_limits_are_clamped_and_version_changes_with_content(): void
    {
        $a = new DeenReminderCatalog(['enabled' => true, 'limits' => ['max_custom' => 9999, 'min_gap_minutes' => 0], 'items' => [$this->item()]]);
        $this->assertSame(50, $a->limits()['max_custom']);
        $this->assertSame(1, $a->limits()['min_gap_minutes']);
        $b = new DeenReminderCatalog(['enabled' => true, 'items' => [$this->item(['title_en' => 'Changed'])]]);
        $this->assertNotSame($a->version(), $b->version());
    }

    public function test_smart_items_stay_soon_until_flag_then_open(): void
    {
        $prayer = $this->item(['id' => 'prayer_before', 'schedule' => 'prayer', 'smart' => true, 'requires' => 'prayer_times', 'available' => false, 'offset_minutes' => -10, 'prayers' => ['fajr', 'bogus']]);
        $white = $this->item(['id' => 'white_days', 'kind' => 'weekly', 'days' => [], 'schedule' => 'hijri', 'smart' => true, 'requires' => 'hijri', 'available' => false, 'hijri_days' => [12, 13, 99], 'hijri_except' => [[12, 12], [13, 1]]]);
        $off = new DeenReminderCatalog(['enabled' => true, 'items' => [$prayer, $white]]);
        $this->assertFalse($off->items()[0]['available']);
        $this->assertFalse($off->items()[1]['available']);

        $on = new DeenReminderCatalog(['enabled' => true, 'smart_schedules' => true, 'items' => [$prayer, $white]]);
        $items = $on->items();
        $this->assertTrue($items[0]['available']);
        $this->assertNull($items[0]['requires']);
        $this->assertSame(['fajr'], $items[0]['prayers']);
        $this->assertSame(-10, $items[0]['offset_minutes']);
        $this->assertTrue($items[1]['available']);
        $this->assertSame([12, 13], $items[1]['hijri_days']);
        $this->assertSame([[12, 12], [13, 1]], $items[1]['hijri_except']);
        $this->assertNotSame($off->version(), $on->version());
    }

    public function test_bad_smart_schedule_is_dropped(): void
    {
        $c = new DeenReminderCatalog(['enabled' => true, 'items' => [
            $this->item(['id' => 'a_bad_offset', 'schedule' => 'prayer', 'offset_minutes' => 30]),
            $this->item(['id' => 'b_no_days', 'schedule' => 'hijri', 'hijri_days' => []]),
            $this->item(['id' => 'c_unknown', 'schedule' => 'lunar']),
        ]]);
        $this->assertSame([], $c->items());
    }
}
