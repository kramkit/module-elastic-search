<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class LocalVectors
{
    private const MAX_BYTES = 8388608;

    public function __construct(
        private CollectionFactory $collections,
        private ResourceConnection $resource,
        private DirectoryList $directories,
        private StoreManagerInterface $stores
    ) {
    }

    /** Build in memory; no shopper query or snapshot is written. */
    public function build(int $storeId): array
    {
        $store = $this->stores->getStore($storeId);
        if (!$storeId || !(int)$store->getId()) {
            throw new \InvalidArgumentException('Select a store view.');
        }
        $collection = $this->collections->create();
        $collection->setStoreId($storeId)->addStoreFilter($store)
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => [Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH]])
            ->addAttributeToSelect(['name', 'sku'])->setOrder('entity_id', 'ASC')->setPageSize(5001)->setCurPage(1);
        $products = [];
        foreach ($collection as $product) {
            $products[] = ['sku' => (string)$product->getSku(), 'name' => (string)$product->getName()];
        }
        $db = $this->resource->getConnection();
        $now = gmdate('Y-m-d H:i:s');
        $rules = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_search_rule'), ['phrase', 'value'])
            ->where('store_id = ?', $storeId)->where('is_active = ?', 1)
            ->where('action IN (?)', ['synonym', 'equivalent'])->where('match_type = ?', 'exact')
            ->where('(starts_at IS NULL OR starts_at <= ?)', $now)
            ->where('(ends_at IS NULL OR ends_at > ?)', $now)->order('priority DESC')->order('rule_id ASC')->limit(500));
        return [
            'model' => LocalModel::build($products, $rules, $storeId),
            'scanned' => count($products),
            'truncated' => count($products) > 5000,
            'rules' => count($rules)
        ];
    }

    public function publish(int $storeId, array $model): void
    {
        if ($storeId < 1 || ($model['store'] ?? null) !== $storeId || ($model['version'] ?? null) !== 1) {
            throw new \InvalidArgumentException('Invalid store model.');
        }
        $json = json_encode($model, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException('The local model exceeds the size limit.');
        }
        $directory = $this->directories->getPath(DirectoryList::VAR_DIR) . '/kramkit_search_models';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the model directory.');
        }
        $temporary = tempnam($directory, '.model-');
        if ($temporary === false) {
            throw new \RuntimeException('Cannot create a temporary model.');
        }
        try {
            if (!chmod($temporary, 0600) || file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
                || !rename($temporary, $directory . '/store-' . $storeId . '.json')
            ) {
                throw new \RuntimeException('Cannot publish the local model.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function neighbors(string $phrase, int $storeId, float $threshold, int $limit): array
    {
        try {
            if ($storeId < 1 || mb_strlen($phrase) > 128 || !mb_check_encoding($phrase, 'UTF-8')) {
                return [];
            }
            $path = $this->directories->getPath(DirectoryList::VAR_DIR) . '/kramkit_search_models/store-' . $storeId . '.json';
            if (!is_file($path) || filesize($path) > self::MAX_BYTES) {
                return [];
            }
            $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            if ($raw === false || strlen($raw) > self::MAX_BYTES) {
                return [];
            }
            $model = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($model) || ($model['version'] ?? null) !== 1 || ($model['store'] ?? null) !== $storeId) {
                return [];
            }
            return LocalModel::rank($model, $phrase, $threshold, $limit);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
