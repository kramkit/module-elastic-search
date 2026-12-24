<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

/** A bounded sparse TF-IDF model with product-name word co-occurrence and curated synonym links. */
final class LocalModel
{
    public static function tokens(string $text): array
    {
        $text = mb_strtolower(mb_substr($text, 0, 512), 'UTF-8');
        preg_match_all('/[\p{L}\p{N}]{2,32}/u', $text, $matches);
        return array_slice(array_values(array_unique($matches[0] ?? [])), 0, 20);
    }

    public static function build(array $products, array $rules, int $storeId): array
    {
        $docs = [];
        $frequency = [];
        $pairs = [];
        foreach (array_slice($products, 0, 5000) as $product) {
            $sku = mb_strtolower(trim((string)($product['sku'] ?? '')), 'UTF-8');
            if ($sku === '' || mb_strlen($sku) > 64 || isset($docs['s:' . $sku])) {
                continue;
            }
            $terms = self::tokens((string)($product['name'] ?? '') . ' ' . $sku);
            if (!$terms) {
                continue;
            }
            $docs['s:' . $sku] = $terms;
            $contextTerms = array_slice($terms, 0, 12);
            foreach ($terms as $word) {
                $frequency[$word] = ($frequency[$word] ?? 0) + 1;
            }
            foreach ($contextTerms as $word) {
                foreach ($contextTerms as $other) {
                    if ($word !== $other) {
                        $pairs[$word][$other] = ($pairs[$word][$other] ?? 0) + 1;
                    }
                }
            }
        }
        $links = [];
        foreach ($pairs as $word => $neighbors) {
            arsort($neighbors, SORT_NUMERIC);
            foreach ($neighbors as $other => $count) {
                if ($count >= 2 && $count >= (int)ceil(($frequency[$word] ?? 1) * 0.25)) {
                    $links[$word][$other] = 0.25;
                    if (count($links[$word]) >= 3) {
                        break;
                    }
                }
            }
        }
        foreach (array_slice($rules, 0, 500) as $rule) {
            $left = self::tokens((string)($rule['phrase'] ?? ''));
            foreach (array_slice(explode(',', (string)($rule['value'] ?? '')), 0, 8) as $value) {
                $right = self::tokens($value);
                foreach ($left as $a) {
                    foreach ($right as $b) {
                        if ($a !== $b) {
                            if (isset($links[$a][$b]) || count($links[$a] ?? []) < 32) {
                                $links[$a][$b] = 0.75;
                            }
                            if (isset($links[$b][$a]) || count($links[$b] ?? []) < 32) {
                                $links[$b][$a] = 0.75;
                            }
                        }
                    }
                }
            }
        }
        return ['version' => 1, 'store' => $storeId, 'docs' => $docs, 'df' => $frequency, 'links' => $links];
    }

    public static function rank(array $model, string $phrase, float $threshold, int $limit): array
    {
        if (!is_finite($threshold) || $threshold < 0 || $threshold > 1 || $limit < 1
            || !isset($model['docs'], $model['df'], $model['links']) || !is_array($model['docs'])
            || !is_array($model['df']) || !is_array($model['links']) || count($model['docs']) > 5000
        ) {
            return [];
        }
        $tokens = self::tokens($phrase);
        if (!$tokens) {
            return [];
        }
        $query = array_fill_keys($tokens, 1.0);
        foreach ($tokens as $word) {
            $related = $model['links'][$word] ?? [];
            if (!is_array($related) || count($related) > 500) {
                return [];
            }
            foreach ($related as $other => $weight) {
                if (is_string($other) && is_numeric($weight) && $weight > 0 && $weight <= 1) {
                    $query[$other] = max($query[$other] ?? 0, (float)$weight);
                }
            }
        }
        $n = count($model['docs']);
        if (!$n) {
            return [];
        }
        $idf = [];
        foreach ($model['df'] as $term => $df) {
            if ((!is_string($term) && !is_int($term)) || !is_int($df) || $df < 1 || $df > $n) {
                return [];
            }
            $idf[$term] = 1 + log((1 + $n) / (1 + $df));
        }
        $queryNorm = 0.0;
        foreach ($query as $word => $weight) {
            $queryNorm += ($weight * ($idf[$word] ?? 1)) ** 2;
        }
        if (!$queryNorm) {
            return [];
        }
        $scores = [];
        foreach ($model['docs'] as $sku => $terms) {
            if (!is_string($sku) || !str_starts_with($sku, 's:') || mb_strlen($sku) < 3 || mb_strlen($sku) > 66 || !is_array($terms) || count($terms) > 20) {
                return [];
            }
            $dot = 0.0;
            $norm = 0.0;
            foreach ($terms as $word) {
                if (!is_string($word) || !isset($idf[$word])) {
                    return [];
                }
                $weight = $idf[$word];
                $norm += $weight * $weight;
                $dot += ($query[$word] ?? 0) * $weight * $weight;
            }
            $score = $norm > 0 ? $dot / sqrt($norm * $queryNorm) : 0;
            if ($score > 0 && $score >= $threshold) {
                $scores[$sku] = min(1.0, round($score, 6));
            }
        }
        uksort($scores, static fn ($a, $b) => ($scores[$b] <=> $scores[$a]) ?: strcmp((string)$a, (string)$b));
        $result = [];
        foreach (array_slice($scores, 0, min(32, $limit), true) as $sku => $score) {
            $result[] = ['sku' => substr((string)$sku, 2), 'score' => $score];
        }
        return $result;
    }
}
