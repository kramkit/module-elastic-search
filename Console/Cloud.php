<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Console;

use KramKit\ElasticSearch\Model\Analytics\Vocabulary;
use KramKit\ElasticSearch\Model\Cloud\Client;
use KramKit\ElasticSearch\Model\Cloud\Matcher;
use KramKit\ElasticSearch\Model\Cloud\Publisher;
use KramKit\ElasticSearch\Model\Engine\Text;
use Magento\Framework\App\CacheInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Cloud extends Command
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Publisher $publisher,
        private readonly Matcher $matcher,
        private readonly Client $client,
        private readonly Vocabulary $drafts,
        private readonly CacheInterface $cache
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:search:cloud')
            ->setDescription('Estimate or publish AI vectors, warm approved phrases or generate disabled synonym drafts.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code or ID')
            ->addOption('warm', null, InputOption::VALUE_REQUIRED, 'Comma-separated catalog phrases, up to 100')
            ->addOption('synonyms', null, InputOption::VALUE_REQUIRED, 'Comma-separated catalog phrases, up to 20')
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Ignore the current snapshot and regenerate all product vectors')
            ->addOption('clear-cache', null, InputOption::VALUE_NONE, 'Clear AI query caches across store views')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Permit provider requests and publish the selected changes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $this->stores->getStore($input->getArgument('store'));
        $id = (int)$store->getId();
        $apply = (bool)$input->getOption('apply');
        $synonyms = $input->getOption('synonyms');
        $warm = $input->getOption('warm');
        $clear = $input->getOption('clear-cache');
        $rebuild = (bool)$input->getOption('rebuild');
        if (!$id || (int)($synonyms !== null) + (int)($warm !== null) + (int)$clear + (int)$rebuild > 1) {
            throw new \InvalidArgumentException('Choose a store view and a single action.');
        }
        if (!$apply) {
            $output->writeln('Dry run. No AI requests or changes will be made.');
        }
        if ($clear) {
            if ($apply) {
                $this->cache->clean(['KK_SEARCH_AI']);
                $output->writeln('Cleared AI query caches for all stores.');
            }
            return Command::SUCCESS;
        }
        $output->writeln('Catalog model ' . $this->client->fingerprint($id), OutputInterface::OUTPUT_RAW);
        if ($synonyms === null && $warm === null) {
            $result = $this->publisher->publish($id, $apply, $rebuild);
            $output->writeln(sprintf('Changed products %d, reusable vectors %d, removed products %d.',
                $result['new'], $result['reused'], $result['removed']));
            return Command::SUCCESS;
        }
        $terms = Text::items($warm ?? $synonyms);
        if (!$terms || count($terms) > ($warm === null ? 20 : 100)
            || count(array_filter($terms, [Matcher::class, 'eligible'])) !== count($terms)) {
            throw new \InvalidArgumentException('Enter a bounded list of public catalog phrases, each 2 to 128 characters.');
        }
        $output->writeln(count($terms) . ' selected phrases.');
        if (!$apply) {
            return Command::SUCCESS;
        }
        $proposals = [];
        foreach ($terms as $phrase) {
            if ($warm !== null) {
                $output->writeln($phrase . ' — ' . count($this->matcher->search($phrase, $id, true)) . ' candidates.', OutputInterface::OUTPUT_RAW);
                continue;
            }
            $items = $this->client->synonyms($id, $phrase, (string)$store->getConfig('general/locale/code'));
            if ($items) {
                $proposals[] = ['phrase' => $phrase, 'value' => implode(',', $items), 'generated' => true];
                $output->writeln($phrase . ' → ' . implode(', ', $items), OutputInterface::OUTPUT_RAW);
            }
        }
        if ($synonyms !== null) {
            $output->writeln('Disabled drafts created ' . $this->drafts->apply($id, $proposals) . '. Review them in Search Studio.');
        }
        return Command::SUCCESS;
    }
}
