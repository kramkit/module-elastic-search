<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

use KramKit\ElasticSearch\Model\Index\Dictionary;
use KramKit\ElasticSearch\Model\Index\Normalizer;

/** Only the text branch is changed. All Magento filters and aggregation definitions stay in place. */
final class Query
{
    public function apply(array $body, array $plan, array $settings): array
    {
        $bool = &$body['query']['bool'];
        $term = $plan['effective'];
        $mode = $plan['quoted'] ? 'phrase' : $settings['mode'];
        $minimum = match ($mode) {
            'all' => '100%',
            'any' => '1',
            default => '2<-25%'
        };
        $phrase = $mode === 'phrase';
        $length = mb_strlen($term);
        $prefix = !$phrase && $settings['prefix'] && $length >= ($settings['partial_min'] ?? 2);
        $fuzzyMin = $settings['fuzzy_min'] ?? 4;
        $fuzzy = !$phrase && $settings['fuzzy'] && $length >= $fuzzyMin && substr_count($term, ' ') < 10;
        $normalized = !empty($settings['mappings']) ? Normalizer::apply($term, $settings['mappings']) : $term;
        $normalized = trim($normalized) === '' ? $term : $normalized;
        $matches = [$this->match('_search', $term, $phrase ? 'phrase' : 'match', 1, $minimum)];
        if ($normalized !== $term || !empty($settings['mappings']) || ($settings['analyzer'] ?? 'default') !== 'default') {
            $matches[] = $this->match('kk_search_normalized', $normalized, $phrase ? 'phrase' : 'match', 5, $minimum);
        }
        if (!$phrase && !empty($settings['dictionary'])) {
            $dictionary = Dictionary::fromConfig($settings['dictionary']);
            foreach (array_unique([$normalized, $term]) as $candidate) {
                $match = $dictionary->match($candidate);
                if ($match['terms'] !== []) {
                    $matches[] = $this->dictionaryMatch($match['terms'], $match['rest'], $minimum);
                    break;
                }
            }
        }
        if (!empty($settings['category_weight'])) {
            $matches[] = $this->match('kk_search_category', $normalized, $phrase ? 'phrase' : 'match', $settings['category_weight'], $minimum);
        }
        foreach ($this->attributes($settings['attributes']) as [$field, $weight, $type]) {
            if ($phrase && $type !== 'exact') {
                $type = 'phrase';
            }
            if ($type === 'prefix') {
                $type = $settings['partial_type'] ?? 'prefix';
            }
            if (in_array($type, ['prefix', 'suffix', 'contains'], true) && !$prefix) {
                $type = 'match';
            }
            if (in_array($type, ['suffix', 'contains'], true)) {
                if ($length >= 4 && preg_match('/^[\p{L}\p{N}]+$/uD', $term)) {
                    $matches[] = ['wildcard' => [$field => [
                        'value' => '*' . $term . ($type === 'contains' ? '*' : ''), 'boost' => $weight
                    ]]];
                    continue;
                }
                $type = 'match';
            }
            if ($type === 'fuzzy' && $fuzzy) {
                $matches[] = $this->fuzzy($field, $term, $weight, $fuzzyMin);
                continue;
            }
            $operator = match ($type) {
                'all' => '100%', 'any' => '1', default => $minimum
            };
            $matches[] = $this->match($field, $term, $type, $weight, $operator);
        }
        foreach ($plan['synonyms'] as $alternative) {
            $matches[] = $this->match('_search', $alternative, $phrase ? 'phrase' : 'match', 1.5, $minimum);
            $matches[] = $this->match('name', $alternative, 'phrase', 4, $minimum);
        }
        $matches[] = ['constant_score' => ['filter' => $this->sku([$term]), 'boost' => 150]];
        $codes = [];
        if (!empty($settings['child_sku'])) {
            $codes['kk_search_child_sku'] = 'kk_search_child_compact';
        }
        if (!empty($settings['identifiers'])) {
            $codes['kk_search_identifier'] = 'kk_search_identifier_compact';
        }
        $compact = Text::compact($term);
        foreach ($codes as $raw => $stripped) {
            $matches[] = ['term' => [$raw => ['value' => $term, 'boost' => 130]]];
            if ($normalized !== $term) {
                $matches[] = ['term' => [$raw => ['value' => $normalized, 'boost' => 125]]];
                $mappedCompact = Text::compact($normalized);
                if (!$phrase && $mappedCompact !== '' && $mappedCompact !== $compact) {
                    $matches[] = ['term' => [$stripped => ['value' => $mappedCompact, 'boost' => 75]]];
                }
            }
            if (!$phrase && $compact !== '') {
                $matches[] = ['term' => [$stripped => ['value' => $compact, 'boost' => 80]]];
                if ($prefix) {
                    $matches[] = ['prefix' => [$stripped => ['value' => $compact, 'boost' => 7]]];
                }
                if ($settings['sku_contains'] && mb_strlen($compact) >= 4) {
                    $matches[] = ['wildcard' => [$stripped => ['value' => '*' . $compact . '*', 'boost' => 2]]];
                }
            }
        }
        if ($compact !== '' && !$phrase) {
            $matches[] = ['term' => ['kk_search_compact' => ['value' => $compact, 'boost' => 90]]];
            if ($prefix) {
                $matches[] = ['prefix' => ['kk_search_compact' => ['value' => $compact, 'boost' => 8]]];
            }
            if ($settings['sku_contains'] && mb_strlen($compact) >= 4) {
                $matches[] = ['wildcard' => ['kk_search_compact' => ['value' => '*' . $compact . '*', 'boost' => 2]]];
            }
        }
        if ($fuzzy) {
            $matches[] = $this->fuzzy('name', $term, 0.6, $fuzzyMin);
        }
        foreach ($plan['neighbors'] as $candidate) {
            $matches[] = ['constant_score' => [
                'filter' => $this->sku([$candidate['sku']]),
                'boost' => $settings['semantic_weight'] * $candidate['score']
            ]];
        }
        $text = ['bool' => ['should' => $matches, 'minimum_should_match' => 1]];
        $functions = $this->functions($plan, $settings);
        if ($functions) {
            $text = ['function_score' => [
                'query' => $text, 'functions' => $functions, 'score_mode' => 'multiply',
                'boost_mode' => 'multiply', 'max_boost' => 40
            ]];
        }
        $bool['should'] = [$text];
        foreach ($plan['pins'] as $position => $sku) {
            $bool['should'][] = ['constant_score' => [
                'filter' => $this->sku([$sku]), 'boost' => 1000000 - $position * 20000
            ]];
        }
        if ($plan['excluded']) {
            $bool['must_not'][] = $this->sku($plan['excluded']);
        }
        if (!empty($plan['budget'])) {
            $rate = $settings['currency_rate'];
            if ($rate <= 0 || !$settings['price_field']) {
                throw new \RuntimeException('A price field and currency conversion rate are required.');
            }
            $range = array_map(static fn(float $price): float => round($price / $rate, 6), $plan['budget']['range']);
            $bool['filter'][] = ['range' => [$settings['price_field'] => $range]];
        }
        if (($plan['within'] ?? '') !== '') {
            $bool['filter'][] = ['bool' => ['minimum_should_match' => 1, 'should' => [
                $this->match('_search', $plan['within'], 'match', 1, '100%'),
                $this->match('name', $plan['within'], 'phrase', 1, '100%')
            ]]];
        }
        if (!empty($settings['stock_last']) && (empty($body['sort']) || isset($body['sort'][0]['_score']))) {
            $body['sort'] ??= [];
            if (!$body['sort']) {
                $body['sort'][] = ['_score' => 'desc'];
            }
            array_unshift($body['sort'], ['is_out_of_stock' => ['order' => 'asc', 'unmapped_type' => 'integer', 'missing' => '_last']]);
        }
        $bool['minimum_should_match'] = 1;
        return $body;
    }

