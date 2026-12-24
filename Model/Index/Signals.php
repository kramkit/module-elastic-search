<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Index;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\AdvancedSearch\Model\Adapter\DataMapper\AdditionalFieldsProviderInterface;
use Magento\Catalog\Model\Indexer\Product\Flat\StateFactory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory as AttributeCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Relation;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

final class Signals implements AdditionalFieldsProviderInterface
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CollectionFactory $collections,
        private readonly Config $config,
        private readonly AttributeCollectionFactory $attributes,
        private readonly Relation $relations,
        private readonly CategoryNames $categories,
        private readonly StoreManagerInterface $stores,
        private readonly StateFactory $flatStates
    ) {
    }

    public function getFields(array $productIds, $storeId): array
    {
        if (!$productIds) {
            return [];
        }
        $storeId = (int)$storeId;
        $store = $this->stores->getStore($storeId);
        $identifiers = $this->getIdentifierCodes($storeId);
        $includeChildSku = $this->config->get('general/child_sku', $storeId) === '1';
        $includeCategories = $this->config->number('general/category_weight', 0, 50, $storeId) > 0;
        $normalizer = Normalizer::fromMappings($this->config->get('general/mappings', $storeId));
        $dictionary = Dictionary::fromConfig($this->config->get('general/dictionary', $storeId));

        $fields = [];
        foreach (array_chunk($productIds, self::BATCH_SIZE) as $ids) {
            $related = $includeChildSku || $identifiers ? $this->relations->getRelationsByParent($ids) : [];
            $children = $this->loadChildren($related, $storeId, (int)$store->getWebsiteId(), $identifiers);
            $categories = $includeCategories ? $this->categories->get(
                $ids,
                $storeId,
                (int)$store->getRootCategoryId(),
                $this->config->get('general/deepest', $storeId) === '1',
                $this->config->get('general/ignore_anchor', $storeId) === '1',
                array_map('intval', array_filter(
                    Text::items($this->config->get('content/exclude_categories', $storeId)),
                    'ctype_digit'
                ))
            ) : [];
            $sales = $this->loadSales($ids, $storeId);
            $products = $this->productCollection($storeId)
                ->addAttributeToSelect(array_merge(['name'], $identifiers))
                ->addIdFilter($ids);

            foreach ($products as $product) {
                $id = (int)$product->getId();
                $sku = (string)$product->getSku();
                $categoryNames = $this->textVariants($categories[$id] ?? [], $normalizer);
                $names = $this->textVariants([(string)$product->getName()], $normalizer);
                $fields[$id] = [
                    'kk_search_product_id' => $id,
                    'kk_search_sku' => Text::key($sku),
                    'kk_search_compact' => Text::compact($sku),
                    'kk_search_created' => (int)str_replace('-', '', substr((string)$product->getCreatedAt(), 0, 10)),
                    'kk_search_sales' => max(0, (int)($sales[$id] ?? 0)),
                    'kk_search_category' => $categoryNames,
                    'kk_search_normalized' => $names
                ];

                $dictionaryTerms = [];
                foreach ($names as $name) {
                    $dictionaryTerms = array_merge($dictionaryTerms, $dictionary->match($name)['terms']);
                }
                if ($dictionaryTerms) {
                    $fields[$id]['kk_search_dictionary'] = array_values(array_unique($dictionaryTerms));
                }

                $childSkus = [];
                $identifierValues = $this->identifierValues($product, $identifiers);
                foreach ($related[$id] ?? [] as $childId) {
                    if (!isset($children[$childId])) {
                        continue;
                    }
                    $childSkus[] = $children[$childId]['sku'];
                    array_push($identifierValues, ...$children[$childId]['identifiers']);
                }
                if ($includeChildSku) {
                    $fields[$id] += $this->keywordFields(
                        'kk_search_child_sku',
                        'kk_search_child_compact',
                        $childSkus,
                        $normalizer
                    );
                }
                $fields[$id] += $this->keywordFields(
                    'kk_search_identifier',
                    'kk_search_identifier_compact',
                    $identifierValues,
                    $normalizer
                );
            }
        }
        return $fields;
    }

    /** @return string[] */
    private function getIdentifierCodes(int $storeId): array
    {
        $codes = Text::items($this->config->get('general/identifiers', $storeId));
        if (!$codes) {
            return [];
        }
        $attributes = $this->attributes->create()
            ->addFieldToFilter('attribute_code', ['in' => $codes])
            ->addFieldToFilter('frontend_input', ['in' => ['text', 'textarea']])
            ->addFieldToFilter('backend_type', ['in' => ['static', 'int', 'decimal', 'varchar', 'text']]);
        return $attributes->getColumnValues('attribute_code');
    }

    private function identifierValues(Product $product, array $codes): array
    {
        $values = [];
        foreach ($codes as $code) {
            $value = $product->getData($code);
            if (is_string($value) || is_int($value) || is_float($value)) {
                $values[] = strip_tags((string)$value);
            }
        }
        return $values;
    }

    private function productCollection(int $storeId): Collection
    {
        // Even a reindex started in the frontend area must read current store-scoped EAV values.
        return $this->collections->create([
            'catalogProductFlatState' => $this->flatStates->create(['isAvailable' => false])
        ])->setStoreId($storeId);
    }

    private function loadChildren(array $related, int $storeId, int $websiteId, array $identifiers): array
    {
        $ids = [];
        foreach ($related as $relatedIds) {
            foreach ($relatedIds as $id) {
                $ids[(int)$id] = true;
            }
        }
        $children = [];
        foreach (array_chunk(array_keys($ids), self::BATCH_SIZE) as $batch) {
            $products = $this->productCollection($storeId)
                ->addIdFilter($batch)
                ->addWebsiteFilter([$websiteId])
                ->addAttributeToSelect($identifiers)
                ->addAttributeToFilter('status', Status::STATUS_ENABLED);
            foreach ($products as $product) {
                $children[(int)$product->getId()] = [
                    'sku' => (string)$product->getSku(),
                    'identifiers' => $this->identifierValues($product, $identifiers)
                ];
            }
        }
        return $children;
    }

    private function loadSales(array $productIds, int $storeId): array
    {
        if (!$this->config->number('general/bestsellers', 0, 10, $storeId)
            && $this->config->get('general/sort_options', $storeId) !== '1'
        ) {
            return [];
        }
        $db = $this->resource->getConnection('sales');
        return $db->fetchPairs($db->select()
            ->from(
                $this->resource->getTableName('sales_bestsellers_aggregated_daily', 'sales'),
                ['product_id', 'SUM(qty_ordered)']
            )
            ->where('store_id = ?', $storeId)
            ->where('period >= ?', gmdate('Y-m-d', strtotime('-29 days')))
            ->where('product_id IN (?)', $productIds)
            ->group('product_id'));
    }

    private function textVariants(array $values, Normalizer $normalizer): array
    {
        $variants = [];
        foreach ($values as $value) {
            $original = Text::clean($value, 255);
            $variants[] = $original;
            $variants[] = Text::clean($normalizer->replace($original), 255);
        }
        return array_values(array_unique(array_filter($variants, 'strlen')));
    }

    private function keywordFields(
        string $exactField,
        string $compactField,
        array $values,
        Normalizer $normalizer
    ): array {
        $exact = [];
        $compact = [];
        foreach ($this->textVariants($values, $normalizer) as $value) {
            $exact[] = Text::key($value);
            $compact[] = Text::compact($value);
        }
        return [
            $exactField => array_values(array_unique(array_filter($exact, 'strlen'))),
            $compactField => array_values(array_unique(array_filter($compact, 'strlen')))
        ];
    }
}
