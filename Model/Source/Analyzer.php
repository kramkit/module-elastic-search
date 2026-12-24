<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

final class Analyzer implements OptionSourceInterface
{
    public const LANGUAGES = [
        'arabic', 'armenian', 'basque', 'bengali', 'brazilian', 'bulgarian', 'catalan', 'czech', 'danish',
        'dutch', 'english', 'finnish', 'french', 'german', 'greek', 'hindi', 'hungarian', 'indonesian',
        'irish', 'italian', 'latvian', 'lithuanian', 'norwegian', 'persian', 'portuguese', 'romanian',
        'russian', 'sorani', 'spanish', 'swedish', 'turkish', 'thai'
    ];

    public function toOptionArray(): array
    {
        $labels = [
            'default' => __('Magento store analyzer'),
            'standard' => __('Standard tokens without stemming'),
            'whitespace' => __('Whitespace and lowercase'),
            'cjk' => __('Chinese, Japanese and Korean bigrams'),
            'smartcn' => __('Simplified Chinese (requires analysis-smartcn)'),
            'kuromoji' => __('Japanese (requires analysis-kuromoji)'),
            'nori' => __('Korean (requires analysis-nori)')
        ];
        foreach (self::LANGUAGES as $language) {
            $labels[$language] = __(ucfirst($language));
        }
        $result = [];
        foreach ($labels as $value => $label) {
            $result[] = ['value' => $value, 'label' => $label];
        }
        return $result;
    }
}
