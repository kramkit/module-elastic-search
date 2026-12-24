<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Integration\FeedData;
use KramKit\ElasticSearch\Model\Integration\Feeds;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Model/Config.php';
require_once __DIR__ . '/../../Model/RuleValidator.php';
require_once __DIR__ . '/../../Model/Engine/Text.php';
require_once __DIR__ . '/../../Model/Integration/FeedData.php';
require_once __DIR__ . '/../../Model/Integration/Feeds.php';

final class FeedsTest extends TestCase
{
    public function testCsvSupportsQuotedFieldsAndPreservesExactSkus(): void
    {
        $csv = <<<CSV
type,name,path,keywords,description,sku,rating,attribution
blog,"Café, ""Trail""",guides/trail,routes,"First line
Second line",,,
review,,,,,001,84,Example Reviews
CSV;
        $feed = FeedData::parse($csv, 'csv');
        self::assertSame('Café, "Trail"', $feed['links']['blog:guides/trail']['name']);
        self::assertSame('First line Second line', $feed['links']['blog:guides/trail']['description']);
        self::assertSame(['rating' => 84, 'attribution' => 'Example Reviews'], $feed['reviews']['001']);
    }

    public function testInvalidFeedsAreRejected(): void
    {
        $sources = [
            ['json', '{"links":[]} trailing'],
            ['json', '{"links":{}}'],
            ['json', '{"links":[{"type":"blog","name":"Unsafe","path":"//example.test/a"}]}'],
            ['json', '{"links":[{"type":"faq","name":"Unsafe","path":"guide/%2e%2e/customers"}]}'],
            ['json', '{"links":[{"type":"landing","name":"Unsafe","path":"https://example.test/guide"}]}'],
            ['json', '{"reviews":[{"sku":"X","rating":101}]}'],
            ['json', '{"reviews":[{"sku":"X","rating":42},{"sku":"X","rating":94}]}'],
            ['json', str_repeat(' ', FeedData::MAX_INPUT_BYTES + 1)],
            ['csv', "type,name,path\nfaq,Help"],
            ['csv', "type,name,path\nfaq,Help,\"questions"],
            ['csv', "type,name,path\nfaq,He\"lp,questions"],
        ];
        foreach ($sources as [$format, $source]) {
            try {
                FeedData::parse($source, $format);
                self::fail('An invalid feed was accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testSnapshotWritesOnlyOnApplyAndIsStoreScoped(): void
    {
        $base = sys_get_temp_dir() . '/kramkit-feeds-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $source = $base . '/test.json';
        $directory = $base . '/kramkit_search_feeds';
        $paths = $this->createStub(DirectoryList::class);
        $paths->method('getPath')->willReturn($base);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static fn($path, $scope, $store) => $store < 3 ? '1' : '0');
        $feeds = new Feeds($paths, new Config($scope));
        try {
            file_put_contents($source, <<<'JSON'
{"links":[{"type":"brands","name":"Café Trail","path":"/brands/cafe","keywords":"route","description":"<b>Public</b> guide"}],"reviews":[{"sku":"001","rating":84,"attribution":"Example Reviews"}]}
JSON);
            self::assertSame(['links' => 1, 'reviews' => 1], $feeds->import(1, $source, false));
            self::assertDirectoryDoesNotExist($directory);
            $feeds->import(1, $source, true);
            self::assertSame([['name' => 'Café Trail', 'url' => 'brands/cafe', 'description' => 'Public guide']],
                $feeds->links('cafe' . "\u{0301}" . ' route', 1, 1)['brands']);
            self::assertSame([], $feeds->links('café absent', 1, 1));
            self::assertSame(84, $feeds->rating('001', 1));
            self::assertNull($feeds->rating('1', 1));
            self::assertSame('Example Reviews', $feeds->attribution('001', 1));

            copy($directory . '/store-1.json', $directory . '/store-2.json');
            self::assertSame([], $feeds->links('café', 1, 2));
            self::assertNull($feeds->rating('001', 2));

            $feeds->import(3, $source, true);
            self::assertSame([], $feeds->links('café', 1, 3));
            self::assertNull($feeds->rating('001', 3));

            file_put_contents($source, '{"reviews":[{"sku":"001","rating":-1}]}');
            try {
                $feeds->import(1, $source, true);
                self::fail('An invalid feed was applied.');
            } catch (\InvalidArgumentException) {
                $fresh = new Feeds($paths, new Config($scope));
                self::assertSame(84, $fresh->rating('001', 1));
            }
            file_put_contents($source, '{"links":[],"reviews":[]}');
            $feeds->import(1, $source, true);
            self::assertSame([], $feeds->links('café', 1, 1));
            self::assertNull($feeds->rating('001', 1));
        } finally {
            foreach (glob($directory . '/*') ?: [] as $snapshot) {
                unlink($snapshot);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
            unlink($source);
            rmdir($base);
        }
    }
}
