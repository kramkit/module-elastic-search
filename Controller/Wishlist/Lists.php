<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Wishlist;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Customer\Model\Config\Share;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Wishlist\Helper\Data as WishlistHelper;
use Magento\Wishlist\Model\ResourceModel\Wishlist\CollectionFactory;
use Psr\Log\LoggerInterface;

class Lists implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $json,
        private readonly Validator $validator,
        private readonly StoreManagerInterface $stores,
        private readonly Session $customer,
        private readonly Share $accountScope,
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WishlistHelper $wishlist,
        private readonly Manager $modules,
        private readonly CollectionFactory $wishlists,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Json
    {
        $response = $this->json->create()
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setData(['lists' => []]);
        try {
            $store = $this->stores->getStore();
            $storeId = (int)$store->getId();
            if (!$storeId || !$this->config->enabled($storeId)
                || $this->config->get('autocomplete/wishlist', $storeId) !== '1'
                || $this->config->get('autocomplete/multiple_wishlists', $storeId) !== '1'
                || !$this->modules->isEnabled('Magento_MultipleWishlist') || !$this->wishlist->isAllow()
                || !$this->scopeConfig->isSetFlag('wishlist/general/multiple_enabled', ScopeInterface::SCOPE_STORE, $storeId)) {
                return $response;
            }
            if (!$this->customer->isLoggedIn() || ($customerId = (int)$this->customer->getCustomerId()) < 1) {
                return $response->setHttpResponseCode(401);
            }
            if (!is_string($this->request->getParam('form_key')) || !$this->validator->validate($this->request)) {
                return $response->setHttpResponseCode(403);
            }
            if ($this->accountScope->isWebsiteScope()
                && (int)$this->customer->getCustomerData()?->getWebsiteId() !== (int)$store->getWebsiteId()) {
                return $response->setHttpResponseCode(403);
            }

            return $response->setData(['lists' => $this->options($customerId)]);
        } catch (\Throwable $error) {
            $this->logger->warning('Search Studio could not load wishlist choices.', ['type' => $error::class]);
            return $response->setHttpResponseCode(503);
        }
    }

    private function options(int $customerId): array
    {
        $collection = $this->wishlists->create()->filterByCustomerId($customerId)->setOrder('wishlist_id', 'ASC');
        $lists = [];
        foreach ($collection as $list) {
            $id = (int)$list->getId();
            if ($id < 1 || (int)$list->getCustomerId() !== $customerId) {
                continue;
            }
            $name = Text::clean((string)$list->getData('name'), 255);
            $lists[$id] = ['id' => $id, 'name' => $name !== '' ? $name : (string)__('Wish List')];
        }
        return count($lists) > 1 ? array_values($lists) : [];
    }
}
