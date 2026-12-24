<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

final class Text
{
    public static function clean(string $value, int $limit = 128): string
    {
        $value = mb_scrub(mb_substr($value, 0, $limit * 2));
        $value = \Normalizer::normalize($value) ?: $value;
        return trim(mb_substr((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $value), 0, $limit));
    }

    public static function key(string $value): string
    {
        return mb_strtolower(self::clean($value, 255));
    }

    public static function compact(string $value): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', self::key($value));
    }

    public static function items(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), 'strlen')));
    }
}
