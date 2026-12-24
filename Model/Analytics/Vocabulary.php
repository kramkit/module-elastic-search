<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Analytics;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\RuleValidator;
use KramKit\ElasticSearch\Model\Studio\RuleCatalog;
use Magento\Framework\App\ResourceConnection;

/** Produces reviewable spelling candidates from aggregate search reports. */
class Vocabulary
{
    public function __construct(
        private ResourceConnection $resource,
        private Config $config,
        private RuleValidator $validator,
        private RuleCatalog $catalog
    ) {
    }

    public function proposals(int $storeId, int $days, int $minimum): array
    {
        if (!$this->config->enabled($storeId) || $this->config->get('analytics/enabled', $storeId) !== '1') {
            return [];
        }
        $db = $this->resource->getConnection();
        $base = $db->select()->from($this->resource->getTableName('kramkit_search_metric'), [
            'phrase', 'searches' => new \Zend_Db_Expr('SUM(searches)'),
            'misses' => new \Zend_Db_Expr('SUM(misses)')
        ])->where('store_id = ?', $storeId)->where('source = ?', 'results')
            ->where('day >= ?', gmdate('Y-m-d', strtotime('-' . (max(1, min(365, $days)) - 1) . ' days')))
            ->where('day <= ?', gmdate('Y-m-d'))->group('phrase');
        $minimum = max(5, $minimum);
        $misses = clone $base;
        $misses->having('SUM(misses) >= ?', $minimum)->order('misses DESC')->limit(100);
        $successful = clone $base;
        $successful->having('SUM(searches - misses) >= ?', $minimum)
            ->having('SUM(misses) = ?', 0)->order('searches DESC')->limit(200);
        return self::match($db->fetchAll($misses), $db->fetchAll($successful), $minimum);
    }

    public static function match(array $misses, array $successful, int $minimum): array
    {
        $minimum = max(5, $minimum);
        $out = [];
        foreach (array_slice($misses, 0, 100) as $miss) {
            $phrase = strtolower((string)($miss['phrase'] ?? ''));
            $count = (int)($miss['misses'] ?? 0);
            $total = (int)($miss['searches'] ?? 0);
            if (!self::eligible($phrase) || $count < $minimum || $count * 2 < $total) {
                continue;
            }
            $best = null;
            $bestDistance = 3;
            foreach (array_slice($successful, 0, 200) as $candidate) {
                $target = strtolower((string)($candidate['phrase'] ?? ''));
                if (!self::eligible($target) || (int)($candidate['misses'] ?? 0) !== 0
                    || (int)($candidate['searches'] ?? 0) < $minimum || $target === $phrase
                ) {
                    continue;
                }
                $distance = levenshtein($phrase, $target);
                if ($distance > 0 && $distance <= 2 && $distance < $bestDistance
                    && $distance * 4 <= max(strlen($phrase), strlen($target))
                ) {
                    $best = $target;
                    $bestDistance = $distance;
                }
            }
            if ($best !== null && !isset($out[$phrase])) {
                $out[$phrase] = ['phrase' => $phrase, 'value' => $best, 'misses' => $count, 'distance' => $bestDistance];
            }
        }
        return array_values($out);
    }

    private static function eligible(string $phrase): bool
    {
        return strlen($phrase) >= 4 && strlen($phrase) <= 48
            && (bool)preg_match('/^[a-z]+(?:[ -][a-z]+)*$/D', $phrase);
    }

    public function apply(int $storeId, array $proposals): int
    {
        $db = $this->resource->getConnection();
        $lock = 'kksearch-vocab-' . $storeId;
        if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            throw new \RuntimeException('Another vocabulary update is running for this store.');
        }
        try {
            $count = 0;
            foreach ($proposals as $proposal) {
                $rule = $this->validator->validate([
                    'name' => mb_substr((!empty($proposal['generated']) ? 'Review synonyms for ' : 'Review spelling: ') . $proposal['phrase'], 0, 128), 'store_id' => $storeId,
                    'is_active' => 0, 'priority' => 0, 'match_type' => 'exact',
                    'phrase' => $proposal['phrase'], 'action' => 'synonym', 'value' => $proposal['value'],
                    'weight' => 1, 'starts_at' => null, 'ends_at' => null
                ]);
                $select = $db->select()->from($this->resource->getTableName('kramkit_search_rule'), ['rule_id'])
                    ->where('store_id = ?', $storeId)->where('action = ?', 'synonym')
                    ->where('match_type = ?', 'exact')->where('phrase = ?', $rule['phrase'])->limit(1);
                if ($db->fetchOne($select)) {
                    continue;
                }
                $this->catalog->save(0, $rule);
                $count++;
            }
            return $count;
        } finally {
            $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
