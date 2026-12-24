<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Integration;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Engine\Text;
use KramKit\ElasticSearch\Model\RuleValidator;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

final class Feeds implements ResetAfterRequestInterface
{
    private const VERSION = 1;

    private array $snapshots = [];

    public function __construct(
        private readonly DirectoryList $directories,
        private readonly Config $config
    ) {
    }

    /** Validate the entire source before optionally replacing the store's snapshot. */
    public function import(int $storeId, string $filename, bool $apply): array
    {
        if ($storeId < 1) {
            throw new \InvalidArgumentException('Select a store view.');
        }
        $file = realpath($filename);
        if ($file === false || !is_file($file)) {
            throw new \InvalidArgumentException('Select a readable local feed file.');
        }
        $source = @file_get_contents($file, false, null, 0, FeedData::MAX_INPUT_BYTES + 1);
        if ($source === false) {
            throw new \InvalidArgumentException('Cannot read the local feed file.');
        }
        [$snapshot, $json] = $this->prepare($storeId, $source, strtolower(pathinfo($filename, PATHINFO_EXTENSION)));
        if ($apply) {
            $this->publish($storeId, $json);
        }
        return ['links' => count($snapshot['links']), 'reviews' => count($snapshot['reviews'])];
    }

    public function importFromInbox(int $storeId, string $format): void
    {
        if ($storeId < 1 || !in_array($format, ['json', 'csv'], true)) {
            throw new \InvalidArgumentException('Select a store view and a supported scheduled feed format.');
        }
        $source = $this->readInbox($storeId, $format);
        if ($source === null) {
            return;
        }
        [, $json] = $this->prepare($storeId, $source, $format);
        unset($this->snapshots[$storeId]);
        if ($json !== $this->readSnapshotFile($storeId)) {
            $this->publish($storeId, $json);
        }
    }

    public function _resetState(): void
    {
        $this->snapshots = [];
    }

