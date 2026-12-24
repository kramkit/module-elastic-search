<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

final class Config
{
    public function __construct(private readonly ScopeConfigInterface $scope)
    {
    }

    public function get(string $path, ?int $storeId = null): string
    {
        return (string)$this->scope->getValue('kramkit_search/' . $path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function enabled(?int $storeId = null): bool
    {
        return $this->get('general/enabled', $storeId) === '1';
    }

    public function number(string $path, int $min, int $max, ?int $storeId = null): int
    {
        return min($max, max($min, (int)$this->get($path, $storeId)));
    }
}
