<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Studio;

use KramKit\ElasticSearch\Model\Studio\RuleCatalog;
use KramKit\ElasticSearch\Model\Studio\RuleCsv;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Context $context,
        private readonly RuleCatalog $catalog,
        private readonly RuleCsv $csv,
        private readonly RawFactory $rawFactory
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $filters = $this->catalog->filters($this->getRequest()->getQueryValue());
        try {
            $rows = $this->catalog->export($filters, RuleCsv::MAX_ROWS + 1);
            return $this->rawFactory->create()
                ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="search-rules.csv"', true)
                ->setHeader('Cache-Control', 'no-store', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)
                ->setContents($this->csv->export($rows));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception $exception) {
            $this->messageManager->addExceptionMessage($exception, __('The CSV could not be exported.'));
        }

        return $this->resultRedirectFactory->create()->setPath(
            'kksearch/studio/index',
            ['_query' => $filters, '_fragment' => 'kk-search-transfer']
        );
    }
}
