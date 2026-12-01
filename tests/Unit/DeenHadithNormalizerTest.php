<?php

namespace Tests\Unit;

use App\Services\Deen\HadithImporter;
use App\Services\Deen\HadithNormalizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DeenHadithNormalizerTest extends TestCase
{
    private function api(): array
    {
        return [
            'metadata' => ['sections' => ['1' => 'كتاب الوحي', '2' => 'كتاب الإيمان']],
            'hadiths' => [
                ['hadithnumber' => 1, 'arabicnumber' => 1, 'text' => '<b>إنما الأعمال بالنيات</b>', 'grades' => [['name' => 'Al-Albani', 'grade' => 'Sahih']], 'reference' => ['book' => 1, 'hadith' => 1]],
                ['hadithnumber' => 2, 'arabicnumber' => 2, 'text' => 'حديث ثان', 'grades' => [['name' => 'Zubair Ali Zai', 'grade' => 'Hasan'], ['name' => 'Al-Albani', 'grade' => 'Daif']], 'reference' => ['book' => 2, 'hadith' => 1]],
                ['hadithnumber' => 3, 'arabicnumber' => 3, 'text' => 'من غير درجة', 'reference' => ['book' => 2, 'hadith' => 2]],
                ['hadithnumber' => 4, 'text' => '', 'reference' => ['book' => 2, 'hadith' => 3]],
            ],
        ];
    }

    public function test_hadith_api_format_books_numbers_and_skips(): void
    {
        $r = HadithNormalizer::normalize($this->api(), ['grader_priority' => ['الألباني', 'albani']]);
        $this->assertSame(3, $r['total']);
        $this->assertSame(1, $r['skipped']);
        $this->assertCount(2, $r['books']);
        $this->assertSame('كتاب الوحي', $r['books'][0]['title']);
        $this->assertSame('إنما الأعمال بالنيات', $r['books'][0]['hadiths'][0]['t']);
        $this->assertSame([1, 2, 3], array_merge(...array_map(fn ($b) => array_column($b['hadiths'], 'i'), $r['books'])));
        $this->assertSame('1', $r['books'][1]['hadiths'][0]['b']);
    }

    public function test_grades_are_taken_from_file_and_primary_follows_priority(): void
    {
        $r = HadithNormalizer::normalize($this->api(), ['grader_priority' => ['albani']]);
        $h = $r['books'][1]['hadiths'][0];
        $this->assertCount(2, $h['grades']);
        $this->assertSame('daif', $h['g']['k']);       // الألباني أولًا حسب الأولوية
        $this->assertSame('item', $h['g']['scope']);
        $this->assertArrayNotHasKey('g', $r['books'][1]['hadiths'][1]);   // مفيش درجة = مفيش حكم مؤلَّف
        $this->assertSame(2, $r['graded']);
    }

    public function test_collection_default_grade_is_marked_with_scope_collection(): void
    {
        $r = HadithNormalizer::normalize($this->api(), ['grade_default' => ['k' => 'sahih', 'by' => 'حكم عام']]);
        $h = $r['books'][1]['hadiths'][1];
        $this->assertSame('sahih', $h['g']['k']);
        $this->assertSame('collection', $h['g']['scope']);
        $this->assertSame('صحيح', $h['g']['l']);
    }

    public function test_grade_key_mapping(): void
    {
        $this->assertSame('sahih', HadithNormalizer::gradeKey('Sahih'));
        $this->assertSame('hasan', HadithNormalizer::gradeKey('Hasan Sahih'));
        $this->assertSame('daif', HadithNormalizer::gradeKey("Da'if"));
        $this->assertSame('mawdu', HadithNormalizer::gradeKey('Mawdu (fabricated)'));
        $this->assertSame('sahih', HadithNormalizer::gradeKey('صحيح'));
        $this->assertSame('other', HadithNormalizer::gradeKey('???'));
    }

    public function test_generic_list_format_with_takhrij(): void
    {
        $r = HadithNormalizer::normalize([['number' => '5', 'text' => 'نص', 'book' => 'الطهارة', 'takhrij' => 'رواه مسلم', 'grade' => 'صحيح']]);
        $h = $r['books'][0]['hadiths'][0];
        $this->assertSame('الطهارة', $r['books'][0]['title']);
        $this->assertSame('رواه مسلم', $h['tk']);
        $this->assertSame('sahih', $h['g']['k']);
    }

    public function test_empty_input_throws(): void
    {
        $this->expectException(RuntimeException::class);
        HadithNormalizer::normalize(['hadiths' => []]);
    }

    public function test_search_line_has_five_safe_columns(): void
    {
        $line = HadithImporter::searchLine(3, ['n' => '12', 't' => "إِنَّمَا|الْأَعْمَالُ\nبِالنِّيَّاتِ", 'g' => ['k' => 'sahih']]);
        $cols = explode('|', rtrim($line, "\n"));
        $this->assertCount(5, $cols);
        $this->assertSame(['3', '12', 's'], array_slice($cols, 0, 3));
        $this->assertStringContainsString('الاعمال', $cols[3]);
        $this->assertStringNotContainsString("\n", $cols[4]);
    }
}
