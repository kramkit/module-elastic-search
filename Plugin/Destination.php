<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Rules;
use Magento\CatalogSearch\Controller\Result\Index;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Search\Model\PopularSearchTerms;
use Magento\Search\Model\QueryFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

final class Destination
{
    public function __construct(
        private readonly Config $config,
        private readonly Rules $rules,
        private readonly QueryFactory $queries,
        private readonly StoreManagerInterface $stores,
        private readonly RedirectFactory $redirects,
        private readonly \KramKit\ElasticSearch\Model\RequestPolicy $policy,
        private readonly \Magento\Framework\App\Request\Http $request,
        private readonly \Magento\Framework\Message\ManagerInterface $messages,
        private readonly LoggerInterface $logger
    ) {
    }

    public function aroundExecute(Index $subject, callable $proceed)
    {
        if ($this->config->enabled()) {
            try {
                $store = $this->stores->getStore();
                try {
                    $this->policy->check($this->request->getParam('q', ''));
                    $this->policy->check($this->request->getParam('kk_within', ''), false);
                } catch (\Magento\Framework\Exception\LocalizedException|\OverflowException $e) {
                    $this->messages->addErrorMessage($e->getMessage());
                    return $this->redirects->create()->setUrl($store->getBaseUrl());
                }
                $phrase = (string)$this->queries->get()->getQueryText();
                $path = $this->rules->forQuery($phrase, (int)$store->getId())['redirect'];
                if ($path !== '') {
                    return $this->redirects->create()->setUrl($store->getUrl('', ['_direct' => $path, '_nosid' => true]));
                }
            } catch (\Throwable $error) {
                $this->logger->warning('Search Studio could not load search destinations.', ['exception' => $error]);
            }
        }
        return $proceed();
    }

    /** Scheduled rules and impression counts need a current result, including for popular terms. */
    public function afterIsCacheable(PopularSearchTerms $subject, bool $result, string $term, int $storeId): bool
    {
        return $result && !$this->config->enabled($storeId);
    }
}
