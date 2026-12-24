<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Engine\Plan;
use KramKit\ElasticSearch\Model\Engine\Query;
use PHPUnit\Framework\TestCase;

final class QueryFeaturesTest extends TestCase
{
    public function testSynonymGroupsExpandFromEitherSideWithoutRewritingOtherRules(): void
    {
        $resolver = new Plan();
        $rules = [
            $this->rule('equivalent', 'Sling Bag', 'Shoulder Bag, Crossbody'),
            $this->rule('synonym', 'crossbody', 'Handbag')
        ];
        $fromPhrase = $resolver->resolve('small sling bag', $rules, '');
        self::assertSame('small sling bag', $fromPhrase['effective']);
        self::assertSame(['small shoulder bag', 'small crossbody'], $fromPhrase['synonyms']);
        self::assertSame(
            ['small shoulder bag', 'small sling bag', 'small handbag'],
            $resolver->resolve('small CROSSBODY', $rules, '')['synonyms']
        );
        self::assertContains(
            ['match_phrase' => ['name' => ['query' => 'small crossbody', 'boost' => 4.0]]],
            $this->textClauses($this->apply($fromPhrase))
        );
    }

    public function testSynonymAndStopWordSensitivityAreIndependent(): void
    {
        $resolver = new Plan();
        $rules = [$this->rule('synonym', 'Pack', 'Bag'), $this->rule('stop', 'FOR', '', 'exact')];
        $insensitive = $resolver->resolve('pack for trail', $rules, '');
        self::assertSame('pack trail', $insensitive['effective']);
        self::assertSame(['bag trail'], $insensitive['synonyms']);

        $sensitive = $resolver->resolve('Pack for trail', $rules, '', true, true);
        self::assertSame('pack for trail', $sensitive['effective']);
        self::assertSame(['bag for trail'], $sensitive['synonyms']);
        self::assertSame([], $resolver->resolve('pack FOR trail', $rules, '', true, false)['synonyms']);
        self::assertSame('pack trail', $resolver->resolve('Pack FOR trail', $rules, '', true, true)['effective']);
    }

    public function testConditionalWeightsAndSearchWithinRespectNativeFiltersAndExplicitSorting(): void
    {
        $nativeFilter = ['term' => ['visibility' => 4]];
        $body = [
            'query' => ['bool' => ['should' => [], 'filter' => [$nativeFilter]]],
            'sort' => [['price_0_1' => 'asc']],
            'aggs' => ['categories' => ['terms' => ['field' => 'category_ids']]]
        ];
        $plan = (new Plan())->resolve('pack', [
            $this->rule('boost_filter', '', 'category_ids=12,23', 'all', 15),
            $this->rule('bury_filter', 'pack', 'color=7', 'exact', 5)
        ], '');
        $plan['within'] = 'water resistant';
        $result = $this->apply($plan, ['stock_last' => 1], $body);

        self::assertSame($body['sort'], $result['sort']);
        self::assertSame($body['aggs'], $result['aggs']);
        $bool = $result['query']['bool'];
        self::assertSame($nativeFilter, $bool['filter'][0]);
        $within = $bool['filter'][1]['bool'];
        self::assertSame(1, $within['minimum_should_match']);
        self::assertSame('water resistant', $within['should'][0]['match']['_search']['query']);
        self::assertSame('100%', $within['should'][0]['match']['_search']['minimum_should_match']);
        self::assertSame([
            ['filter' => ['terms' => ['category_ids' => [12, 23]]], 'weight' => 4],
            ['filter' => ['terms' => ['color' => [7]]], 'weight' => 0.5]
        ], $bool['should'][0]['function_score']['functions']);
    }

    public function testChildSkuAndIdentifierUseExactAndCompactKeywords(): void
    {
        $plan = (new Plan())->resolve('ŽT-01', [], '');
        $matches = $this->textClauses($this->apply($plan, ['child_sku' => 1, 'identifiers' => 'gtin']));
        foreach (['kk_search_child_sku', 'kk_search_identifier'] as $field) {
            self::assertContains(['term' => [$field => ['value' => 'žt-01', 'boost' => 130]]], $matches);
        }
        foreach (['kk_search_child_compact', 'kk_search_identifier_compact'] as $field) {
            self::assertContains(['term' => [$field => ['value' => 'žt01', 'boost' => 80]]], $matches);
            self::assertContains(['prefix' => [$field => ['value' => 'žt01', 'boost' => 7]]], $matches);
        }
        $disabled = $this->textClauses($this->apply($plan));
        self::assertSame([], $this->clausesFor($disabled, 'term', 'kk_search_child_sku'));
        self::assertSame([], $this->clausesFor($disabled, 'term', 'kk_search_identifier'));
    }

    public function testCategoryWeightAndAnalyzerUseTheMappedText(): void
    {
        $plan = (new Plan())->resolve('Œuf', [], '');
        $matches = $this->textClauses($this->apply($plan, [
            'mappings' => 'œ => oe', 'category_weight' => 11, 'attributes' => 'name:7:all'
        ]));
        self::assertSame('œuf', $this->clausesFor($matches, 'match', '_search')[0]['query']);
        self::assertSame('oeuf', $this->clausesFor($matches, 'match', 'kk_search_normalized')[0]['query']);
        $category = $this->clausesFor($matches, 'match', 'kk_search_category')[0];
        self::assertSame('oeuf', $category['query']);
        self::assertSame(11.0, $category['boost']);
        $name = $this->clausesFor($matches, 'match', 'name')[0];
        self::assertSame(7.0, $name['boost']);
        self::assertSame('100%', $name['minimum_should_match']);

        $plain = $this->textClauses($this->apply($plan));
        self::assertSame([], $this->clausesFor($plain, 'match', 'kk_search_category'));
        self::assertSame([], $this->clausesFor($plain, 'match', 'kk_search_normalized'));
        $analyzed = $this->textClauses($this->apply($plan, ['analyzer' => 'whitespace']));
        self::assertSame('œuf', $this->clausesFor($analyzed, 'match', 'kk_search_normalized')[0]['query']);
    }

