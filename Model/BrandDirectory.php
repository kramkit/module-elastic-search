<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\DB\Select;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class BrandDirectory
{
    private array $cachedBrands = [];

    /** Store media paths only. A merchant may also supply a description without a logo. */
    public static function profiles(string $rows): array
    {
        $profiles = [];
        foreach (array_slice(preg_split('/\R/u', $rows) ?: [], 0, 500) as $row) {
            [$id, $image, $copy] = array_pad(array_map('trim', explode('|', $row, 3)), 3, '');
            if (!preg_match('/^[1-9]\d{0,9}$/D', $id)) {
                continue;
            }
            if (!preg_match('~^(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.(?:png|webp|jpe?g|avif)$~iD', $image)) {
                $image = '';
            }
            $profiles[(int)$id] = ['image' => $image, 'description' => Engine\Text::clean(strip_tags($copy), 200)];
        }
        return $profiles;
    }

    public function __construct(
        private Config $config,
        private StoreManagerInterface $stores,
        private EavConfig $eav,
        private CollectionFactory $collections,
        private UrlInterface $urls
    ) {
    }

    public function enabled(): bool
    {
        $id = (int)$this->stores->getStore()->getId();
        return $this->config->enabled($id) && (int)$this->config->get('content/brands', $id) > 0;
    }

    private function attribute()
    {
        $storeId = (int)$this->stores->getStore()->getId();
        $code = $this->config->get('content/brand_attribute', $storeId) ?: 'manufacturer';
        if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $code)) {
            return null;
        }
        $attribute = $this->eav->getAttribute('catalog_product', $code);
        if (!$attribute || !$attribute->getId() || $attribute->getFrontendInput() !== 'select'
            || $attribute->getBackendType() !== 'int' || !$attribute->usesSource()
        ) {
            return null;
        }
        $attribute->setStoreId($storeId);
        return $attribute;
    }

    private function baseCollection(): Collection
    {
        $store = $this->stores->getStore();
        $collection = $this->collections->create();
        $collection->setStoreId((int)$store->getId())->addStoreFilter($store);
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => [Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH]]);
        return $collection;
    }

    /** Available brands have at least one enabled, search-visible product in this store. */
    public function brands(): array
    {
        $storeId = (int)$this->stores->getStore()->getId();
        if (isset($this->cachedBrands[$storeId])) {
            return $this->cachedBrands[$storeId];
        }
        if (!$this->enabled() || !($attribute = $this->attribute())) {
            return [];
        }
        $collection = $this->baseCollection();
        $code = (string)$attribute->getAttributeCode();
        $collection->addAttributeToFilter($code, ['notnull' => true])->addAttributeToSelect($code, 'left');
        $select = clone $collection->getSelect();
        $expression = null;
        foreach ($select->getPart(Select::COLUMNS) as $column) {
            if ($column[2] === $code) {
                $expression = $column[1] instanceof \Zend_Db_Expr ? $column[1] : $column[0] . '.' . $column[1];
                break;
            }
        }
        if ($expression === null) {
            return [];
        }
        $select->reset(Select::COLUMNS)->reset(Select::ORDER)->columns(['option_id' => $expression])->distinct(true);
        $ids = array_fill_keys(array_map('intval', $collection->getConnection()->fetchCol($select)), true);
        $profiles = self::profiles($this->config->get('content/brand_profiles', $storeId));
        $media = rtrim($this->stores->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/');
        $brands = [];
        foreach ($attribute->getSource()->getAllOptions(false) as $option) {
            $id = (int)($option['value'] ?? 0);
            $label = $option['label'] ?? '';
            if ($label instanceof \Stringable) {
                $label = (string)$label;
            }
            if ($id > 0 && isset($ids[$id]) && is_string($label) && trim($label) !== '') {
                $name = trim($label);
                $brands[$id] = [
                    'id' => $id,
                    'name' => $name,
                    'url' => $this->urls->getUrl('kksearch/brands/view', ['id' => $id, '_scope' => (int)$this->stores->getStore()->getId()]),
                    'image' => empty($profiles[$id]['image']) ? '' : $media . '/' . $profiles[$id]['image'],
                    'description' => ($profiles[$id]['description'] ?? '') ?: (string)__('Browse products from %1', $name)
                ];
            }
        }
        uasort($brands, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return $this->cachedBrands[$storeId] = $brands;
    }

    public function links(string $term, int $limit): array
    {
        $storeId = (int)$this->stores->getStore()->getId();
        $limit = min(8, max(0, $limit), max(0, (int)$this->config->get('content/brands', $storeId)));
        $term = mb_strtolower(trim($term));
        if (!$limit || $term === '' || !mb_check_encoding($term, 'UTF-8') || mb_strlen($term) > 128) {
            return [];
        }
        $result = [];
        foreach ($this->brands() as $brand) {
            if (mb_stripos($brand['name'], $term, 0, 'UTF-8') !== false) {
                $result[] = array_intersect_key($brand, array_flip(['name', 'url', 'description', 'image']));
                if (count($result) >= $limit) {
                    break;
                }
            }
        }
        return $result;
    }

    public function featured(): array
    {
        $ids = array_filter(array_map('intval', explode(',', $this->config->get('content/featured_brands', (int)$this->stores->getStore()->getId()))));
        $brands = $this->brands();
        $result = [];
        foreach (array_unique($ids) as $id) {
            if (isset($brands[$id])) {
                $result[] = $brands[$id];
            }
        }
        return $result;
    }

    public function products(int $brandId, int $page): ?Collection
    {
        $brands = $this->brands();
        $attribute = $this->attribute();
        if (!isset($brands[$brandId]) || !$attribute) {
            return null;
        }
        $collection = $this->baseCollection();
        $collection->addAttributeToFilter($attribute->getAttributeCode(), $brandId)
            ->addAttributeToSelect(['name', 'url_key', 'small_image', 'small_image_label', 'tax_class_id',
                'price', 'price_type', 'price_view', 'special_price', 'special_from_date', 'special_to_date',
                'msrp', 'msrp_display_actual_price_type'])
            ->setPageSize(24)->setCurPage(max(1, $page))->addAttributeToSort('name', 'ASC');
        return $collection;
    }
}
