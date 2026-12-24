<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Engine\Plan;
use KramKit\ElasticSearch\Model\Engine\Query;
use KramKit\ElasticSearch\Model\Index\Dictionary;
use KramKit\ElasticSearch\Model\Index\Mapping;
use PHPUnit\Framework\TestCase;

final class DictionaryTest extends TestCase
{
    private const WORDS = "green tea => 緑茶 | 녹차 | 綠茶 | 绿茶\nelectric kettle => 電気ケトル | 전기 주전자\n電気ポット\ntea";

    public function testAliasesRecognizeWholeTermsAcrossScriptsAndInsideUnspacedNames(): void
    {
        $dictionary = Dictionary::fromConfig(self::WORDS);
        foreach (['green TEA', '緑茶', '녹차', '綠茶', '绿茶'] as $alias) {
            self::assertSame(['terms' => ['green tea'], 'rest' => ''], $dictionary->match($alias));
        }
        self::assertSame(['terms' => ['green tea'], 'rest' => '有機 セット'], $dictionary->match('有機緑茶セット'));
        self::assertSame(['terms' => ['electric kettle'], 'rest' => 'ステンレス mini'], $dictionary->match('ステンレス電気ケトルmini'));
        self::assertSame(['terms' => ['電気ポット'], 'rest' => 'ステンレス'], $dictionary->match('ステンレス電気ポット'));
        self::assertSame(['terms' => [], 'rest' => 'teapot'], $dictionary->match('teapot'));
        self::assertSame(['terms' => ['tea'], 'rest' => '試飲'], $dictionary->match('tea試飲'));
        self::assertSame(['terms' => ['green tea'], 'rest' => ''], $dictionary->match('green tea, 緑茶!'));
        self::assertSame(['type' => 'keyword'], (new Mapping())->getFields()['kk_search_dictionary']);
    }

    public function testDictionaryRejectsBadRowsWithoutAllowingLiteralSyntaxOrCascades(): void
    {
        $dictionary = Dictionary::fromConfig(implode("\n", [
            'café => 喫茶店',
            'another => 喫茶店 | 茶館',
            'broken => .*',
            '茶器 => ||',
            '123 => 茶杯',
            'espresso => 456',
            'coffee => 咖啡'
        ]));
        self::assertSame(['terms' => ['café'], 'rest' => ''], $dictionary->match("CAFE\u{0301}"));
        self::assertSame(['terms' => ['café'], 'rest' => ''], $dictionary->match('喫茶店'));
        self::assertSame(['terms' => [], 'rest' => '茶館'], $dictionary->match('茶館'));
        self::assertSame(['terms' => [], 'rest' => 'broken 茶器 茶杯 espresso 456'], $dictionary->match('broken 茶器 茶杯 espresso 456'));
        self::assertSame(['terms' => ['coffee'], 'rest' => ''], $dictionary->match('咖啡'));
    }

    public function testLargeDictionaryStillRecognizesFinalAllowedRow(): void
    {
        $lines = [];
        for ($entry = 0; $entry < 128; $entry++) {
            $line = 'name' . $entry . ' => ';
            $aliases = [];
            for ($alias = 0; $alias < 8; $alias++) {
                $aliases[] = 'v' . $entry . 'x' . $alias;
            }
            $lines[] = $line . implode(' | ', $aliases);
        }
        $dictionary = Dictionary::fromConfig(implode("\n", $lines) . "\nignored => 磁器");
        self::assertSame(['terms' => ['name127'], 'rest' => ''], $dictionary->match('v127x7'));
        self::assertSame(['terms' => [], 'rest' => '磁器'], $dictionary->match('磁器'));
        $oversized = Dictionary::fromConfig(self::WORDS . str_repeat(' ', 16384));
        self::assertSame(['terms' => [], 'rest' => '緑茶'], $oversized->match('緑茶'));
    }

    public function testQueryUsesEffectiveTextAndRequiresAllDictionaryTermsPlusResidual(): void
    {
        $plan = (new Plan())->resolve('for 녹차 電気ケトル ceramic', [], 'for');
        $plan['budget'] = ['range' => ['lte' => 80.0]];
        $original = ['term' => ['visibility' => 4]];
        $search = (new Query())->apply(
            ['query' => ['bool' => ['filter' => [$original]]]],
            $plan,
            $this->settings(['currency_rate' => 2.0, 'price_field' => 'price_0_1'])
        );

        $bool = $search['query']['bool'];
        self::assertSame([$original, ['range' => ['price_0_1' => ['lte' => 40.0]]]], $bool['filter']);
        $clauses = $bool['should'][0]['bool']['should'];
        self::assertSame('녹차 電気ケトル ceramic', $clauses[0]['match']['_search']['query']);
        $filters = $clauses[1]['constant_score']['filter']['bool']['filter'];
        self::assertSame(['term' => ['kk_search_dictionary' => 'green tea']], $filters[0]);
        self::assertSame(['term' => ['kk_search_dictionary' => 'electric kettle']], $filters[1]);
        self::assertSame('ceramic', $filters[2]['bool']['should'][0]['match']['_search']['query']);
    }

    public function testQuotedPhraseAndDisabledDictionaryKeepExistingQueries(): void
    {
        $query = new Query();
        $resolver = new Plan();
        $request = ['query' => ['bool' => ['should' => []]]];
        $phrase = $resolver->resolve('"green tea"', [], '');
        $regular = $resolver->resolve('green tea', [], '');
        $off = $this->settings(['dictionary' => '']);
        self::assertSame($query->apply($request, $phrase, $off), $query->apply($request, $phrase, $this->settings()));
        self::assertSame(
            $query->apply($request, $regular, $this->settings(['mode' => 'phrase', 'dictionary' => ''])),
            $query->apply($request, $regular, $this->settings(['mode' => 'phrase']))
        );
        self::assertSame(
            $query->apply($request, $regular, $off),
            $query->apply($request, $regular, array_diff_key($off, ['dictionary' => true]))
        );
    }

    private function settings(array $overrides = []): array
    {
        return $overrides + [
            'dictionary' => self::WORDS,
            'mode' => 'all',
            'attributes' => '',
            'prefix' => false,
            'fuzzy' => false,
            'sku_contains' => false,
            'stock' => false,
            'fresh' => false,
            'bestsellers' => false
        ];
    }
}
