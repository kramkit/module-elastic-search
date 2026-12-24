<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

final class MatchMode implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'balanced', 'label' => __('Balanced · require most words')],
            ['value' => 'all', 'label' => __('Precise · require every word')],
            ['value' => 'any', 'label' => __('Broad · allow any word')],
            ['value' => 'phrase', 'label' => __('Phrase · preserve word order')]
        ];
    }
}
