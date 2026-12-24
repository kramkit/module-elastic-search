<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Cloud;

use Magento\Framework\App\Filesystem\DirectoryList;

/** Store one validated snapshot per store. The reader always sees a complete generation. */
class VectorFile
{
    private const MAX_PRODUCTS = 25000;

    public function __construct(private readonly DirectoryList $paths)
    {
    }

    private function path(int $store): string
    {
        if ($store < 1) {
            throw new \InvalidArgumentException('Choose a store view.');
        }
        return $this->paths->getPath(DirectoryList::VAR_DIR) . '/kramkit_search_cloud/store-' . $store . '.jsonl';
    }

    public function version(int $store, string $model): string
    {
        return $this->summary($store, $model)['generation'] ?? '';
    }

    public function summary(int $store, string $model): array
    {
        $path = $this->path($store);
        if (!is_file($path) || is_link($path)) {
            return [];
        }
        $file = new \SplFileObject($path, 'rb');
        $file->setMaxLineLen(4096);
        $header = json_decode($file->fgets(), true, 4, JSON_THROW_ON_ERROR);
        return ($header['store'] ?? null) === $store && ($header['model'] ?? null) === $model
            && is_string($header['generation'] ?? null) && is_int($header['count'] ?? null) ? $header : [];
    }

    public function rows(int $store, string $model, string $generation): \Generator
    {
        if ($generation === '') {
            return;
        }
        $file = new \SplFileObject($this->path($store), 'rb');
        $file->setMaxLineLen(4096);
        $header = json_decode($file->fgets(), true, 4, JSON_THROW_ON_ERROR);
        if (($header['store'] ?? 0) !== $store || ($header['model'] ?? '') !== $model
            || ($header['generation'] ?? '') !== $generation) {
            throw new \RuntimeException('The AI catalog changed during this request.');
        }
        $count = 0;
        while (!$file->eof()) {
            $line = $file->fgets();
            if ($line === '') {
                break;
            }
            $row = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($row) || count($row) !== 3 || !is_string($row[0] ?? null)
                || !is_string($row[1] ?? null) || !is_string($row[2] ?? null) || ++$count > self::MAX_PRODUCTS) {
                throw new \RuntimeException('Invalid AI catalog row.');
            }
            $bytes = base64_decode($row[2], true);
            if ($bytes === false || strlen($bytes) !== 4 * Client::DIMENSIONS) {
                throw new \RuntimeException('Invalid product vector dimensions.');
            }
            yield [$row[0], $row[1], $bytes];
        }
        if ($count !== ($header['count'] ?? null)) {
            throw new \RuntimeException('Incomplete AI catalog.');
        }
    }

    public function publish(int $store, string $model, array $records): void
    {
        if (count($records) > self::MAX_PRODUCTS) {
            throw new \RuntimeException('The cloud catalog supports up to 25,000 visible products per store.');
        }
        $path = $this->path($store);
        $dir = dirname($path);
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            throw new \RuntimeException('Cannot initialize the private AI catalog directory.');
        }
        $temp = tempnam($dir, 'snapshot-');
        if (!$temp) {
            throw new \RuntimeException('Cannot create a new AI catalog.');
        }
        try {
            $file = new \SplFileObject($temp, 'wb');
            $write = static function (array $row) use ($file): void {
                $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                if ($file->fwrite($line) !== strlen($line)) {
                    throw new \RuntimeException('Incomplete AI catalog write.');
                }
            };
            $write(['store' => $store, 'model' => $model, 'generation' => bin2hex(random_bytes(12)), 'count' => count($records)]);
            foreach ($records as $sku => [$hash, $vector]) {
                if (strlen($vector) !== 4 * Client::DIMENSIONS) {
                    throw new \RuntimeException('Invalid product vector.');
                }
                $write([(string)$sku, $hash, base64_encode($vector)]);
            }
            if (!$file->fflush() || !chmod($temp, 0600) || !rename($temp, $path)) {
                throw new \RuntimeException('Cannot publish the new AI catalog.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    public function nearest(int $store, string $model, string $version, array $query, float $threshold, int $limit): array
    {
        if (count($query) !== Client::DIMENSIONS || !$limit) {
            return [];
        }
        $top = [];
        foreach ($this->rows($store, $model, $version) as [$sku, , $bytes]) {
            $score = 0.0;
            foreach (unpack('g*', $bytes) as $i => $value) {
                $score += $query[$i - 1] * $value;
            }
            if (is_finite($score) && $score >= $threshold - 1e-7) {
                $top[$sku] = min(1.0, round($score, 6));
                if (count($top) >= 2 * $limit) {
                    arsort($top, SORT_NUMERIC);
                    $top = array_slice($top, 0, $limit, true);
                }
            }
        }
        arsort($top, SORT_NUMERIC);
        $result = [];
        foreach (array_slice($top, 0, $limit, true) as $sku => $score) {
            $result[] = ['sku' => (string)$sku, 'score' => $score];
        }
        return $result;
    }
}
