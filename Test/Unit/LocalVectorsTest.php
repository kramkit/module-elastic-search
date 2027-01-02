<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Engine\LocalModel;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Model/Engine/LocalModel.php';
require_once __DIR__ . '/../../Model/Engine/LocalVectors.php';

final class LocalVectorsTest extends TestCase
{
    public function testUnseenQueryUsesLearnedContextAndCuratedLinks(): void
    {
        $model = LocalModel::build([
            ['sku' => 'A-1', 'name' => 'red running shoes'],
            ['sku' => 'A-2', 'name' => 'blue running shoes'],
            ['sku' => '123', 'name' => 'green walking boots'],
        ], [['phrase' => 'sneakers', 'value' => 'shoes']], 3);
        $unseen = LocalModel::rank($model, 'red sneakers', 0.01, 10);
        self::assertSame('a-1', $unseen[0]['sku']);
        self::assertGreaterThan(0.0, $unseen[0]['score']);
        $context = LocalModel::rank($model, 'running', 0.01, 10);
        self::assertNotEmpty($context);
        self::assertSame('123', LocalModel::rank($model, 'walking boots', 0.01, 10)[0]['sku']);
        self::assertSame([], LocalModel::rank($model, 'unknownphrase', 0.01, 10));
    }

    public function testRejectsMalformedModelsAndInvalidThreshold(): void
    {
        self::assertSame([], LocalModel::rank(['docs' => 'wrong'], 'shoes', 0.1, 5));
        $model = LocalModel::build([['sku' => 'a', 'name' => 'red shoes']], [], 1);
        self::assertSame([], LocalModel::rank($model, 'shoes', NAN, 5));
        $model['df']['red'] = -1;
        self::assertSame([], LocalModel::rank($model, 'red', 0.1, 5));
    }
    public function testSnapshotsAreStoreBoundAndMalformedSnapshotsFailClosed(): void
    {
        $directory = sys_get_temp_dir() . '/kk-vector-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $paths = $this->createStub(\Magento\Framework\App\Filesystem\DirectoryList::class);
        $paths->method('getPath')->willReturn($directory);
        $vectors = new \KramKit\ElasticSearch\Model\Engine\LocalVectors(
            $this->createStub(\Magento\Catalog\Model\ResourceModel\Product\CollectionFactory::class),
            $this->createStub(\Magento\Framework\App\ResourceConnection::class),
            $paths,
            $this->createStub(\Magento\Store\Model\StoreManagerInterface::class)
        );
        try {
            $model = LocalModel::build([['sku' => 'A', 'name' => 'red shoes']], [], 1);
            self::assertSame([], $vectors->neighbors('shoes', 1, 0.1, 5));
            $vectors->publish(1, $model);
            self::assertSame('a', $vectors->neighbors('shoes', 1, 0.1, 5)[0]['sku']);
            copy($directory . '/kramkit_search_models/store-1.json', $directory . '/kramkit_search_models/store-2.json');
            self::assertSame([], $vectors->neighbors('shoes', 2, 0.1, 5));
            $path = $directory . '/kramkit_search_models/store-1.json';
            $contents = file_get_contents($path);
            $limit = 8 * 1024 * 1024;
            file_put_contents($path, str_pad($contents, $limit, ' '));
            self::assertSame('a', $vectors->neighbors('shoes', 1, 0.1, 5)[0]['sku']);
            file_put_contents($path, ' ', FILE_APPEND);
            self::assertSame([], $vectors->neighbors('shoes', 1, 0.1, 5));
            file_put_contents($path, '{invalid');
            self::assertSame([], $vectors->neighbors('shoes', 1, 0.1, 5));
        } finally {
            foreach (glob($directory . '/kramkit_search_models/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory . '/kramkit_search_models')) {
                rmdir($directory . '/kramkit_search_models');
            }
            rmdir($directory);
        }
    }
}
