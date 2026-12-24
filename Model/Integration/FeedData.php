<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Integration;

use KramKit\ElasticSearch\Model\Engine\Text;
use KramKit\ElasticSearch\Model\RuleValidator;

final class FeedData
{
    public const MAX_INPUT_BYTES = 1048576;
    public const MAX_SNAPSHOT_BYTES = 2097152;
    public const LINK_TYPES = ['blog', 'faq', 'landing', 'locations', 'brands'];
    private const MAX_LINKS = 500;
    private const MAX_REVIEWS = 5000;
    private const LINK_FIELDS = ['name', 'path', 'keywords', 'description'];
    private const REVIEW_FIELDS = ['sku', 'rating', 'attribution'];

    public static function parse(string $source, string $format): array
    {
        if (strlen($source) > self::MAX_INPUT_BYTES || !mb_check_encoding($source, 'UTF-8')
            || str_contains($source, "\0")) {
            throw new \InvalidArgumentException('Use a UTF-8 feed of at most 1 MiB.');
        }
        if (str_starts_with($source, "\xEF\xBB\xBF")) {
            $source = substr($source, 3);
        }

        return match ($format) {
            'json' => self::json($source),
            'csv' => self::csv($source),
            default => throw new \InvalidArgumentException('Use a file with a .json or .csv extension.')
        };
    }

    private static function json(string $source): array
    {
        try {
            $data = json_decode($source, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException('Invalid JSON feed.', 0, $exception);
        }
        if (!$data instanceof \stdClass || (array)$data === []
            || array_diff(array_keys((array)$data), ['links', 'reviews'])) {
            throw new \InvalidArgumentException('Supply a JSON object with links or reviews arrays.');
        }

        $snapshot = ['links' => [], 'reviews' => []];
        foreach ($data as $group => $rows) {
            if (!is_array($rows)) {
                throw new \InvalidArgumentException('Each JSON feed group must be an array.');
            }
            foreach ($rows as $index => $row) {
                if (!$row instanceof \stdClass || ($group === 'links' && ($row->type ?? '') === 'review')
                    || ($group === 'reviews' && property_exists($row, 'type'))) {
                    throw new \InvalidArgumentException(sprintf('Invalid %s row %d.', $group, $index + 1));
                }
                $fields = (array)$row;
                if ($group === 'reviews') {
                    $fields['type'] = 'review';
                }
                self::add($snapshot, $fields, sprintf('%s row %d', $group, $index + 1));
            }
        }
        return $snapshot;
    }

    private static function csv(string $source): array
    {
        $stream = fopen('php://temp', 'w+b');
        try {
            if (fwrite($stream, $source) !== strlen($source) || !rewind($stream)) {
                throw new \RuntimeException('Cannot open CSV feed for validation.');
            }
            $header = fgetcsv($stream, null, ',', '"', '');
            $offset = ftell($stream);
            $allowed = array_merge(['type'], self::LINK_FIELDS, self::REVIEW_FIELDS);
            if ($header === false || !in_array('type', $header, true) || array_diff($header, $allowed)
                || count(array_unique($header)) !== count($header)
                || !self::validCsvRecord(substr($source, 0, $offset))
                || (array_diff(['name', 'path'], $header) && array_diff(['sku', 'rating'], $header))) {
                throw new \InvalidArgumentException('Use a CSV header with type and supported field names.');
            }

            $snapshot = ['links' => [], 'reviews' => []];
            $row = 1;
            while (($fields = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $row++;
                $next = ftell($stream);
                $record = substr($source, $offset, $next - $offset);
                $offset = $next;
                if ($fields === [null]) {
                    continue;
                }
                if (count($fields) !== count($header) || !self::validCsvRecord($record)) {
                    throw new \InvalidArgumentException(sprintf('Invalid CSV record %d.', $row));
                }
                $fields = array_filter(array_combine($header, $fields), static fn(string $value): bool => $value !== '');
                self::add($snapshot, $fields, sprintf('CSV record %d', $row));
            }
            return $snapshot;
        } finally {
            fclose($stream);
        }
    }

    private static function validCsvRecord(string $record): bool
    {
        $field = '(?:"(?:[^"]++|"")*+"|[^"\r\n,]*+)';
        return (bool)preg_match('/\A' . $field . '(?:,' . $field . ')*+(?:\r?\n)?\z/', $record);
    }

    private static function add(array &$snapshot, array $row, string $location): void
    {
        $type = $row['type'] ?? null;
        unset($row['type']);
        if ($type === 'review') {
            self::addReview($snapshot['reviews'], $row, $location);
            return;
        }
        if (!in_array($type, self::LINK_TYPES, true) || array_diff(array_keys($row), self::LINK_FIELDS)) {
            throw new \InvalidArgumentException(sprintf('Unknown link type or field in %s.', $location));
        }
        $name = self::plain($row, 'name', 128, $location);
        $path = $row['path'] ?? '';
        if ($name === '' || !is_string($path) || strlen($path) > 512 || !RuleValidator::isPath($path)) {
            throw new \InvalidArgumentException(sprintf('Supply a name and a valid store-relative path in %s.', $location));
        }
        $path = ltrim($path, '/');
        $key = $type . ':' . $path;
        if (isset($snapshot['links'][$key]) || count($snapshot['links']) >= self::MAX_LINKS) {
            throw new \InvalidArgumentException(sprintf('Duplicate link or more than 500 links in %s.', $location));
        }
        $snapshot['links'][$key] = [
            'type' => $type,
            'name' => $name,
            'path' => $path,
            'keywords' => self::plain($row, 'keywords', 255, $location),
            'description' => self::plain($row, 'description', 200, $location)
        ];
    }

    private static function addReview(array &$reviews, array $row, string $location): void
    {
        $sku = $row['sku'] ?? null;
        $rating = $row['rating'] ?? null;
        if (is_string($rating) && preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $rating)) {
            $rating = (int)$rating;
        }
        if (array_diff(array_keys($row), self::REVIEW_FIELDS) || !is_string($sku) || trim($sku) === ''
            || mb_strlen($sku) > 64 || preg_match('/\p{Cc}/u', $sku) || !is_int($rating) || $rating < 0 || $rating > 100) {
            throw new \InvalidArgumentException(sprintf('Supply a valid SKU and integer rating from 0 to 100 in %s.', $location));
        }
        if (isset($reviews[$sku]) || count($reviews) >= self::MAX_REVIEWS) {
            throw new \InvalidArgumentException(sprintf('Duplicate SKU or more than 5,000 reviews in %s.', $location));
        }
        $reviews[$sku] = [
            'rating' => $rating,
            'attribution' => self::plain($row, 'attribution', 128, $location)
        ];
    }

    private static function plain(array $row, string $field, int $limit, string $location): string
    {
        $value = array_key_exists($field, $row) ? $row[$field] : '';
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('Use text for %s in %s.', $field, $location));
        }
        $value = strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (mb_strlen($value) > $limit) {
            throw new \InvalidArgumentException(sprintf('%s exceeds %d characters in %s.', $field, $limit, $location));
        }
        return Text::clean($value, $limit);
    }
}
