<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || ini_get('allow_url_fopen')) {
    exit(1);
}
require __DIR__.'/../backend/vendor/autoload.php';
require __DIR__.'/R27ExportCheck.php';

use App\Actions\Payments\FinancialReportExport;

$merchant = str_repeat('M', 26);
$valid = [
    ['Merchant', $merchant],
    ['Filtered confirmed payment total TZS', 12500],
    ['settled_simulated_tzs', 12500],
    ['completed_fictional_payout_tzs', 2500],
    ['simulated_available_tzs', 10000],
    ['operational_available_tzs', 0],
];
$file = tempnam(sys_get_temp_dir(), 'xlipa-export-');
$checks = 0;
try {
    foreach (['csv', 'xlsx', 'pdf'] as $format) {
        foreach (['valid', 'wrong tenant', 'missing', 'duplicate', 'one TZS'] as $case) {
            $rows = $valid;
            match ($case) {
                'wrong tenant' => $rows[0][1] = str_repeat('B', 26),
                'missing' => array_pop($rows),
                'duplicate' => $rows[] = $rows[2],
                'one TZS' => $rows[3][1]++,
                default => null,
            };
            $bytes = match ($format) {
                'pdf' => FinancialReportExport::pdf('Merchant financial report', array_map(fn ($row) => implode(' | ', $row), $rows)),
                'csv' => FinancialReportExport::csv($rows),
                'xlsx' => FinancialReportExport::xlsx($rows),
            };
            file_put_contents($file, $bytes);
            clearstatcache(true, $file);
            try {
                R27ExportCheck::check($format, $file, $merchant);
                $accepted = true;
            } catch (RuntimeException) {
                $accepted = false;
            }
            if ($accepted !== ($case === 'valid')) {
                throw new LogicException("Unexpected $format result for $case");
            }
            $checks++;
        }
    }
    echo "PASS $checks isolated export checks".PHP_EOL;
} finally {
    unlink($file);
}
