<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

class FieldWeights extends Field
{
    public function __construct(
        Context $context,
        private readonly CollectionFactory $attributes,
        SecureHtmlRenderer $renderer,
        array $data = []
    ) {
        parent::__construct($context, $data, $renderer);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $fields = [];
        $attributes = $this->attributes->create()->addIsSearchableFilter()->addVisibleFilter()
            ->addFieldToFilter('main_table.attribute_code', ['nin' => ['status', 'visibility', 'tax_class_id']]);
        foreach ($attributes as $attribute) {
            $input = $attribute->getFrontendInput();
            if (!in_array($input, ['text', 'textarea', 'select', 'multiselect'], true)) {
                continue;
            }
            $field = (string)$attribute->getAttributeCode();
            if (in_array($input, ['select', 'multiselect'], true)) {
                $field .= '_value';
            }
            if (preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $field)) {
                $fields[$field] = (string)($attribute->getFrontendLabel() ?: $field);
            }
        }
        asort($fields, SORT_NATURAL | SORT_FLAG_CASE);
        $config = json_encode(['KramKit_ElasticSearch/js/weights' => [
            'id' => $element->getHtmlId(), 'fields' => $fields
        ]], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        return '<div class="kk-search-weights" data-mage-init="' . $this->escapeHtmlAttr($config) . '"></div>'
            . parent::_getElementHtml($element);
    }
}
