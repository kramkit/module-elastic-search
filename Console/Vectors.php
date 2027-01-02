<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Console;

use KramKit\ElasticSearch\Model\Engine\Similarity;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Vectors extends Command
{
    private const MAX_BYTES = 33554432;

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resource,
        private readonly Similarity $similarity
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:search:vectors')
            ->setDescription('Validate an offline JSON vector feed and optionally replace the store shortlist.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code or ID')
            ->addArgument('file', InputArgument::REQUIRED, 'Local JSON file containing products and queries')
            ->addOption('threshold', null, InputOption::VALUE_REQUIRED, 'Minimum cosine similarity', '0.75')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum neighbors per phrase', '12')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Replace the selected store view shortlist atomically');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeId = (int)$this->stores->getStore($input->getArgument('store'))->getId();
        $path = realpath($input->getArgument('file'));
        if (!$storeId || !$path || !stream_is_local($path) || !is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException('Select a storefront and a readable JSON file up to 32 MiB.');
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Select a storefront and a readable JSON file up to 32 MiB.');
        }
        $feed = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($feed)) {
            throw new \InvalidArgumentException('The JSON file must contain product and query vectors.');
        }
        $sets = $this->similarity->build($feed, (float)$input->getOption('threshold'), (int)$input->getOption('limit'));
        $output->writeln(sprintf('%d phrases, %d with matches.', count($sets), count(array_filter($sets))));
        if (!$input->getOption('apply')) {
            $output->writeln('Validation only. Use --apply to publish this feed.');
            return Command::SUCCESS;
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_search_neighbors');
        $db->beginTransaction();
        try {
            $db->delete($table, ['store_id = ?' => $storeId]);
            foreach (array_chunk($sets, 100, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $phrase => $items) {
                    $rows[] = ['store_id' => $storeId, 'phrase' => (string)$phrase,
                        'candidates' => json_encode($items, JSON_THROW_ON_ERROR)];
                }
                $db->insertMultiple($table, $rows);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        $output->writeln('Store similarity matches published. Check the store configuration to enable them.');
        return Command::SUCCESS;
    }
}
