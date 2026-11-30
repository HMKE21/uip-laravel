<?php

namespace Tests\Unit;

use App\Services\Deen\AdhkarNormalizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DeenAdhkarNormalizerTest extends TestCase
{
    public function test_list_format_is_normalized_with_kinds_and_ids(): void
    {
        $out = AdhkarNormalizer::normalize([
            ['id' => 1, 'category' => 'أذكار الصباح والمساء', 'array' => [['id' => 1, 'text' => 'ذكر أول', 'count' => '٣']]],
            ['id' => 2, 'category' => 'أذكار النوم', 'array' => [['text' => 'ذكر النوم', 'count' => 1, 'reference' => 'مرجع']]],
        ]);
        $this->assertCount(2, $out);
        $this->assertSame('morning-evening', $out[0]['kind']);
        $this->assertSame('morning-evening', $out[0]['id']);
        $this->assertSame(3, $out[0]['items'][0]['count']);
        $this->assertSame('sleep', $out[1]['id']);
        $this->assertSame('sleep-1', $out[1]['items'][0]['id']);
        $this->assertSame('مرجع', $out[1]['items'][0]['reference']);
    }

    public function test_object_format_and_alternate_field_names(): void
    {
        $out = AdhkarNormalizer::normalize(['عنوان عام' => [['content' => 'نص', 'count' => '2', 'description' => 'فضل']]]);
        $this->assertSame('general', $out[0]['kind']);
        $this->assertSame('c1', $out[0]['id']);
        $this->assertSame(2, $out[0]['items'][0]['count']);
        $this->assertSame('فضل', $out[0]['items'][0]['virtue']);
    }

    public function test_count_is_clamped_and_html_is_stripped_but_letters_kept(): void
    {
        $this->assertSame(1, AdhkarNormalizer::count('بدون رقم'));
        $this->assertSame(1000, AdhkarNormalizer::count(99999));
        $this->assertSame(7, AdhkarNormalizer::count('٧ مرات'));
        $this->assertSame("سطر1\nسطر2", AdhkarNormalizer::clean('<b>سطر1</b><br/>سطر2'));
    }

    public function test_empty_or_unreadable_input_throws(): void
    {
        $this->expectException(RuntimeException::class);
        AdhkarNormalizer::normalize([['category' => 'فارغة', 'array' => []]]);
    }
}
