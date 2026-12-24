<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Adminhtml\Report;

use KramKit\ElasticSearch\Block\Adminhtml\Report;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\View\LayoutFactory;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ElasticSearch::reports';

    public function __construct(Action\Context $context, private RawFactory $files, private LayoutFactory $layouts)
    {
        parent::__construct($context);
    }

    public function execute(): Raw
    {
        $report = $this->layouts->create()->createBlock(Report::class);
        $stream = fopen('php://temp', 'w+b');
        try {
            $columns = ['Day (UTC)', 'Search phrase', 'Source', 'Searches', 'Zero results', 'Clicks', 'Autocomplete CTR (%)'];
            fputcsv($stream, $columns, ',', '"', '');
            foreach ($report->rows(true) as $row) {
                $phrase = (string)$row['phrase'];
                if (preg_match('/^[\s\p{C}]*[=+\-@＝＋－＠]/u', $phrase)) {
                    $phrase = "'" . $phrase;
                }
                $ctr = $row['source'] === 'suggest' && $row['searches']
                    ? round(100 * $row['clicks'] / $row['searches'], 2) : '';
                $line = [$row['day'], $phrase, $row['source'], $row['searches'], $row['misses'], $row['clicks'], $ctr];
                fputcsv($stream, $line, ',', '"', '');
            }
            rewind($stream);
            return $this->files->create()->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="search-analytics.csv"', true)
                ->setHeader('Cache-Control', 'no-store', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)
                ->setContents(stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }
}
