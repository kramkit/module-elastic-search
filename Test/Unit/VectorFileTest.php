<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Cloud\Client;
use KramKit\ElasticSearch\Model\Cloud\VectorFile;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VectorFileTest extends TestCase
{
    private const MODEL = 'openai/text-embedding-3-small/256';
    private string $root;
    private VectorFile $file;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/search-vectors-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->root, 0700));
        $directory = $this->createStub(DirectoryList::class);
        $directory->method('getPath')->willReturnMap([[DirectoryList::VAR_DIR, $this->root]]);
        $this->file = new VectorFile($directory);
    }

    protected function tearDown(): void
    {
        $directory = $this->root . '/kramkit_search_cloud';
        if (is_dir($directory)) {
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
        rmdir($this->root);
    }

    public function testPublishedSnapshotKeepsProductsPrivateAndReturnsOnlyNearestMatches(): void
    {
        self::assertSame('', $this->file->version(3, self::MODEL));
        $axis = [1.0, 0.0, ...array_fill(0, Client::DIMENSIONS - 2, 0.0)];
        $packed = pack('g*', ...$axis);
        $hash = hash('sha256', 'Café filter');
        $this->file->publish(3, self::MODEL, [
            123 => [$hash, $packed],
            'second' => [$hash, pack('g*', 0.8, 0.6, ...array_fill(0, Client::DIMENSIONS - 2, 0.0))],
            'below-threshold' => [$hash, pack('g*', 0.0, 1.0, ...array_fill(0, Client::DIMENSIONS - 2, 0.0))]
        ]);
        $path = $this->root . '/kramkit_search_cloud/store-3.jsonl';
        $generation = $this->file->version(3, self::MODEL);
        self::assertNotSame('', $generation);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0700, fileperms(dirname($path)) & 0777);
        self::assertStringNotContainsString('Café filter', file_get_contents($path));
        self::assertSame('', $this->file->version(4, self::MODEL));
        self::assertSame('', $this->file->version(3, 'gemini/gemini-embedding-2/256'));

        $rows = iterator_to_array($this->file->rows(3, self::MODEL, $generation));
        self::assertSame(['123', $hash, $packed], $rows[0]);
        self::assertSame([['sku' => '123', 'score' => 1.0]], $this->file->nearest(3, self::MODEL, $generation, $axis, 0.75, 1));
        self::assertSame([
            ['sku' => '123', 'score' => 1.0],
            ['sku' => 'second', 'score' => 0.8]
        ], $this->file->nearest(3, self::MODEL, $generation, $axis, 0.75, 4));
    }

    public function testFailedPartialPublicationPreservesPreviousGenerationAndCleansTemporaryFile(): void
    {
        $row = ['hash', pack('g*', ...array_fill(0, Client::DIMENSIONS, 1.0))];
        $this->file->publish(3, self::MODEL, ['previous' => $row]);
        $generation = $this->file->version(3, self::MODEL);
        try {
            $this->file->publish(3, self::MODEL, ['first-valid' => $row, 'later-invalid' => ['hash', 'too short']]);
            self::fail('An invalid vector must abort the publication.');
        } catch (RuntimeException $error) {
            self::assertSame('Invalid product vector.', $error->getMessage());
        }

        self::assertSame($generation, $this->file->version(3, self::MODEL));
        self::assertSame([['previous', ...$row]], iterator_to_array($this->file->rows(3, self::MODEL, $generation)));
        self::assertSame(['store-3.jsonl'], array_map('basename', glob($this->root . '/kramkit_search_cloud/*')));
    }

    public function testAStaleReaderCannotMixGenerations(): void
    {
        $this->file->publish(3, self::MODEL, []);
        $generation = $this->file->version(3, self::MODEL);
        $this->file->publish(3, self::MODEL, []);
        self::assertNotSame($generation, $this->file->version(3, self::MODEL));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The AI catalog changed during this request.');
        iterator_to_array($this->file->rows(3, self::MODEL, $generation));
    }

    public function testTruncatedSnapshotCannotReturnSearchMatches(): void
    {
        $this->file->publish(3, self::MODEL, []);
        $generation = $this->file->version(3, self::MODEL);
        $path = $this->root . '/kramkit_search_cloud/store-3.jsonl';
        $header = ['store' => 3, 'model' => self::MODEL, 'generation' => $generation, 'count' => 1];
        file_put_contents($path, json_encode($header, JSON_THROW_ON_ERROR) . "\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Incomplete AI catalog.');
        $this->file->nearest(3, self::MODEL, $generation, array_fill(0, Client::DIMENSIONS, 1.0), 0.9, 4);
    }
}
