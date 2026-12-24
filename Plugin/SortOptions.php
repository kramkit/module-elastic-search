<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\Config;
use Magento\Catalog\Model\Product\ProductList\ToolbarMemorizer;
use Magento\CatalogSearch\Block\Result;
use Magento\Elasticsearch\ElasticAdapter\SearchAdapter\Mapper;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Module\Manager;
use Magento\Framework\Search\RequestInterface;
use Magento\Search\Model\EngineResolver;

final class SortOptions
{
    private const STOCK_OPTION = 'kk_stock';
    private const FIELD_BY_OPTION = [
        'kk_bestsellers' => 'kk_search_sales',
        'kk_newest' => 'kk_search_created',
        self::STOCK_OPTION => 'is_out_of_stock'
    ];

    public function __construct(
        private readonly Config $config,
        private readonly Http $http,
        private readonly ToolbarMemorizer $toolbar,
        private readonly EngineResolver $engine,
        private readonly Manager $modules
    ) {
    }

    public function afterSetListOrders(Result $subject, Result $result): Result
    {
        if (!$this->isEnabled()) {
            return $result;
        }
        $list = $result->getListBlock();
        if (!$list) {
            return $result;
        }
        $available = (array)$list->getAvailableOrders() + [
            'kk_bestsellers' => __('Bestsellers'),
            'kk_newest' => __('Newest')
        ];
        if ($this->hasStockSort()) {
            $available += [self::STOCK_OPTION => __('Availability')];
        }
        $list->setAvailableOrders($available);
        return $result;
    }

    public function afterBuildQuery(Mapper $subject, array $result, RequestInterface $request): array
    {
        if ($request->getName() !== 'quick_search_container' || !$this->isEnabled()) {
            return $result;
        }
        $option = $this->toolbar->getOrder();
        if (!is_string($option) || !isset(self::FIELD_BY_OPTION[$option])) {
            return $result;
        }
        if ($option === self::STOCK_OPTION && !$this->hasStockSort()) {
            return $result;
        }

        // A facet count can execute the query before the toolbar has assigned a collection order.
        $requestedDirection = $this->toolbar->getDirection();
        $direction = is_string($requestedDirection) && strtolower($requestedDirection) === 'asc' ? 'asc' : 'desc';
        if ($option === self::STOCK_OPTION) {
            $direction = $direction === 'asc' ? 'desc' : 'asc';
        }
        $result['body']['sort'] = [
            [self::FIELD_BY_OPTION[$option] => ['order' => $direction, 'unmapped_type' => 'integer', 'missing' => '_last']],
            ['_score' => ['order' => 'desc']],
            ['kk_search_sku' => ['order' => 'asc', 'unmapped_type' => 'keyword', 'missing' => '_last']]
        ];
        return $result;
    }

    private function isEnabled(): bool
    {
        return $this->http->getFullActionName() === 'catalogsearch_result_index'
            && $this->config->enabled()
            && $this->config->get('general/sort_options') === '1'
            && in_array($this->engine->getCurrentSearchEngine(), ['opensearch', 'elasticsearch7', 'elasticsearch8'], true);
    }

    private function hasStockSort(): bool
    {
        return $this->modules->isEnabled('Magento_InventoryElasticsearch');
    }
}
