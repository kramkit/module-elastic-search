<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use KramKit\ElasticSearch\Model\Engine\Conditions;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

final class RuleValidator
{
    public const ACTIONS = [
        'synonym', 'replace', 'stop', 'pin', 'boost', 'bury', 'exclude', 'redirect', 'banner', 'suggest',
        'equivalent', 'boost_filter', 'bury_filter'
    ];
    public const MATCHES = ['exact', 'contains', 'prefix', 'all'];

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ?Conditions $conditions = null
    ) {
    }

    public function validate(array $data): array
    {
        $out = [];
        foreach (['name' => 128, 'match_type' => 16, 'phrase' => 255, 'action' => 16, 'value' => 2048] as $key => $limit) {
            $input = $data[$key] ?? '';
            if (!is_scalar($input) || !mb_check_encoding((string)$input) || mb_strlen((string)$input) > $limit) {
                throw new LocalizedException(__('Check %1. Use valid text up to %2 characters.', $key, $limit));
            }
            $out[$key] = Text::clean((string)$input, $limit);
        }
        foreach (['store_id' => [0, 65535], 'is_active' => [0, 1], 'priority' => [-1000000, 1000000], 'weight' => [1, 100]] as $key => [$min, $max]) {
            $value = filter_var($data[$key] ?? null, FILTER_VALIDATE_INT);
            if ($value === false || $value < $min || $value > $max) {
                throw new LocalizedException(__('Enter a whole number between %1 and %2 for %3.', $min, $max, $key));
            }
            $out[$key] = $value;
        }
        if ($out['store_id'] && !isset($this->stores->getStores()[$out['store_id']])) {
            throw new LocalizedException(__('Select an existing store view.'));
        }
        $action = $out['action'];
        $match = $out['match_type'];
        if (!in_array($action, self::ACTIONS, true) || !in_array($match, self::MATCHES, true) || $out['name'] === '') {
            throw new LocalizedException(__('Provide a name and a valid match type and action.'));
        }
        $out['phrase'] = $match === 'all' ? '' : (in_array($action, ['synonym', 'equivalent', 'stop'], true)
            ? $out['phrase'] : Text::key($out['phrase']));
        if ($match !== 'all' && $out['phrase'] === '') {
            throw new LocalizedException(__('Enter a search phrase.'));
        }
        if ($match === 'all' && in_array($action, ['redirect', 'replace', 'synonym', 'equivalent', 'stop'], true)) {
            throw new LocalizedException(__('Choose a specific phrase for this action.'));
        }
        if ($action === 'stop') {
            if ($match !== 'exact' || str_contains($out['phrase'], ' ')) {
                throw new LocalizedException(__('A stop word requires an exact match and one word.'));
            }
            $out['value'] = '';
        } elseif ($out['value'] === '') {
            throw new LocalizedException(__('Enter a value for the selected action.'));
        }
        if (in_array($action, ['boost_filter', 'bury_filter'], true)) {
            $expression = (string)$data['value'];
            if (($this->conditions ?? new Conditions(null))->filter($expression) === null) {
                throw new LocalizedException(__(
                    'Enter valid indexed product conditions, such as %1. Use up to %2 conditions and groups, %3 group levels, and %4 IDs per field.',
                    'AND(category_ids=12,23; NOT(color=4))',
                    Conditions::MAX_NODES,
                    Conditions::MAX_GROUP_DEPTH,
                    Conditions::MAX_IDS
                ));
            }
            $out['value'] = trim($expression);
        }
        if ($action === 'redirect' && !self::isPath($out['value'])) {
            throw new LocalizedException(__('Enter a local path such as sale/summer.html without a domain or query string.'));
        }
        if (in_array($action, ['pin', 'boost', 'bury', 'exclude', 'synonym', 'equivalent'], true)) {
            $items = Text::items($out['value']);
            $words = in_array($action, ['synonym', 'equivalent'], true);
            $limit = $words ? 8 : 40;
            $length = $words ? 128 : 64;
            if (!$items || count($items) > $limit || max(array_map('mb_strlen', $items)) > $length) {
                throw new LocalizedException(__('Use up to %1 comma-separated entries of up to %2 characters each.', $limit, $length));
            }
            $out['value'] = implode(', ', $items);
        }
        if (in_array($action, ['suggest', 'replace'], true) && mb_strlen($out['value']) > 128) {
            throw new LocalizedException(__('Search terms must be 128 characters or shorter.'));
        }
        foreach (['starts_at', 'ends_at'] as $key) {
            $out[$key] = $this->date($data[$key] ?? null);
        }
        if ($out['starts_at'] && $out['ends_at'] && $out['starts_at'] >= $out['ends_at']) {
            throw new LocalizedException(__('The end time must be after the start time.'));
        }
        return $out;
    }

    public static function isPath(string $value): bool
    {
        return (bool)preg_match('~^/?[\p{L}\p{N}_-][\p{L}\p{N}_./-]*$~uD', $value)
            && !str_contains($value, '..') && !str_contains($value, '//')
            && !preg_match('~^/?(?:index\.php/)?(?:[^/]+/)?catalogsearch(?:/|$)~i', $value);
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = is_string($value) ? str_replace('T', ' ', trim($value)) : '';
        $format = strlen($value) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $value || (int)$date->format('Y') < 1000) {
            throw new LocalizedException(__('Enter a valid UTC date and time.'));
        }
        return $date->format('Y-m-d H:i:s');
    }
}
