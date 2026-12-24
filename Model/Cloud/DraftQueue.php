<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Cloud;

use KramKit\ElasticSearch\Model\Analytics\Vocabulary;
use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

final class DraftQueue
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly ResourceConnection $resource,
        private readonly Vocabulary $drafts,
        private readonly Client $client,
        private readonly CacheInterface $cache,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    /** The source text always comes from a merchant-approved list, including in miss-only mode. */
    public function pending(int $id): array
    {
        if (!$this->config->enabled($id) || $this->config->get('cloud/enabled', $id) !== '1') {
            return [];
        }
        $min = $this->config->number('cloud/minimum', 2, 128, $id);
        $max = $this->config->number('cloud/maximum', 2, 128, $id);
        $approved = [];
        foreach (array_slice(Text::items($this->config->get('cloud/approved', $id)), 0, 500) as $phrase) {
            if (Matcher::eligible($phrase) && mb_strlen($phrase) >= $min && mb_strlen($phrase) <= $max) {
                $approved[Text::key($phrase)] = $phrase;
            }
        }
        if (!$approved) {
            return [];
        }
        $db = $this->resource->getConnection();
        if ($this->config->get('cloud/misses', $id)) {
            if (!$this->config->get('analytics/enabled', $id)) {
                return [];
            }
            $terms = $db->fetchCol($db->select()
                ->from($this->resource->getTableName('kramkit_search_metric'), ['phrase'])
                ->where('store_id = ?', $id)->where('source = ?', 'results')
                ->where('day BETWEEN ? AND ' . $db->quote(gmdate('Y-m-d')), gmdate('Y-m-d', time() - 29 * 86400))
                ->where('phrase IN (?)', array_values($approved))->group('phrase')
                ->having('SUM(searches) > 0 AND SUM(searches) = SUM(misses)'));
            $approved = array_intersect_key($approved, array_fill_keys(array_map([Text::class, 'key'], $terms), true));
        }
        if ($approved) {
            $existing = $db->fetchCol($db->select()
                ->from($this->resource->getTableName('kramkit_search_rule'), ['phrase'])
                ->where('store_id IN (?)', [0, $id])->where('action IN (?)', ['synonym', 'equivalent'])
                ->where('phrase IN (?)', array_values($approved)));
            foreach ($existing as $phrase) {
                unset($approved[Text::key($phrase)]);
            }
        }
        return array_values($approved);
    }

    public function execute(): void
    {
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            if (!$store->isActive() || $this->config->get('cloud/drafts', $id) !== '1') {
                continue;
            }
            $lock = 'kk_draft_queue_' . $id;
            if (!$this->locks->lock($lock, 0)) {
                continue;
            }
            try {
                $attempts = 0;
                foreach ($this->pending($id) as $phrase) {
                    $skip = 'kk_draft_skip_' . hash('sha256', $id . '/' . $phrase);
                    if ($this->cache->load($skip)) {
                        continue;
                    }
                    $items = $this->client->synonyms($id, $phrase, (string)$store->getConfig('general/locale/code'));
                    if ($items) {
                        $this->drafts->apply($id, [[
                            'phrase' => $phrase, 'value' => implode(',', $items), 'generated' => true
                        ]]);
                    } else {
                        $this->cache->save('1', $skip, ['KK_SEARCH_AI'], 7 * 86400);
                    }
                    if (++$attempts === 10) {
                        break;
                    }
                }
            } catch (\Throwable $error) {
                $this->logger->warning('Search Studio paused automatic synonym drafts.', [
                    'store' => $id, 'type' => $error::class
                ]);
            } finally {
                $this->locks->unlock($lock);
            }
        }
    }
}
