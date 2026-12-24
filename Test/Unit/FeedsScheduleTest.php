<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Integration\Feeds;
use KramKit\ElasticSearch\Model\Integration\ScheduledImport;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Model/Config.php';
require_once __DIR__ . '/../../Model/RuleValidator.php';
require_once __DIR__ . '/../../Model/Engine/Text.php';
require_once __DIR__ . '/../../Model/Integration/FeedData.php';
require_once __DIR__ . '/../../Model/Integration/Feeds.php';
require_once __DIR__ . '/../../Model/Integration/ScheduledImport.php';

final class FeedsScheduleTest extends TestCase
{
    private string $base;
    private DirectoryList $paths;
    private Config $config;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/kramkit-feeds-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0700);
        mkdir($this->base . '/kramkit_search_inbox', 0700);
        $this->paths = $this->createStub(DirectoryList::class);
        $this->paths->method('getPath')->willReturn($this->base);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static function (string $path, string $scope, int $storeId): string {
            return match ($path) {
                'kramkit_search/general/enabled' => $storeId === 4 ? '0' : '1',
                'kramkit_search/content/feed_schedule' => match ($storeId) {
                    2 => 'csv',
                    5 => '',
                    default => 'json'
                },
                default => '1'
            };
        });
        $this->config = new Config($scope);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base . '/*') as $path) {
            if (is_dir($path) && !is_link($path)) {
                foreach (glob($path . '/*') as $file) {
                    unlink($file);
                }
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($this->base);
    }

    public function testCronIsolatesInvalidFeedsAndSkipsIneligibleStores(): void
    {
        $inbox = $this->base . '/kramkit_search_inbox';
        $feeds = new Feeds($this->paths, $this->config);
        file_put_contents($inbox . '/store-1.json', '{"reviews":[{"sku":"A","rating":80}]}');
        $feeds->importFromInbox(1, 'json');
        file_put_contents($inbox . '/store-1.json', '{"reviews":[{"sku":"A","rating":1000}]}');
        file_put_contents($inbox . '/store-2.csv', "type,sku,rating\nreview,A,86");
        foreach ([3, 4, 5] as $id) {
            file_put_contents($inbox . "/store-$id.json", '{"reviews":[{"sku":"A","rating":85}]}');
        }
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'Search Studio could not import a scheduled feed.',
            ['store_id' => 1, 'type' => \InvalidArgumentException::class]
        );
        $cron = new ScheduledImport($this->stores([1 => true, 2 => true, 3 => false, 4 => true, 5 => true]), $this->config, $feeds, $logger);
        $cron->execute();

        self::assertSame(80, $feeds->rating('A', 1));
        self::assertSame(86, $feeds->rating('A', 2));
        self::assertFileExists($inbox . '/store-2.csv');
        foreach ([3, 4, 5] as $id) {
            self::assertFileDoesNotExist($this->base . "/kramkit_search_feeds/store-$id.json");
        }
    }

    public function testIdenticalSnapshotsArePreservedAndMemoResets(): void
    {
        $source = $this->base . '/kramkit_search_inbox/store-1.json';
        $snapshot = $this->base . '/kramkit_search_feeds/store-1.json';
        $feeds = new Feeds($this->paths, $this->config);
        $cron = new ScheduledImport($this->stores([1 => true]), $this->config, $feeds, new NullLogger());
        $original = '{"reviews":[{"sku":"A","rating":85}]}';
        file_put_contents($source, $original);
        $cron->execute();

        self::assertSame(85, $feeds->rating('A', 1));
        $timestamp = 1234567890;
        touch($snapshot, $timestamp);
        file_put_contents($source, $original . "\n");
        $cron->execute();
        clearstatcache(true, $snapshot);
        self::assertSame($timestamp, filemtime($snapshot));
        self::assertSame(85, $feeds->rating('A', 1));
        self::assertFileExists($source);

        file_put_contents($source, '{"reviews":[{"sku":"A","rating":93}]}');
        (new Feeds($this->paths, $this->config))->importFromInbox(1, 'json');
        self::assertSame(85, $feeds->rating('A', 1));
        self::assertInstanceOf(ResetAfterRequestInterface::class, $feeds);
        $feeds->_resetState();
        self::assertSame(93, $feeds->rating('A', 1));
    }

    public function testSymlinkFilesAndDirectoriesAreRejected(): void
    {
        $feeds = new Feeds($this->paths, $this->config);
        $original = $this->base . '/valid.json';
        file_put_contents($original, '{"reviews":[{"sku":"A","rating":85}]}');
        $inbox = $this->base . '/kramkit_search_inbox';
        symlink($original, $inbox . '/store-1.json');
        try {
            $feeds->importFromInbox(1, 'json');
            self::fail('A linked inbox file was accepted.');
        } catch (\RuntimeException $exception) {
            self::assertSame('The inbox feed must be a regular file.', $exception->getMessage());
        }

        rename($inbox, $this->base . '/other-inbox');
        symlink($this->base . '/other-inbox', $inbox);
        $this->expectExceptionMessage('The search feed inbox must be a local directory.');
        $feeds->importFromInbox(1, 'json');
    }

    private function stores(array $states): StoreManagerInterface
    {
        $views = [];
        foreach ($states as $id => $active) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $store->method('getIsActive')->willReturn($active);
            $views[] = $store;
        }
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn($views);
        return $stores;
    }
}
