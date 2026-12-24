<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Suggest;

use KramKit\ElasticSearch\Model\SearchService;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Psr\Log\LoggerInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $json,
        private readonly SearchService $service,
        private readonly \KramKit\ElasticSearch\Model\RequestPolicy $policy,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $term = $this->request->getParam('q', '');
        if (!is_string($term) || strlen($term) > 1024 || !mb_check_encoding($term)) {
            return $result->setHttpResponseCode(400)->setData(['message' => __('Enter a valid search term.')]);
        }
        try {
            $this->policy->check($term);
            $viewed = $this->request->getParam('viewed', '');
            $ids = is_string($viewed) && preg_match('/^[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,4}$/D', $viewed)
                ? array_map('intval', explode(',', $viewed)) : [];
            return $result->setData($this->service->suggestionsForViewer($term, true, $ids));
        } catch (\OverflowException $e) {
            return $result->setHttpResponseCode(429)->setData(['message' => $e->getMessage()]);
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            return $result->setHttpResponseCode(400)->setData(['message' => $e->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Search Studio suggestions failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(503)->setData(['message' => __('Suggestions are temporarily unavailable.')]);
        }
    }
}
