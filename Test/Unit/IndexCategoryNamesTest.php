<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use ArrayIterator;
use KramKit\ElasticSearch\Model\Index\CategoryNames;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

final class IndexCategoryNamesTest extends TestCase
{
    public function testDeepestKeepsTheEligibleLeafOnEachStoreBranch(): void
    {
        $provider = $this->provider();
        self::assertSame([10 => ['Travel Packs', 'Kits']], $provider->get([10], 3, 2, true, false, []));
    }

    public function testAnchorAndExclusionSettingsApplyAfterValidatingTheStorePath(): void
    {
        $provider = $this->provider();
        self::assertSame(
            [10 => ['Backpacks', 'Travel Packs', 'Winter', 'Kits']],
            $provider->get([10], 3, 2, false, false, [])
        );
        self::assertSame([10 => ['Backpacks', 'Kits']], $provider->get([10], 3, 2, true, false, [6]));
        self::assertSame([10 => ['Kits']], $provider->get([10], 3, 2, false, true, [6]));
    }

    private function provider(): CategoryNames
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([
            ['product_id' => 10, 'path' => '1/2/5/6'],
            ['product_id' => 10, 'path' => '1/2/7/8'],
            ['product_id' => 10, 'path' => '1/2/9/10'],
            ['product_id' => 10, 'path' => '1/20/21']
        ]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $categories = $this->createStub(Collection::class);
        $categories->method('setStoreId')->willReturnSelf();
        $categories->method('addAttributeToSelect')->willReturnSelf();
        $categories->method('addAttributeToFilter')->willReturnSelf();
        $categories->method('addIdFilter')->willReturnSelf();
        $categories->method('getIterator')->willReturnCallback(static fn() => new ArrayIterator([
            new DataObject(['id' => 2, 'name' => 'Store Root', 'is_anchor' => true]),
            new DataObject(['id' => 5, 'name' => 'Backpacks', 'is_anchor' => true]),
            new DataObject(['id' => 6, 'name' => 'Travel Packs', 'is_anchor' => false]),
            new DataObject(['id' => 8, 'name' => 'Inactive Branch', 'is_anchor' => false]),
            new DataObject(['id' => 9, 'name' => 'Winter', 'is_anchor' => true]),
            new DataObject(['id' => 10, 'name' => 'Kits', 'is_anchor' => false]),
            new DataObject(['id' => 21, 'name' => 'Different Store', 'is_anchor' => false])
        ]));
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($categories);

        return new CategoryNames($resource, $factory);
    }
}
