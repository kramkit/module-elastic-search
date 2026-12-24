<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Studio;

use KramKit\ElasticSearch\Model\RuleValidator;
use KramKit\ElasticSearch\Model\Studio\RuleCsv;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class RuleCsvTest extends TestCase
{
    private RuleValidator $validator;
    private RuleCsv $csv;

    protected function setUp(): void
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([2 => true]);
        $this->validator = new RuleValidator($stores);
        $this->csv = new RuleCsv($this->validator);
    }

    public function testRoundTripPreservesScopeScheduleAndInternationalText(): void
    {
        $normalized = $this->validator->validate($this->rule());
        $content = $this->csv->export([$normalized]);

        self::assertStringContainsString('Été', $content);
        self::assertSame([$normalized], $this->csv->import($content));
    }

    public function testExportEscapesFormulaLikeCellsAndPreservesOriginalText(): void
    {
        $rule = $this->validator->validate([
            'name' => '=Summer',
            'phrase' => "'pêche",
            'value' => '＋Réduction',
        ] + $this->rule());

        $content = $this->csv->export([$rule]);

        self::assertStringContainsString("'=Summer", $content);
        self::assertStringContainsString("''pêche", $content);
        self::assertStringContainsString("'＋Réduction", $content);
        self::assertSame([$rule], $this->csv->import($content));
    }

    public function testImportRejectsBrokenQuoting(): void
    {
        $header = $this->csv->export([]);
        $record = 'Été,2,1,-7,exact,pêche,banner,"Missing closing quote,5,,' . "\r\n";

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('CSV record 2 has invalid quoting.');
        $this->csv->import($header . $record);
    }

    public function testImportIdentifiesInvalidRecordBeforeAnyRowsCanBeSaved(): void
    {
        $rows = [$this->rule(), ['store_id' => 3] + $this->rule()];
        $content = $this->csv->export($rows);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('CSV record 3. Select an existing store view.');
        $this->csv->import($content);
    }

    public function testImportEnforcesRowLimit(): void
    {
        $record = implode(',', ['Summer', 2, 1, 0, 'exact', 'tea', 'banner', 'Sale', 1, '', '']) . "\r\n";
        $content = $this->csv->export([]) . str_repeat($record, RuleCsv::MAX_ROWS + 1);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Upload no more than 500 rules at a time.');
        $this->csv->import($content);
    }

    private function rule(): array
    {
        return [
            'name' => 'Été',
            'store_id' => 2,
            'is_active' => 1,
            'priority' => -7,
            'match_type' => 'exact',
            'phrase' => '電気ケトル',
            'action' => 'banner',
            'value' => 'Découvrez les offres, collection "Hiver"',
            'weight' => 5,
            'starts_at' => '2030-07-14 08:00:00',
            'ends_at' => '2030-07-14 20:00:00',
        ];
    }
}
