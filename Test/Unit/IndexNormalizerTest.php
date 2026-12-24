<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use KramKit\ElasticSearch\Model\Index\Normalizer;
use PHPUnit\Framework\TestCase;

final class IndexNormalizerTest extends TestCase
{
    public function testInternationalMappingsApplyLongestMatchWithoutCascading(): void
    {
        $mappings = "œ => oe\r\nœu => eu\r\nOE => x\ré => e\n・ =>";
        self::assertSame('oef euf cafe 商品500', Normalizer::apply("Œf Œuf Cafe\u{0301} 商品・500", $mappings));
        self::assertSame('x', Normalizer::apply('OE', $mappings));
    }

    public function testUnchangedTextKeepsItsOriginalForm(): void
    {
        $text = "  CAFE\u{0301}  ";
        self::assertSame($text, Normalizer::apply($text, "malformed\n=> deleted"));
        self::assertSame($text, Normalizer::apply($text, 'ß => ss'));
    }

    public function testAnExplicitEmptyReplacementRemovesCharacters(): void
    {
        self::assertSame('ab', Normalizer::apply('A—B', '— =>'));
        self::assertSame('0', Normalizer::apply('⓪', '⓪ => 0'));
    }
}
