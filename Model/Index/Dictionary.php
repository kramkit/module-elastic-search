<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Index;

use KramKit\ElasticSearch\Model\Engine\Text;

/** Recognize literal catalog phrases before handing the rest to the configured analyzer. */
final class Dictionary
{
    private const MAX_CONFIG_BYTES = 16384;
    private const MAX_ENTRIES = 128;
    private const MAX_ALIASES = 8;
    private const MAX_TERM_LENGTH = 64;
    private const MAX_TEXT_LENGTH = 255;
    private const WORD = '[\p{L}\p{M}\p{N}]';
    private const UNSEGMENTED = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]';

    private function __construct(private readonly array $entries, private readonly ?string $pattern)
    {
    }

    public static function fromConfig(string $config): self
    {
        if (trim($config) === '' || strlen($config) > self::MAX_CONFIG_BYTES || !mb_check_encoding($config, 'UTF-8')) {
            return new self([], null);
        }

        $entries = [];
        foreach (array_slice(preg_split('/\R/u', $config), 0, self::MAX_ENTRIES) as $line) {
            $parts = explode('=>', $line, 2);
            $canonical = self::term($parts[0]);
            $aliases = count($parts) === 2 ? explode('|', $parts[1]) : [];
            if ($canonical === null || count($aliases) > self::MAX_ALIASES) {
                continue;
            }

            $group = [$canonical => $canonical];
            foreach ($aliases as $alias) {
                $alias = self::term($alias);
                if ($alias === null) {
                    continue 2;
                }
                $group[$alias] = $canonical;
            }
            if (!array_intersect_key($entries, $group)) {
                $entries += $group;
            }
        }

        $aliases = array_keys($entries);
        usort($aliases, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $boundaries = '(?(DEFINE)(?<start>(?<!' . self::WORD . ')|(?<=' . self::UNSEGMENTED . '))'
            . '(?<end>(?!' . self::WORD . ')|(?=' . self::UNSEGMENTED . ')))';
        $patterns = [];
        foreach ($aliases as $alias) {
            $startsUnsegmented = preg_match('/\A' . self::UNSEGMENTED . '/u', $alias);
            $endsUnsegmented = preg_match('/' . self::UNSEGMENTED . '\z/u', $alias);
            $prefix = $startsUnsegmented ? '' : '(?&start)';
            $suffix = $endsUnsegmented ? '' : '(?&end)';
            $patterns[] = $prefix . preg_quote($alias, '~') . $suffix;
        }
        return new self($entries, $patterns ? '~' . $boundaries . '(?:' . implode('|', $patterns) . ')~u' : null);
    }

    /** @return array{terms: list<string>, rest: string} */
    public function match(string $text): array
    {
        if ($this->pattern === null || mb_strlen($text, 'UTF-8') > self::MAX_TEXT_LENGTH) {
            return ['terms' => [], 'rest' => $text];
        }

        $terms = [];
        $rest = preg_replace_callback($this->pattern, function (array $match) use (&$terms): string {
            $terms[$this->entries[$match[0]]] = true;
            return ' ';
        }, Text::key($text));
        if ($rest === null || !$terms) {
            return ['terms' => [], 'rest' => $text];
        }
        return ['terms' => array_keys($terms), 'rest' => preg_match('/[\p{L}\p{N}]/u', $rest) ? Text::key($rest) : ''];
    }

    private static function term(string $value): ?string
    {
        $value = trim($value);
        if (mb_strlen($value, 'UTF-8') > self::MAX_TERM_LENGTH
            || !preg_match("/\A[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:[ '’‐‑-][\p{L}\p{N}][\p{L}\p{M}\p{N}]*)*\z/u", $value)
            || !preg_match('/\p{L}/u', $value)) {
            return null;
        }
        return Text::key($value);
    }
}
