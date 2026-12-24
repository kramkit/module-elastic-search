<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use KramKit\ElasticSearch\Model\Analytics\Discovery;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

final class Sections
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Catalog $catalog,
        private readonly Content $content,
        private readonly BrandDirectory $brands,
        private readonly Discovery $discovery,
        private readonly PublicSources $sources,
        private readonly Integration\Feeds $feeds,
        private readonly Emulation $emulation,
        private readonly LoggerInterface $logger
    ) {
    }

    public function build(array $plan, array $suggestions, array $viewed = []): array
    {
        $term = $plan['effective'];
        $query = $plan['query'];
        $sections = [];
        $add = static function (string $key, string $title, array $links = [], array $products = []) use (&$sections): void {
            if ($links || $products) {
                $sections[] = compact('key', 'title', 'links', 'products');
            }
        };
        $approved = Text::items($this->config->get('content/approved'));
        $ranked = $this->discovery->rank(
            (int)$this->stores->getStore()->getId(), $term, $approved,
            $this->config->number('content/popular', 0, 8), 30, $this->config->number('content/popular_min', 3, 10000)
        );
        $links = [];
        foreach ($ranked as $phrase) {
            $links[] = ['name' => $phrase, 'url' => $this->content->resultsUrl($phrase)];
        }
        if ($query === '') {
            $add('popular', (string)__('Popular searches'), $links);
            $add('suggestions', (string)__('Suggested searches'), $suggestions);
            if ($viewed && $this->config->get('autocomplete/viewed')) {
                $add('viewed', (string)__('Recently viewed'), [], $this->catalog->shelf(array_slice($viewed, 0, 5)));
            }
            $add('featured', (string)__('Featured products'), [],
                $this->catalog->shelf(Text::items($this->config->get('content/featured')), true));
            $add('bestsellers', (string)__('Bestsellers'), [],
                $this->catalog->bestsellers($this->config->number('content/bestsellers', 0, 8)));
            return $sections;
        }
        $used = array_map(static fn(array $item) => Text::key($item['name']), $suggestions);
        $links = array_values(array_filter($links, static fn($item) => !in_array(Text::key($item['name']), $used, true)));
        $add('popular', (string)__('Popular related searches'), $links);
        $brands = $this->config->number('content/brands', 0, 8);
        $limit = $this->config->number('content/directory_limit', 0, 8);
        $feed = $this->feeds->links($term, $limit, (int)$this->stores->getStore()->getId());
        foreach ($feed as &$links) {
            foreach ($links as &$link) {
                $link['url'] = $this->stores->getStore()->getUrl('', ['_direct' => $link['url'], '_nosid' => true]);
            }
            unset($link);
        }
        unset($links);
        if ($brands || isset($feed['brands'])) {
            $add('brands', (string)__('Brands'), PublicSources::combine(
                $brands ? $this->brands->links($term, $brands) : [], $feed['brands'] ?? [], $brands ?: $limit
            ));
        }
        $add('stores', (string)__('Other stores'), $this->otherStores($query));
        $titles = [
            'blog' => __('Articles'), 'faq' => __('Questions and answers'),
            'landing' => __('Collections'), 'locations' => __('Store locations')
        ];
        $directory = self::directory($this->config->get('content/directory'), $term, $limit);
        $live = $this->sources->collect($term, $limit);
        foreach ($titles as $key => $title) {
            $items = $directory[$key] ?? [];
            foreach ($items as &$item) {
                $item['url'] = $this->stores->getStore()->getUrl('', ['_direct' => $item['url'], '_nosid' => true]);
            }
            unset($item);
            $add($key, (string)$title, PublicSources::combine(
                $items, array_merge($live[$key] ?? [], $feed[$key] ?? []), $limit
            ));
        }
        return $sections;
    }

    /** Merchant-approved public destinations. No request fetches a remote page or renders its markup. */
    public static function directory(string $rows, string $term, int $limit): array
    {
        $matches = [];
        if ($limit < 1 || $term === '' || $rows === '') {
            return [];
        }
        $tokens = array_unique(explode(' ', Text::key($term)));
        foreach (array_slice(preg_split('/\R/u', $rows), 0, 500) as $line) {
            [$key, $name, $path, $keywords, $description] = array_pad(array_map('trim', explode('|', $line, 5)), 5, '');
            if (!in_array($key, ['blog', 'faq', 'landing', 'locations'], true)
                || $name === '' || !RuleValidator::isPath($path) || count($matches[$key] ?? []) >= $limit) {
                continue;
            }
            $haystack = mb_strtolower($name . ' ' . $keywords . ' ' . $description);
            foreach ($tokens as $token) {
                if (!str_contains($haystack, $token)) {
                    continue 2;
                }
            }
            $url = ltrim($path, '/');
            $matches[$key][$url] = [
                'name' => Text::clean($name), 'url' => $url, 'description' => Text::clean(strip_tags($description), 200)
            ];
        }
        return array_map('array_values', $matches);
    }

    private function otherStores(string $query): array
    {
        $codes = array_slice(Text::items($this->config->get('content/stores')), 0, 3);
        if (!$codes) {
            return [];
        }
        $current = $this->stores->getStore();
        $available = $this->stores->getStores(false, true);
        $limit = $this->config->number('content/store_limit', 1, 4);
        $links = [];
        foreach ($codes as $code) {
            $store = $available[$code] ?? null;
            if (!$store || !$store->isActive() || $store->getId() == $current->getId()
                || !$this->config->enabled((int)$store->getId())) {
                continue;
            }
            try {
                $this->emulation->startEnvironmentEmulation((int)$store->getId(), 'frontend', true);
                if ($this->stores->getStore()->getId() != $store->getId()) {
                    continue;
                }
                $result = $this->catalog->find($query, $limit, true, true);
                foreach ($result['products'] as $item) {
                    $links[] = ['name' => $store->getName() . ' · ' . $item['name'], 'url' => $item['url']];
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Unable to fetch search suggestions from another store.', ['store' => $code]);
            } finally {
                $this->emulation->stopEnvironmentEmulation();
            }
        }
        return $links;
    }
}
