<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Cloud;

use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\CacheInterface;

class Client
{
    public const DIMENSIONS = 256;

    public function __construct(
        private readonly Config $config,
        private readonly Transport $transport,
        private readonly Usage $usage,
        private readonly CacheInterface $cache
    ) {
    }

    public function provider(int $store): string
    {
        $provider = $this->config->get('cloud/provider', $store);
        if (!in_array($provider, ['openai', 'gemini'], true)) {
            throw new \InvalidArgumentException('Choose an AI provider.');
        }
        return $provider;
    }

    public function model(int $store): string
    {
        return $this->provider($store) === 'gemini' ? 'gemini-embedding-2'
            : ($this->config->get('cloud/large', $store) ? 'text-embedding-3-large' : 'text-embedding-3-small');
    }

    public function fingerprint(int $store): string
    {
        return $this->provider($store) . '/' . $this->model($store) . '/' . self::DIMENSIONS;
    }

    public function embed(int $store, array $texts, bool $query): array
    {
        $provider = $this->provider($store);
        $payload = Protocol::embeddingRequest($provider, $this->model($store), $texts, self::DIMENSIONS, $query);
        $timeout = $query ? $this->config->number('cloud/timeout', 200, 3000, $store) : 25000;
        return $this->request($store, $provider, $payload, count($texts), $timeout,
            static fn(array $result): array => Protocol::vectors($provider, $result, count($texts), self::DIMENSIONS)
        );
    }

    public function synonyms(int $store, string $term, string $locale): array
    {
        $provider = $this->provider($store);
        $model = trim($this->config->get('cloud/' . $provider . '_chat', $store));
        $limit = $this->config->number('cloud/alternatives', 1, 8, $store);
        $payload = Protocol::synonymRequest($provider, $model, $term, $locale, $limit);
        return $this->request($store, $provider, $payload, 1, 25000,
            static fn(array $reply): array => Protocol::synonyms($provider, $reply, $term, $limit)
        );
    }

    private function request(
        int $store,
        string $provider,
        array $payload,
        int $items,
        int $timeout,
        callable $parse
    ): array {
        if (!$this->config->enabled($store) || $this->config->get('cloud/enabled', $store) !== '1') {
            throw new \RuntimeException('Cloud AI is disabled for this store.');
        }
        $key = trim($this->config->get('cloud/' . $provider . '_key', $store));
        if ($key === '') {
            $key = trim((string)getenv(strtoupper($provider) . '_API_KEY'));
        }
        if ($key === '') {
            throw new \RuntimeException('Configure the selected AI provider key.');
        }
        $backoff = 'kk_search_pause_' . $provider . '_' . $store;
        if ($this->cache->load($backoff)) {
            throw new \RuntimeException('AI service is cooling down. Try again in one minute.');
        }
        $this->usage->reserve($store, $items, $this->config->number('cloud/daily', 0, 1000000, $store));
        try {
            return $parse($this->transport->send($provider, $payload, $key, $timeout));
        } catch (\Throwable $e) {
            $this->cache->save('1', $backoff, [], 60);
            throw $e;
        }
    }
}
