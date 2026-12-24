<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Engine\Budget;
use KramKit\ElasticSearch\Model\Engine\Plan;
use KramKit\ElasticSearch\Model\Engine\Query;
use KramKit\ElasticSearch\Model\Engine\Similarity;
use KramKit\ElasticSearch\Model\Engine\Spelling;
use KramKit\ElasticSearch\Model\Engine\Text;
use KramKit\ElasticSearch\Model\RuleValidator;
use PHPUnit\Framework\TestCase;

final class EngineTest extends TestCase
{
    private function rule(string $action, string $value, string $key = 'bag', string $type = 'contains'): array
    {
        return ['name' => $action, 'action' => $action, 'value' => $value, 'phrase' => $key, 'match_type' => $type, 'weight' => 80];
    }

    public function testRewriteDoesNotLoopAndStopWordsNeverEraseTheQuery(): void
    {
        $resolver = new Plan();
        $rules = [
            $this->rule('replace', 'tote'),
            $this->rule('replace', 'bag', 'tote'),
            $this->rule('synonym', 'sack, backpack'),
            $this->rule('stop', '', 'the', 'exact')
        ];
        $plan = $resolver->resolve('THE summer Bag', $rules, '');
        self::assertSame('summer tote', $plan['effective']);
        self::assertSame(['summer sack', 'summer backpack'], $plan['synonyms']);
        self::assertSame('the', $resolver->resolve('the', $rules, '')['effective']);
        self::assertSame('the bag', $resolver->resolve('"The bag"', $rules, '')['effective']);
        self::assertSame('0', $resolver->resolve('0', [], '')['effective']);
    }

    public function testPromotionConflictsAndExplicitExclusions(): void
    {
        $plan = (new Plan())->resolve('bag', [
            $this->rule('pin', 'P2, P1, P3'), $this->rule('pin', 'P1'),
            $this->rule('exclude', 'p2'), $this->rule('bury', 'P3'), $this->rule('boost', 'P3'),
            $this->rule('banner', 'First'), $this->rule('banner', 'Second'),
            $this->rule('redirect', '//example.org'), $this->rule('redirect', '/sale/bags.html')
        ], '');
        self::assertSame(['p1', 'p3'], $plan['pins']);
        self::assertSame(-80, $plan['boosts']['p3']);
        self::assertSame('First', $plan['banner']);
        self::assertSame('sale/bags.html', $plan['redirect']);
    }

    public function testStoreLocalDestinationsOnly(): void
    {
        foreach (['//example.net', 'https://example.net', '\\host', 'a?u=b', '../x', '%2Ffoo', 'catalogsearch/result/', 'foo#end'] as $path) {
            self::assertFalse(RuleValidator::isPath($path), $path);
        }
        self::assertTrue(RuleValidator::isPath('/été/sacs.html'));
    }

    public function testNativeFiltersAndSortingSurviveEnrichment(): void
    {
        $body = [
            'query' => ['bool' => ['should' => [['match' => ['name' => 'bag']]],
                'must' => [['terms' => ['visibility' => [3, 4]]]], 'filter' => [['range' => ['price_0_1' => ['lte' => 50]]]],
                'must_not' => [['term' => ['category_ids' => 100]]]]],
            'sort' => [['price_0_1' => 'asc']], 'aggs' => ['test' => ['terms' => ['field' => 'category_ids']]],
            'from' => 2, 'size' => 8
        ];
        $plan = (new Plan())->resolve('bag', [$this->rule('pin', 'ABC'), $this->rule('exclude', 'DEF')], '');
        $result = (new Query())->apply($body, $plan, [
            'mode' => 'all', 'prefix' => 1, 'fuzzy' => 1, 'stock' => 1, 'sku_contains' => 0,
            'attributes' => "name:8:prefix\nsku:10:phrase", 'fresh' => 2, 'bestsellers' => 0
        ]);
        foreach (['sort', 'aggs', 'from', 'size'] as $key) {
            self::assertSame($body[$key], $result[$key]);
        }
        foreach (['must', 'filter'] as $key) {
            self::assertSame($body['query']['bool'][$key], $result['query']['bool'][$key]);
        }
        self::assertSame($body['query']['bool']['must_not'][0], $result['query']['bool']['must_not'][0]);
        self::assertSame(['def'], $result['query']['bool']['must_not'][1]['bool']['should'][0]['terms']['kk_search_sku']);
        self::assertSame(1, $result['query']['bool']['minimum_should_match']);
    }

    public function testInternationalTextAndSpelling(): void
    {
        self::assertSame('café', Text::key("  CAFE\u{0301}   "));
        self::assertSame('商品500', Text::compact('商品-50/0'));
        $spelling = new Spelling();
        self::assertSame('trail', $spelling->suggest('trial', ['Red Trail Running']));
        self::assertSame('école', $spelling->suggest('écolle', ['École']));
        self::assertSame('', $spelling->suggest('trai', ['Trail']));
        self::assertSame('', $spelling->suggest('x500', ['X600']));
    }

    public function testCorrectionsConsiderNamesBeyondTheFirstLongTitle(): void
    {
        $spelling = new Spelling();
        $longName = str_repeat('Walking ', 32);
        self::assertSame('trail', $spelling->suggest('trial', [$longName, 'Trail Backpack']));
        self::assertSame('', $spelling->suggest('trial', ['Trail', $longName, 'Trial Pack']));
    }

    public function testTrailingBudgetsOnly(): void
    {
        $parser = new Budget();
        self::assertSame(['lt' => 46.5], $parser->parse('shoes under 46,50')['range']);
        self::assertSame(['gte' => 12.0, 'lte' => 23.0], $parser->parse('shoes between 12 and 23')['range']);
        self::assertSame('under armour', $parser->parse('under armour over 12')['text']);
        foreach (['under 10', 'coat under 12 and 14', 'ski between 30 and 20', 'shoe under 1,000', 'under armour'] as $literal) {
            self::assertNull($parser->parse($literal));
        }
    }

    public function testVectorRankingAndThreshold(): void
    {
        $feed = ['products' => ['A' => [1, 0], 'B' => [3, 4], 'C' => [-2, 0]], 'queries' => ['Summer' => [2, 0]]];
        $nearest = (new Similarity())->build($feed, 0.5, 2);
        self::assertSame([['sku' => 'a', 'score' => 1.0], ['sku' => 'b', 'score' => 0.6]], $nearest['summer']);
        self::assertCount(1, (new Similarity())->build($feed, 0.9, 3)['summer']);
    }

    public function testInconsistentVectorsFailBeforePublishing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Similarity())->build(['products' => ['A' => [1, 0]], 'queries' => ['x' => [1, 0, 0]]], 0.1, 5);
    }
}
