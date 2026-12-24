<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

class CloudProvider implements \Magento\Framework\Data\OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'openai', 'label' => __('OpenAI')],
            ['value' => 'gemini', 'label' => __('Google Gemini')]
        ];
    }
}
