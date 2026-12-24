<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\History;

use KramKit\ElasticSearch\Model\AccountHistory;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Index implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $json,
        private readonly Validator $validator,
        private readonly StoreManagerInterface $stores,
        private readonly Session $customer,
        private readonly AccountHistory $history,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Json
    {
        $response = $this->json->create()
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true);
        $storeId = (int) $this->stores->getStore()->getId();
        if (!$this->history->available($storeId)) {
            return $response->setHttpResponseCode(404)->setData(['enabled' => false]);
        }
        if (!$this->customer->isLoggedIn()) {
            return $response->setHttpResponseCode(401)->setData(['enabled' => false]);
        }
        if (!is_string($this->request->getParam('form_key')) || !$this->validator->validate($this->request)) {
            return $response->setHttpResponseCode(403)->setData(['enabled' => false]);
        }

        $customerId = (int) $this->customer->getCustomerId();
        try {
            return $this->handle($response, $customerId, $storeId);
        } catch (\Throwable $error) {
            $this->logger->error('Account search history request failed.', ['exception' => $error]);
            return $response->setHttpResponseCode(503)->setData(['message' => __('Account history is temporarily unavailable.')]);
        }
    }

    private function handle(Json $response, int $customerId, int $storeId): Json
    {
        $action = $this->request->getParam('action');
        $sessionKey = 'kramkit_search_history_grant_' . $storeId;
        if ($action === 'record') {
            return $this->record($response, $customerId, $storeId, $sessionKey);
        }
        if ($action === 'disable') {
            $this->history->disable($customerId, $storeId);
            $this->customer->unsetData($sessionKey);
            return $response->setData(['enabled' => false]);
        }
        if ($action === 'enable') {
            $this->history->enable($customerId, $storeId);
        } elseif ($action === 'clear') {
            $this->history->clear($customerId, $storeId);
        } elseif ($action !== 'status' && $action !== 'consent') {
            return $response->setHttpResponseCode(400)->setData(['message' => __('Invalid account history action.')]);
        }

        $data = $action === 'consent'
            ? ['enabled' => $this->history->consent($customerId, $storeId)]
            : $this->history->snapshot($customerId, $storeId);
        if ($data['enabled']) {
            $data['grant'] = $this->grant($sessionKey, $customerId);
        } else {
            $this->customer->unsetData($sessionKey);
        }
        return $response->setData($data);
    }

    private function grant(string $sessionKey, int $customerId): string
    {
        $grant = $this->customer->getData($sessionKey);
        if (!is_array($grant) || ($grant['customer'] ?? 0) !== $customerId || !is_string($grant['value'] ?? null)) {
            $grant = ['customer' => $customerId, 'value' => bin2hex(random_bytes(24))];
            $this->customer->setData($sessionKey, $grant);
        }
        return $grant['value'];
    }

    private function record(Json $response, int $customerId, int $storeId, string $sessionKey): Json
    {
        $stored = $this->customer->getData($sessionKey);
        $grant = $this->request->getParam('grant');
        if (!is_string($grant) || !is_array($stored) || ($stored['customer'] ?? 0) !== $customerId
            || !is_string($stored['value'] ?? null)
            || !hash_equals($stored['value'], $grant)
        ) {
            return $response->setHttpResponseCode(403)->setData(['enabled' => false]);
        }
        $kind = $this->request->getParam('kind');
        $id = filter_var($this->request->getParam('id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295],
        ]);
        if (!in_array($kind, ['search', 'view'], true) || $id === false) {
            return $response->setHttpResponseCode(400)->setData(['message' => __('Invalid account history item.')]);
        }
        return $response->setData(['enabled' => $this->history->record($customerId, $storeId, $kind, $id)]);
    }
}