    /** The native keyword keeps SKU rules available during the first index rollover. */
    private function sku(array $keys): array
    {
        return ['bool' => ['should' => [
            ['terms' => ['kk_search_sku' => $keys]],
            ['terms' => ['sku.keyword' => $keys]]
        ], 'minimum_should_match' => 1]];
    }

    private function match(string $field, string $term, string $type, float $weight, string $minimum): array
    {
        $args = ['query' => $term, 'boost' => $weight];
        return match ($type) {
            'prefix' => ['match_phrase_prefix' => [$field => $args + ['max_expansions' => 30]]],
            'phrase' => ['match_phrase' => [$field => $args]],
            'exact' => ['term' => [$field . '.keyword' => ['value' => $term, 'boost' => $weight]]],
            default => ['match' => [$field => $args + ['minimum_should_match' => $minimum, 'lenient' => true]]]
        };
    }

    private function dictionaryMatch(array $terms, string $rest, string $minimum): array
    {
        $filters = array_map(static fn(string $term): array => ['term' => ['kk_search_dictionary' => $term]], $terms);
        if ($rest !== '') {
            $filters[] = ['bool' => [
                'should' => [
                    $this->match('_search', $rest, 'match', 1, $minimum),
                    $this->match('kk_search_normalized', $rest, 'match', 1, $minimum)
                ],
                'minimum_should_match' => 1
            ]];
        }
        return ['constant_score' => ['filter' => ['bool' => ['filter' => $filters]], 'boost' => 3]];
    }

