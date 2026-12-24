<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Console;

use KramKit\ElasticSearch\Model\Analytics\Vocabulary as VocabularyService;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Vocabulary extends Command
{
    public function __construct(private StoreManagerInterface $stores, private VocabularyService $vocabulary)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:search:vocabulary')
            ->setDescription('Propose spelling synonyms for review from opted-in aggregate search reports.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code or ID')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Lookback in days (1–365)', '30')
            ->addOption('min', null, InputOption::VALUE_REQUIRED, 'Minimum sample size (5 or greater)', '5')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Create disabled drafts for review');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = filter_var($input->getOption('days'), FILTER_VALIDATE_INT);
        $minimum = filter_var($input->getOption('min'), FILTER_VALIDATE_INT);
        if ($days === false || $days < 1 || $days > 365 || $minimum === false || $minimum < 5) {
            throw new \InvalidArgumentException('Use 1–365 days and a minimum sample of at least 5.');
        }
        $store = $this->stores->getStore($input->getArgument('store'));
        if (!(int)$store->getId()) {
            throw new \InvalidArgumentException('Select a store view.');
        }
        $proposals = $this->vocabulary->proposals((int)$store->getId(), $days, $minimum);
        foreach ($proposals as $proposal) {
            $output->writeln(sprintf(
                '%s → %s (zero-result searches: %d; edit distance: %d)',
                $proposal['phrase'],
                $proposal['value'],
                $proposal['misses'],
                $proposal['distance']
            ), OutputInterface::OUTPUT_RAW);
        }
        if ($input->getOption('apply')) {
            $count = $this->vocabulary->apply((int)$store->getId(), $proposals);
            $output->writeln(sprintf('Created %d disabled drafts. Review and preview them in Search Studio before enabling.', $count));
        } else {
            $output->writeln(sprintf('%d proposals. Dry run; use --apply to create disabled drafts.', count($proposals)));
        }
        return Command::SUCCESS;
    }
}
