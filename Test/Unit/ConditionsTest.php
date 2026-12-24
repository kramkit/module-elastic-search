<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Engine\Conditions;
use KramKit\ElasticSearch\Model\Engine\Plan;
use KramKit\ElasticSearch\Model\Engine\Query;
use KramKit\ElasticSearch\Model\RuleValidator;
use KramKit\ElasticSearch\Model\Studio\RuleCsv;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Model\Config;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class ConditionsTest extends TestCase
{
    public function testNestedConditionsChangeOnlyScoring(): void
    {
        $conditions = $this->conditions();
        $row = $this->rule("AND(OR(category_ids=12,23; color=4);\n NOT(kk_search_sales<10))");
        $body = ['query' => ['bool' => ['filter' => [['term' => ['visibility' => 4]]]]]];
        $plan = (new Plan($conditions))->resolve('pack', [$row], '');
        $search = (new Query())->apply($body, $plan, [
            'mode' => 'balanced', 'attributes' => '', 'prefix' => 0, 'fuzzy' => 0, 'stock' => 0, 'sku_contains' => 0,
            'fresh' => 0, 'bestsellers' => 0
        ]);
        $filter = ['bool' => ['filter' => [
            ['bool' => ['should' => [
                ['terms' => ['category_ids' => [12, 23]]],
                ['terms' => ['color' => [4]]]
            ], 'minimum_should_match' => 1]],
            ['bool' => ['must_not' => [['range' => ['kk_search_sales' => ['lt' => 10]]]]]]
        ]]];

        self::assertSame($body['query']['bool']['filter'], $search['query']['bool']['filter']);
        self::assertSame(
            [['filter' => $filter, 'weight' => 0.5]],
            $search['query']['bool']['should'][0]['function_score']['functions']
        );
    }

    public function testInvalidConditionsCannotContributePartialFilters(): void
    {
        $conditions = $this->conditions();
        foreach ([
            'OR(category_ids=12;)', 'OR(category_ids=12)', 'NOT(category_ids=12; color=4)',
            'AND(category_ids=12; OR(unknown=4; color=7))', 'NOT(created_at=20260101)',
            'category_ids=12 OR color=4', 'category_ids=12,', '_id=1', 'sku.keyword=12',
            '{"script":"x"}', 'category_ids=12; script=1', "category_ids=\x001", 'color>=4',
            'kk_search_created<20260230', 'kk_search_sales>1,2', 'kk_search_sales>2147483648',
            'category_ids=' . implode(',', range(1, 41)), 'NOT(NOT(NOT(NOT(NOT(category_ids=12)))))',
            'AND(' . implode(';', array_fill(0, 24, 'category_ids=12')) . ')',
            str_repeat(' ', 2048) . 'category_ids=12'
        ] as $value) {
            self::assertNull($conditions->filter($value), $value);
            $plan = (new Plan($conditions))->resolve('pack', [$this->rule($value)], '');
            self::assertSame([], $plan['conditions'], $value);
            self::assertSame([], $plan['rules'], $value);
        }
    }

    public function testLegacyTermsDatesAndNestedExpressionsRoundTripThroughCsv(): void
    {
        $conditions = $this->conditions();
        $validator = new RuleValidator($this->createStub(StoreManagerInterface::class), $conditions);
        $csv = new RuleCsv($validator);
        $rows = array_map(fn(string $value) => $validator->validate($this->rule($value)), [
            'color=004,23',
            'kk_search_created >= 20240229',
            "and(category_ids=12,23;\n NOT(color=4))"
        ]);

        self::assertSame(['terms' => ['color' => [4, 23]]], $conditions->filter($rows[0]['value']));
        self::assertSame(['range' => ['kk_search_created' => ['gte' => 20240229]]], $conditions->filter($rows[1]['value']));
        self::assertSame($rows, $csv->import($csv->export($rows)));
    }

    public function testCsvRejectsInvalidConditionWithRecordNumber(): void
    {
        $validator = new RuleValidator($this->createStub(StoreManagerInterface::class), $this->conditions());
        $csv = new RuleCsv($validator);
        $row = $validator->validate($this->rule('category_ids=12'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('CSV record 3. Enter valid indexed product conditions');
        $csv->import($csv->export([$row, ['value' => 'NOT(unknown=7)'] + $row]));
    }

    private function conditions(): Conditions
    {
        $color = $this->createStub(Attribute::class);
        $color->method('getAttributeId')->willReturn(42);
        $color->method('getFrontendInput')->willReturn('select');
        $color->method('getBackendType')->willReturn('int');
        $color->method('getIsFilterable')->willReturn(1);

        $config = $this->createStub(Config::class);
        $config->method('getAttribute')->willReturnMap([['catalog_product', 'color', $color]]);
        return new Conditions($config);
    }

    private function rule(string $value): array
    {
        return [
            'name' => 'Product condition',
            'store_id' => 0,
            'is_active' => 1,
            'priority' => 0,
            'match_type' => 'all',
            'phrase' => '',
            'action' => 'bury_filter',
            'value' => $value,
            'weight' => 5
        ];
    }
}
