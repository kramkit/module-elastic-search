<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Studio;

use KramKit\ElasticSearch\Model\RuleValidator;
use KramKit\ElasticSearch\Model\SearchService;
use Magento\Store\Model\StoreManagerInterface;
use KramKit\ElasticSearch\Model\Studio\Drafts;
use KramKit\ElasticSearch\Model\Studio\RuleCatalog;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Save extends PostAction
{
    public function __construct(
        Context $context,
        private readonly RuleValidator $validator,
        private readonly RuleCatalog $catalog,
        private readonly SearchService $search,
        private readonly StoreManagerInterface $stores,
        private readonly Drafts $drafts
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $id = 0;
        $data = $this->getRequest()->getPostValue();
        try {
            $id = $this->postedInteger('rule_id');
            $rule = $this->validator->validate($data);
            if (($data['compare'] ?? '') === '1') {
                $query = trim(is_string($data['test_query'] ?? null) ? $data['test_query'] : '');
                $storeId = $this->postedInteger('test_store');
                if ($query === '' || !mb_check_encoding($query) || mb_strlen($query) > 255 || !isset($this->stores->getStores()[$storeId])) {
                    throw new LocalizedException(__('Enter a test query and select a store view.'));
                }
                $comparison = $this->search->compare($query, $storeId, $rule, $id);
                $this->drafts->saveEditor($id, $data);
                $this->drafts->saveComparison($id, $query, $storeId, $comparison);
                return $this->returnToStudio(['edit' => $id ?: 'new', '_fragment' => 'kk-search-comparison']);
            }
            $this->catalog->save($id, $rule);
            $this->messageManager->addSuccessMessage(__('The search rule was saved.'));
            return $this->returnToStudio(['_fragment' => 'kk-search-rules']);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception $exception) {
            $this->messageManager->addExceptionMessage($exception, __('The rule could not be processed. Check its values and search connection.'));
        }

        $this->drafts->saveEditor($id, $data);
        return $this->returnToStudio(['edit' => $id ?: 'new', '_fragment' => 'kk-search-editor']);
    }
}
