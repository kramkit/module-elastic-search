<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

/** Offer corrections only from visible product names, never from other shoppers' queries. */
final class Spelling
{
    public function suggest(string $term, array $names): string
    {
        $term = Text::key($term);
        if (!$names || !preg_match('/^\p{L}+(?: \p{L}+){0,4}$/u', $term)) {
            return '';
        }
        $tokens = explode(' ', $term);
        $words = array_unique(preg_split(
            '/[^\p{L}]+/u',
            implode(' ', array_map([Text::class, 'key'], $names)),
            -1,
            PREG_SPLIT_NO_EMPTY
        ));
        foreach ($tokens as $index => $token) {
            $n = mb_strlen($token);
            if ($n < 4 || $n > 32 || in_array($token, $words, true)) {
                continue;
            }
            $best = $n >= 8 ? 3 : 2;
            foreach ($words as $word) {
                if (str_starts_with($word, $token)) {
                    $tokens[$index] = $token;
                    break;
                }
                if (abs(mb_strlen($word) - $n) >= $best || mb_substr($word, 0, 1) !== mb_substr($token, 0, 1)) {
                    continue;
                }
                $distance = $this->distance($token, $word);
                if ($distance < $best) {
                    $best = $distance;
                    $tokens[$index] = $word;
                }
            }
        }
        $suggestion = implode(' ', $tokens);
        return $suggestion === $term ? '' : $suggestion;
    }

    private function distance(string $a, string $b): int
    {
        $first = mb_str_split($a);
        $second = mb_str_split($b);
        $row = range(0, count($second));
        foreach ($first as $i => $letter) {
            $next = [$i + 1];
            foreach ($second as $j => $other) {
                $next[] = min($next[$j] + 1, $row[$j + 1] + 1, $row[$j] + (int)($letter !== $other));
                if ($i > 0 && $j > 0 && $first[$i - 1] === $other && $second[$j - 1] === $letter) {
                    $next[$j + 1] = min($next[$j + 1], $previous[$j - 1] + 1);
                }
            }
            $previous = $row;
            $row = $next;
        }
        return (int)end($row);
    }
}
