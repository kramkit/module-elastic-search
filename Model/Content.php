<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as Categories;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as Pages;
use Magento\Framework\DB\Helper;
use Magento\Store\Model\StoreManagerInterface;

final class Content
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Categories $categories,
        private readonly Pages $pages,
        private readonly Helper $dbHelper
    ) {
    }

    public function links(array $plan, bool $empty): array
    {
        $query = $plan['query'];
        $term = $plan['effective'];
        $view = $this->stores->getStore();
        $suggestions = [];
        foreach ([...$plan['suggestions'], ...Text::items($this->config->get('content/suggestions'))] as $phrase) {
            $phrase = Text::clean($phrase);
            $key = Text::key($phrase);
            if ($key === '' || $key === Text::key($query) || (!$empty && !str_contains($key, $term)
                && !in_array($phrase, $plan['suggestions'], true))) {
                continue;
            }
            $suggestions[$key] = ['name' => $phrase, 'url' => $this->resultsUrl($phrase)];
            if (count($suggestions) >= 6) {
                break;
            }
        }
        $like = $term !== '' ? $this->dbHelper->escapeLikeValue($term, ['position' => 'any']) : '';
        return [
            'categories' => $like ? $this->categories($like) : [],
            'pages' => $like ? $this->pages($like) : [],
            'suggestions' => array_values($suggestions),
            'banner' => $plan['budget']
                ? trim((string)__('Price filter applied · %1', $plan['budget']['label']) . '  ' . $plan['banner'])
                : $plan['banner'],
            'redirect' => $plan['redirect'] !== '' ? $view->getUrl('', ['_direct' => $plan['redirect']]) : '',
            'results_url' => $this->resultsUrl($query)
        ];
    }

    public function resultsUrl(string $phrase): string
    {
        $route = trim($this->config->get('content/route'));
        if (self::validRoute($route) && $phrase !== '' && preg_match('/^[\p{L}\p{N} _-]+$/uD', $phrase)) {
            return $this->stores->getStore()->getUrl('', ['_direct' => $route . '/' . rawurlencode($phrase), '_nosid' => true]);
        }
        return $this->stores->getStore()->getUrl('catalogsearch/result', ['_query' => ['q' => $phrase], '_nosid' => true]);
    }

    public static function validRoute(string $key): bool
    {
        return (bool)preg_match('/^[a-z][a-z0-9-]{1,39}$/D', $key)
            && !in_array($key, ['catalogsearch', 'catalog', 'customer', 'admin', 'cms', 'shop', 'checkout',
                'kksearch', 'graphql', 'rest', 'static', 'media', 'pub', 'sales', 'wishlist', 'contact'], true);
    }

    private function categories(string $like): array
    {
        $limit = $this->config->number('content/categories', 0, 8);
        if (!$limit) {
            return [];
        }
        $store = $this->stores->getStore();
        $root = (int)$store->getRootCategoryId();
        $collection = $this->categories->create()->setStoreId($store->getId())
            ->addAttributeToSelect(['name', 'url_key', 'url_path'])
            ->addIsActiveFilter()->addAttributeToFilter('include_in_menu', 1)
            ->addAttributeToFilter('path', ['like' => '1/' . $root . '/%'])
            ->addAttributeToFilter('name', ['like' => $like])
            ->addAttributeToSort('level', 'ASC')->addAttributeToSort('name', 'ASC')
            ->setPageSize($limit * 3);
        $exclude = array_map('intval', Text::items($this->config->get('content/exclude_categories')));
        $parents = [];
        foreach ($collection as $category) {
            $parents = array_merge($parents, array_slice($category->getPathIds(), 2, -1));
        }
        $active = [];
        if ($parents) {
            $ancestors = $this->categories->create()->setStoreId($store->getId())->addIsActiveFilter()
                ->addAttributeToFilter('include_in_menu', 1)->addIdFilter(array_unique($parents));
            $ancestors->addAttributeToSelect('name');
            foreach ($ancestors as $ancestor) {
                $active[(int)$ancestor->getId()] = (string)$ancestor->getName();
            }
        }
        $items = [];
        foreach ($collection as $category) {
            $path = array_slice($category->getPathIds(), 2, -1);
            if (!array_diff($path, array_keys($active)) && !in_array((int)$category->getId(), $exclude, true)) {
                $names = [];
                if ($this->config->get('content/category_path')) {
                    foreach (array_diff($path, $exclude) as $parent) {
                        $names[] = $active[$parent];
                    }
                }
                $names[] = (string)$category->getName();
                $items[] = ['name' => implode(' › ', $names), 'url' => (string)$category->getUrl()];
            }
            if (count($items) >= $limit) {
                break;
            }
        }
        return $items;
    }

    private function pages(string $like): array
    {
        $limit = $this->config->number('content/pages', 0, 8);
        $exclude = array_map('mb_strtolower', Text::items($this->config->get('content/exclude_pages')));
        $public = array_filter(Text::items($this->config->get('content/identifiers')),
            static fn($key) => !in_array(mb_strtolower($key), $exclude, true));
        if (!$limit || !$public) {
            return [];
        }
        $store = $this->stores->getStore();
        $collection = $this->pages->create()->addStoreFilter($store)
            ->addFieldToSelect(['identifier', 'title'])->addFieldToFilter('is_active', 1)
            ->addFieldToFilter('identifier', ['in' => $public])
            ->setOrder('title', 'ASC')->setPageSize($limit);
        $fields = $this->config->get('content/body') ? ['title', 'identifier', 'content'] : ['title', 'identifier'];
        $collection->addFieldToFilter($fields, array_fill(0, count($fields), ['like' => $like]));
        $items = [];
        foreach ($collection as $page) {
            $path = (string)$page->getIdentifier();
            $items[$path] = ['name' => (string)$page->getTitle(), 'url' => $store->getUrl('', ['_direct' => $path])];
        }
        return array_values($items);
    }
}
