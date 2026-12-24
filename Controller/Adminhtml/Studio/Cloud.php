<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Studio;

use KramKit\ElasticSearch\Model\Analytics\Vocabulary;
use KramKit\ElasticSearch\Model\Cloud\Client;
use KramKit\ElasticSearch\Model\Cloud\Matcher;
use KramKit\ElasticSearch\Model\Config;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Store\Model\StoreManagerInterface;

class Cloud extends PostAction
{
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Client $client,
        private readonly Matcher $matcher,
        private readonly Vocabulary $vocabulary
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_ElasticSearch::settings');
    }

    public function execute(): Redirect
    {
        $destination = ['_fragment' => 'kk-search-cloud'];
        try {
            $id = $this->postedInteger('store_id');
            $store = $this->stores->getStores()[$id] ?? null;
            $values = $this->getRequest()->getPostValue();
            $phrase = is_string($values['phrase'] ?? null) ? trim($values['phrase']) : '';
            $action = $values['operation'] ?? null;
            if (!$store || !$store->isActive() || !$this->config->enabled($id)
                || $this->config->get('cloud/enabled', $id) !== '1'
                || ($values['confirm'] ?? null) !== '1' || !Matcher::eligible($phrase)
                || !in_array($action, ['synonyms', 'warm'], true)) {
                $this->messageManager->addErrorMessage(__('Select an enabled store and confirm a public phrase of 2 to 128 characters.'));
            } elseif ($action === 'warm') {
                $rows = $this->matcher->search($phrase, $id, true);
                $this->messageManager->addSuccessMessage(__('The phrase is cached with %1 candidates.', count($rows)));
            } else {
                $synonyms = $this->client->synonyms($id, $phrase, (string)$store->getConfig('general/locale/code'));
                $created = $synonyms && $this->vocabulary->apply($id, [[
                    'phrase' => $phrase, 'value' => implode(',', $synonyms), 'generated' => true
                ]]);
                if ($created) {
                    $destination = ['_fragment' => 'kk-search-rules'];
                    $this->messageManager->addSuccessMessage(__('A disabled synonym draft is ready. Review it before activation.'));
                } else {
                    $this->messageManager->addNoticeMessage(__('No draft was added. Check for an existing rule or try another phrase.'));
                }
            }
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(
                __('Cloud AI could not finish this action. Check the key, daily limit and published model, then retry after one minute.')
            );
        }
        return $this->returnToStudio($destination);
    }
}
