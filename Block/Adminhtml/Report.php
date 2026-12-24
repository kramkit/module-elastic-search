<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Block\Adminhtml;

use KramKit\ElasticSearch\Model\Analytics\SessionCounts;
use Magento\Backend\Block\Template;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class Report extends Template
{
    public function __construct(
        Template\Context $context,
        private ResourceConnection $resource,
        private StoreManagerInterface $stores,
        array $data = [],
        private ?SessionCounts $sessions = null
    ) {
        parent::__construct($context, $data);
    }

    public function stores(): array
    {
        return $this->stores->getStores();
    }

    public function storeId(): int
    {
        $value = $this->getRequest()->getParam('store', 0);
        return is_scalar($value) ? max(0, (int)$value) : 0;
    }

    public function date(string $name): string
    {
        $fallback = $name === 'from' ? gmdate('Y-m-d', strtotime('-29 days')) : gmdate('Y-m-d');
        $value = $this->getRequest()->getParam($name, $fallback);
        $value = is_string($value) ? $value : $fallback;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : $fallback;
    }

    private function metrics(?string $from = null, ?string $to = null)
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName('kramkit_search_metric'), [])
            ->where('day >= ?', $from ?? $this->date('from'))->where('day <= ?', $to ?? $this->date('to'));
        if ($this->storeId()) {
            $select->where('store_id = ?', $this->storeId());
        }
        return $select;
    }

    private function sums(): array
    {
        return [
            'searches' => new \Zend_Db_Expr('SUM(searches)'),
            'misses' => new \Zend_Db_Expr('SUM(misses)'),
            'clicks' => new \Zend_Db_Expr('SUM(clicks)')
        ];
    }

    public function totals(): array
    {
        $select = $this->metrics()->columns(array_merge(['source'], $this->sums()))->group('source');
        $totals = [];
        foreach ($this->resource->getConnection()->fetchAll($select) as $row) {
            $totals[$row['source']] = $row;
        }
        return $totals;
    }

    public function priorPeriod(): array
    {
        $from = new \DateTimeImmutable($this->date('from'), new \DateTimeZone('UTC'));
        $to = new \DateTimeImmutable($this->date('to'), new \DateTimeZone('UTC'));
        if ($from > $to) {
            return [];
        }
        $days = (int)$from->diff($to)->days + 1;
        $priorEnd = $from->modify('-1 day');
        $priorStart = $priorEnd->modify('-' . ($days - 1) . ' days');
        $select = $this->metrics($priorStart->format('Y-m-d'), $priorEnd->format('Y-m-d'))
            ->columns(array_merge(['source'], $this->sums()))->group('source');
        $totals = [];
        foreach ($this->resource->getConnection()->fetchAll($select) as $row) {
            $totals[$row['source']] = $row;
        }
        return $totals;
    }

    public function opportunities(): array
    {
        $select = $this->metrics()->columns(array_merge(['phrase', 'source'], $this->sums()))
            ->group(['phrase', 'source'])->having('SUM(misses) > ?', 0)
            ->order('misses DESC')->order('searches DESC')->limit(20);
        return $this->resource->getConnection()->fetchAll($select);
    }

    public function rows(bool $daily = false): array
    {
        $columns = $daily ? ['day', 'phrase', 'source'] : ['phrase', 'source'];
        $select = $this->metrics()->columns(array_merge($columns, $this->sums()))
            ->group($columns)->order($daily ? 'day DESC' : 'searches DESC');
        if (!$daily) {
            $select->limit(100);
        }
        return $this->resource->getConnection()->fetchAll($select);
    }

    public function trend(): array
    {
        $end = new \DateTimeImmutable($this->date('to'), new \DateTimeZone('UTC'));
        $start = $end->modify('-6 days');
        $select = $this->metrics()->columns(array_merge(['day', 'source'], $this->sums()))
            ->where('day >= ?', $start->format('Y-m-d'))->group(['day', 'source']);
        $data = [];
        foreach ($this->resource->getConnection()->fetchAll($select) as $row) {
            $data[$row['day']][$row['source']] = [
                'searches' => (int)$row['searches'],
                'clicks' => (int)$row['clicks']
            ];
        }
        $trend = [];
        for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) {
            $day = $date->format('Y-m-d');
            if ($day >= $this->date('from')) {
                $trend[$day] = $data[$day] ?? [];
            }
        }
        return $trend;
    }

    public function dailySessions(): array
    {
        $to = $this->date('to');
        $end = new \DateTimeImmutable($to, new \DateTimeZone('UTC'));
        $from = max($this->date('from'), $end->modify('-6 days')->format('Y-m-d'));
        return $this->sessions?->daily($this->storeId(), $from, $to) ?? [];
    }

    public function products(): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(
            ['c' => $this->resource->getTableName('kramkit_search_click')],
            ['product_id', 'clicks' => new \Zend_Db_Expr('SUM(c.clicks)')]
        )->joinLeft(
            ['p' => $this->resource->getTableName('catalog_product_entity')],
            'p.entity_id = c.product_id',
            ['sku']
        )->where('c.day >= ?', $this->date('from'))->where('c.day <= ?', $this->date('to'))
            ->group(['c.product_id', 'p.sku'])->order('clicks DESC')->limit(20);
        if ($this->storeId()) {
            $select->where('c.store_id = ?', $this->storeId());
        }
        return $db->fetchAll($select);
    }
}
