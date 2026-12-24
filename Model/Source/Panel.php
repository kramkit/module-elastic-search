<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

final class Panel implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'auto', 'label' => __('Responsive')],
            ['value' => 'compact', 'label' => __('Compact list')],
            ['value' => 'wide', 'label' => __('Wide panel')],
            ['value' => 'fullscreen', 'label' => __('Full screen')]
        ];
    }
}
