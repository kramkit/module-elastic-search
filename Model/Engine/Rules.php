<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\ResourceConnection;

final class Rules implements \Magento\Framework\ObjectManager\ResetAfterRequestInterface
{
    private array $plans = [];
    private ?array $draft = null;

    /** Keep a proposed change local to one preview, including exceptions and nested searches. */
    public function simulate(array $draft, int $ruleId, callable $search): array
    {
        $previous = [$this->plans, $this->draft];
        $this->plans = [];
        $this->draft = ['rule_id' => $ruleId ?: PHP_INT_MAX] + $draft;
        try {
            return $search();
        } finally {
            [$this->plans, $this->draft] = $previous;
        }
    }

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly Plan $resolver,
        private readonly \KramKit\ElasticSearch\Model\Cloud\Matcher $cloud,
        private readonly LocalVectors $vectors
    ) {
    }

    public function forQuery(string $query, int $storeId): array
    {
        $query = Text::clean($query, 255);
        $cacheKey = $storeId . '/' . $query;
        if (isset($this->plans[$cacheKey])) {
            return $this->plans[$cacheKey];
        }
        $key = Text::key($query);
        $budget = $this->config->get('general/budget', $storeId) && !str_contains($key, '"')
            ? (new Budget())->parse($key) : null;
        if ($budget) {
            $key = $budget['text'];
        }
        $db = $this->resource->getConnection();
        $now = gmdate('Y-m-d H:i:s');
        $select = $db->select()->from($this->resource->getTableName('kramkit_search_rule'))
            ->where('store_id IN (?)', [0, $storeId])->where('is_active = ?', 1)
            ->where('starts_at IS NULL OR starts_at <= ?', $now)
            ->where('ends_at IS NULL OR ends_at > ?', $now)
            ->where("match_type <> 'exact' OR action = 'equivalent' OR LOWER(phrase) IN (?)", array_unique([$key, ...explode(' ', $key)]))
            ->order(['priority DESC', 'store_id DESC', 'rule_id ASC']);
        $rows = $db->fetchAll($select);
        if ($this->draft !== null) {
            $draft = $this->draft;
            $rows = array_filter($rows, static fn(array $row): bool => (int)$row['rule_id'] !== $draft['rule_id']);
            if ($draft['is_active'] && in_array($draft['store_id'], [0, $storeId], true)
                && (!$draft['starts_at'] || $draft['starts_at'] <= $now)
                && (!$draft['ends_at'] || $draft['ends_at'] > $now)) {
                $rows[] = $draft;
            }
            usort($rows, static fn(array $a, array $b): int =>
                ($b['priority'] <=> $a['priority']) ?: ($b['store_id'] <=> $a['store_id']) ?: ($a['rule_id'] <=> $b['rule_id']));
        }
        $original = $budget ? mb_substr($query, 0, -mb_strlen($budget['label']) - 1) : $query;
        $plan = $this->resolver->resolve(
            $original, $rows, $this->config->get('general/stop_words', $storeId),
            (bool)$this->config->get('general/case_synonym', $storeId),
            (bool)$this->config->get('general/case_stop', $storeId)
        );
        $plan['query'] = $query;
        $plan['budget'] = $budget;
        if ($this->config->get('general/semantic', $storeId) && !$plan['quoted'] && $key !== '') {
            $json = $db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_search_neighbors'), 'candidates')
                ->where('store_id = ?', $storeId)->where('phrase = ?', $plan['effective']));
            $plan['neighbors'] = json_decode((string)$json, true) ?: [];
        }
        if ($this->config->get('general/local', $storeId) && !$plan['quoted'] && $plan['effective'] !== '') {
            $local = $this->vectors->neighbors(
                $plan['effective'], $storeId, $this->config->number('general/local_min', 1, 100, $storeId) / 100,
                $this->config->number('general/local_limit', 1, 32, $storeId)
            );
            $seen = array_fill_keys(array_column($plan['neighbors'], 'sku'), true);
            foreach ($local as $candidate) {
                if (count($plan['neighbors']) < 32 && !isset($seen[$candidate['sku']])) {
                    $plan['neighbors'][] = $candidate;
                }
            }
        }
        if (!$plan['quoted'] && $plan['effective'] !== '' && $plan['redirect'] === ''
            && $this->config->get('cloud/enabled', $storeId) && count($plan['neighbors']) < 32) {
            $seen = array_fill_keys(array_column($plan['neighbors'], 'sku'), true);
            foreach ($this->cloud->search($plan['effective'], $storeId) as $candidate) {
                $candidate['sku'] = Text::key($candidate['sku']);
                if (count($plan['neighbors']) >= 32) {
                    break;
                }
                if (!isset($seen[$candidate['sku']])) {
                    $plan['neighbors'][] = $candidate;
                    $seen[$candidate['sku']] = true;
                }
            }
        }
        if (count($this->plans) > 64) {
            $this->plans = [];
        }
        return $this->plans[$cacheKey] = $plan;
    }

    public function _resetState(): void
    {
        $this->plans = [];
        $this->draft = null;
    }
}
