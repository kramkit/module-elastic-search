<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Studio;

use KramKit\ElasticSearch\Model\Studio\RuleCatalog;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Change extends PostAction
{
    public function __construct(Context $context, private readonly RuleCatalog $catalog)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        try {
            $id = $this->postedInteger('rule_id');
            if ($id === 0) {
                throw new LocalizedException(__('Select an existing search rule.'));
            }

            $operation = $this->getRequest()->getPostValue('operation');
            switch ($operation) {
                case 'enable':
                    $this->catalog->save($id, ['is_active' => 1]);
                    $message = __('The search rule was enabled.');
                    break;
                case 'disable':
                    $this->catalog->save($id, ['is_active' => 0]);
                    $message = __('The search rule was disabled.');
                    break;
                case 'duplicate':
                    $this->catalog->duplicate($id);
                    $message = __('A disabled copy of the search rule was created.');
                    break;
                case 'delete':
                    $this->catalog->delete($id);
                    $message = __('The search rule was deleted.');
                    break;
                default:
                    throw new LocalizedException(__('Select a supported rule action.'));
            }

            $this->messageManager->addSuccessMessage($message);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception $exception) {
            $this->messageManager->addExceptionMessage($exception, __('The search rule could not be updated.'));
        }

        $filters = $this->catalog->filters($this->getRequest()->getPostValue());
        $rawPage = $this->getRequest()->getPostValue('p');
        $page = filter_var($rawPage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        return $this->returnToStudio(['_query' => $filters + ['p' => $page], '_fragment' => 'kk-search-rules']);
    }
}
