<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Plugin\SortOptions;
use Magento\Catalog\Block\Product\ListProduct;
use Magento\Catalog\Model\Product\ProductList\ToolbarMemorizer;
use Magento\CatalogSearch\Block\Result;
use Magento\Elasticsearch\ElasticAdapter\SearchAdapter\Mapper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Module\Manager;
use Magento\Framework\Search\RequestInterface;
use Magento\Search\Model\EngineResolver;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class SortOptionsTest extends TestCase
{
    public function testTheToolbarAppendsSortOptionsAndKeepsItsNativeDefault(): void
    {
        $block = $this->createStub(Result::class);
        $list = (new ReflectionClass(ListProduct::class))->newInstanceWithoutConstructor();
        $list->setAvailableOrders(['price' => 'Price', 'relevance' => 'Relevance']);
        $list->setDefaultSortBy('relevance');
        $block->method('getListBlock')->willReturn($list);

        $this->plugin(stock: false)->afterSetListOrders($block, $block);
        self::assertSame(['price', 'relevance', 'kk_bestsellers', 'kk_newest'], array_keys($list->getAvailableOrders()));
        $this->plugin()->afterSetListOrders($block, $block);
        self::assertArrayHasKey('kk_stock', $list->getAvailableOrders());
        self::assertSame('relevance', $list->getDefaultSortBy());
    }

    public function testTheSelectedOrderSortsBeforePagingAndKeepsMagentoSearchFilters(): void
    {
        $native = [
            'index' => 'magento_product_3',
            'body' => [
                'query' => ['term' => ['category_ids' => 17]],
                'sort' => [],
                'from' => 24,
                'size' => 12
            ]
        ];
        $expected = $native;
        $expected['body']['sort'] = [
            ['kk_search_sales' => ['order' => 'desc', 'unmapped_type' => 'integer', 'missing' => '_last']],
            ['_score' => ['order' => 'desc']],
            ['kk_search_sku' => ['order' => 'asc', 'unmapped_type' => 'keyword', 'missing' => '_last']]
        ];
        self::assertSame($expected, $this->sorted($this->plugin('kk_bestsellers'), $native));

        $newest = $this->sorted($this->plugin('kk_newest', 'asc'), $native);
        self::assertSame('asc', $newest['body']['sort'][0]['kk_search_created']['order']);
    }

    public function testStockSortDefaultsToSalableFirstAndRequiresAnInventoryField(): void
    {
        $native = ['body' => ['sort' => [['_score' => 'desc']]]];
        $inStock = $this->sorted($this->plugin('kk_stock'), $native);
        self::assertSame('asc', $inStock['body']['sort'][0]['is_out_of_stock']['order']);
        $outOfStock = $this->sorted($this->plugin('kk_stock', 'asc'), $native);
        self::assertSame('desc', $outOfStock['body']['sort'][0]['is_out_of_stock']['order']);
        self::assertSame($native, $this->sorted($this->plugin('kk_stock', stock: false), $native));
    }

    public function testNativeOrdersAndOtherSearchContextsKeepTheirOriginalSort(): void
    {
        $native = ['body' => ['sort' => [['price_0_1' => 'asc']]]];
        self::assertSame($native, $this->sorted($this->plugin('price'), $native));
        self::assertSame($native, $this->sorted($this->plugin('relevance'), $native));
        self::assertSame($native, $this->sorted($this->plugin('kk_newest', enabled: false), $native));
        self::assertSame($native, $this->sorted($this->plugin('kk_newest', action: 'catalog_category_view'), $native));
        self::assertSame($native, $this->sorted($this->plugin('kk_newest', engine: 'other'), $native));
        self::assertSame($native, $this->sorted($this->plugin('kk_newest'), $native, 'catalog_view_container'));
    }

    private function sorted(SortOptions $plugin, array $result, string $requestName = 'quick_search_container'): array
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getName')->willReturn($requestName);
        return $plugin->afterBuildQuery($this->createStub(Mapper::class), $result, $request);
    }

    private function plugin(
        string $option = '',
        string $direction = '',
        bool $stock = true,
        bool $enabled = true,
        string $action = 'catalogsearch_result_index',
        string $engine = 'opensearch'
    ): SortOptions {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static fn(string $path) => match ($path) {
            'kramkit_search/general/enabled' => '1',
            'kramkit_search/general/sort_options' => $enabled ? '1' : '0',
            default => ''
        });
        $http = $this->createStub(Http::class);
        $http->method('getFullActionName')->willReturn($action);
        $toolbar = $this->createStub(ToolbarMemorizer::class);
        $toolbar->method('getOrder')->willReturn($option);
        $toolbar->method('getDirection')->willReturn($direction);
        $resolver = $this->createStub(EngineResolver::class);
        $resolver->method('getCurrentSearchEngine')->willReturn($engine);
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn($stock);
        return new SortOptions(new Config($scope), $http, $toolbar, $resolver, $modules);
    }
}
