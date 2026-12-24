<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Block\Widget;

use KramKit\ElasticSearch\Block\Autocomplete;
use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\View\Element\Template;
use Magento\Widget\Block\BlockInterface;

class Search extends Template implements BlockInterface
{
    protected $_template = 'KramKit_ElasticSearch::widget.phtml';

    public function __construct(
        Template\Context $context,
        private readonly Autocomplete $autocomplete,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isAutocompleteEnabled(): bool
    {
        return $this->config->enabled() && $this->config->get('autocomplete/enabled') === '1';
    }

    public function getAutocomplete(): Autocomplete
    {
        return $this->autocomplete;
    }

    public function renderAutocomplete(): string
    {
        $child = $this->getLayout()->createBlock(Template::class);
        $child->setData('kramkit_search_autocomplete', $this->autocomplete);
        $child->setData('kramkit_search_theme', 'luma');
        $child->setData('kramkit_search_instance_id', 'kk-widget-' . bin2hex(random_bytes(8)));
        $child->setTemplate('KramKit_ElasticSearch::autocomplete.phtml');
        return $child->toHtml();
    }
}
