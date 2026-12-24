<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Block\Adminhtml;

use KramKit\ElasticSearch\Model\Cloud\Client;
use KramKit\ElasticSearch\Model\Cloud\Usage;
use KramKit\ElasticSearch\Model\Cloud\VectorFile;
use KramKit\ElasticSearch\Model\Config;
use Magento\Backend\Block\Template;
use Magento\Store\Model\StoreManagerInterface;

class Cloud extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Client $client,
        private readonly Usage $usage,
        private readonly \KramKit\ElasticSearch\Model\Cloud\DraftQueue $queue,
        private readonly VectorFile $files,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function summaries(): array
    {
        $inputs = $this->usage->today();
        $rows = [];
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            if (!$store->isActive() || !$this->config->enabled($id) || $this->config->get('cloud/enabled', $id) !== '1') {
                continue;
            }
            $model = '';
            try {
                $model = $this->client->fingerprint($id);
                $snapshot = $this->files->summary($id, $model);
                $status = $snapshot ? __('%1 product vectors', $snapshot['count']) : __('Publish a catalog to enable matching');
            } catch (\Throwable) {
                $status = __('Check the model and catalog file');
            }
            $rows[$id] = [
                'name' => $store->getName() . ' (' . $store->getCode() . ')',
                'model' => $model,
                'status' => $status,
                'pending' => $this->queue->pending($id),
                'count' => (int)($inputs[$id] ?? 0),
                'limit' => $this->config->number('cloud/daily', 0, 1000000, $id),
            ];
        }
        return $rows;
    }
}
