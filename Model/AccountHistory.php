<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use Magento\Framework\App\ResourceConnection;

final class AccountHistory
{
    private const TABLE = 'kramkit_search_history';
    private const KINDS = ['search', 'view'];
    private const LIMIT = 5;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly Catalog $catalog
    ) {
    }

    public function available(int $storeId): bool
    {
        return $this->config->enabled($storeId)
            && $this->config->get('autocomplete/enabled', $storeId) === '1'
            && $this->config->get('autocomplete/account_history', $storeId) === '1';
    }

    public function consent(int $customerId, int $storeId): bool
    {
        return $this->available($storeId) && $this->read($customerId, $storeId) !== null;
    }

    public function enable(int $customerId, int $storeId): void
    {
        if ($this->available($storeId)) {
            $this->resource->getConnection()->insertOnDuplicate($this->resource->getTableName(self::TABLE), [
                'customer_id' => $customerId,
                'store_id' => $storeId,
                'entries' => '[]',
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ], ['customer_id']);
        }
    }

    public function disable(int $customerId, int $storeId): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['customer_id = ?' => $customerId, 'store_id = ?' => $storeId]
        );
    }

    public function clear(int $customerId, int $storeId): void
    {
        $this->change($customerId, $storeId, static fn(array $entries): array => []);
    }

    public function record(int $customerId, int $storeId, string $kind, int $productId): bool
    {
        if (!$this->consent($customerId, $storeId)) {
            return false;
        }
        if (!in_array($kind, self::KINDS, true) || $productId <= 0 || !$this->catalog->shelf([$productId])) {
            return true;
        }

        return $this->change($customerId, $storeId, static function (array $entries) use ($kind, $productId): array {
            $next = [['kind' => $kind, 'id' => $productId, 'time' => time()]];
            $count = 1;
            foreach ($entries as $entry) {
                if ($entry['kind'] !== $kind) {
                    $next[] = $entry;
                } elseif ($entry['id'] !== $productId && $count < self::LIMIT) {
                    $next[] = $entry;
                    $count++;
                }
            }
            return $next;
        }) !== null;
    }

    public function snapshot(int $customerId, int $storeId): array
    {
        $output = ['enabled' => false, 'searches' => [], 'viewed' => []];
        if (!$this->available($storeId)) {
            return $output;
        }
        $entries = $this->change($customerId, $storeId, static fn(array $entries): array => $entries);
        if ($entries === null) {
            return $output;
        }
        $output['enabled'] = true;

        $products = [];
        foreach ($this->catalog->shelf(array_column($entries, 'id')) as $item) {
            $products[(int) $item['id']] = ['name' => (string) $item['name'], 'url' => (string) $item['url']];
        }
        foreach ($entries as $entry) {
            if (isset($products[$entry['id']])) {
                $section = $entry['kind'] === 'search' ? 'searches' : 'viewed';
                $output[$section][] = $products[$entry['id']];
            }
        }
        return $output;
    }

    public function prune(): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $customerId = 0;
        $storeId = 0;
        do {
            $select = $db->select()->from($table, ['customer_id', 'store_id', 'entries'])
                ->where('(customer_id, store_id) > (:customer, :store)')
                ->order(['customer_id ASC', 'store_id ASC'])->limit(250);
            $rows = $db->fetchAll($select, ['customer' => $customerId, 'store' => $storeId]);
            foreach ($rows as $row) {
                $customerId = (int) $row['customer_id'];
                $storeId = (int) $row['store_id'];
                if ($this->encode($this->active($row['entries'], $storeId)) !== $row['entries']) {
                    $this->change($customerId, $storeId, static fn(array $entries): array => $entries);
                }
            }
        } while (count($rows) === 250);
    }

    private function read(int $customerId, int $storeId, bool $lock = false): ?string
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName(self::TABLE), 'entries')
            ->where('customer_id = ?', $customerId)->where('store_id = ?', $storeId);
        if ($lock) {
            $select->forUpdate();
        }
        $row = $db->fetchRow($select);
        return is_array($row) ? (string) $row['entries'] : null;
    }

    private function active(string $json, int $storeId): array
    {
        $cutoff = time() - $this->config->number('autocomplete/history_days', 1, 365, $storeId) * 86400;
        $decoded = json_decode($json, true);
        $entries = [];
        foreach (is_array($decoded) ? $decoded : [] as $item) {
            if (is_array($item) && in_array($item['kind'] ?? '', self::KINDS, true)
                && is_int($item['id'] ?? null) && $item['id'] > 0
                && is_int($item['time'] ?? null) && $item['time'] > $cutoff
            ) {
                $entries[] = ['kind' => $item['kind'], 'id' => $item['id'], 'time' => $item['time']];
            }
        }
        return $entries;
    }

    private function change(int $customerId, int $storeId, callable $update): ?array
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $current = $this->read($customerId, $storeId, true);
            $entries = $current === null ? null : $update($this->active($current, $storeId));
            $encoded = $entries === null ? null : $this->encode($entries);
            if ($encoded !== $current) {
                $db->update($this->resource->getTableName(self::TABLE), [
                    'entries' => $encoded,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ], ['customer_id = ?' => $customerId, 'store_id = ?' => $storeId]);
            }
            $db->commit();
            return $entries;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function encode(array $entries): string
    {
        return json_encode($entries, JSON_THROW_ON_ERROR);
    }
}
