<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Console;

use Magento\CatalogSearch\Model\Indexer\Fulltext;
use Magento\Elasticsearch\Model\Adapter\Index\Builder;
use Magento\Elasticsearch\SearchAdapter\ConnectionManager;
use Magento\Elasticsearch\SearchAdapter\SearchIndexNameResolver;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Health extends Command
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly IndexerRegistry $indexers,
        private readonly ConnectionManager\Proxy $connections,
        private readonly SearchIndexNameResolver $names,
        private readonly Builder\Proxy $builder
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:search:health')
            ->setDescription('Check the full-text indexer, store aliases, mapped fields and searchable product counts.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code or ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $view = $input->getOption('store');
        $stores = $view === null ? $this->stores->getStores() : [$this->stores->getStore($view)];
        if ($view !== null && !(int)$stores[0]->getId()) {
            throw new \InvalidArgumentException('Choose a storefront store view.');
        }
        $index = $this->indexers->get(Fulltext::INDEXER_ID);
        $healthy = $index->isValid();
        $output->writeln('Catalog search indexer ' . $index->getState()->getStatus());
        try {
            $client = $this->connections->getConnection();
            if (!$client->testConnection()) {
                throw new \RuntimeException();
            }
        } catch (\Throwable) {
            $output->writeln('<error>Check the Magento search service connection and authentication.</error>');
            return Command::FAILURE;
        }
        foreach ($stores as $store) {
            $id = (int)$store->getId();
            if (!$id || (!$store->isActive() && $view === null)) {
                continue;
            }
            $alias = $this->names->getIndexName($id, Fulltext::INDEXER_ID);
            $output->writeln($store->getCode() . ' — ' . $alias, OutputInterface::OUTPUT_RAW);
            try {
                $this->builder->setStoreId($id);
                $analysis = $this->builder->build()['analysis']['analyzer'] ?? [];
                if (!isset($analysis['kk_search_text'])) {
                    $output->writeln('<error>Missing analyzer registration. Refresh compiled configuration and interception caches.</error>');
                    $healthy = false;
                    continue;
                }
                $mappings = $client->getMapping(['index' => $alias]);
                $fields = reset($mappings)['mappings']['properties'] ?? [];
                if (count($mappings) !== 1 || ($fields['kk_search_normalized']['analyzer'] ?? '') !== 'kk_search_text'
                    || ($fields['kk_search_product_id']['type'] ?? '') !== 'long'
                    || ($fields['kk_search_sku']['type'] ?? '') !== 'keyword'
                    || ($fields['kk_search_dictionary']['type'] ?? '') !== 'keyword') {
                    $output->writeln('<error>Check the store alias and rebuild catalogsearch_fulltext with the current field mappings.</error>');
                    $healthy = false;
                    continue;
                }
                $response = $client->query(['index' => $alias, 'body' => [
                    'size' => 0, 'track_total_hits' => true, 'query' => ['match_all' => new \stdClass()],
                ]]);
                $count = $response['hits']['total']['value'] ?? null;
                if (!is_int($count) || !empty($response['_shards']['failed']) || !empty($response['timed_out'])) {
                    throw new \RuntimeException();
                }
                $output->writeln(sprintf('  Analyzer and mappings OK. Indexed products %d.', $count));
            } catch (\Throwable) {
                $output->writeln('<error>Cannot read the store index. Check alias access, search logs and available disk space.</error>');
                $healthy = false;
            }
        }
        return $healthy ? Command::SUCCESS : Command::FAILURE;
    }
}
