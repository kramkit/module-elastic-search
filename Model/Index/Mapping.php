<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Index;

use Magento\Elasticsearch\Model\Adapter\FieldMapper\Product\FieldProviderInterface;

final class Mapping implements FieldProviderInterface
{
    public function getFields(array $context = []): array
    {
        return [
            'kk_search_product_id' => ['type' => 'long'],
            'kk_search_sku' => ['type' => 'keyword'],
            'kk_search_compact' => ['type' => 'keyword'],
            'kk_search_child_sku' => ['type' => 'keyword'],
            'kk_search_child_compact' => ['type' => 'keyword'],
            'kk_search_identifier' => ['type' => 'keyword'],
            'kk_search_identifier_compact' => ['type' => 'keyword'],
            'kk_search_category' => ['type' => 'text'],
            'kk_search_normalized' => ['type' => 'text', 'analyzer' => 'kk_search_text'],
            'kk_search_dictionary' => ['type' => 'keyword'],
            'kk_search_created' => ['type' => 'integer'],
            'kk_search_sales' => ['type' => 'integer']
        ];
    }
}
