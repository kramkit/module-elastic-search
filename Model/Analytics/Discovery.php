<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Analytics;

use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\ResourceConnection;

/** Ranks merchant-approved terms using successful submitted searches only. */
class Discovery
{
    public function __construct(private ResourceConnection $resource, private Config $config)
    {
    }

    public function rank(int $storeId, string $term, array $allowed, int $limit, int $days, int $minimum): array
    {
        try {
            if ($storeId <= 0 || !$this->config->enabled($storeId)
                || $this->config->get('analytics/enabled', $storeId) !== '1' || $limit <= 0
            ) {
                return [];
            }
            $term = $this->normalize($term);
            if (mb_strlen($term) > 128 || preg_match('/[@\p{C}]|\d[\d\s().+\-]{5,}\d/u', $term)) {
                return [];
            }
            $words = array_values(array_filter(
                preg_split('/[^\p{L}\p{N}]+/u', $term) ?: [],
                static fn ($word) => mb_strlen($word) >= 2
            ));
            if ($term !== '' && !$words) {
                return [];
            }
            $curated = [];
            foreach (array_slice($allowed, 0, 500) as $phrase) {
                if (!is_string($phrase)) {
                    continue;
                }
                $phrase = trim(preg_replace('/\s+/u', ' ', $phrase) ?? '');
                $normalized = $this->normalize($phrase);
                if ($normalized === '' || mb_strlen($normalized) > 128
                    || preg_match('/[@\p{C}]|\d[\d\s().+\-]{5,}\d/u', $normalized)
                    || ($term !== '' && $normalized === $term)
                ) {
                    continue;
                }
                if ($term !== '') {
                    $candidateWords = preg_split('/[^\p{L}\p{N}]+/u', $normalized) ?: [];
                    if (!array_intersect($words, $candidateWords)) {
                        continue;
                    }
                }
                $curated[$normalized] = $phrase;
            }
            if (!$curated) {
                return [];
            }
            $db = $this->resource->getConnection();
            $select = $db->select()->from(
                $this->resource->getTableName('kramkit_search_metric'),
                ['phrase', 'successful' => new \Zend_Db_Expr('SUM(searches - misses)')]
            )->where('store_id = ?', $storeId)
                ->where('source = ?', 'results')
                ->where('day >= ?', gmdate('Y-m-d', strtotime('-' . (max(1, min(365, $days)) - 1) . ' days')))
                ->where('day <= ?', gmdate('Y-m-d'))
                ->where('phrase IN (?)', array_values($curated))
                ->group('phrase')->having('SUM(searches - misses) >= ?', max(3, $minimum))
                ->order('successful DESC')->order('phrase ASC');
            $ranked = [];
            foreach ($db->fetchAll($select) as $row) {
                $key = $this->normalize((string)$row['phrase']);
                if (isset($curated[$key]) && !isset($ranked[$key])) {
                    $ranked[$key] = $curated[$key];
                    if (count($ranked) >= min(50, $limit)) {
                        break;
                    }
                }
            }
            return array_values($ranked);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function normalize(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 'UTF-8');
    }
}
