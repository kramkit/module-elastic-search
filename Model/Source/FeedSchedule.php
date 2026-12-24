<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

final class FeedSchedule implements \Magento\Framework\Data\OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => '', 'label' => __('Manual imports only')],
            ['value' => 'json', 'label' => __('Hourly JSON snapshot')],
            ['value' => 'csv', 'label' => __('Hourly CSV snapshot')]
        ];
    }
}
