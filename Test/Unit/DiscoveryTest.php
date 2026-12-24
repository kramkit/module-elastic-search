<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Content;
use KramKit\ElasticSearch\Model\RequestPolicy;
use KramKit\ElasticSearch\Model\Sections;
use PHPUnit\Framework\TestCase;

final class DiscoveryTest extends TestCase
{
    public function testQueryLengthUsesCharactersAndPreservesIdentifiers(): void
    {
        self::assertTrue(RequestPolicy::valid('HK-42/B', 7));
        self::assertTrue(RequestPolicy::valid('café', 4));
        self::assertFalse(RequestPolicy::valid('café', 3));
        foreach (['bad{term', 'a>b', 'a<b', 'a|b', "line\nbreak", "\xff", ['word']] as $value) {
            self::assertFalse(RequestPolicy::valid($value, 128));
        }
    }

    public function testShortRoutesCannotReplaceBuiltInEndpoints(): void
    {
        self::assertTrue(Content::validRoute('find-it'));
        foreach (['graphql', 'catalogsearch', 'checkout', 'rest', 'static', 'http://example.org', 'in/side', ''] as $name) {
            self::assertFalse(Content::validRoute($name));
        }
    }

    public function testPublicDirectoryRestrictsPathsAndAppliesIndependentLimits(): void
    {
        $items = Sections::directory(implode("\n", [
            'faq | Trail fit | shipping/trail | shoes | <b>First result</b>',
            'blog | shoes | news/title | trail | Second section',
            'locations | shoes | https://example.org | trail | External',
            'faq | Shoes | help/another | trail | Above limit',
            'landing | Trail | offers | packs | Missing word',
            'unknown | trail shoes | anything | book | Unknown group',
            'blog | trail shoes | ../bad | test | No path traversal'
        ]), 'Trail shoes', 1);
        self::assertSame(['faq', 'blog'], array_keys($items));
        self::assertCount(1, $items['faq']);
        self::assertSame('First result', $items['faq'][0]['description']);
        self::assertSame('news/title', $items['blog'][0]['url']);
        self::assertSame([], Sections::directory('faq | A | local', '', 3));
        self::assertSame([], Sections::directory('faq | A | local', 'a', 0));
    }
}
