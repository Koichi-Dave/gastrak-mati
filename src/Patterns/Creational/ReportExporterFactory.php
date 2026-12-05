<?php
/**
 * Creational Pattern — Factory Method (ReportExporterFactory)
 * Instantiates concrete ReportExporterInterface implementations based on requested format.
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Creational;

use InvalidArgumentException;

final class ReportExporterFactory
{
    /**
     * Create a report exporter for the requested output format ('csv', 'html', 'print').
     */
    public static function create(string $format): ReportExporterInterface
    {
        return match (strtolower(trim($format))) {
            'csv' => new CsvReportExporter(),
            'html', 'print', 'pdf' => new HtmlPrintReportExporter(),
            default => throw new InvalidArgumentException(
                sprintf('Unsupported report export format "%s". Expected "csv" or "html".', $format)
            ),
        };
    }
}
