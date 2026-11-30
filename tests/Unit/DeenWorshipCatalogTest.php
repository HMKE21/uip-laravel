<?php

namespace Tests\Unit;

use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenWorshipCatalog;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DeenWorshipCatalogTest extends TestCase
{
    /** @return array<string,mixed> */
    private function base(): array
    {
        return [
            'groups' => [['id' => 'fard', 'title_ar' => 'ص', 'title_en' => 'P']],
            'items' => [
                ['id' => 'fajr', 'group' => 'fard', 'kind' => 'check', 'jamaa' => true, 'title_ar' => 'الفجر', 'title_en' => 'Fajr'],
                ['id' => 'pages', 'group' => 'fard', 'kind' => 'count', 'max' => 604, 'unit' => 'page', 'title_ar' => 'صفحات', 'title_en' => 'Pages'],
            ],
            'goals' => ['suggestions' => [['id' => 'g1', 'item' => 'pages', 'period' => 'daily', 'target' => 5, 'title_ar' => 'خمس']]],
            'khatma' => ['presets' => [['id' => 'one-month', 'days' => 30, 'title_ar' => 'شهر']]],
        ];
    }

    private function mutate(callable $f): array
    {
        $c = $this->base();
        $f($c);

        return $c;
    }

    public function test_the_shipped_config_is_valid(): void
    {
        $cfg = require __DIR__ . '/../../config/deen_content.php';
        $d = DeenWorshipCatalog::normalize($cfg['worship']);
        $this->assertNotEmpty($d['items']);
        $this->assertSame(604, $d['khatma']['total_pages']);
        $ids = array_column($d['items'], 'id');
        $this->assertSame(array_unique($ids), $ids);
        foreach (['fajr', 'dhuhr', 'asr', 'maghrib', 'isha'] as $p) {
            $this->assertContains($p, $ids);
        }
    }

    public function test_valid_base_normalizes_with_defaults(): void
    {
        $d = DeenWorshipCatalog::normalize($this->base());
        $this->assertSame([0, 1, 2, 3, 4, 5, 6], $d['items'][0]['days']);
        $this->assertTrue($d['items'][0]['jamaa']);
        $this->assertSame('page', $d['items'][1]['unit']);
        $this->assertSame(['daily', 'weekly', 'monthly'], $d['goals']['periods']);
        $this->assertSame(1, $d['khatma']['min_days']);
    }

    public function test_target_rules(): void
    {
        $check = ['kind' => 'check'];
        $count = ['kind' => 'count', 'max' => 604];
        $this->assertTrue(DeenWorshipCatalog::targetOk($check, 'daily', 1));
        $this->assertFalse(DeenWorshipCatalog::targetOk($check, 'daily', 2));
        $this->assertTrue(DeenWorshipCatalog::targetOk($check, 'weekly', 7));
        $this->assertFalse(DeenWorshipCatalog::targetOk($check, 'weekly', 8));
        $this->assertTrue(DeenWorshipCatalog::targetOk($check, 'monthly', 31));
        $this->assertTrue(DeenWorshipCatalog::targetOk($count, 'daily', 604));
        $this->assertFalse(DeenWorshipCatalog::targetOk($count, 'daily', 605));
        $this->assertFalse(DeenWorshipCatalog::targetOk($count, 'daily', 0));
        $this->assertFalse(DeenWorshipCatalog::targetOk($count, 'yearly', 5));
    }

    /** @dataProvider badConfigs */
    public function test_invalid_configs_are_rejected(callable $f): void
    {
        $this->expectException(RuntimeException::class);
        DeenWorshipCatalog::normalize($this->mutate($f));
    }

    /** @return array<string,array{0:callable}> */
    public static function badConfigs(): array
    {
        return [
            'duplicate item id'     => [function (&$c) { $c['items'][1]['id'] = 'fajr'; }],
            'unknown group'         => [function (&$c) { $c['items'][0]['group'] = 'nope'; }],
            'bad item id'           => [function (&$c) { $c['items'][0]['id'] = 'Bad Id'; }],
            'count without unit'    => [function (&$c) { unset($c['items'][1]['unit']); }],
            'count max too large'   => [function (&$c) { $c['items'][1]['max'] = 999999; }],
            'bad kind'              => [function (&$c) { $c['items'][0]['kind'] = 'text'; }],
            'bad day'               => [function (&$c) { $c['items'][0]['days'] = [7]; }],
            'empty days'            => [function (&$c) { $c['items'][0]['days'] = []; }],
            'no items'              => [function (&$c) { $c['items'] = []; }],
            'goal unknown item'     => [function (&$c) { $c['goals']['suggestions'][0]['item'] = 'zzz'; }],
            'goal bad period'       => [function (&$c) { $c['goals']['suggestions'][0]['period'] = 'yearly'; }],
            'goal check > days'     => [function (&$c) { $c['goals']['suggestions'][0] = ['id' => 'g', 'item' => 'fajr', 'period' => 'daily', 'target' => 2, 'title_ar' => 'x']; }],
            'khatma no presets'     => [function (&$c) { $c['khatma']['presets'] = []; }],
            'khatma preset too long' => [function (&$c) { $c['khatma']['presets'][0]['days'] = 5000; }],
            'khatma bad season'     => [function (&$c) { $c['khatma']['presets'][0]['season'] = 'hajj'; }],
            'bad backfill'          => [function (&$c) { $c['log']['backfill_days'] = 9999; }],
        ];
    }

    public function test_domain_key_for_the_worship_source(): void
    {
        $this->assertSame(DeenDomains::TOOLS, DeenDomains::ofKey(DeenDomains::TOOLS_WORSHIP));
        $this->assertSame('tools-worship', DeenDomains::TOOLS_WORSHIP);
    }
}
