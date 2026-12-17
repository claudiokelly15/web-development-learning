<?php

declare(strict_types=1);

/** Checks the bounded XLipa fixture writer formats, never general uploads. */
final class R27ExportCheck
{
    private const TOTALS = [
        'Filtered confirmed payment total TZS' => '12500',
        'settled_simulated_tzs' => '12500',
        'completed_fictional_payout_tzs' => '2500',
        'simulated_available_tzs' => '10000',
        'operational_available_tzs' => '0',
    ];

    private static function ensure(bool $ok): void
    {
        if (! $ok) {
            throw new RuntimeException('Fictional export reconciliation failed.');
        }
    }

    public static function check(string $format, string $file, string $merchant): void
    {
        self::ensure(preg_match('/^[A-Za-z0-9]{26}$/D', $merchant) === 1);
        self::ensure(is_file($file) && ! is_link($file) && filesize($file) > 0 && filesize($file) <= 16777216);
        $expected = ['Merchant' => $merchant, ...self::TOTALS];
        $found = [];
        $rows = match ($format) {
            'csv' => self::csv($file),
            'xlsx' => self::xlsx($file),
            'pdf' => self::pdf($file),
            default => throw new InvalidArgumentException,
        };
        foreach ($rows as $row) {
            $key = $row[0] ?? '';
            if (isset($expected[$key])) {
                self::ensure(! isset($found[$key]) && $row === [$key, $expected[$key]]);
                $found[$key] = true;
            }
        }
        self::ensure(count($found) === count($expected));
    }

    private static function csv(string $file): Generator
    {
        $handle = fopen($file, 'rb');
        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                foreach ($row as $cell) {
                    self::ensure(preg_match('/^[\s\x00-\x20\x{FEFF}\x{200B}]*[=+@-]/u', $cell ?? '') === 0);
                }
                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }

    private static function xlsx(string $file): Generator
    {
        $zip = new ZipArchive;
        self::ensure($zip->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true);
        try {
            $names = ['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml'];
            self::ensure($zip->numFiles === count($names));
            foreach ($names as $i => $name) {
                $entry = $zip->statIndex($i);
                self::ensure($entry['name'] === $name && $entry['comp_method'] === 0 && $entry['size'] <= 16777216);
                $xml = $zip->getFromIndex($i);
                self::ensure(is_string($xml) && ! preg_match('/<!|TargetMode|externalLink|macroEnabled/i', $xml));
                $document = new DOMDocument;
                self::ensure($document->loadXML($xml, LIBXML_NONET));
            }
            self::ensure($document->getElementsByTagNameNS('*', 'f')->length === 0);
            foreach ($document->getElementsByTagNameNS('*', 'row') as $row) {
                $cells = [];
                foreach ($row->getElementsByTagNameNS('*', 'c') as $cell) {
                    if (count($cells) === 1 && isset(self::TOTALS[$cells[0]])) {
                        self::ensure($cell->getAttribute('t') === '' && $cell->firstElementChild?->localName === 'v');
                    }
                    $cells[] = $cell->textContent;
                }
                yield $cells;
            }
        } finally {
            $zip->close();
        }
    }

    private static function pdf(string $file): Generator
    {
        $bytes = file_get_contents($file);
        self::ensure(str_starts_with($bytes, '%PDF-1.4') && str_ends_with(rtrim($bytes), '%%EOF'));
        foreach (explode("\n", $bytes) as $line) {
            if (preg_match('/^\((.*)\) Tj T\*$/D', rtrim($line), $match)) {
                yield explode(' | ', $match[1]);
            }
        }
    }
}
