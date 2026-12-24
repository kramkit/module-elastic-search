<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Source\Analyzer;
use Magento\Elasticsearch\Model\Adapter\Index\BuilderInterface;

final class Analysis
{
    private \WeakMap $stores;

    public function __construct(private readonly Config $config)
    {
        $this->stores = new \WeakMap();
    }

    public function beforeSetStoreId(BuilderInterface $subject, $storeId): void
    {
        $this->stores[$subject] = (int)$storeId;
    }

    public function afterBuild(BuilderInterface $subject, array $settings): array
    {
        $id = $this->stores[$subject] ?? null;
        $mode = $this->config->get('general/analyzer', $id);
        $analyzer = $settings['analysis']['analyzer']['default'] ?? ['type' => 'standard'];
        if ($mode === 'whitespace') {
            $analyzer = ['type' => 'custom', 'tokenizer' => 'whitespace', 'filter' => ['lowercase', 'asciifolding']];
        } elseif (in_array($mode, ['standard', 'smartcn', 'kuromoji', 'nori', 'cjk', ...Analyzer::LANGUAGES], true)) {
            $analyzer = ['type' => $mode];
            if (in_array($mode, Analyzer::LANGUAGES, true) && !$this->config->get('general/language_stops', $id)) {
                $analyzer['stopwords'] = '_none_';
            }
        }
        $settings['analysis']['analyzer']['kk_search_text'] = $analyzer;
        return $settings;
    }
}
