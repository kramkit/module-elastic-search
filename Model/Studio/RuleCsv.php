<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Studio;

use KramKit\ElasticSearch\Model\RuleValidator;
use Magento\Framework\Exception\LocalizedException;

class RuleCsv
{
    public const MAX_ROWS = 500;
    public const MAX_BYTES = 524288;

    public function __construct(private readonly RuleValidator $validator)
    {
    }

    public function import(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new LocalizedException(__('Use a CSV file no larger than 512 KB.'));
        }
        if (!mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw new LocalizedException(__('Save the CSV as UTF-8 before uploading.'));
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $content);
            rewind($stream);
            $header = $this->readRecord($stream, $content, 1);
            if (
                !is_array($header)
                || count($header) !== count(RuleCatalog::FIELDS)
                || array_diff(RuleCatalog::FIELDS, $header)
            ) {
                throw new LocalizedException(__('Use the exact column names from the Search Studio CSV export.'));
            }

            $rows = [];
            $record = 1;
            while (($fields = $this->readRecord($stream, $content, ++$record)) !== false) {
                if ($fields === [null]) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw new LocalizedException(__('Upload no more than %1 rules at a time.', self::MAX_ROWS));
                }
                if (count($fields) !== count($header)) {
                    throw new LocalizedException(__('CSV record %1 has the wrong number of columns.', $record));
                }

                $data = array_combine($header, array_map($this->decode(...), $fields));
                try {
                    $rows[] = $this->validator->validate($data);
                } catch (LocalizedException $exception) {
                    throw new LocalizedException(
                        __('CSV record %1. %2', $record, $exception->getMessage()),
                        $exception
                    );
                }
            }

            if ($rows === []) {
                throw new LocalizedException(__('Include at least one rule in the CSV file.'));
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    public function export(array $rows): string
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new LocalizedException(__('Filter the list to export no more than %1 rules.', self::MAX_ROWS));
        }

        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, RuleCatalog::FIELDS, ',', '"', '', "\r\n");
            foreach ($rows as $row) {
                fputcsv(
                    $stream,
                    array_map(fn (string $field): string => $this->encode((string) $row[$field]), RuleCatalog::FIELDS),
                    ',',
                    '"',
                    '',
                    "\r\n"
                );
                if (ftell($stream) > self::MAX_BYTES) {
                    throw new LocalizedException(__('Narrow the filters to export a CSV under 512 KB.'));
                }
            }

            rewind($stream);
            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private function readRecord($stream, string $content, int $record): array|false
    {
        $start = ftell($stream);
        $fields = fgetcsv($stream, 0, ',', '"', '');
        if ($fields !== false) {
            $raw = substr($content, $start, ftell($stream) - $start);
            $field = '(?:"(?:[^"]++|"")*+"|[^,"\r\n]*+)';
            if (!preg_match('/\A' . $field . '(?:,' . $field . ')*+\r?\n?\z/', $raw)) {
                throw new LocalizedException(__('CSV record %1 has invalid quoting.', $record));
            }
        }

        return $fields;
    }

    private function encode(string $value): string
    {
        return str_starts_with($value, "'") || $this->isSpreadsheetFormula($value) ? "'" . $value : $value;
    }

    private function decode(string $value): string
    {
        if (str_starts_with($value, "'")) {
            $unquoted = substr($value, 1);
            if (str_starts_with($unquoted, "'") || $this->isSpreadsheetFormula($unquoted)) {
                return $unquoted;
            }
        }

        return $value;
    }

    private function isSpreadsheetFormula(string $value): bool
    {
        return (bool) preg_match('/^(?:[\t\r\n]|[\p{Z}\s\x{FEFF}]*[=+@\-＝＋＠－])/u', $value);
    }
}
