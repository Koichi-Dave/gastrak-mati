<?php
/**
 * Creational Pattern — Report Exporter Contract
 */

declare(strict_types=1);

namespace GasTrak\Patterns\Creational;

interface ReportExporterInterface
{
    /**
     * Export tabular report data to the concrete output format.
     *
     * @param string              $title   Human-readable report title
     * @param array<int, string>  $headers Column header labels
     * @param array<int, array<int, scalar|null>> $rows Data rows matching header columns
     */
    public function export(string $title, array $headers, array $rows): void;
}
