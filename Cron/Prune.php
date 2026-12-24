<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use KramKit\ElasticSearch\Model\Config;

class Prune
{
    public function __construct(private ResourceConnection $resource, private StoreManagerInterface $stores, private Config $config)
    {
    }
    public function execute(): void
    {
        $db = $this->resource->getConnection();
        $db->delete($this->resource->getTableName('kramkit_search_nonce'), ['expires_at < ?' => gmdate('Y-m-d H:i:s')]);
        foreach ($this->stores->getStores(true) as $store) {
            $id = (int)$store->getId();
            $days = max(1, min(365, (int)$this->config->get('analytics/retention', $id)));
            $cutoff = gmdate('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
            foreach (['kramkit_search_metric', 'kramkit_search_click', 'kramkit_search_session'] as $table) {
                $db->delete($this->resource->getTableName($table), ['store_id = ?' => $id, 'day < ?' => $cutoff]);
            }
        }
    }
}
