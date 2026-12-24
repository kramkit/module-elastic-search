<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Block\Adminhtml;

use KramKit\ElasticSearch\Model\Studio\Drafts;
use KramKit\ElasticSearch\Model\Studio\RuleCatalog;
use Magento\Backend\Block\Template;
use Magento\Store\Model\StoreManagerInterface;

class Studio extends Template
{
    private ?array $stores = null;

    public function __construct(
        Template\Context $context,
        private readonly RuleCatalog $catalog,
        private readonly Drafts $drafts,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function canViewInsights(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ElasticSearch::reports');
    }

    public function canViewSettings(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ElasticSearch::settings');
    }

    public function stores(): array
    {
        if ($this->stores === null) {
            $this->stores = [];
            foreach ($this->storeManager->getStores() as $store) {
                $this->stores[(int) $store->getId()] = __('%1 (%2)', $store->getName(), $store->getCode());
            }
        }

        return $this->stores;
    }

    public function scopeLabels(): array
    {
        return [0 => __('All store views')] + $this->stores();
    }

    public function scopeLabel(int $scope): string
    {
        return (string) ($this->scopeLabels()[$scope] ?? __('Store ID %1', $scope));
    }

    public function actionLabels(): array
    {
        return [
            'synonym' => __('Expand with synonyms'),
            'equivalent' => __('Match synonyms in both directions'),
            'boost_filter' => __('Boost a category or option'),
            'bury_filter' => __('Bury a category or option'),
            'replace' => __('Rewrite query'),
            'pin' => __('Pin products'),
            'boost' => __('Boost products'),
            'bury' => __('Bury products'),
            'exclude' => __('Exclude products'),
            'redirect' => __('Redirect'),
            'banner' => __('Show banner'),
            'stop' => __('Ignore word'),
            'suggest' => __('Suggest query'),
        ];
    }

    public function matchLabels(): array
    {
        return [
            'exact' => __('Exact phrase'),
            'contains' => __('Contains phrase'),
            'prefix' => __('Starts with phrase'),
            'all' => __('Any search'),
        ];
    }

    public function filters(): array
    {
        return $this->catalog->filters($this->getRequest()->getQueryValue());
    }

    public function rules(): array
    {
        $page = filter_var(
            $this->getRequest()->getQueryValue('p'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        ) ?: 1;

        return $this->catalog->page($this->filters(), $page);
    }

    public function editorRequested(): bool
    {
        return $this->getRequest()->getParam('edit') !== null || $this->newPhrase() !== '';
    }

    private function newPhrase(): string
    {
        $value = $this->getRequest()->getParam('new_phrase');
        return is_string($value) ? mb_substr(trim($value), 0, 128) : '';
    }

    public function editor(): ?array
    {
        $edit = $this->getRequest()->getParam('edit');
        $id = filter_var($edit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $rule = $this->catalog->find($id);
            return $rule === null ? null : array_replace($rule, $this->drafts->takeEditor($id));
        }
        if ($edit !== 'new' && $this->newPhrase() === '') {
            return null;
        }

        return array_replace([
            'rule_id' => 0,
            'name' => '',
            'store_id' => 0,
            'is_active' => 1,
            'priority' => 0,
            'match_type' => 'exact',
            'phrase' => $this->newPhrase(),
            'action' => $this->newPhrase() !== '' ? 'synonym' : 'pin',
            'value' => '',
            'weight' => 50,
            'starts_at' => '',
            'ends_at' => '',
        ], $this->drafts->takeEditor(0));
    }

    public function dateInput(?string $date): string
    {
        return str_replace(' ', 'T', (string) $date);
    }

    public function ruleStatus(array $rule): array
    {
        if (!(int) $rule['is_active']) {
            return ['disabled', __('Disabled')];
        }

        $now = gmdate('Y-m-d H:i:s');
        if (!empty($rule['ends_at']) && $rule['ends_at'] <= $now) {
            return ['expired', __('Ended')];
        }
        if (!empty($rule['starts_at']) && $rule['starts_at'] > $now) {
            return ['scheduled', __('Scheduled')];
        }

        return ['enabled', __('Active')];
    }

    public function comparison(int $id): array
    {
        return $this->drafts->takeComparison($id);
    }

    public function liveTest(): array
    {
        return $this->drafts->takePreview() + [
            'query' => '',
            'store' => (int) $this->storeManager->getDefaultStoreView()?->getId(),
            'result' => null,
        ];
    }

    public function importReview(): ?array
    {
        return $this->drafts->getImport();
    }

    public function listUrl(array $query = [], string $fragment = 'kk-search-rules'): string
    {
        return $this->getUrl('kksearch/studio/index', ['_query' => $query, '_fragment' => $fragment]);
    }
}
