<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

use InvalidArgumentException;

/** Compute cosine neighbors at import time. A search request only reads its precomputed shortlist. */
final class Similarity
{
    public function build(array $feed, float $threshold, int $limit): array
    {
        $products = $feed['products'] ?? null;
        $queries = $feed['queries'] ?? null;
        if (!is_array($products) || !$products || !is_array($queries) || !$queries
            || $threshold < 0.01 || $threshold > 1 || $limit < 1 || $limit > 32) {
            throw new InvalidArgumentException('Provide product and query vectors, a threshold from 0.01 to 1 and a limit from 1 to 32.');
        }
        $dimension = 0;
        $index = [];
        foreach ($products as $sku => $values) {
            $key = Text::key((string)$sku);
            if ($key === '' || mb_strlen((string)$sku) > 64 || isset($index[$key])) {
                throw new InvalidArgumentException('Each product needs a distinct SKU of up to 64 characters.');
            }
            $index[$key] = $this->normalize($values, $dimension);
        }
        $result = [];
        foreach ($queries as $phrase => $values) {
            $key = Text::key((string)$phrase);
            if ($key === '' || mb_strlen((string)$phrase) > 128 || isset($result[$key])) {
                throw new InvalidArgumentException('Each query needs a distinct phrase of up to 128 characters.');
            }
            $query = $this->normalize($values, $dimension);
            $scores = [];
            foreach ($index as $sku => $product) {
                $score = 0.0;
                foreach ($query as $i => $value) {
                    $score += $value * $product[$i];
                }
                if ($score + 1e-10 >= $threshold) {
                    $scores[$sku] = min(1.0, round($score, 6));
                }
            }
            arsort($scores, SORT_NUMERIC);
            $result[$key] = [];
            foreach (array_slice($scores, 0, $limit, true) as $sku => $score) {
                $result[$key][] = ['sku' => (string)$sku, 'score' => $score];
            }
        }
        return $result;
    }

    private function normalize(mixed $values, int &$dimension): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) < 2 || count($values) > 4096) {
            throw new InvalidArgumentException('Vectors must be arrays of 2 to 4096 numbers.');
        }
        $dimension = $dimension ?: count($values);
        if (count($values) !== $dimension) {
            throw new InvalidArgumentException('Use one vector dimension throughout the feed.');
        }
        $square = 0.0;
        foreach ($values as $value) {
            if (!is_float($value) && !is_int($value)) {
                throw new InvalidArgumentException('Use numeric vector components.');
            }
            $square += $value * $value;
        }
        $norm = sqrt($square);
        if (!is_finite($norm) || $norm == 0) {
            throw new InvalidArgumentException('Vectors must have finite, nonzero length.');
        }
        return array_map(static fn($v): float => $v / $norm, $values);
    }
}
