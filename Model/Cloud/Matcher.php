<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Cloud;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Lock\LockManagerInterface;

class Matcher
{
    public function __construct(
        private readonly Config $config,
        private readonly Client $client,
        private readonly VectorFile $files,
        private readonly CacheInterface $cache,
        private readonly LockManagerInterface $locks,
        private readonly DeploymentConfig $deployment
    ) {
    }

    /** Reject likely personal identifiers before any provider or query cache access. */
    public static function eligible(string $term): bool
    {
        return mb_strlen($term) >= 2 && mb_strlen($term) <= 128
            && (bool)preg_match("/^[\p{L}\p{N}\p{M} '\x{2019}-]+$/uD", $term)
            && preg_match('/\p{L}/u', $term) && !preg_match('/(?:\d[ -]*){6}/u', $term);
    }

    public function search(string $phrase, int $store, bool $warm = false): array
    {
        if (!$this->config->enabled($store) || !$this->config->get('cloud/enabled', $store)
            || (!$warm && !$this->config->get('cloud/blend', $store)) || !self::eligible($phrase)) {
            if ($warm) {
                throw new \RuntimeException('Enable Cloud AI and use an eligible public phrase before warming the cache.');
            }
            return [];
        }
        try {
            return $this->matches(Text::key($phrase), $store, $warm);
        } catch (\Throwable $e) {
            if ($warm) {
                throw $e;
            }
            // A provider outage must not remove matching filters or interrupt ordinary catalog search.
            return [];
        }
    }

    private function matches(string $term, int $store, bool $warm): array
    {
        $mode = $this->config->get('cloud/query_mode', $store);
        $model = $this->client->fingerprint($store);
        $generation = $this->files->version($store, $model);
        if (!$generation) {
            if ($warm) {
                throw new \RuntimeException('Publish the cloud catalog for this model first.');
            }
            return [];
        }
        $threshold = $this->config->number('cloud/threshold', 1, 100, $store);
        $limit = $this->config->number('cloud/limit', 1, 32, $store);
        $secret = (string)$this->deployment->get('crypt/key');
        if ($secret === '') {
            throw new \RuntimeException('Configure the Magento encryption key.');
        }
        $id = hash_hmac('sha256', $store . '/' . $model . '/' . $term, $secret);
        $vectorKey = 'kk_ai_vector_' . $id;
        $resultKey = 'kk_ai_match_' . hash('sha256', $id . '/' . $generation . '/' . $threshold . '/' . $limit);
        $cached = $this->cache->load($resultKey);
        if ($cached !== false) {
            return json_decode($cached, true, 5, JSON_THROW_ON_ERROR);
        }
        $lock = 'kk_ai_' . substr($id, 0, 40);
        if (!$this->locks->lock($lock, 0)) {
            throw new \RuntimeException('This phrase is already being processed.');
        }
        try {
            $ttl = $this->config->number('cloud/days', 1, 90, $store) * 86400;
            $cached = $this->cache->load($vectorKey);
            if ($cached !== false) {
                $vector = json_decode($cached, true, 3, JSON_THROW_ON_ERROR);
            } else {
                if (!$warm && $mode !== 'live') {
                    if ($mode !== 'approved' || !in_array($term, array_map([Text::class, 'key'],
                        Text::items($this->config->get('cloud/approved', $store))), true)) {
                        return [];
                    }
                }
                $vector = $this->client->embed($store, [$term], true)[0];
                $this->cache->save(json_encode($vector, JSON_THROW_ON_ERROR), $vectorKey, ['KK_SEARCH_AI'], $ttl);
            }
            $rows = $this->files->nearest($store, $model, $generation, $vector, $threshold / 100, $limit);
            $this->cache->save(json_encode($rows, JSON_THROW_ON_ERROR), $resultKey, ['KK_SEARCH_AI'], min(3600, $ttl));
            return $rows;
        } finally {
            $this->locks->unlock($lock);
        }
    }
}
