<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Block;

use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\View\Element\Template;
use Magento\Search\Helper\Data as SearchHelper;
use Magento\Search\ViewModel\AdditionalSearchFormData;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Autocomplete
{
    private const THEMES = [
        'top.search' => 'luma',
        'header-search' => 'hyva',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly SearchHelper $search,
        private readonly AdditionalSearchFormData $additionalFormData,
        private readonly StoreManagerInterface $stores,
        private readonly ModuleManager $modules,
        private readonly ScopeConfigInterface $scope
    ) {
    }

    public function beforeToHtml(Template $block): void
    {
        $theme = self::THEMES[(string)$block->getNameInLayout()] ?? null;
        if ($theme === null || !$this->config->enabled() || $this->config->get('autocomplete/enabled') !== '1') {
            return;
        }

        $block->setData('kramkit_search_autocomplete', $this);
        $block->setData('kramkit_search_theme', $theme);
        $block->setTemplate('KramKit_ElasticSearch::autocomplete.phtml');
    }

    public function getSearchHelper(): SearchHelper
    {
        return $this->search;
    }

    public function getFormFields(Template $block): array
    {
        $formData = $block->getData('additionalSearchFormData');
        return ($formData instanceof AdditionalSearchFormData ? $formData : $this->additionalFormData)->getFormData();
    }

    public function getSettings(): array
    {
        $layout = $this->config->get('autocomplete/layout');
        $accent = $this->config->get('autocomplete/accent');
        return [
            'min' => $this->config->number('autocomplete/min_chars', 1, 10),
            'maximum' => $this->config->number('autocomplete/maximum', 10, 128),
            'products' => $this->config->number('autocomplete/products', 1, 16),
            'delay' => $this->config->number('autocomplete/delay', 80, 1000),
            'recent' => $this->config->get('autocomplete/recent') === '1',
            'viewed' => $this->config->get('autocomplete/viewed') === '1',
            'account_history' => $this->config->get('autocomplete/account_history') === '1',
            'multiple' => $this->config->get('autocomplete/multiple_wishlists') === '1'
                && $this->modules->isEnabled('Magento_MultipleWishlist')
                && $this->scope->isSetFlag('wishlist/general/multiple_enabled', ScopeInterface::SCOPE_STORE),
            'wishlist' => $this->config->get('autocomplete/wishlist') === '1'
                && $this->modules->isEnabled('Magento_Wishlist')
                && $this->scope->isSetFlag('wishlist/general/active', ScopeInterface::SCOPE_STORE),
            'cart' => $this->config->get('autocomplete/cart') === '1',
            'shortcut' => $this->config->get('autocomplete/shortcut') === '1',
            'first_click' => $this->config->get('autocomplete/first_click') !== '0',
            'autofocus' => $this->config->get('autocomplete/autofocus') === '1',
            'show_count' => $this->config->get('autocomplete/show_count') !== '0',
            'show_sku' => $this->config->get('autocomplete/show_sku') !== '0',
            'show_stock' => $this->config->get('autocomplete/show_stock') !== '0',
            'mouse' => $this->config->get('autocomplete/mouse') === '1',
            'button' => $this->config->get('autocomplete/button') !== '0',
            'layout' => in_array($layout, ['compact', 'wide', 'fullscreen'], true) ? $layout : 'auto',
            'panel_width' => $this->width('panel_width'),
            'input_width' => $this->width('input_width'),
            'accent' => preg_match('/^#[a-f0-9]{6}$/iD', $accent) ? $accent : '#146153',
            'order' => $this->config->get('autocomplete/order'),
            'titles' => $this->config->get('autocomplete/titles'),
            'placeholder' => trim($this->config->get('autocomplete/placeholder')),
            'store' => (int) $this->stores->getStore()->getId(),
        ];
    }

    private function width(string $name): string
    {
        $width = $this->config->get('autocomplete/' . $name);
        return in_array($width, ['narrow', 'standard', 'wide'], true) ? $width : 'theme';
    }
}
