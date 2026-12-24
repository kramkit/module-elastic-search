<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Studio;

use KramKit\ElasticSearch\Model\RuleValidator;
use KramKit\ElasticSearch\Model\Studio\Drafts;
use KramKit\ElasticSearch\Model\Studio\RuleCatalog;
use KramKit\ElasticSearch\Model\Studio\RuleCsv;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Import extends PostAction
{
    public function __construct(
        Context $context,
        private readonly RuleCsv $csv,
        private readonly RuleCatalog $catalog,
        private readonly Drafts $drafts,
        private readonly RuleValidator $validator
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        try {
            $operation = $this->getRequest()->getPostValue('operation');
            switch ($operation) {
                case 'review':
                    $this->drafts->clearImport();
                    $this->drafts->stageImport($this->csv->import($this->getUpload()));
                    break;
                case 'confirm':
                    $token = $this->getRequest()->getPostValue('token');
                    $rows = $this->drafts->confirmImport(is_string($token) ? $token : '');
                    $rows = array_map($this->validator->validate(...), $rows);
                    $this->catalog->import($rows);
                    $this->drafts->clearImport();
                    $this->messageManager->addSuccessMessage(__('Imported %1 search rules.', count($rows)));
                    return $this->returnToStudio(['_fragment' => 'kk-search-rules']);
                case 'cancel':
                    $this->drafts->clearImport();
                    break;
                default:
                    throw new LocalizedException(__('Select a supported import action.'));
            }
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception $exception) {
            $this->messageManager->addExceptionMessage($exception, __('The CSV could not be processed.'));
        }

        return $this->returnToStudio(['_fragment' => 'kk-search-transfer']);
    }

    private function getUpload(): string
    {
        $file = $this->getRequest()->getFiles('rules');
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
            throw new LocalizedException(__('Choose a CSV file no larger than 512 KB and upload it again.'));
        }
        if (($file['size'] ?? 0) > RuleCsv::MAX_BYTES || !is_uploaded_file($file['tmp_name'])) {
            throw new LocalizedException(__('Choose a CSV file no larger than 512 KB and upload it again.'));
        }

        $content = file_get_contents($file['tmp_name'], false, null, 0, RuleCsv::MAX_BYTES + 1);
        if ($content === false) {
            throw new LocalizedException(__('The uploaded CSV could not be read.'));
        }

        return $content;
    }
}
