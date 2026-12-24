<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Analytics\Recorder;
use KramKit\ElasticSearch\Model\Analytics\SessionCounts;
use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Model/Config.php';
require_once __DIR__ . '/../../Model/Analytics/Recorder.php';
require_once __DIR__ . '/../../Model/Analytics/SessionCounts.php';

final class SessionCountsTest extends TestCase
{
    #[DataProvider('excludedRequests')]
    public function testExcludesIneligibleRequestsWithoutWriting(
        array $flags,
        ?string $consent,
        ?string $formKey,
        string $installationKey
    ): void {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $cookies = $this->createMock(CookieManagerInterface::class);
        $expectedLookups = $flags ? [] : ['kk_search_analytics'];
        if (!$flags && $consent === '1') {
            $expectedLookups[] = 'form_key';
        }
        $lookups = [];
        $cookies->expects(self::exactly(count($expectedLookups)))->method('getCookie')
            ->willReturnCallback(static function (string $name) use (&$lookups, $consent, $formKey): ?string {
                $lookups[] = $name;
                return $name === 'kk_search_analytics' ? $consent : $formKey;
            });
        $model = new SessionCounts($resource, $this->config($flags), $this->deployment($installationKey), $cookies);
        $model->record(1, '2026-01-14', false);
        self::assertSame($expectedLookups, $lookups);
    }

    public static function excludedRequests(): iterable
    {
        yield 'search disabled' => [['general/enabled' => '0'], '1', 'ABCDEFGHIJKLMNOP', 'secret'];
        yield 'analytics disabled' => [['analytics/enabled' => '0'], '1', 'ABCDEFGHIJKLMNOP', 'secret'];
        yield 'sessions disabled' => [['analytics/sessions' => '0'], '1', 'ABCDEFGHIJKLMNOP', 'secret'];
        yield 'cookie absent' => [[], null, 'ABCDEFGHIJKLMNOP', 'secret'];
        yield 'consent denied' => [[], '0', 'ABCDEFGHIJKLMNOP', 'secret'];
        yield 'cookie malformed' => [[], '01', 'ABCDEFGHIJKLMNOP', 'secret'];
        yield 'no browser key' => [[], '1', null, 'secret'];
        yield 'browser key malformed' => [[], '1', 'not valid', 'secret'];
        yield 'installation key missing' => [[], '1', 'ABCDEFGHIJKLMNOP', ''];
    }

    public function testPseudonymsAreScopedAndOnlyDailyCountersAreWritten(): void
    {
        $bindings = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(4))->method('query')
            ->willReturnCallback(static function (string $sql, array $parameters) use (&$bindings): void {
                self::assertStringContainsString('ON DUPLICATE KEY UPDATE searches = searches + 1', $sql);
                $bindings[] = $parameters;
            });
        $model = new SessionCounts(
            $this->resource($db),
            $this->config(),
            $this->deployment('installation secret'),
            $this->cookies('1', 'ABCDEFGHIJKLMNOP')
        );
        $model->record(1, '2026-01-14', false);
        $model->record(1, '2026-01-14', true);
        $model->record(2, '2026-01-14', true);
        $model->record(1, '2026-01-15', false);
        [$first, $duplicate, $otherStore, $otherDay] = $bindings;
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $first[2]);
        self::assertSame([1, '2026-01-14', $first[2], 0], $first);
        self::assertSame([1, '2026-01-14', $first[2], 1], $duplicate);
        self::assertNotSame($first[2], $otherStore[2]);
        self::assertNotSame($first[2], $otherDay[2]);
        self::assertStringNotContainsString('ABCDEFGHIJKLMNOP', json_encode($bindings, JSON_THROW_ON_ERROR));
    }

    public function testRecorderPreservesExistingAggregateWhenSessionWriteFails(): void
    {
        $queries = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(2))->method('query')
            ->willReturnCallback(static function (string $sql) use (&$queries): void {
                $queries[] = $sql;
                if (str_contains($sql, 'kramkit_search_session')) {
                    throw new \RuntimeException('Optional table unavailable.');
                }
            });
        $resource = $this->resource($db);
        $config = $this->config();
        $deployment = $this->deployment('installation secret');
        $sessions = new SessionCounts($resource, $config, $deployment, $this->cookies('1', 'ABCDEFGHIJKLMNOP'));
        $recorder = new Recorder($resource, $config, $deployment, $sessions);
        self::assertSame('', $recorder->record('person@example.test', 0, 'suggest', 1));
        self::assertNotSame('', $recorder->record('hiking shoes', 0, 'suggest', 1));
        self::assertStringContainsString('kramkit_search_metric', $queries[0]);
        self::assertStringContainsString('kramkit_search_session', $queries[1]);
    }

    public function testDailyReportSelectsOnlyGroupedCounters(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with(
            'kramkit_search_session',
            self::callback(static fn(array $columns): bool => array_keys($columns) === [0, 'sessions', 'searches', 'misses']
                && $columns[0] === 'day' && (string)$columns['sessions'] === 'COUNT(*)')
        )->willReturnSelf();
        $where = [];
        $select->expects(self::exactly(3))->method('where')
            ->willReturnCallback(static function ($condition, $value) use (&$where, $select): Select {
                $where[$condition] = $value;
                return $select;
            });
        $select->expects(self::once())->method('group')->with('day')->willReturnSelf();
        $select->expects(self::once())->method('order')->with('day DESC')->willReturnSelf();
        $db->method('select')->willReturn($select);
        $expected = [['day' => '2026-01-14', 'sessions' => '2', 'searches' => '4', 'misses' => '1']];
        $db->expects(self::once())->method('fetchAll')->with($select)->willReturn($expected);
        $model = new SessionCounts($this->resource($db), $this->config(), $this->deployment('secret'), $this->cookies(null, null));
        self::assertSame($expected, $model->daily(3, '2026-01-08', '2026-01-14'));
        self::assertSame(['day >= ?' => '2026-01-08', 'day <= ?' => '2026-01-14', 'store_id = ?' => 3], $where);
    }

    private function resource(AdapterInterface $db): ResourceConnection
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $resource->method('getConnection')->willReturn($db);
        return $resource;
    }

    private function config(array $flags = []): Config
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')
            ->willReturnCallback(static fn(string $path): string => $flags[substr($path, strlen('kramkit_search/'))] ?? '1');
        return new Config($scope);
    }

    private function deployment(string $key): DeploymentConfig
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn($key);
        return $deployment;
    }

    private function cookies(?string $consent, ?string $formKey): CookieManagerInterface
    {
        $cookies = $this->createStub(CookieManagerInterface::class);
        $cookies->method('getCookie')->willReturnMap([['kk_search_analytics', null, $consent], ['form_key', null, $formKey]]);
        return $cookies;
    }
}
