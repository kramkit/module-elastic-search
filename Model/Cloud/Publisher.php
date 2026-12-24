<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Cloud;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Publisher
{
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly StoreManagerInterface $stores,
        private readonly LockManagerInterface $locks,
        private readonly Client $client,
        private readonly Config $config,
        private readonly VectorFile $files,
        private readonly LoggerInterface $logger
    ) {
    }

    public function scheduled(): void
    {
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            if (!$store->isActive() || !$this->config->enabled($id) || !$this->config->get('cloud/enabled', $id)
                || !$this->config->get('cloud/scheduled', $id)) {
                continue;
            }
            try {
                $this->publish($id, true);
            } catch (\Throwable $e) {
                $this->logger->warning('Search Studio could not refresh the AI catalog.', ['store' => $id, 'type' => $e::class]);
            }
        }
    }

    public function publish(int $store, bool $apply, bool $rebuild = false): array
    {
        $lock = 'kk_cloud_publish_' . $store;
        if (!$this->locks->lock($lock, 0)) {
            throw new \RuntimeException('Another refresh is in progress for this store.');
        }
        try {
            return $this->build($store, $apply, $rebuild);
        } finally {
            $this->locks->unlock($lock);
        }
    }

    private function build(int $store, bool $apply, bool $rebuild): array
    {
        if ($apply && (!$this->config->enabled($store) || !$this->config->get('cloud/enabled', $store))) {
            throw new \RuntimeException('Enable Cloud AI before publishing vectors.');
        }
        $model = $this->client->fingerprint($store);
        $version = $rebuild ? '' : $this->files->version($store, $model);
        $old = [];
        foreach ($this->files->rows($store, $model, $version) as [$sku, $hash, $vector]) {
            $old[$sku] = [$hash, $vector];
        }
        $publish = $pending = [];
        foreach ($this->products($store) as $sku => $text) {
            $hash = hash('sha256', $text);
            if (isset($old[$sku]) && $old[$sku][0] === $hash) {
                $publish[$sku] = $old[$sku];
            } else {
                $pending[$sku] = $text;
            }
            unset($old[$sku]);
            if (count($pending) + count($publish) > 25000) {
                throw new \RuntimeException('The cloud catalog supports up to 25,000 visible products per store.');
            }
        }
        $result = ['new' => count($pending), 'reused' => count($publish), 'removed' => count($old)];
        if (!$apply || (!$pending && !$old && $version !== '')) {
            return $result;
        }
        if (count($pending) > $this->config->number('cloud/daily', 0, 1000000, $store)) {
            throw new \RuntimeException('Changed products exceed the daily AI input limit. Review your budget.');
        }
        foreach (array_chunk($pending, 32, true) as $batch) {
            $vectors = $this->client->embed($store, array_values($batch), false);
            $n = 0;
            foreach ($batch as $sku => $text) {
                $publish[$sku] = [hash('sha256', $text), pack('g*', ...$vectors[$n++])];
            }
        }
        $this->files->publish($store, $model, $publish);
        return $result;
    }

    private function products(int $id): \Generator
    {
        $store = $this->stores->getStore($id);
        $description = (bool)$this->config->get('cloud/description', $id);
        $after = 0;
        do {
            $collection = $this->collections->create();
            $collection->setStoreId($id)->addStoreFilter($store)
                ->addAttributeToFilter('status', Status::STATUS_ENABLED)
                ->addAttributeToFilter('visibility', ['in' => [Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH]])
                ->addAttributeToFilter('entity_id', ['gt' => $after])
                ->addAttributeToSelect($description ? ['name', 'short_description'] : ['name'])
                ->setOrder('entity_id', 'ASC')->setPageSize(250);
            $count = 0;
            foreach ($collection as $product) {
                $after = (int)$product->getId();
                ++$count;
                $text = (string)$product->getName();
                if ($description) {
                    $text .= ' ' . strip_tags((string)$product->getShortDescription());
                }
                $text = Text::clean((string)preg_replace('/\{\{.*?\}\}/s', ' ', $text), 768);
                if ($text !== '') {
                    yield (string)$product->getSku() => $text;
                }
            }
            $collection->clear();
        } while ($count === 250);
    }
}
