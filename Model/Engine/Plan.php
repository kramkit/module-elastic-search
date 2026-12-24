<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Engine;

use KramKit\ElasticSearch\Model\RuleValidator;

/** Resolve rules against the original input once. Rewrites never trigger another pass. */
final class Plan
{
    public function __construct(private readonly ?Conditions $conditions = null)
    {
    }

    public function resolve(string $query, array $rules, string $ignored, bool $caseSynonym = false, bool $caseStop = false): array
    {
        $key = Text::key($query);
        $plan = [
            'query' => $query, 'effective' => $key, 'rules' => [], 'synonyms' => [], 'pins' => [],
            'boosts' => [], 'excluded' => [], 'redirect' => '', 'banner' => '', 'suggestions' => [],
            'conditions' => [], 'neighbors' => [], 'quoted' => mb_strlen($key) > 2 && str_starts_with($key, '"') && str_ends_with($key, '"')
        ];
        $words = explode(' ', $caseStop ? $query : $key);
        $stops = $caseStop ? Text::items($ignored) : array_map([Text::class, 'key'], Text::items($ignored));
        $replaced = false;
        foreach ($rules as $row) {
            $action = $row['action'];
            $sensitive = $action === 'stop' ? $caseStop : ($caseSynonym && in_array($action, ['synonym', 'equivalent'], true));
            $source = $sensitive ? $query : $key;
            $phrase = $sensitive ? $row['phrase'] : Text::key($row['phrase']);
            $value = $row['value'];
            if ($action === 'stop') {
                if (in_array($phrase, $words, true) && !$plan['quoted']) {
                    $stops[] = $phrase;
                    $plan['rules'][] = $row['name'];
                }
                continue;
            }
            $alternatives = [];
            if ($action === 'equivalent') {
                $group = array_unique([$phrase, ...Text::items($value)]);
                if (!$sensitive) {
                    $group = array_unique(array_map([Text::class, 'key'], $group));
                }
                usort($group, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
                foreach ($group as $variant) {
                    if ($this->matches($source, $variant, $row['match_type'])) {
                        $phrase = $variant;
                        $alternatives = array_diff($group, [$variant]);
                        break;
                    }
                }
            }
            $match = $this->matches($source, $phrase, $row['match_type']);
            if (!$match || ($key === '' && $action !== 'suggest')) {
                continue;
            }
            if (in_array($action, ['boost_filter', 'bury_filter'], true)) {
                if (count($plan['conditions']) >= 24) {
                    continue;
                }
                $filter = ($this->conditions ?? new Conditions(null))->filter($value);
                if ($filter === null) {
                    continue;
                }
                $plan['conditions'][] = [
                    'filter' => $filter,
                    'weight' => ($action === 'boost_filter' ? 1 : -1) * (int)$row['weight']
                ];
                $plan['rules'][] = $row['name'];
                continue;
            }

            $plan['rules'][] = $row['name'];
            switch ($action) {
                case 'replace':
                    if (!$replaced && !$plan['quoted']) {
                        $plan['effective'] = Text::key(str_replace($phrase, $value, $key));
                        $replaced = true;
                    }
                    break;
                case 'equivalent':
                case 'synonym':
                    if (!$plan['quoted']) {
                        foreach ($alternatives ?: Text::items($value) as $item) {
                            if (count($plan['synonyms']) < 8) {
                                $plan['synonyms'][] = Text::clean(str_replace($phrase, $item, $source), 255);
                            }
                        }
                    }
                    break;
                case 'pin':
                case 'exclude':
                case 'boost':
                case 'bury':
                    foreach (Text::items($value) as $sku) {
                        $sku = Text::key($sku);
                        if ($action === 'exclude') {
                            $plan['excluded'][] = $sku;
                        } elseif ($action === 'pin') {
                            $plan['pins'][] = $sku;
                        } elseif (!isset($plan['boosts'][$sku])) {
                            $plan['boosts'][$sku] = ($action === 'bury' ? -1 : 1) * (int)$row['weight'];
                        }
                    }
                    break;
                case 'redirect':
                    if (!$plan['redirect'] && RuleValidator::isPath($value)) {
                        $plan['redirect'] = ltrim($value, '/');
                    }
                    break;
                case 'banner':
                    $plan['banner'] = $plan['banner'] ?: $value;
                    break;
                case 'suggest':
                    $plan['suggestions'][] = $value;
                    break;
            }
        }
        if ($plan['quoted']) {
            $inner = trim(mb_substr($key, 1, -1));
            $plan['effective'] = $inner === '' ? $key : $inner;
        } else {
            $strip = static function (string $text) use ($caseStop, $stops): string {
                $original = $caseStop ? $text : Text::key($text);
                $kept = array_diff(explode(' ', $original), $stops);
                return Text::key($kept ? implode(' ', $kept) : $original);
            };
            $plan['effective'] = $strip($replaced ? $plan['effective'] : $query);
            $plan['synonyms'] = array_values(array_unique(array_map($strip, $plan['synonyms'])));
        }
        $plan['excluded'] = array_values(array_unique($plan['excluded']));
        $plan['pins'] = array_slice(array_values(array_unique(array_diff($plan['pins'], $plan['excluded']))), 0, 40);
        $plan['boosts'] = array_slice($plan['boosts'], 0, 100, true);
        return $plan;
    }

    private function matches(string $source, string $phrase, string $type): bool
    {
        return match ($type) {
            'all' => true,
            'exact' => $source === $phrase,
            'prefix' => str_starts_with($source, $phrase),
            'contains' => str_contains($source, $phrase),
            default => false
        };
    }
}
