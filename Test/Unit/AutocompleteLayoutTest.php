<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Block\Autocomplete;
use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\View\Element\Template;
use Magento\Search\Helper\Data;
use Magento\Search\ViewModel\AdditionalSearchFormData;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class AutocompleteLayoutTest extends TestCase
{
    public function testStandaloneTemplateWithoutLayoutNameSkipsSearchConfiguration(): void
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->expects(self::never())->method('getValue');
        $plugin = new Autocomplete(
            new Config($scope),
            $this->createStub(Data::class),
            new AdditionalSearchFormData(),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(Manager::class),
            $scope
        );
        $block = $this->createMock(Template::class);
        $block->expects(self::once())->method('getNameInLayout')->willReturn(null);
        $block->expects(self::never())->method('setTemplate');
        $plugin->beforeToHtml($block);
    }
}