    private function fuzzy(string $field, string $term, float $weight, int $boundary): array
    {
        return ['match' => [$field => [
            'query' => $term, 'fuzziness' => 'AUTO:' . $boundary . ',' . max(8, $boundary + 3),
            'prefix_length' => 1, 'max_expansions' => 20, 'minimum_should_match' => '100%', 'boost' => $weight
        ]]];
    }

    private function attributes(string $config): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $config) as $line) {
            if (preg_match('/^([a-z][a-z0-9_]{0,62}):([1-9]|[1-4][0-9]|50):(match|phrase|exact|prefix|suffix|contains|all|any|fuzzy)$/D', trim($line), $m)) {
                $rows[$m[1]] = [$m[1], (int)$m[2], $m[3]];
                if (count($rows) === 16) {
                    break;
                }
            }
        }
        return $rows;
    }

    private function functions(array $plan, array $settings): array
    {
        $functions = [];
        if ($settings['stock']) {
            $functions[] = ['filter' => ['term' => ['is_out_of_stock' => 1]], 'weight' => 0.05];
        }
        if ($settings['fresh']) {
            $functions[] = ['filter' => ['range' => ['kk_search_created' => ['gte' => (int)gmdate('Ymd', strtotime('-30 days'))]]],
                'weight' => 1 + $settings['fresh'] / 10];
        }
        if ($settings['bestsellers']) {
            foreach ([1, 10, 100] as $units) {
                $functions[] = ['filter' => ['range' => ['kk_search_sales' => ['gte' => $units]]],
                    'weight' => 1 + $settings['bestsellers'] / 25];
            }
        }
        foreach ($plan['conditions'] ?? [] as $condition) {
            $factor = 1 + abs($condition['weight']) / 5;
            $functions[] = ['filter' => $condition['filter'],
                'weight' => $condition['weight'] < 0 ? 1 / $factor : $factor];
        }
        foreach ($plan['boosts'] as $sku => $weight) {
            $factor = 1 + abs($weight) / 5;
            $functions[] = ['filter' => $this->sku([(string)$sku]),
                'weight' => $weight < 0 ? 1 / $factor : $factor];
        }
        return $functions;
    }
}
