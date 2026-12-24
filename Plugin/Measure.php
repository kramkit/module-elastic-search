<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\Analytics\Recorder;
use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\SearchService;
use Magento\CatalogSearch\Block\Result;
use Magento\Framework\App\RequestInterface;
use Magento\Search\Model\QueryFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

final class Measure
{
    public function __construct(
        private readonly Config $config,
        private readonly QueryFactory $queries,
        private readonly RequestInterface $request,
        private readonly \Magento\Framework\App\Response\Http $response,
        private readonly StoreManagerInterface $stores,
        private readonly Recorder $recorder,
        private readonly SearchService $search,
        private readonly LoggerInterface $logger
    ) {
    }

    public function afterToHtml(Result $subject, string $result): string
    {
        if (!$this->config->enabled() || $subject->getNameInLayout() !== 'search.result'
            || $subject->hasData('kk_search_rendered') || !$subject->hasData('result_count')) {
            return $result;
        }
        $subject->setData('kk_search_rendered', true);
        try {
            $query = (string)$this->queries->get()->getQueryText();
            $count = (int)$subject->getData('result_count');
            $storeId = (int)$this->stores->getStore()->getId();
            if (!array_diff(array_keys($this->request->getParams()), ['q', '___store', '___from_store'])) {
                $this->recorder->record($query, $count, 'results', $storeId);
                // Reuse the visible, store-filtered result after the native search layer has been created.
                if ($count === 1 && $query !== '' && $this->config->get('content/single')
                    && !$this->response->isRedirect() && $subject->getListBlock()) {
                    $product = $subject->getListBlock()->getLoadedProductCollection()->getFirstItem();
                    if ($product->getId()) {
                        $this->response->setNoCacheHeaders();
                        $this->response->setRedirect($product->getProductUrl(), 302);
                        return '';
                    }
                }
            }
            $panel = $subject->getChildBlock('kk_search_links');
            if (!$panel || !$this->config->get('content/results')) {
                return $result;
            }
            $names = [];
            if ($count && $subject->getListBlock()) {
                foreach ($subject->getListBlock()->getLoadedProductCollection() as $product) {
                    $names[] = (string)$product->getName();
                    if (count($names) >= 8) {
                        break;
                    }
                }
            }
            $data = $this->search->related($query, $count, $names);
            $data['query'] = $query;
            $data['refinement'] = (string)$this->request->getParam('kk_within', '');
            $data['within'] = $this->config->get('content/within') && ($count || $data['refinement'] !== '');
            $data['tabs'] = $this->config->get('content/tabs');
            $data['filters'] = [];
            foreach ($this->request->getParams() as $key => $value) {
                if (is_string($key) && is_scalar($value) && preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $key)
                    && !in_array($key, ['form_key', 'p', 'q', 'kk_within', 'uenc', 'key', 'token', 'sid', 'isajax'], true)) {
                    $data['filters'][$key] = (string)$value;
                }
            }
            $data['empty_html'] = '';
            $identifier = trim($this->config->get('content/empty_block'));
            if (!$count && $identifier !== '') {
                $data['empty_html'] = $panel->getLayout()->createBlock(\Magento\Cms\Block\Block::class)
                    ->setBlockId($identifier)->toHtml();
            }
            $panel->setData('links', $data);
            return $panel->toHtml() . $result;
        } catch (\Throwable $error) {
            $this->logger->warning('Search Studio could not display related content.', ['exception' => $error]);
            return $result;
        }
    }
}