    public function testMappedCodeMatchesCanonicalChildSkuAndIdentifier(): void
    {
        $plan = (new Plan())->resolve('ŒT-01', [], '');
        $clauses = $this->textClauses($this->apply($plan, [
            'child_sku' => 1, 'identifiers' => 'mpn', 'mappings' => 'œ => oe'
        ]));
        foreach (['kk_search_child_sku', 'kk_search_identifier'] as $field) {
            $values = array_column($this->clausesFor($clauses, 'term', $field), 'value');
            self::assertContains('œt-01', $values);
            self::assertContains('oet-01', $values);
        }
        foreach (['kk_search_child_compact', 'kk_search_identifier_compact'] as $field) {
            $values = array_column($this->clausesFor($clauses, 'term', $field), 'value');
            self::assertContains('œt01', $values);
            self::assertContains('oet01', $values);
        }
    }

    public function testWildcardAndFuzzyClausesRequireTheirConfiguredBoundaries(): void
    {
        $settings = [
            'attributes' => "name:8:prefix\nbrand:3:suffix",
            'partial_type' => 'contains', 'partial_min' => 5, 'fuzzy' => 1, 'fuzzy_min' => 6,
            'sku_contains' => 1
        ];
        $resolver = new Plan();
        $tooShort = $this->textClauses($this->apply($resolver->resolve('abc', [], ''), $settings));
        self::assertSame([], array_column($tooShort, 'wildcard'));
        self::assertSame([], array_column($this->clausesFor($tooShort, 'match', 'name'), 'fuzziness'));

        $partial = $this->textClauses($this->apply($resolver->resolve('abcde', [], ''), $settings));
        self::assertSame('*abcde*', $this->clausesFor($partial, 'wildcard', 'name')[0]['value']);
        self::assertSame('*abcde', $this->clausesFor($partial, 'wildcard', 'brand')[0]['value']);
        self::assertSame('*abcde*', $this->clausesFor($partial, 'wildcard', 'kk_search_compact')[0]['value']);
        self::assertSame([], array_column($this->clausesFor($partial, 'match', 'name'), 'fuzziness'));

        $fuzzy = $this->textClauses($this->apply($resolver->resolve('abcdef', [], ''), $settings));
        self::assertSame(['AUTO:6,9'], array_column($this->clausesFor($fuzzy, 'match', 'name'), 'fuzziness'));
        $literal = $this->textClauses($this->apply($resolver->resolve('abc*de', [], ''), $settings));
        self::assertSame([], $this->clausesFor($literal, 'wildcard', 'name'));
    }

    public function testQuotedPhrasesSkipExpansionAndKeepExactCodeMatches(): void
    {
        $plan = (new Plan())->resolve('"Trail Pack"', [$this->rule('synonym', 'pack', 'Bag')], 'trail');
        self::assertSame('trail pack', $plan['effective']);
        self::assertSame([], $plan['synonyms']);
        $matches = $this->textClauses($this->apply($plan, [
            'attributes' => 'name:8:fuzzy', 'category_weight' => 4, 'child_sku' => 1, 'sku_contains' => 1, 'fuzzy' => 1
        ]));
        self::assertSame('trail pack', $this->clausesFor($matches, 'match_phrase', 'name')[0]['query']);
        self::assertSame('trail pack', $this->clausesFor($matches, 'match_phrase', 'kk_search_category')[0]['query']);
        self::assertSame('trail pack', $this->clausesFor($matches, 'term', 'kk_search_child_sku')[0]['value']);
        self::assertSame([], array_column($matches, 'wildcard'));
        self::assertSame([], array_column($matches, 'prefix'));
        self::assertSame([], array_column($matches, 'match'));
    }

    public function testQuotedZeroRemainsASearchableLiteral(): void
    {
        $plan = (new Plan())->resolve('"0"', [], '');
        self::assertTrue($plan['quoted']);
        self::assertSame('0', $plan['effective']);
    }

    public function testMappingCannotSubmitAnEmptyTextClause(): void
    {
        $plan = (new Plan())->resolve('Œ', [], '');
        $matches = $this->textClauses($this->apply($plan, ['mappings' => 'œ =>', 'category_weight' => 5]));
        self::assertSame('œ', $this->clausesFor($matches, 'match', '_search')[0]['query']);
        foreach (['kk_search_normalized', 'kk_search_category'] as $field) {
            foreach ($this->clausesFor($matches, 'match', $field) as $clause) {
                self::assertNotSame('', trim($clause['query']));
            }
        }
    }

    private function rule(string $action, string $phrase, string $value, string $type = 'contains', int $weight = 10): array
    {
        return ['name' => $action, 'action' => $action, 'phrase' => $phrase, 'value' => $value,
            'match_type' => $type, 'weight' => $weight];
    }

    private function apply(array $plan, array $settings = [], array $body = []): array
    {
        return (new Query())->apply($body ?: ['query' => ['bool' => ['should' => []]]], $plan, $settings + [
            'mode' => 'balanced', 'attributes' => '', 'prefix' => 1, 'sku_contains' => 0, 'fuzzy' => 0,
            'stock' => 0, 'fresh' => 0, 'bestsellers' => 0
        ]);
    }

    private function textClauses(array $body): array
    {
        return $body['query']['bool']['should'][0]['bool']['should'];
    }

    private function clausesFor(array $matches, string $clause, string $field): array
    {
        return array_column(array_column($matches, $clause), $field);
    }
}
