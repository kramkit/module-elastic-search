<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Console;

use KramKit\ElasticSearch\Model\Engine\LocalVectors;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Learn extends Command
{
    public function __construct(private StoreManagerInterface $stores, private LocalVectors $vectors)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:search:learn')
            ->setDescription('Build an offline search model from the local catalog.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code or ID')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Publish the local snapshot');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $this->stores->getStore($input->getArgument('store'));
        $id = (int)$store->getId();
        if (!$id) {
            throw new \InvalidArgumentException('Select a store view.');
        }
        $build = $this->vectors->build($id);
        $count = count($build['model']['docs']);
        $output->writeln(sprintf('Store %d: %d indexed products; %d enabled exact synonym rules.', $id, $count, $build['rules']));
        if ($build['truncated']) {
            $output->writeln('The catalog exceeds 5,000 products; only the first 5,000 by product ID are included.');
        }
        if (!$count) {
            $output->writeln('<error>No eligible products were indexed; the existing model was not changed.</error>');
            return Command::FAILURE;
        }
        if ($input->getOption('apply')) {
            $this->vectors->publish($id, $build['model']);
            $output->writeln('Snapshot published. Rebuild after catalog or rule changes.');
        } else {
            $output->writeln('Dry run. Add --apply to publish.');
        }
        return Command::SUCCESS;
    }
}
