<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Brands;

use KramKit\ElasticSearch\Model\BrandDirectory;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\View\Result\PageFactory;

class View implements HttpGetActionInterface
{
    public function __construct(
        private BrandDirectory $brands,
        private RequestInterface $request,
        private PageFactory $pages,
        private ForwardFactory $forwards
    ) {
    }

    public function execute()
    {
        $id = $this->request->getParam('id');
        $id = is_scalar($id) ? filter_var($id, FILTER_VALIDATE_INT) : false;
        $brands = $this->brands->brands();
        if (!$id || !isset($brands[$id])) {
            return $this->forwards->create()->forward('noroute');
        }
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set($brands[$id]['name']);
        return $page;
    }
}
