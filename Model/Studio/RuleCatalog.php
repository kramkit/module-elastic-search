<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Studio;

use KramKit\ElasticSearch\Model\RuleValidator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;

class RuleCatalog
{
    public const FIELDS = [
        'name', 'store_id', 'is_active', 'priority', 'match_type', 'phrase',
        'action', 'value', 'weight', 'starts_at', 'ends_at',
    ];

    private const TABLE = 'kramkit_search_rule';
    private const PAGE_SIZE = 20;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function filters(array $input): array
    {
        $scope = filter_var($input['scope'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $action = $input['action_filter'] ?? '';
        $status = $input['status'] ?? '';
        $text = $input['search'] ?? '';

        return [
            'search' => is_string($text) && mb_check_encoding($text, 'UTF-8')
                ? mb_substr(trim($text), 0, 128)
                : '',
            'scope' => $scope === false ? '' : (string) $scope,
            'action_filter' => in_array($action, RuleValidator::ACTIONS, true) ? $action : '',
            'status' => in_array($status, ['0', '1'], true) ? $status : '',
        ];
    }

    public function page(array $filters, int $requestedPage): array
    {
        $connection = $this->resource->getConnection();
        $select = $this->filtered($filters);
        $count = clone $select;
        $count->reset(Select::COLUMNS)->columns(new Expression('COUNT(*)'));
        $total = (int) $connection->fetchOne($count);
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($lastPage, $requestedPage));
        $rows = $connection->fetchAll($this->ordered($select)->limitPage($page, self::PAGE_SIZE));

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'last_page' => $lastPage];
    }

    public function export(array $filters, int $limit): array
    {
        $select = $this->ordered($this->filtered($filters))->limit($limit);
        return $this->resource->getConnection()->fetchAll($select);
    }

    public function find(int $id): ?array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table())->where('rule_id = ?', $id);
        $row = $connection->fetchRow($select);

        return $row ?: null;
    }

    public function save(int $id, array $data): void
    {
        $connection = $this->resource->getConnection();
        if ($id === 0) {
            $connection->insert($this->table(), $data);
            return;
        }

        $changed = $connection->update($this->table(), $data, ['rule_id = ?' => $id]);
        if (!$changed && $this->find($id) === null) {
            throw new LocalizedException(__('This search rule no longer exists.'));
        }
    }

    public function duplicate(int $id): void
    {
        $source = $this->find($id);
        if ($source === null) {
            throw new LocalizedException(__('This search rule no longer exists.'));
        }

        $copy = array_intersect_key($source, array_flip(self::FIELDS));
        $copy['name'] = mb_substr((string) __('Copy of %1', $copy['name']), 0, 128);
        $copy['is_active'] = 0;
        $this->save(0, $copy);
    }

    public function delete(int $id): void
    {
        $deleted = $this->resource->getConnection()->delete($this->table(), ['rule_id = ?' => $id]);
        if (!$deleted) {
            throw new LocalizedException(__('This search rule no longer exists.'));
        }
    }

    public function import(array $rows): void
    {
        $this->resource->getConnection()->insertMultiple($this->table(), $rows);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    private function filtered(array $filters): Select
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->table());
        if ($filters['search'] !== '') {
            $like = '%' . strtr($filters['search'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $name = $connection->quoteInto("name LIKE ? ESCAPE '!'", $like);
            $phrase = $connection->quoteInto("phrase LIKE ? ESCAPE '!'", $like);
            $select->where($name . ' OR ' . $phrase);
        }

        foreach (['scope' => 'store_id', 'action_filter' => 'action', 'status' => 'is_active'] as $key => $field) {
            if ($filters[$key] !== '') {
                $select->where($field . ' = ?', $filters[$key]);
            }
        }

        return $select;
    }

    private function ordered(Select $select): Select
    {
        return $select->order(['priority DESC', 'rule_id DESC']);
    }
}
