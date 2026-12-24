<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

final class RequestPolicy
{
    public function __construct(
        private readonly Config $config,
        private readonly Http $request,
        private readonly DeploymentConfig $deployment,
        private readonly CacheInterface $cache,
        private readonly LockManagerInterface $locks,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public static function valid(mixed $value, int $maximum): bool
    {
        return is_string($value) && strlen($value) <= $maximum * 4
            && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $maximum
            && !preg_match('/[{}<>|\p{Cc}]/u', $value);
    }

    public function check(mixed $term, bool $measure = true): void
    {
        if (!$this->config->enabled()) {
            return;
        }
        $maximum = $this->config->number('autocomplete/maximum', 10, 128);
        if (!self::valid($term, $maximum)) {
            throw new LocalizedException(__('Use up to %1 characters without braces, angle brackets, pipes or control characters.', $maximum));
        }
        $limit = $this->config->number('analytics/requests', 0, 10000);
        if (!$measure || !$limit) {
            return;
        }
        $window = $this->config->number('analytics/window', 5, 3600);
        $bucket = intdiv(time(), $window);
        $value = implode('/', [
            $this->stores->getStore()->getId(), $this->request->getServer('REMOTE_ADDR'), $window, $bucket
        ]);
        $key = 'kk_limit_' . substr(hash_hmac('sha256', $value, (string)$this->deployment->get('crypt/key')), 0, 32);
        if (!$this->locks->lock($key, 1)) {
            throw new \OverflowException((string)__('Search is busy. Please try again shortly.'));
        }
        try {
            $count = (int)$this->cache->load($key);
            if ($count >= $limit) {
                throw new \OverflowException((string)__('Search limit reached. Try again in a moment.'));
            }
            $this->cache->save((string)($count + 1), $key, [], $window);
        } finally {
            $this->locks->unlock($key);
        }
    }
}
