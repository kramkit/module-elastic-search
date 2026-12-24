<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Brands;

use KramKit\ElasticSearch\Model\BrandDirectory;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\View\Result\PageFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(private BrandDirectory $brands, private PageFactory $pages, private ForwardFactory $forwards)
    {
    }

    public function execute()
    {
        if (!$this->brands->enabled()) {
            return $this->forwards->create()->forward('noroute');
        }
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Brands'));
        return $page;
    }
}
