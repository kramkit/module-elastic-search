<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Catalog\Helper\Image;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Checkout\Helper\Cart;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Url\EncoderInterface;
use Magento\Msrp\Helper\Data as Msrp;
use Magento\Review\Model\ResourceModel\Review\Summary;
use Magento\Store\Model\StoreManagerInterface;

final class Catalog
{
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly CollectionFactory $products,
        private readonly Visibility $visibility,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Image $image,
        private readonly PriceCurrencyInterface $currency,
        private readonly Msrp $msrp,
        private readonly Cart $cart,
        private readonly EncoderInterface $encoder,
        private readonly \Magento\Framework\App\ResourceConnection $resource,
        private readonly Integration\Feeds $feeds,
        private readonly Summary $ratings
    ) {
    }

    /** Fetch a single bounded page through the same full-text collection as the native result list. */
    public function find(string $query, int $limit, bool $preview = false, bool $linksOnly = false): array
    {
        $store = $this->stores->getStore();
        $collection = $this->collections->create();
        $this->prepare($collection, $preview);
        if ($linksOnly) {
            $collection->addUrlRewrite();
        }
        $collection->addSearchFilter($query)->setOrder('relevance', 'desc')->setPageSize($limit)->setCurPage(1);
        $items = [];
        foreach ($collection as $product) {
            if (!$this->visible($product)) {
                continue;
            }
            $data = ['sku' => (string)$product->getSku(), 'name' => (string)$product->getName()];
            if ($linksOnly) {
                $data['url'] = $store->getUrl('catalog/product/view', [
                    '_scope' => (int)$store->getId(), '_nosid' => true, 'id' => (int)$product->getId()
                ]);
            }
            $items[] = $preview ? $data : $data + $this->details($product, $query);
        }
        return ['total' => (int)$collection->getSize(), 'products' => $items];
    }

    private function prepare(\Magento\Catalog\Model\ResourceModel\Product\Collection $collection, bool $preview): void
    {
        $store = $this->stores->getStore();
        $collection->setStore($store)->addStoreFilter()
            ->addAttributeToSelect(['name', 'status', 'visibility', 'small_image', 'thumbnail', 'url_key',
                'price', 'special_price', 'special_from_date', 'special_to_date', 'price_type', 'price_view',
                'short_description', 'msrp', 'msrp_display_actual_price_type', 'tax_class_id', 'required_options'])
            ->setVisibility($this->visibility->getVisibleInSearchIds());
        if (!$preview) {
            $collection->addFinalPrice()->addMinimalPrice()->addTaxPercents()->addUrlRewrite();
            if ($this->config->get('autocomplete/reviews')) {
                $this->ratings->appendSummaryFieldsToCollection($collection, (int)$store->getId(), 'product');
            }
        }
    }

    /** Resolve explicit recommendations in one store-scoped collection, preserving merchant or shopper order. */
    public function shelf(array $keys, bool $sku = false): array
    {
        $keys = array_slice(array_unique($keys), 0, 16);
        if (!$keys) {
            return [];
        }
        $collection = $this->products->create();
        $this->prepare($collection, false);
        $collection->addAttributeToFilter('status', 1)->setPageSize(16);
        if ($sku) {
            $collection->addAttributeToFilter('sku', ['in' => $keys]);
            $keys = array_map([Text::class, 'key'], $keys);
        } else {
            $collection->addIdFilter($keys);
        }
        $items = [];
        foreach ($collection as $product) {
            if ($this->visible($product) && $product->isSaleable()) {
                $code = (string)$product->getSku();
                $key = $sku ? Text::key($code) : (int)$product->getId();
                $items[$key] = ['sku' => $code, 'name' => (string)$product->getName()] + $this->details($product, '');
            }
        }
        return array_values(array_filter(array_map(static fn($key) => $items[$key] ?? null, $keys)));
    }

    public function bestsellers(int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $db = $this->resource->getConnection('sales');
        $ids = $db->fetchCol($db->select()
            ->from($this->resource->getTableName('sales_bestsellers_aggregated_daily', 'sales'), 'product_id')
            ->where('store_id = ?', (int)$this->stores->getStore()->getId())
            ->where('period >= ?', gmdate('Y-m-d', strtotime('-29 days')))
            ->group('product_id')->having('SUM(qty_ordered) > 0')
            ->order(new \Zend_Db_Expr('SUM(qty_ordered) DESC'))->order('product_id ASC')->limit(16));
        return array_slice($this->shelf($ids), 0, $limit);
    }

    public function recovery(array $excluded): array
    {
        $skus = array_slice(Text::items($this->config->get('content/fallback')), 0, 12);
        if (!$skus) {
            return [];
        }
        $collection = $this->products->create()->setStore($this->stores->getStore())
            ->addStoreFilter()->addAttributeToSelect(['name', 'status', 'visibility', 'url_key'])
            ->addAttributeToFilter('sku', ['in' => $skus])
            ->addAttributeToFilter('status', 1)->setVisibility($this->visibility->getVisibleInSearchIds())
            ->addUrlRewrite()->setPageSize(12);
        $items = [];
        foreach ($collection as $product) {
            $sku = Text::key((string)$product->getSku());
            if ($this->visible($product) && !in_array($sku, $excluded, true) && $product->isSaleable()) {
                $items[$sku] = ['name' => (string)$product->getName(), 'url' => $product->getProductUrl()];
            }
        }
        $ordered = [];
        foreach ($skus as $sku) {
            if (isset($items[Text::key($sku)])) {
                $ordered[] = $items[Text::key($sku)];
            }
        }
        return array_slice($ordered, 0, 6);
    }

    private function visible(Product $product): bool
    {
        return (int)$product->getStatus() === 1
            && in_array((int)$product->getVisibility(), $this->visibility->getVisibleInSearchIds(), true);
    }

    private function thumbnail(Product $product): string
    {
        foreach (['thumbnail', 'small_image'] as $type) {
            $file = (string)$product->getData($type);
            if ($file !== '' && $file !== 'no_selection') {
                return $this->image->init($product, 'product_thumbnail_image', ['type' => $type])
                    ->resize(112, 112)->getUrl();
            }
        }
        // GraphQL has no storefront placeholder theme. Let the client render its empty tile.
        return '';
    }

    private function details(Product $product, string $query): array
    {
        $salable = (bool)$product->isSaleable();
        $allow = (bool)($product->getData('can_show_price') ?? true) && !$this->msrp->canApplyMsrp($product);
        $price = '';
        if ($allow && $this->config->get('autocomplete/price')) {
            $final = $product->getPriceInfo()->getPrice('final_price');
            $composite = $product->getTypeInstance()->isComposite($product);
            $amount = $composite ? $final->getMinimalPrice() : $final->getAmount();
            $price = $this->currency->format((float)$amount->getValue(), false);
            if ($composite) {
                $price = (string)__('From %1', $price);
            }
        }
        $cartUrl = '';
        if ($salable && $allow && $this->config->get('autocomplete/cart') && $product->getTypeId() === 'simple'
            && !$product->getRequiredOptions()) {
            $returnUrl = $query === '' ? $this->stores->getStore()->getBaseUrl()
                : $this->stores->getStore()->getUrl('catalogsearch/result', ['_query' => ['q' => $query]]);
            $cartUrl = $this->cart->getAddUrl($product, ['uenc' => $this->encoder->encode($returnUrl)]);
        }
        $text = '';
        if ($this->config->get('autocomplete/description')) {
            $text = strip_tags((string)$product->getShortDescription());
            $text = Text::clean(html_entity_decode((string)preg_replace('/\{\{.*?\}\}/s', '', $text), ENT_QUOTES),
                $this->config->number('content/description_length', 20, 300));
        }
        $reviews = $this->config->get('autocomplete/reviews');
        $storeId = (int)$this->stores->getStore()->getId();
        $sku = (string)$product->getSku();
        $external = $reviews ? $this->feeds->rating($sku, $storeId) : null;
        return [
            'rating_source' => $external !== null ? $this->feeds->attribution($sku, $storeId) : null,
            'id' => (int)$product->getId(), 'url' => (string)$product->getProductUrl(),
            'image' => $this->thumbnail($product),
            'price' => $price, 'salable' => $salable, 'cart_url' => $cartUrl,
            'description' => $text, 'rating' => $reviews ? ($external ?? (int)$product->getRatingSummary()) : 0
        ];
    }
}
