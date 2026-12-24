<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Console;

use KramKit\ElasticSearch\Model\SearchService;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command
{
    public function __construct(
        private readonly State $state,
        private readonly StoreManagerInterface $stores,
        private readonly SearchService\Proxy $search
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:search:check')
            ->setDescription('Show matching rules and ranked SKUs. Optionally enforce a relevance check.')
            ->addArgument('query', InputArgument::REQUIRED, 'Search phrase')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code or ID')
            ->addOption('expect', null, InputOption::VALUE_REQUIRED, 'SKU expected among the first results')
            ->addOption('top', null, InputOption::VALUE_REQUIRED, 'Acceptable position from 1 to 12', '3')
            ->addOption('min', null, InputOption::VALUE_REQUIRED, 'Required result count', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $view = $input->getOption('store');
        $store = $view === null ? $this->stores->getDefaultStoreView() : $this->stores->getStore($view);
        $query = trim((string)$input->getArgument('query'));
        $top = (int)$input->getOption('top');
        $min = (int)$input->getOption('min');
        if (!$store || !$store->getId() || $query === '' || mb_strlen($query) > 255 || $top < 1 || $top > 12 || $min < 0) {
            throw new \InvalidArgumentException('Verify the store view, phrase and result limits.');
        }
        $this->state->setAreaCode(Area::AREA_FRONTEND);
        $result = $this->search->preview($query, (int)$store->getId());
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        $expected = $input->getOption('expect');
        $ranked = array_slice(array_column($result['products'], 'sku'), 0, $top);
        if ($result['total'] < $min || ($expected !== null && !in_array($expected, $ranked, true))) {
            $output->writeln('<error>The expected relevance threshold was not met.</error>');
            return Command::FAILURE;
        }
        return Command::SUCCESS;
    }
}
