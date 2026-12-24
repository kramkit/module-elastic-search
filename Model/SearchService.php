<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model;

use KramKit\ElasticSearch\Model\Analytics\Recorder;
use KramKit\ElasticSearch\Model\Engine\Rules;
use KramKit\ElasticSearch\Model\Engine\Spelling;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

class SearchService
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Rules $rules,
        private readonly Catalog $catalog,
        private readonly Content $content,
        private readonly Spelling $spelling,
        private readonly Recorder $recorder,
        private readonly Sections $sections,
        private readonly Emulation $emulation
    ) {
    }

    public function suggestions(string $input, bool $measure = false): array
    {
        return $this->suggestionsForViewer($input, $measure, []);
    }

    public function suggestionsForViewer(string $input, bool $measure, array $viewed): array
    {
        $storeId = (int)$this->stores->getStore()->getId();
        $query = Text::clean($input);
        $empty = [
            'query' => $query, 'total' => 0, 'products' => [], 'categories' => [], 'pages' => [], 'suggestions' => [], 'sections' => [],
            'banner' => '', 'correction' => '', 'redirect' => '', 'results_url' => '', 'token' => ''
        ];
        if (!$this->config->enabled() || !$this->config->get('autocomplete/enabled')
            || ($query !== '' && mb_strlen($query) < $this->config->number('autocomplete/min_chars', 1, 10))) {
            return $empty;
        }
        $plan = $this->rules->forQuery($query, $storeId);
        $result = $query !== '' ? $this->catalog->find($query, $this->config->number('autocomplete/products', 1, 16))
            : ['total' => 0, 'products' => []];
        $result += $this->content->links($plan, !$result['total']);
        $result['sections'] = $this->sections->build($plan, $result['suggestions'], $viewed);
        $result['correction'] = $this->correction($plan, array_column($result['products'], 'name'));
        if ($measure && $query !== '') {
            $result['token'] = $this->recorder->record($query, $result['total'], 'suggest', $storeId, array_column($result['products'], 'id'));
        }
        return $result + $empty;
    }

    public function preview(string $query, int $storeId): array
    {
        if (!$this->config->enabled($storeId)) {
            throw new LocalizedException(__('Enable Search Studio for this store view to test its rules.'));
        }
        $this->emulation->startEnvironmentEmulation($storeId, 'frontend', true);
        try {
            $plan = $this->rules->forQuery($query, $storeId);
            $result = $this->catalog->find($query, 12, true);
            return $result + [
                'query' => $query, 'effective' => $plan['effective'], 'rules' => $plan['rules'],
                'redirect' => $plan['redirect'], 'banner' => $plan['banner'], 'budget' => $plan['budget']['label'] ?? '',
                'correction' => $this->correction($plan, array_column($result['products'], 'name'))
            ];
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    public function compare(string $query, int $storeId, array $draft, int $id): array
    {
        $current = $this->preview($query, $storeId);
        $proposed = $this->rules->simulate($draft, $id, fn(): array => $this->preview($query, $storeId));
        return ['current' => $current, 'proposed' => $proposed];
    }

    public function related(string $query, int $count, array $names): array
    {
        $plan = $this->rules->forQuery($query, (int)$this->stores->getStore()->getId());
        $data = $this->content->links($plan, $count === 0);
        $suggestion = $this->correction($plan, $names);
        $data['sections'] = $this->sections->build($plan, $data['suggestions']);
        $data['correction'] = $suggestion;
        $data['correction_url'] = $suggestion !== '' ? $this->content->resultsUrl($suggestion) : '';
        $data['recovery'] = $count === 0 ? $this->catalog->recovery($plan['excluded']) : [];
        return $data;
    }

    private function correction(array $plan, array $names): string
    {
        if (!$this->config->get('general/fuzzy') || $plan['quoted'] || $plan['synonyms']
            || $plan['effective'] !== Text::key($plan['query'])) {
            return '';
        }
        return $this->spelling->suggest($plan['effective'], $names);
    }
}
