<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Studio;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

abstract class PostAction extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    protected function returnToStudio(array $parameters = []): Redirect
    {
        return $this->resultRedirectFactory->create()->setPath('kksearch/studio/index', $parameters);
    }

    protected function postedInteger(string $key): int
    {
        $value = filter_var(
            $this->getRequest()->getPostValue($key),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );
        if ($value === false) {
            throw new LocalizedException(__('Refresh Search Studio and try again.'));
        }

        return $value;
    }
}
