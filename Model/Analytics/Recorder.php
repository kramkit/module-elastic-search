<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Analytics;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use KramKit\ElasticSearch\Model\Config;

class Recorder
{
    public function __construct(
        private ResourceConnection $resource,
        private Config $config,
        private DeploymentConfig $deployment,
        private ?SessionCounts $sessions = null
    ) {
    }

    public function record(string $phrase, int $total, string $source, int $storeId, array $productIds = []): string
    {
        try {
            $phrase = trim(preg_replace('/\s+/u', ' ', $phrase) ?? '');
            // Avoid collecting addresses, long numeric identifiers, and unusually long input.
            if (!$this->config->enabled($storeId) || $this->config->get('analytics/enabled', $storeId) !== '1'
                || !in_array($source, ['suggest', 'results'], true) || $phrase === '' || mb_strlen($phrase) > 128
                || preg_match('/[@\p{C}]|\d[\d\s().+\-]{5,}\d/u', $phrase)) {
                return '';
            }
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('kramkit_search_metric');
            $day = gmdate('Y-m-d');
            $db->query("INSERT INTO $table (store_id, day, phrase, source, searches, misses, clicks) VALUES (?, ?, ?, ?, 1, ?, 0) ON DUPLICATE KEY UPDATE searches = searches + 1, misses = misses + VALUES(misses)", [$storeId, $day, $phrase, $source, $total <= 0 ? 1 : 0]);
            $this->sessions?->record($storeId, $day, $total <= 0);
            $key = (string)$this->deployment->get('crypt/key');
            if ($key === '') {
                return '';
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn ($id) => $id > 0)));
            $payload = rtrim(strtr(base64_encode((string)json_encode(['s' => $storeId,'d' => $day,'p' => $phrase,'o' => $source,'i' => array_slice($ids, 0, 100),'e' => time() + 900,'n' => bin2hex(random_bytes(16))])), '+/', '-_'), '=');
            return $payload . '.' . hash_hmac('sha256', $payload, $key);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function click(string $token, string $type, int $id, int $storeId): void
    {
        try {
            if (!$this->config->enabled($storeId) || $this->config->get('analytics/enabled', $storeId) !== '1') {
                return;
            }
            $parts = explode('.', $token);
            $key = (string)$this->deployment->get('crypt/key');
            if (count($parts) !== 2 || $key === '' || !hash_equals(hash_hmac('sha256', $parts[0], $key), $parts[1])) {
                return;
            }
            $data = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/'), true), true);
            if (!is_array($data) || ($data['s'] ?? null) !== $storeId || ($data['e'] ?? 0) < time()
                || !isset($data['n']) || !is_string($data['n']) || !preg_match('/^[a-f0-9]{32}$/D', $data['n'])
                || !in_array($type, ['product','category','page','suggestion','results'], true)
                || ($type === 'product' && !in_array($id, $data['i'] ?? [], true)) || ($type !== 'product' && $id !== 0)) {
                return;
            }
            $db = $this->resource->getConnection();
            $metric = $this->resource->getTableName('kramkit_search_metric');
            // The unique nonce insert atomically consumes the token across application nodes.
            $db->insert($this->resource->getTableName('kramkit_search_nonce'), [
                'nonce' => $data['n'], 'expires_at' => gmdate('Y-m-d H:i:s', (int)$data['e'])
            ]);
            $db->query("UPDATE $metric SET clicks = clicks + 1 WHERE store_id = ? AND day = ? AND phrase = ? AND source = ?", [$storeId, $data['d'], $data['p'], $data['o']]);
            if ($type === 'product') {
                $products = $this->resource->getTableName('kramkit_search_click');
                $db->query("INSERT INTO $products (store_id, day, product_id, clicks) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE clicks = clicks + 1", [$storeId, $data['d'], $id]);
            }
        } catch (\Throwable $e) { /* Analytics must not interrupt shopping. */
        }
    }
}
