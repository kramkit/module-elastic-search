<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

class QueryMode implements \Magento\Framework\Data\OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'cached', 'label' => __('Cached phrases only')],
            ['value' => 'approved', 'label' => __('Generate for approved phrases')],
            ['value' => 'live', 'label' => __('Generate for eligible live searches')]
        ];
    }
}
