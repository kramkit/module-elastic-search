<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Cloud\Client;
use KramKit\ElasticSearch\Model\Cloud\Matcher;
use KramKit\ElasticSearch\Model\Cloud\Transport;
use KramKit\ElasticSearch\Model\Cloud\Usage;
use KramKit\ElasticSearch\Model\Cloud\VectorFile;
use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CloudRuntimeTest extends TestCase
{
    private const PRODUCT_VECTOR_MODEL = 'openai/text-embedding-3-small/256';

    public function testDisabledClientDoesNotTouchTransportBudgetOrCache(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects($this->never())->method('send');
        $usage = $this->createMock(Usage::class);
        $usage->expects($this->never())->method('reserve');
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method('load');
        $client = new Client($this->config(['cloud/enabled' => '0']), $transport, $usage, $cache);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cloud AI is disabled');
        $client->embed(3, ['coffee beans'], true);
    }

    public function testBudgetGuardUsesAtomicConditionalUpdateBeforeTransport(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects($this->never())->method('send');
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn(false);
        $cache->expects($this->never())->method('save');

        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())->method('insertOnDuplicate')->with(
            'search_usage',
            $this->callback(static fn(array $record): bool =>
                $record['store_id'] === 3 && $record['inputs'] === 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $record['day']) === 1),
            ['store_id']
        );
        $connection->expects($this->once())->method('update')->with(
            'search_usage',
            $this->callback(static fn(array $values): bool => (string)$values['inputs'] === 'inputs + 2'),
            $this->callback(static fn(array $where): bool =>
                $where['store_id = ?'] === 3 && $where['inputs <= ?'] === 2 && isset($where['day = ?']))
        )->willReturn(0);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturn('search_usage');

        $client = new Client($this->config(['cloud/daily' => '4']), $transport, new Usage($resource), $cache);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Daily AI input limit reached for this store.');
        $client->embed(3, ['coffee beans', 'espresso grounds'], false);
    }

    public function testTransportFailureSetsBackoffAndDoesNotReserveAnotherAttempt(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects($this->once())->method('send')->with(
            'openai',
            $this->callback(static fn(array $request): bool =>
                $request['url'] === 'https://api.openai.com/v1/embeddings' && $request['body']['input'] === ['coffee beans']),
            'synthetic-key',
            750
        )->willThrowException(new RuntimeException('Synthetic outage'));
        $usage = $this->createMock(Usage::class);
        $usage->expects($this->once())->method('reserve')->with(3, 1, 25);
        $entries = $writes = [];
        $client = new Client($this->config(), $transport, $usage, $this->cache($entries, $writes));

        try {
            $client->embed(3, ['coffee beans'], true);
            self::fail('The transport exception should propagate.');
        } catch (RuntimeException $error) {
            self::assertSame('Synthetic outage', $error->getMessage());
        }
        self::assertSame([['kk_search_pause_openai_3', [], 60]], $writes);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AI service is cooling down.');
        $client->embed(3, ['coffee beans'], true);
    }

    #[DataProvider('blockedQueries')]
    public function testMatcherRejectsDisabledOrPrivateQueriesBeforeProviderAndCache(string $phrase, array $settings): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('fingerprint');
        $client->expects($this->never())->method('embed');
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method('load');
        $matcher = new Matcher(
            $this->config($settings),
            $client,
            $this->createStub(VectorFile::class),
            $cache,
            $this->createStub(LockManagerInterface::class),
            $this->deployment()
        );
        self::assertSame([], $matcher->search($phrase, 3));
    }

    public static function blockedQueries(): iterable
    {
        yield 'module off' => ['coffee beans', ['general/enabled' => '0']];
        yield 'cloud off' => ['coffee beans', ['cloud/enabled' => '0']];
        yield 'blending off' => ['coffee beans', ['cloud/blend' => '0']];
        yield 'email' => ['name@example.test', []];
        yield 'phone-like' => ['Call 555 555 0100', []];
        yield 'payment-like' => ['Card 4111-1111-1111-1111', []];
        yield 'url' => ['https://example.test/coffee', []];
        yield 'control character' => ["coffee\nbeans", []];
    }

    public function testApprovedQueryCachesVectorsAndInvalidatesOnlyResultsAfterNewPublication(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('fingerprint')->willReturn(self::PRODUCT_VECTOR_MODEL);
        $vector = [1.0, ...array_fill(0, Client::DIMENSIONS - 1, 0.0)];
        $client->expects($this->once())->method('embed')->with(3, ['café filtre'], true)->willReturn([$vector]);
        $generation = 'first';
        $files = $this->createMock(VectorFile::class);
        $files->method('version')->willReturnCallback(static function () use (&$generation): string {
            return $generation;
        });
        $files->expects($this->exactly(2))->method('nearest')->willReturnCallback(
            static fn(int $store, string $model, string $version): array => [['sku' => $version, 'score' => 0.94]]
        );
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects($this->exactly(3))->method('lock')->willReturn(true);
        $locks->expects($this->exactly(3))->method('unlock')->willReturn(true);
        $entries = $writes = [];
        $matcher = new Matcher(
            $this->config(['cloud/query_mode' => 'approved', 'cloud/approved' => 'Café filtre']),
            $client,
            $files,
            $this->cache($entries, $writes),
            $locks,
            $this->deployment()
        );

        self::assertSame([], $matcher->search('coffee beans', 3));
        self::assertSame([['sku' => 'first', 'score' => 0.94]], $matcher->search('CAFÉ FILTRE', 3));
        self::assertSame([['sku' => 'first', 'score' => 0.94]], $matcher->search('café filtre', 3));
        $generation = 'second';
        self::assertSame([['sku' => 'second', 'score' => 0.94]], $matcher->search('café filtre', 3));
        self::assertCount(3, $writes);
        self::assertMatchesRegularExpression('/^kk_ai_vector_[a-f0-9]{64}$/D', $writes[0][0]);
        self::assertSame([['KK_SEARCH_AI'], 172800], array_slice($writes[0], 1));
        foreach (array_slice($writes, 1) as [$key, $tags, $ttl]) {
            self::assertMatchesRegularExpression('/^kk_ai_match_[a-f0-9]{64}$/D', $key);
            self::assertSame(['KK_SEARCH_AI'], $tags);
            self::assertSame(3600, $ttl);
        }
        self::assertStringNotContainsString('filtre', implode('', $entries));
    }

    public function testMatcherReleasesLockAndFallsBackOnOutageWhileWarmReportsFailure(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('fingerprint')->willReturn(self::PRODUCT_VECTOR_MODEL);
        $client->expects($this->exactly(2))->method('embed')->willThrowException(new RuntimeException('Synthetic outage'));
        $files = $this->createMock(VectorFile::class);
        $files->method('version')->willReturn('published');
        $files->expects($this->never())->method('nearest');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects($this->exactly(2))->method('lock')->willReturn(true);
        $locks->expects($this->exactly(2))->method('unlock')->willReturn(true);
        $entries = $writes = [];
        $matcher = new Matcher(
            $this->config(['cloud/query_mode' => 'live']),
            $client,
            $files,
            $this->cache($entries, $writes),
            $locks,
            $this->deployment()
        );
        self::assertSame([], $matcher->search('coffee beans', 3));
        self::assertSame([], $writes);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Synthetic outage');
        $matcher->search('coffee beans', 3, true);
    }

    private function config(array $overrides = []): Config
    {
        $values = $overrides + [
            'general/enabled' => '1',
            'cloud/enabled' => '1',
            'cloud/approved' => '',
            'cloud/provider' => 'openai',
            'cloud/openai_key' => 'synthetic-key',
            'cloud/large' => '0',
            'cloud/blend' => '1',
            'cloud/query_mode' => 'cached',
            'cloud/daily' => '25',
            'cloud/days' => '2',
            'cloud/threshold' => '75',
            'cloud/limit' => '10',
            'cloud/timeout' => '750'
        ];
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(
            static fn(string $path): ?string => $values[str_replace('kramkit_search/', '', $path)] ?? null
        );
        return new Config($scope);
    }

    private function deployment(): DeploymentConfig
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnMap([['crypt/key', null, 'synthetic-deployment-key']]);
        return $deployment;
    }

    private function cache(array &$entries, array &$writes): CacheInterface
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(static function (string $key) use (&$entries): string|false {
            return $entries[$key] ?? false;
        });
        $cache->method('save')->willReturnCallback(static function (
            string $value,
            string $key,
            array $tags,
            int $ttl
        ) use (&$entries, &$writes): bool {
            $entries[$key] = $value;
            $writes[] = [$key, $tags, $ttl];
            return true;
        });
        return $cache;
    }
}
