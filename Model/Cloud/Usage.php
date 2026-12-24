<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Cloud;

use Magento\Framework\App\ResourceConnection;

/** Count input items, including failed attempts. No text, credentials, or customer data are stored here. */
class Usage
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function reserve(int $store, int $amount, int $limit): void
    {
        if ($store < 1 || $amount < 1 || $amount > $limit) {
            throw new \RuntimeException('The daily AI input limit is too low for this request.');
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_search_ai_usage');
        $day = gmdate('Y-m-d');
        $db->insertOnDuplicate($table, ['store_id' => $store, 'day' => $day, 'inputs' => 0], ['store_id']);
        $changed = $db->update($table, ['inputs' => new \Zend_Db_Expr('inputs + ' . $amount)], [
            'store_id = ?' => $store, 'day = ?' => $day, 'inputs <= ?' => $limit - $amount
        ]);
        if (!$changed) {
            throw new \RuntimeException('Daily AI input limit reached for this store.');
        }
    }

    public function today(): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchPairs($db->select()
            ->from($this->resource->getTableName('kramkit_search_ai_usage'), ['store_id', 'inputs'])
            ->where('day = ?', gmdate('Y-m-d')));
    }

    public function prune(): void
    {
        $this->resource->getConnection()->delete($this->resource->getTableName('kramkit_search_ai_usage'), [
            'day < ?' => gmdate('Y-m-d', time() - 31 * 86400)
        ]);
    }
}
