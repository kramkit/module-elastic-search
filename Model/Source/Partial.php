<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

final class Partial implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'prefix', 'label' => __('Starts with')],
            ['value' => 'suffix', 'label' => __('Ends with')],
            ['value' => 'contains', 'label' => __('Contains')]
        ];
    }
}
