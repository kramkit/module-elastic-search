<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Report;

use Magento\Backend\App\Action;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements \Magento\Framework\App\Action\HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ElasticSearch::reports';
    public function __construct(Action\Context $context, private PageFactory $pages)
    {
        parent::__construct($context);
    }
    public function execute()
    {
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->prepend(__('Search Analytics'));
        return $page;
    }
}
