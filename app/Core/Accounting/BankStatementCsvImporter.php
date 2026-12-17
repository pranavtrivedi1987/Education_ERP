<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use InvalidArgumentException;

final class BankStatementCsvImporter
{
    public const MAX_BYTES = 2_097_152;
    public const MAX_ROWS = 5_000;

    /** @return list<array{row:int,date:string,description:string,reference:?string,amount:string}> */
    public static function parse(string $csv): array
    {
        if ($csv === '' || strlen($csv) > self::MAX_BYTES) {
            throw new InvalidArgumentException('CSV files must be non-empty and no larger than 2 MB.');
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            throw new InvalidArgumentException('The CSV file must use UTF-8 encoding.');
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new InvalidArgumentException('The CSV file could not be processed.');
        }
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $headers = fgetcsv($stream, 0, ',', '"', '');
            if (!is_array($headers) || $headers === []) {
                throw new InvalidArgumentException('The CSV header row is missing.');
            }
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]) ?? (string) $headers[0];
            $headers = array_map(static fn ($value): string => strtolower(trim((string) $value)), $headers);
            if (count($headers) !== count(array_unique($headers))) {
                throw new InvalidArgumentException('The CSV contains duplicate column headers.');
            }
            foreach (['transaction_date', 'description', 'signed_amount'] as $required) {
                if (!in_array($required, $headers, true)) {
                    throw new InvalidArgumentException('CSV must include transaction_date, description, and signed_amount headers.');
                }
            }
            $dateIndex = array_search('transaction_date', $headers, true);
            $descriptionIndex = array_search('description', $headers, true);
            $amountIndex = array_search('signed_amount', $headers, true);
            $referenceIndex = array_search('bank_reference', $headers, true);
            $lines = [];
            $rowNumber = 1;
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $rowNumber++;
                if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
                    continue;
                }
                if (count($row) !== count($headers)) {
                    throw new InvalidArgumentException('CSV row '.$rowNumber.': the number of values does not match the header.');
                }
                if (count($lines) >= self::MAX_ROWS) {
                    throw new InvalidArgumentException('A maximum of 5,000 statement rows can be imported at once.');
                }
                try {
                    $line = BankReconciliationPolicy::validateStatementLine(
                        (string) $row[$dateIndex],
                        (string) $row[$descriptionIndex],
                        (string) $row[$amountIndex],
                        $referenceIndex === false ? '' : (string) $row[$referenceIndex]
                    );
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidArgumentException('CSV row '.$rowNumber.': '.$exception->getMessage(), 0, $exception);
                }
                $line['row'] = $rowNumber;
                $lines[] = $line;
            }
            if ($lines === []) {
                throw new InvalidArgumentException('The CSV contains no statement transactions.');
            }
            return $lines;
        } finally {
            fclose($stream);
        }
    }
}
