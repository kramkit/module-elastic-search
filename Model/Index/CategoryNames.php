<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Index;

use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\App\ResourceConnection;

final class CategoryNames
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CollectionFactory $collections
    ) {
    }

    /** @param int[] $productIds */
    public function get(
        array $productIds,
        int $storeId,
        int $rootId,
        bool $deepest,
        bool $ignoreAnchor,
        array $excludedIds
    ): array {
        if ($rootId <= 0 || !$productIds) {
            return [];
        }

        $db = $this->resource->getConnection();
        $assignments = $db->fetchAll($db->select()
            ->from(['assignment' => $this->resource->getTableName('catalog_category_product')], ['product_id'])
            ->join(
                ['category' => $this->resource->getTableName('catalog_category_entity')],
                'category.entity_id = assignment.category_id',
                ['path']
            )
            ->where('assignment.product_id IN (?)', $productIds));

        $pathsByProduct = [];
        $needed = [];
        foreach ($assignments as $assignment) {
            $path = array_map('intval', explode('/', $assignment['path']));
            $rootPosition = array_search($rootId, $path, true);
            if ($rootPosition === false || $rootPosition === count($path) - 1) {
                continue;
            }
            $path = array_slice($path, $rootPosition);
            foreach ($path as $id) {
                $needed[$id] = true;
            }
            $pathsByProduct[(int)$assignment['product_id']][] = $path;
        }

        $active = [];
        foreach (array_chunk(array_keys($needed), self::BATCH_SIZE) as $ids) {
            $categories = $this->collections->create()
                ->setStoreId($storeId)
                ->addAttributeToSelect(['name', 'is_anchor'])
                ->addAttributeToFilter('is_active', 1)
                ->addIdFilter($ids);
            foreach ($categories as $category) {
                $active[(int)$category->getId()] = [
                    'name' => Text::clean((string)$category->getName(), 255),
                    'anchor' => (bool)$category->getIsAnchor()
                ];
            }
        }

        $excluded = array_fill_keys($excludedIds, true);
        $result = [];
        foreach ($pathsByProduct as $productId => $paths) {
            $eligible = [];
            foreach ($paths as $path) {
                if (array_diff_key(array_fill_keys($path, true), $active)) {
                    continue;
                }
                $assigned = end($path);
                foreach (array_slice($path, 1) as $position => $id) {
                    if (isset($excluded[$id]) || $active[$id]['name'] === '') {
                        continue;
                    }
                    if ($active[$id]['anchor'] ? $ignoreAnchor : $id !== $assigned) {
                        continue;
                    }
                    $eligible[$id] = array_slice($path, 1, $position);
                }
            }
            if ($deepest) {
                foreach ($eligible as $ancestors) {
                    foreach ($ancestors as $ancestor) {
                        unset($eligible[$ancestor]);
                    }
                }
            }
            $names = [];
            foreach ($eligible as $id => $ancestors) {
                $names[] = $active[$id]['name'];
            }
            $result[$productId] = array_values(array_unique($names));
        }
        return $result;
    }
}
