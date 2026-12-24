<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

final class Width implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'theme', 'label' => __('Theme default')],
            ['value' => 'narrow', 'label' => __('Narrow')],
            ['value' => 'standard', 'label' => __('Standard')],
            ['value' => 'wide', 'label' => __('Wide')]
        ];
    }
}
