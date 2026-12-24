<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Eav\Model\Config;

/** Parse merchant expressions directly into bounded backend filter clauses. */
final class Conditions
{
    private const MAX_BYTES = 2048;
    public const MAX_GROUP_DEPTH = 4;
    public const MAX_NODES = 24;
    public const MAX_IDS = 40;
    private const MAX_INTEGER = 2147483647;
    private const RANGES = ['kk_search_sales', 'kk_search_created'];
    private const NATIVE_NUMBERS = ['category_ids', 'visibility', 'is_out_of_stock', 'kk_search_product_id'];
    private const COMPARISONS = ['<' => 'lt', '<=' => 'lte', '>' => 'gt', '>=' => 'gte'];

    public function __construct(private readonly ?Config $attributes)
    {
    }

    public function filter(string $expression): ?array
    {
        if (strlen($expression) > self::MAX_BYTES || !preg_match('/\A[a-z0-9_()=<>;, \t\r\n]+\z/i', $expression)) {
            return null;
        }
        $tokens = array_values(array_filter(
            array_map('trim', preg_split('/([();])/', $expression, -1, PREG_SPLIT_DELIM_CAPTURE)),
            'strlen'
        ));
        $position = $nodes = 0;
        $filter = $this->clause($tokens, $position, $nodes, 0);
        return $position === count($tokens) ? $filter : null;
    }

    private function clause(array $tokens, int &$position, int &$nodes, int $depth): ?array
    {
        $token = $tokens[$position++] ?? '';
        if (++$nodes > self::MAX_NODES) {
            return null;
        }

        $group = strtoupper($token);
        if (!in_array($group, ['AND', 'OR', 'NOT'], true)) {
            return $this->leaf($token);
        }
        if ($depth >= self::MAX_GROUP_DEPTH || ($tokens[$position++] ?? '') !== '(') {
            return null;
        }

        $children = [];
        do {
            $child = $this->clause($tokens, $position, $nodes, $depth + 1);
            if ($child === null) {
                return null;
            }
            $children[] = $child;
            $separator = $tokens[$position++] ?? '';
        } while ($separator === ';');

        if ($separator !== ')' || ($group === 'NOT' ? count($children) !== 1 : count($children) < 2)) {
            return null;
        }
        return ['bool' => match ($group) {
            'AND' => ['filter' => $children],
            'OR' => ['should' => $children, 'minimum_should_match' => 1],
            'NOT' => ['must_not' => $children]
        }];
    }

    private function leaf(string $token): ?array
    {
        $listPattern = '[0-9]{1,10}(?:\s*,\s*[0-9]{1,10}){0,' . (self::MAX_IDS - 1) . '}';
        if (!preg_match('/\A([a-z][a-z0-9_]{0,62})\s*(=|<=?|>=?)\s*(' . $listPattern . ')\z/', $token, $parts)) {
            return null;
        }

        [, $field, $operator, $list] = $parts;
        $values = array_map('intval', explode(',', $list));
        if (max($values) > self::MAX_INTEGER) {
            return null;
        }
        if ($operator === '=') {
            return $this->isIndexedNumber($field) ? ['terms' => [$field => $values]] : null;
        }
        if (count($values) !== 1 || !in_array($field, self::RANGES, true)) {
            return null;
        }
        if ($field === 'kk_search_created' && (
            strlen($list) !== 8 || $values[0] < 10000101
            || !checkdate((int)substr($list, 4, 2), (int)substr($list, 6, 2), (int)substr($list, 0, 4))
        )) {
            return null;
        }
        return ['range' => [$field => [self::COMPARISONS[$operator] => $values[0]]]];
    }

    private function isIndexedNumber(string $field): bool
    {
        if (in_array($field, self::NATIVE_NUMBERS, true) || in_array($field, self::RANGES, true)) {
            return true;
        }
        if ($this->attributes === null) {
            return true;
        }

        $attribute = $this->attributes->getAttribute(ProductAttributeInterface::ENTITY_TYPE_CODE, $field);
        if (!$attribute || !$attribute->getAttributeId()) {
            return false;
        }
        $indexed = $attribute->getIsSearchable() || $attribute->getIsVisibleInAdvancedSearch()
            || $attribute->getIsFilterable() || $attribute->getIsFilterableInSearch();
        return $indexed && (
            in_array($attribute->getBackendType(), ['int', 'smallint', 'decimal'], true)
            || in_array($attribute->getFrontendInput(), ['select', 'multiselect', 'boolean'], true)
        );
    }
}
