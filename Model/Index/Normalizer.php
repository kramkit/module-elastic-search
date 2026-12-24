<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Index;

final class Normalizer
{
    private function __construct(private readonly array $replacements)
    {
    }

    public static function apply(string $text, string $mappings): string
    {
        return self::fromMappings($mappings)->replace($text);
    }

    public static function fromMappings(string $mappings): self
    {
        $replacements = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $mappings)) as $line) {
            $parts = explode('=>', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $from = self::fold(trim($parts[0]));
            if ($from !== '') {
                $replacements[$from] = self::fold(trim($parts[1]));
            }
        }
        return new self($replacements);
    }

    public function replace(string $text): string
    {
        if ($this->replacements === [] || $text === '') {
            return $text;
        }
        $folded = self::fold($text);
        $mapped = strtr($folded, $this->replacements);
        return $mapped === $folded ? $text : $mapped;
    }

    private static function fold(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $normalized = \Normalizer::normalize($text);
        return mb_strtolower($normalized === false ? $text : $normalized, 'UTF-8');
    }
}
