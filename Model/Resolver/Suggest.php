<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Resolver;

use KramKit\ElasticSearch\Model\SearchService;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class Suggest implements ResolverInterface
{
    public function __construct(private readonly SearchService $search, private readonly \KramKit\ElasticSearch\Model\RequestPolicy $policy)
    {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        $query = $args['query'] ?? '';
        try {
            $this->policy->check($query);
        } catch (\Magento\Framework\Exception\LocalizedException|\OverflowException $e) {
            throw new GraphQlInputException(__('%1', $e->getMessage()));
        }
        return $this->search->suggestions($query);
    }
}
