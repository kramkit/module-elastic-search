<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\AccountHistory;
use KramKit\ElasticSearch\Model\Catalog;
use KramKit\ElasticSearch\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

final class AccountHistoryTest extends TestCase
{
    public function testPruneExpiresEntriesForTheirOwnStoreAndPreservesConsent(): void
    {
        $current = time();
        $old = ['kind' => 'view', 'id' => 14, 'time' => $current - 86400 * 10];
        $recent = ['kind' => 'search', 'id' => 23, 'time' => $current - 60];
        $json = json_encode([$old, $recent], JSON_THROW_ON_ERROR);
        $db = $this->createMock(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $db->expects(self::once())->method('fetchAll')->with($select, ['customer' => 0, 'store' => 0])->willReturn([
            ['customer_id' => 4, 'store_id' => 1, 'entries' => $json],
            ['customer_id' => 4, 'store_id' => 2, 'entries' => $json]
        ]);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('fetchRow')->willReturn(['entries' => $json]);
        $db->expects(self::once())->method('update')->with(
            'kramkit_search_history',
            self::callback(static function (array $value) use ($recent): bool {
                return json_decode($value['entries'], true, flags: JSON_THROW_ON_ERROR) === [$recent]
                    && strtotime($value['updated_at'] . ' UTC') >= time() - 10;
            }),
            ['customer_id = ?' => 4, 'store_id = ?' => 1]
        );
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('delete');

        $this->model($db)->prune();
    }

    public function testRecordingCannotRecreateConsent(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $db->method('select')->willReturn($select);
        $db->expects(self::once())->method('fetchRow')->willReturn(false);
        $db->expects(self::never())->method('insertOnDuplicate');
        $db->expects(self::never())->method('update');

        self::assertFalse($this->model($db)->record(4, 1, 'search', 12));
    }

    private function model(AdapterInterface $db): AccountHistory
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static function (string $path, string $scope, int $store): string {
            return str_ends_with($path, '/history_days') ? ($store === 1 ? '2' : '30') : '1';
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $catalog = (new \ReflectionClass(Catalog::class))->newInstanceWithoutConstructor();

        return new AccountHistory($resource, new Config($scope), $catalog);
    }
}
