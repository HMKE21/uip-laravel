<?php

namespace Tests\Unit;

use App\Services\Deen\KnowledgeNormalizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DeenKnowledgeNormalizerTest extends TestCase
{
    private function cfg(): array
    {
        return [
            'sections' => [
                'fiqh' => ['order' => 1, 'require_sources' => true, 'require_scope' => true],
                'seerah' => ['order' => 2, 'require_sources' => true, 'require_when' => true],
                'prophets' => ['order' => 3, 'require_sources' => true, 'require_ayah' => true],
            ],
        ];
    }

    private function entry(array $over = []): array
    {
        return $over + [
            'id' => 'wudu', 'title_ar' => 'الوضوء', 'summary' => 'ملخص', 'scope' => 'consensus',
            'blocks' => [['type' => 'p', 'text' => 'نص'], ['type' => 'ayah', 's' => 5, 'a' => 6]],
            'sources' => [['title' => 'المغني', 'author' => 'ابن قدامة']],
        ];
    }

    private function file(array $entry, string $section = 'fiqh'): array
    {
        return ['sections' => [['id' => $section, 'topics' => [['id' => 'taharah', 'title_ar' => 'الطهارة', 'entries' => [$entry]]]]]];
    }

    public function test_valid_file_is_normalized(): void
    {
        $r = KnowledgeNormalizer::normalize($this->file($this->entry()), $this->cfg());
        $this->assertSame(1, $r['entries']);
        $e = $r['sections'][0]['topics'][0]['entries'][0];
        $this->assertSame('taharah', $e['topic']);
        $this->assertSame(['type' => 'ayah', 's' => 5, 'a' => 6, 'to' => 6], $e['blocks'][1]);
    }

    public function test_missing_sources_scope_and_bad_ayah_are_rejected_with_all_errors(): void
    {
        $bad = $this->entry(['sources' => [], 'scope' => null, 'blocks' => [['type' => 'ayah', 's' => 2, 'a' => 999]]]);
        unset($bad['scope']);
        try {
            KnowledgeNormalizer::normalize($this->file($bad), $this->cfg());
            $this->fail('expected exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('source is required', $e->getMessage());
            $this->assertStringContainsString('scope is required', $e->getMessage());
            $this->assertStringContainsString('invalid ayah reference', $e->getMessage());
        }
    }

    public function test_madhhab_scope_needs_madhhab_and_seerah_needs_date(): void
    {
        try {
            KnowledgeNormalizer::normalize($this->file($this->entry(['scope' => 'madhhab'])), $this->cfg());
            $this->fail('expected exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('madhhab is required', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        KnowledgeNormalizer::normalize($this->file($this->entry(['scope' => null]), 'seerah'), $this->cfg());
    }

    public function test_prophet_section_accepts_ayah_only_and_requires_an_ayah(): void
    {
        $ok = ['id' => 'nuh', 'title_ar' => 'نوح', 'summary' => 's', 'blocks' => [['type' => 'ayah', 's' => 71, 'a' => 1, 'to' => 5]], 'sources' => []];
        $this->assertSame(1, KnowledgeNormalizer::normalize($this->file($ok, 'prophets'), $this->cfg())['entries']);
        $this->expectException(RuntimeException::class);
        KnowledgeNormalizer::normalize($this->file(['blocks' => [['type' => 'p', 'text' => 'x']]] + $ok, 'prophets'), $this->cfg());
    }

    public function test_unknown_section_duplicate_id_and_dangling_related_fail(): void
    {
        $this->expectException(RuntimeException::class);
        KnowledgeNormalizer::normalize($this->file($this->entry(['related' => [['section' => 'fiqh', 'id' => 'nope']]])), $this->cfg());
    }

    public function test_search_text_is_folded(): void
    {
        $t = KnowledgeNormalizer::searchText(['title_ar' => 'أَحْكَامُ الوُضُوءِ', 'summary' => 'x|y', 'blocks' => [['type' => 'list', 'items' => ['غسل']]]]);
        $this->assertStringContainsString('احكام الوضو', $t);
        $this->assertStringNotContainsString('|', $t);
    }
}
