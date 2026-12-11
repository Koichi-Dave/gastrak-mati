<?php
/**
 * Creational Pattern — Printable HTML Report Exporter (Concrete Product)
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Creational;

final class HtmlPrintReportExporter implements ReportExporterInterface
{
    /**
     * Render a self-contained, print-ready HTML5 regulatory report.
     *
     * @param string                              $title
     * @param array<int, string>                  $headers
     * @param array<int, array<int, scalar|null>> $rows
     */
    public function export(string $title, array $headers, array $rows): void
    {
        if (!function_exists('e')) {
            require_once dirname(__DIR__, 3) . '/includes/functions.php';
        }

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }

        $safeTitle = e($title !== '' ? $title : 'GasTrak Mati Regulatory Report');
        $generatedAt = e(date('F j, Y g:i A'));
        $rowCount = count($rows);

        echo "<!DOCTYPE html>\n";
        echo "<html lang=\"en\">\n<head>\n";
        echo "  <meta charset=\"UTF-8\">\n";
        echo "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n";
        echo "  <title>{$safeTitle} — GasTrak Mati</title>\n";
        echo "  <link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">\n";
        echo "  <link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>\n";
        echo "  <link rel=\"stylesheet\" href=\"https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap\">\n";
        echo "  <style>\n";
        echo "    :root { --navy: #1B365D; --border: #CBD5E1; --muted: #475569; --bg-alt: #F8FAFC; }\n";
        echo "    * { box-sizing: border-box; }\n";
        echo "    body { font-family: 'Manrope', 'Segoe UI', Arial, sans-serif; color: #0F172A; margin: 24px; line-height: 1.45; }\n";
        echo "    .report-header { border-bottom: 3px solid var(--navy); padding-bottom: 12px; margin-bottom: 18px; display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; }\n";
        echo "    .report-kicker { font-size: 12px; text-transform: uppercase; letter-spacing: 0.06em; color: var(--navy); font-weight: 700; }\n";
        echo "    h1 { margin: 4px 0 0; font-size: 20px; color: var(--navy); }\n";
        echo "    .report-meta { font-size: 12px; color: var(--muted); text-align: right; }\n";
        echo "    .print-actions { margin-bottom: 16px; }\n";
        echo "    .btn-print { background: var(--navy); color: #fff; border: none; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-size: 13px; font-weight: 600; }\n";
        echo "    table { width: 100%; border-collapse: collapse; font-size: 13px; }\n";
        echo "    th { background: var(--navy); color: #fff; text-align: left; padding: 9px 10px; border: 1px solid var(--navy); }\n";
        echo "    td { padding: 8px 10px; border: 1px solid var(--border); vertical-align: top; }\n";
        echo "    tbody tr:nth-child(even) { background: var(--bg-alt); }\n";
        echo "    .empty-row { text-align: center; color: var(--muted); padding: 20px; }\n";
        echo "    @media print { .no-print { display: none !important; } body { margin: 0; } }\n";
        echo "  </style>\n";
        echo "</head>\n<body>\n";
        echo "  <div class=\"print-actions no-print\">\n";
        echo "    <button type=\"button\" class=\"btn-print\" onclick=\"window.print()\">Print / Save as PDF</button>\n";
        echo "  </div>\n";
        echo "  <header class=\"report-header\">\n";
        echo "    <div>\n";
        echo "      <div class=\"report-kicker\">City Government of Mati — Business Permits &amp; Licensing Office (BPLO)</div>\n";
        echo "      <h1>{$safeTitle}</h1>\n";
        echo "    </div>\n";
        echo "    <div class=\"report-meta\">\n";
        echo "      <div>Generated: {$generatedAt}</div>\n";
        echo "      <div>Total Records: {$rowCount}</div>\n";
        echo "    </div>\n";
        echo "  </header>\n";
        echo "  <table>\n";

        if ($headers !== []) {
            echo "    <thead>\n      <tr>\n";
            foreach ($headers as $header) {
                echo '        <th>' . e($header) . "</th>\n";
            }
            echo "      </tr>\n    </thead>\n";
        }

        echo "    <tbody>\n";
        if ($rows === []) {
            $colspan = max(1, count($headers));
            echo "      <tr><td colspan=\"{$colspan}\" class=\"empty-row\">No records matched the selected report criteria.</td></tr>\n";
        } else {
            foreach ($rows as $row) {
                echo "      <tr>\n";
                foreach ($row as $cell) {
                    $display = is_bool($cell) ? ($cell ? 'Yes' : 'No') : (string) ($cell ?? '');
                    echo '        <td>' . e($display) . "</td>\n";
                }
                echo "      </tr>\n";
            }
        }
        echo "    </tbody>\n";
        echo "  </table>\n";
        echo "</body>\n</html>";
    }
}
