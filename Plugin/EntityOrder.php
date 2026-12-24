<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\Config;
use Magento\Elasticsearch\SearchAdapter\Query\Builder\Sort\EntityId;
use Magento\Search\Model\EngineResolver;

final class EntityOrder
{
    public function __construct(private readonly Config $config, private readonly EngineResolver $engine)
    {
    }

    /** Use numeric doc values for the catalog tie-breaker on engines that restrict sorting on metadata. */
    public function afterBuild(EntityId $subject, array $result, $attribute, string $direction): array
    {
        if (!$this->config->enabled() || $this->engine->getCurrentSearchEngine() !== 'elasticsearch8') {
            return $result;
        }
        return ['kk_search_product_id' => ['order' => $direction, 'unmapped_type' => 'long', 'missing' => '_last']];
    }
}
