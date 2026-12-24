<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Query;
use KramKit\ElasticSearch\Model\Engine\Rules;
use Magento\Elasticsearch\ElasticAdapter\SearchAdapter\Mapper;
use Magento\Elasticsearch\Model\Adapter\FieldMapperInterface;
use Magento\Framework\Search\Request\Query\BoolExpression;
use Magento\Framework\Search\Request\Query\MatchQuery;
use Magento\Framework\App\RequestInterface as HttpRequest;
use Magento\Framework\Search\RequestInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

final class Relevance
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Rules $rules,
        private readonly Query $query,
        private readonly FieldMapperInterface $fields,
        private readonly HttpRequest $http,
        private readonly \Magento\Search\Model\EngineResolver $engine,
        private readonly LoggerInterface $logger
    ) {
    }

    public function afterBuildQuery(Mapper $subject, array $result, RequestInterface $request): array
    {
        // Elasticsearch returns IDs as hit metadata. A doc-value lookup on the metadata field is restricted.
        if ($this->engine->getCurrentSearchEngine() === 'elasticsearch8' && $this->config->enabled()
            && isset($result['body']['docvalue_fields']) && is_array($result['body']['docvalue_fields'])) {
            $fields = array_values(array_filter($result['body']['docvalue_fields'],
                static fn($field) => !in_array($field, ['_id', '_score'], true)));
            if ($fields) {
                $result['body']['docvalue_fields'] = $fields;
            } else {
                unset($result['body']['docvalue_fields']);
            }
            if (($result['body']['stored_fields'] ?? '') === '_none_') {
                unset($result['body']['stored_fields']);
                $result['body']['_source'] ??= false;
            }
        }
        if (!in_array($request->getName(), [
            'quick_search_container', 'graphql_product_search', 'graphql_product_search_with_aggregation'
        ], true) || empty($result['body']['query']['bool']['should'])) {
            return $result;
        }
        try {
            $storeId = (int)$this->stores->getStore()->getId();
            $root = $request->getQuery();
            if (!$this->config->enabled($storeId) || !$root instanceof BoolExpression) {
                return $result;
            }
            foreach ($root->getShould() as $match) {
                if (!$match instanceof MatchQuery || !in_array($match->getName(), ['search', 'partial_search'], true)) {
                    continue;
                }
                $input = trim((string)$match->getValue());
                if ($input === '' || mb_strlen($input) > 255) {
                    return $result;
                }
                $settings = [];
                foreach (['mode', 'attributes', 'prefix', 'sku_contains', 'fuzzy', 'stock', 'partial_type',
                    'mappings', 'child_sku', 'identifiers', 'stock_last', 'analyzer', 'dictionary'] as $key) {
                    $settings[$key] = $this->config->get('general/' . $key, $storeId);
                }
                $settings['category_weight'] = $this->config->number('general/category_weight', 0, 50, $storeId);
                $settings['partial_min'] = $this->config->number('general/partial_min', 1, 12, $storeId);
                $settings['fuzzy_min'] = $this->config->number('general/fuzzy_min', 3, 12, $storeId);
                $settings['fresh'] = $this->config->number('general/fresh', 0, 10, $storeId);
                $settings['bestsellers'] = $this->config->number('general/bestsellers', 0, 10, $storeId);
                $settings['semantic_weight'] = $this->config->number('general/semantic_weight', 1, 50, $storeId);
                $plan = $this->rules->forQuery($input, $storeId);
                if ($this->http->getModuleName() === 'catalogsearch' && $this->config->get('content/within', $storeId)) {
                    $within = $this->http->getParam('kk_within');
                    if (is_string($within)) {
                        $plan['within'] = \KramKit\ElasticSearch\Model\Engine\Text::clean($within);
                    }
                }
                if ($this->http->getModuleName() === 'kksearch' && $this->http->getActionName() === 'index'
                    && !$this->config->get('autocomplete/rules', $storeId)) {
                    $plan['pins'] = $plan['boosts'] = $plan['conditions'] = [];
                }
                if ($plan['budget']) {
                    $settings['currency_rate'] = (float)$this->stores->getStore()->getCurrentCurrencyRate();
                    $settings['price_field'] = $this->fields->getFieldName('price');
                }
                $result['body'] = $this->query->apply($result['body'], $plan, $settings);
                break;
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Search Studio could not enrich the catalog query.', ['exception' => $error]);
        }
        return $result;
    }
}
