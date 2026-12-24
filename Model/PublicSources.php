<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/** Resolve optional module services only when both the module and its store-specific source are enabled. */
final class PublicSources
{
    public function __construct(
        private readonly Manager $modules,
        private readonly ObjectManagerInterface $services,
        private readonly StoreManagerInterface $stores,
        private readonly CollectionFactory $pages,
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public function collect(string $term, int $limit): array
    {
        if ($limit < 1 || mb_strlen(trim($term)) < 2) {
            return [];
        }
        $groups = [];
        foreach (['blog' => 'KramKit_Blog', 'faq' => 'KramKit_SeoSuite'] as $key => $module) {
            if (!$this->config->get('content/native_' . $key) || !$this->modules->isEnabled($module)) {
                continue;
            }
            try {
                $groups[$key] = $key === 'blog' ? $this->articles($term, $limit) : $this->questions($term, $limit);
            } catch (\Throwable $error) {
                $this->logger->warning('Search Studio skipped an unavailable content source.', [
                    'module' => $module, 'type' => $error::class
                ]);
            }
        }
        return $groups;
    }

    private function articles(string $term, int $limit): array
    {
        $store = (int)$this->stores->getStore()->getId();
        $settings = $this->services->get(\KramKit\Blog\Model\Settings::class);
        if (!$settings->enabled($store)) {
            return [];
        }
        $library = $this->services->get(\KramKit\Blog\Model\Library::class);
        $links = $this->services->get(\KramKit\Blog\Model\Links::class);
        // A null group requests only unrestricted articles, including for signed-in shoppers.
        $select = $library->visible($store, null)->where('post.noindex = 0')
            ->reset(Select::COLUMNS)->columns(['post.title', 'post.slug', 'post.excerpt'])
            ->order(['post.publish_at DESC', 'post.id DESC'])->limit($limit);
        $rows = $this->resource->getConnection()->fetchAll($library->search($select, $term));
        $items = [];
        foreach ($rows as $post) {
            if (preg_match('/^[a-z0-9-]+$/D', $post['slug'])) {
                $items[] = [
                    'name' => Text::clean($post['title']),
                    'url' => $links->post($post, $store),
                    'description' => self::plain($post['excerpt'])
                ];
            }
        }
        return $items;
    }

    private function questions(string $term, int $limit): array
    {
        $identifiers = self::faqPages(
            $this->config->get('content/native_faq'),
            $this->config->get('content/exclude_pages')
        );
        if (!$identifiers) {
            return [];
        }
        $store = $this->stores->getStore();
        $faq = $this->services->get(\KramKit\SeoSuite\Api\FaqInterface::class);
        $pages = $this->pages->create()->addStoreFilter($store)
            ->addFieldToSelect(['page_id', 'identifier'])->addFieldToFilter('is_active', 1)
            ->addFieldToFilter('identifier', ['in' => $identifiers])->setPageSize(4)->setOrder('page_id', 'ASC');
        $items = [];
        foreach ($pages as $page) {
            try {
                $questions = $faq->forEntity('cms', (int)$page->getId());
            } catch (\Magento\Framework\Exception\NoSuchEntityException) {
                continue;
            }
            foreach ($questions as $question) {
                $name = self::plain($question->getQuestion());
                $description = self::plain($question->getAnswer());
                if (mb_stripos($name . ' ' . $description, $term) === false) {
                    continue;
                }
                $url = $store->getUrl('', ['_direct' => $page->getIdentifier(), '_nosid' => true]);
                $items[$question->getId()] = compact('name', 'url', 'description');
                if (count($items) >= $limit) {
                    break 2;
                }
            }
        }
        return array_values($items);
    }

    public static function faqPages(string $allow, string $deny): array
    {
        $ids = array_diff(Text::items(mb_strtolower($allow)), Text::items(mb_strtolower($deny)));
        return array_slice(array_values(array_filter($ids, [RuleValidator::class, 'isPath'])), 0, 4);
    }

    private static function plain(string $html): string
    {
        return Text::clean(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 200);
    }

    public static function combine(array $curated, array $live, int $limit): array
    {
        $seen = [];
        foreach (array_merge($curated, $live) as $item) {
            $key = $item['url'] . "\n" . Text::key($item['name']);
            $seen[$key] ??= $item;
        }
        return array_slice(array_values($seen), 0, max(0, $limit));
    }
}
