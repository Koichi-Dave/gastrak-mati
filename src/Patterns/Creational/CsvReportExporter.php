<?php
/**
 * Creational Pattern — CSV Report Exporter (Concrete Product)
 * Neutralizes spreadsheet formula injection via csvSafe() on every cell.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Creational;

final class CsvReportExporter implements ReportExporterInterface
{
    /**
     * Stream a formula-safe UTF-8 CSV download to the client.
     *
     * @param string                              $title
     * @param array<int, string>                  $headers
     * @param array<int, array<int, scalar|null>> $rows
     */
    public function export(string $title, array $headers, array $rows): void
    {
        if (!function_exists('csvSafe')) {
            require_once dirname(__DIR__, 3) . '/includes/functions.php';
        }

        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $title), '-'));
        $filename = ($slug !== '' ? $slug : 'gastrak-report') . '-' . date('Ymd-His') . '.csv';

        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new \RuntimeException('Unable to open output stream for CSV export.');
        }

        // UTF-8 BOM ensures Excel properly renders Philippine Peso (₱) symbols
        fwrite($output, "\xEF\xBB\xBF");

        if (trim($title) !== '') {
            fputcsv($output, [csvSafe($title)]);
            fputcsv($output, [csvSafe('Generated: ' . date('Y-m-d H:i:s'))]);
            fputcsv($output, []);
        }

        if ($headers !== []) {
            fputcsv($output, array_map(static fn($cell): string => csvSafe($cell), $headers));
        }

        foreach ($rows as $row) {
            $safeRow = array_map(
                static fn($cell): string => csvSafe(is_bool($cell) ? ($cell ? 'Yes' : 'No') : $cell),
                array_values($row)
            );
            fputcsv($output, $safeRow);
        }

        fclose($output);
    }
}
