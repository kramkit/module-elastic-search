<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Analytics;

use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\PageCache\FormKey;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\CookieManagerInterface;

final class SessionCounts
{
    private const TABLE = 'kramkit_search_session';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly DeploymentConfig $deployment,
        private readonly CookieManagerInterface $cookies
    ) {
    }

    /** Count one eligible interaction under a key scoped to one store and UTC day. */
    public function record(int $storeId, string $day, bool $miss): void
    {
        try {
            if ($storeId < 1 || !$this->config->enabled($storeId)
                || $this->config->get('analytics/enabled', $storeId) !== '1'
                || $this->config->get('analytics/sessions', $storeId) !== '1'
                || $this->cookies->getCookie('kk_search_analytics') !== '1') {
                return;
            }
            $browserKey = $this->cookies->getCookie(FormKey::COOKIE_NAME);
            if (!is_string($browserKey) || !preg_match('/^[a-zA-Z0-9_-]{16,128}$/D', $browserKey)) {
                return;
            }
            $installationKey = (string)$this->deployment->get('crypt/key');
            if ($installationKey === '') {
                return;
            }
            $sessionKey = hash_hmac('sha256', "kramkit-search-session-v1\0$storeId\0$day\0$browserKey", $installationKey);
            $table = $this->resource->getTableName(self::TABLE);
            $this->resource->getConnection()->query(
                "INSERT INTO $table (store_id, day, session_key, searches, misses) VALUES (?, ?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE searches = searches + 1, misses = misses + VALUES(misses)",
                [$storeId, $day, $sessionKey, (int)$miss]
            );
        } catch (\Throwable) {
            // Optional activity measurement must keep storefront search available.
        }
    }

    public function daily(int $storeId, string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }
        try {
            $db = $this->resource->getConnection();
            $select = $db->select()->from($this->resource->getTableName(self::TABLE), [
                'day',
                'sessions' => new \Zend_Db_Expr('COUNT(*)'),
                'searches' => new \Zend_Db_Expr('SUM(searches)'),
                'misses' => new \Zend_Db_Expr('SUM(misses)')
            ])->where('day >= ?', $from)->where('day <= ?', $to)->group('day')->order('day DESC');
            if ($storeId > 0) {
                $select->where('store_id = ?', $storeId);
            }
            return $db->fetchAll($select);
        } catch (\Throwable) {
            // Keep the main report available during deployment of the optional table.
            return [];
        }
    }
}
