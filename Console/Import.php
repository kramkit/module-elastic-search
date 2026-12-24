<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Console;

use KramKit\ElasticSearch\Model\Integration\Feeds;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Import extends Command
{
    public function __construct(private readonly StoreManagerInterface $stores, private readonly Feeds $feeds)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:search:import')
            ->setDescription('Validate or replace the store view search feed from a local JSON or CSV file.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code or ID')
            ->addArgument('file', InputArgument::REQUIRED, 'Local JSON or CSV file')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Replace the selected store view snapshot');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeId = (int)$this->stores->getStore($input->getArgument('store'))->getId();
        $apply = (bool)$input->getOption('apply');
        $count = $this->feeds->import($storeId, (string)$input->getArgument('file'), $apply);
        $output->writeln(sprintf(
            'Public links %d. Review summaries %d. %s',
            $count['links'],
            $count['reviews'],
            $apply ? 'Replaced the store view feed.' : 'Dry run. Use --apply to replace the store view feed.'
        ));
        return Command::SUCCESS;
    }
}
