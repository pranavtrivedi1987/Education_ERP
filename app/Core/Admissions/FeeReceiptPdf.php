<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Admissions;

/**
 * Small dependency-free PDF renderer for official fee receipts.
 *
 * Uses the built-in PDF Helvetica font with Windows-1252 transliteration so
 * the output remains portable without a Composer PDF dependency.
 */
final class FeeReceiptPdf
{
    /** @param array<string, string|null> $receipt */
    public static function render(array $receipt): string
    {
        $lines = [
            (string) ($receipt['institution_name'] ?? 'Institution'),
            'FEE PAYMENT RECEIPT',
            '',
            'Receipt number: ' . (string) ($receipt['receipt_number'] ?? ''),
            'Issued: ' . (string) ($receipt['issued_at'] ?? ''),
            'Student: ' . trim((string) ($receipt['first_name'] ?? '') . ' ' . (string) ($receipt['middle_name'] ?? '') . ' ' . (string) ($receipt['last_name'] ?? '')),
            'Application: ' . (string) (($receipt['application_number'] ?? '') ?: '—'),
            'Enrollment: ' . (string) (($receipt['enrollment_number'] ?? '') ?: '—'),
            'Fee demand: ' . (string) ($receipt['demand_number'] ?? ''),
            '',
            'Payment number: ' . (string) ($receipt['payment_number'] ?? ''),
            'Payment method: ' . (string) ($receipt['method_name'] ?? ''),
            'Payer: ' . (string) (($receipt['payer_name'] ?? '') ?: '—'),
            'Payer phone: ' . (string) (($receipt['payer_phone'] ?? '') ?: '—'),
            'Transaction reference: ' . (string) (($receipt['external_transaction_reference'] ?? '') ?: '—'),
            '',
            'AMOUNT RECEIVED: ' . (string) ($receipt['currency_code'] ?? '') . ' ' . (string) ($receipt['amount'] ?? '0.00'),
            '',
            'Payment recorded as received by the institution.',
            'This is a computer-generated receipt.',
        ];

        $wrapped = [];
        foreach ($lines as $line) {
            $line = self::pdfText($line);
            foreach (explode("\n", wordwrap($line, 82, "\n", true)) as $part) {
                $wrapped[] = $part;
            }
        }

        $commands = ["BT", "/F1 11 Tf", "48 794 Td"];
        foreach ($wrapped as $index => $line) {
            if ($index === 0) {
                $commands[] = "/F1 18 Tf";
            } elseif ($index === 1) {
                $commands[] = "/F1 14 Tf";
            } elseif (str_starts_with($line, 'AMOUNT RECEIVED:')) {
                $commands[] = "/F1 13 Tf";
            } else {
                $commands[] = "/F1 11 Tf";
            }
            if ($index > 0) {
                $commands[] = "0 -26 Td";
            }
            $commands[] = '(' . self::escape($line) . ') Tj';
        }
        $commands[] = 'ET';
        $stream = implode("\n", $commands);

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";
        return $pdf;
    }

    private static function pdfText(string $value): string
    {
        $value = str_replace(["\r", "\n", "\t"], ' ', $value);
        if (function_exists('iconv')) {
            $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
            if ($converted !== false) {
                return $converted;
            }
        }
        return preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '';
    }

    private static function escape(string $value): string
    {
        return str_replace(["\\", '(', ')'], ["\\\\", '\\(', '\\)'], $value);
    }
}
