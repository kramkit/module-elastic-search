<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\RequestPolicy;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;

final class ProductSearch
{
    public function __construct(private readonly RequestPolicy $policy)
    {
    }

    public function beforeResolve($subject, $field, $context, $info, ?array $value = null, ?array $args = null): void
    {
        if (isset($args['search'])) {
            try {
                $this->policy->check($args['search']);
            } catch (LocalizedException|\OverflowException $e) {
                throw new GraphQlInputException(__('%1', $e->getMessage()));
            }
        }
    }
}
