<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Integration;

use KramKit\ElasticSearch\Model\Config;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

final class ScheduledImport
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Feeds $feeds,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        foreach ($this->stores->getStores() as $store) {
            $storeId = (int)$store->getId();
            try {
                if ($storeId < 1 || !$store->getIsActive() || !$this->config->enabled($storeId)) {
                    continue;
                }
                $format = $this->config->get('content/feed_schedule', $storeId);
                if (in_array($format, ['csv', 'json'], true)) {
                    $this->feeds->importFromInbox($storeId, $format);
                }
            } catch (\Throwable $error) {
                $this->logger->warning('Search Studio could not import a scheduled feed.', [
                    'store_id' => $storeId,
                    'type' => $error::class
                ]);
            }
        }
    }
}