    private function prepare(int $storeId, string $source, string $format): array
    {
        $snapshot = FeedData::parse($source, $format);
        $json = json_encode(
            ['version' => self::VERSION, 'store' => $storeId] + $snapshot,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        if (strlen($json) > FeedData::MAX_SNAPSHOT_BYTES) {
            throw new \RuntimeException('The feed snapshot exceeds the size limit.');
        }
        return [$snapshot, $json];
    }

    private function readInbox(int $storeId, string $format): ?string
    {
        // Check a fresh view of files that the feed producer may have renamed into place.
        clearstatcache(true);
        $root = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        if ($root === false) {
            return null;
        }
        $directory = $root . '/kramkit_search_inbox';
        if (is_link($directory)) {
            throw new \RuntimeException('The search feed inbox must be a local directory.');
        }
        if (!file_exists($directory)) {
            return null;
        }
        if (!is_dir($directory) || realpath($directory) !== $directory) {
            throw new \RuntimeException('The search feed inbox must be a local directory.');
        }
        $path = $directory . '/store-' . $storeId . '.' . $format;
        if (is_link($path)) {
            throw new \RuntimeException('The inbox feed must be a regular file.');
        }
        if (!file_exists($path)) {
            return null;
        }
        $expected = @lstat($path);
        if ($expected === false || !is_file($path) || realpath($path) !== $path) {
            throw new \RuntimeException('The inbox feed must be a regular file.');
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open the inbox feed.');
        }
        try {
            $actual = fstat($stream);
            if ($actual === false || $actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']) {
                throw new \RuntimeException('The inbox feed changed before it could be read.');
            }
            $source = stream_get_contents($stream, FeedData::MAX_INPUT_BYTES + 1);
            if ($source === false) {
                throw new \RuntimeException('Cannot read the inbox feed.');
            }
            return $source;
        } finally {
            fclose($stream);
        }
    }

    /** Match approved content within each group. Paths are relative to the selected store view. */
    public function links(string $term, int $limit, int $storeId): array
    {
        $term = Text::key($term);
        if ($storeId < 1 || mb_strlen($term) < 2 || $limit < 1
            || $this->config->get('content/feed', $storeId) !== '1') {
            return [];
        }
        $matches = [];
        $tokens = array_unique(explode(' ', $term));
        foreach ($this->snapshot($storeId)['links'] ?? [] as $row) {
            if (!is_array($row) || !in_array($row['type'] ?? null, FeedData::LINK_TYPES, true)
                || !is_string($row['name'] ?? null) || !is_string($row['keywords'] ?? null)
                || !is_string($row['description'] ?? null) || !is_string($row['path'] ?? null)
                || !RuleValidator::isPath($row['path'])) {
                continue;
            }
            $type = $row['type'];
            if (count($matches[$type] ?? []) >= min($limit, 8)) {
                continue;
            }
            $text = mb_strtolower($row['name'] . ' ' . $row['keywords'] . ' ' . $row['description']);
            foreach ($tokens as $token) {
                if (!str_contains($text, $token)) {
                    continue 2;
                }
            }
            $matches[$type][] = ['name' => $row['name'], 'url' => $row['path'], 'description' => $row['description']];
        }
        return $matches;
    }

    /** Look up metadata only after the caller has resolved an eligible catalog product. */
    public function rating(string $sku, int $storeId): ?int
    {
        $rating = $this->review($sku, $storeId)['rating'] ?? null;
        return is_int($rating) && $rating >= 0 && $rating <= 100 ? $rating : null;
    }

    public function attribution(string $sku, int $storeId): ?string
    {
        $attribution = $this->review($sku, $storeId)['attribution'] ?? null;
        return is_string($attribution) && $attribution !== '' ? $attribution : null;
    }

    private function review(string $sku, int $storeId): array
    {
        if ($storeId < 1 || $sku === '' || $this->config->get('autocomplete/feed_reviews', $storeId) !== '1') {
            return [];
        }
        $review = $this->snapshot($storeId)['reviews'][$sku] ?? null;
        return is_array($review) ? $review : [];
    }

    private function directory(): string
    {
        return $this->directories->getPath(DirectoryList::VAR_DIR) . '/kramkit_search_feeds';
    }

    private function publish(int $storeId, string $json): void
    {
        $directory = $this->directory();
        if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))) {
            throw new \RuntimeException('Cannot create the private feed directory.');
        }
        $temporary = @tempnam($directory, '.feed-');
        if ($temporary === false) {
            throw new \RuntimeException('Cannot create a temporary feed snapshot.');
        }
        try {
            if (dirname($temporary) !== realpath($directory) || !@chmod($temporary, 0600)
                || @file_put_contents($temporary, $json) !== strlen($json)
                || !@rename($temporary, $directory . '/store-' . $storeId . '.json')) {
                throw new \RuntimeException('Cannot publish the feed snapshot.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        unset($this->snapshots[$storeId]);
    }

    private function snapshot(int $storeId): array
    {
        return $this->snapshots[$storeId] ??= $this->readSnapshot($storeId);
    }

    private function readSnapshot(int $storeId): array
    {
        $raw = $this->readSnapshotFile($storeId);
        if ($raw === null) {
            return [];
        }
        $snapshot = json_decode($raw, true, 8);
        if (!is_array($snapshot) || ($snapshot['store'] ?? null) !== $storeId
            || ($snapshot['version'] ?? null) !== self::VERSION || !is_array($snapshot['links'] ?? null)
            || !is_array($snapshot['reviews'] ?? null)) {
            return [];
        }
        return $snapshot;
    }

    private function readSnapshotFile(int $storeId): ?string
    {
        $directory = $this->directory();
        $path = $directory . '/store-' . $storeId . '.json';
        if (is_link($directory) || is_link($path) || !is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, FeedData::MAX_SNAPSHOT_BYTES + 1);
        return $raw !== false && strlen($raw) <= FeedData::MAX_SNAPSHOT_BYTES ? $raw : null;
    }
}
