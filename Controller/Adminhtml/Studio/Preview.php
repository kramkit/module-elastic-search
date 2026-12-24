<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Studio;

use KramKit\ElasticSearch\Model\SearchService;
use KramKit\ElasticSearch\Model\Studio\Drafts;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Preview extends PostAction
{
    public function __construct(
        Context $context,
        private readonly SearchService $search,
        private readonly StoreManagerInterface $stores,
        private readonly Drafts $drafts
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $query = $this->getRequest()->getPostValue('query');
        $query = is_string($query) && mb_check_encoding($query, 'UTF-8') ? trim($query) : '';
        $store = 0;
        $result = null;

        try {
            $store = $this->postedInteger('test_store');
            if ($store === 0 || !isset($this->stores->getStores()[$store])) {
                throw new LocalizedException(__('Select an available store view.'));
            }
            if ($query === '' || mb_strlen($query) > 255 || preg_match('/[\x00-\x1F\x7F]/', $query)) {
                throw new LocalizedException(__('Enter a search phrase between 1 and 255 characters.'));
            }

            $result = $this->search->preview($query, $store);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception $exception) {
            $this->messageManager->addExceptionMessage($exception, __('The live query could not be tested.'));
        }

        $this->drafts->savePreview(mb_substr($query, 0, 255), $store, $result);
        return $this->returnToStudio(['_fragment' => 'kk-search-test']);
    }
}
