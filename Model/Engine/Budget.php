<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

final class Budget
{
    /** Recognize a trailing budget only if a product phrase remains. Quoted and ambiguous requests stay literal. */
    public function parse(string $query): ?array
    {
        $amount = '([0-9]{1,8}(?:[.,][0-9]{1,2})?)';
        if (!preg_match('/^(.+?) (under|over|up to|at least|between) ' . $amount . '(?: and ' . $amount . ')?$/uD', $query, $m)) {
            return null;
        }
        $first = (float)str_replace(',', '.', $m[3]);
        if ($m[2] === 'between') {
            if (!isset($m[4])) {
                return null;
            }
            $second = (float)str_replace(',', '.', $m[4]);
            if ($first >= $second) {
                return null;
            }
            $range = ['gte' => $first, 'lte' => $second];
        } else {
            if (isset($m[4])) {
                return null;
            }
            $operator = ['under' => 'lt', 'over' => 'gt', 'up to' => 'lte', 'at least' => 'gte'][$m[2]];
            $range = [$operator => $first];
        }
        return ['text' => $m[1], 'range' => $range, 'label' => mb_substr($query, mb_strlen($m[1]) + 1)];
    }
}
