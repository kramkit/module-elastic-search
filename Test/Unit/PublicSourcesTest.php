<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\BrandDirectory;
use KramKit\ElasticSearch\Model\PublicSources;
use PHPUnit\Framework\TestCase;

final class PublicSourcesTest extends TestCase
{
    public function testFaqUsesApprovedPathsWithTheExclusionListAppliedFirst(): void
    {
        $allowed = 'help, HELP, sales, ../hidden, https://example.test, a, b, c, d, e';
        self::assertSame(['help', 'a', 'b', 'c'], PublicSources::faqPages($allowed, 'Sales'));
        self::assertSame([], PublicSources::faqPages('', ''));
    }

    public function testCuratedDescriptionsWinAndQuestionsCanShareACmsPage(): void
    {
        $first = ['url' => '/help', 'name' => 'Returns', 'description' => 'Reviewed'];
        $updated = ['url' => '/help', 'name' => 'returns', 'description' => 'Live'];
        $next = ['url' => '/help', 'name' => 'Refunds'];
        self::assertSame([$first, $next], PublicSources::combine([$first], [$updated, $next], 3));
        self::assertSame([$first], PublicSources::combine([$first], [$next], 1));
        self::assertSame([], PublicSources::combine([$first], [], 0));
    }

    public function testOnlyLocalBrandMediaPathsAreAccepted(): void
    {
        $rows = implode("\n", [
            '1 | brands/logo-1.webp | <b>Café</b>',
            '2 | ../outside.png | Path',
            '3 | https://example.test/logo.png | Remote',
            '4 | //example.test/logo.jpg | Remote',
            '5 | logo.svg | Vector',
            '6 | | Words only',
            '0 | ok.jpg | Invalid ID'
        ]);
        $profiles = BrandDirectory::profiles($rows);
        self::assertCount(6, $profiles);
        self::assertSame(['image' => 'brands/logo-1.webp', 'description' => 'Café'], $profiles[1]);
        foreach ([2, 3, 4, 5, 6] as $id) {
            self::assertSame('', $profiles[$id]['image']);
        }
    }
}
