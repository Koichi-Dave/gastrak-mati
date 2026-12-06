<?php
/**
 * Structural Pattern — Facade (BploGovernanceFacade)
 *
 * Provides a unified interface behind which BPLO cross-portal governance
 * concerns live: active-station queries, discrepancy report status-history
 * lookups, and CSV/PDF snapshot export (delegated to the ReportExporter
 * creational factory). Controllers depend on this facade instead of scattering
 * raw SQL and export logic across pages.
 *
 * @pattern Structural — Facade
 */

declare(strict_types=1);

namespace Bplo\Structural;

use GasTrak\Patterns\Creational\CsvReportExporter;
use GasTrak\Patterns\Creational\ReportExporterFactory;
use PDO;
use Throwable;

final class BploGovernanceFacade
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        if ($pdo === null) {
            if (!function_exists('getDB')) {
                require_once dirname(__DIR__, 3) . '/config/database.php';
            }
            $this->pdo = getDB();
        } else {
            $this->pdo = $pdo;
        }
    }

    /**
     * Fetch active, onboarded stations with their station account manager.
     * Dynamic JOIN on station_accounts for manager_name; Inactive and
     * un-onboarded stations are excluded.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listActiveStationsWithManagers(): array
    {
        $sql = '
            SELECT
                gs.id, gs.station_name, gs.brand, gs.permit_number, gs.barangay,
                gs.address, gs.contact_number, gs.operating_status, gs.stock_status,
                gs.onboarding_completed, gs.is_active,
                sa.id AS account_id, sa.full_name AS manager_name, sa.email AS manager_email,
                sa.is_active AS account_active
            FROM gasoline_stations gs
            INNER JOIN station_accounts sa ON sa.station_id = gs.id
            WHERE gs.is_active = 1
              AND gs.onboarding_completed = 1
            ORDER BY gs.station_name ASC
        ';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * Status transition audit trail for a discrepancy report
     * (report_status_history), newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function reportStatusHistory(int $reportId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT rsh.id, rsh.previous_status, rsh.new_status, rsh.closure_reason,
                    rsh.changed_by_bplo_id, rsh.changed_at,
                    bu.full_name AS changed_by_name
             FROM report_status_history rsh
             LEFT JOIN bplo_users bu ON bu.id = rsh.changed_by_bplo_id
             WHERE rsh.report_id = :report_id
             ORDER BY rsh.changed_at DESC, rsh.id DESC'
        );
        $stmt->execute([':report_id' => $reportId]);
        return $stmt->fetchAll();
    }

    /**
     * Count discrepancy reports by spec-facing status label.
     *
     * @return array<string, int>
     */
    public function reportsBySpecStatus(): array
    {
        $specToSchema = [
            'Submitted'          => 'pending',
            'Under Review'       => 'under_review',
            'Contacted Station'  => 'clarification_requested',
            'Resolved'           => 'resolved',
            'Referred to DOE'    => 'verified',
            'Closed'             => 'dismissed',
        ];
        $counts = [];
        foreach ($specToSchema as $specLabel => $schemaStatus) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM price_discrepancy_reports WHERE status = :status'
            );
            $stmt->execute([':status' => $schemaStatus]);
            $counts[$specLabel] = (int) $stmt->fetchColumn();
        }
        return $counts;
    }

    /**
     * Export report rows to CSV using the creational ReportExporter factory.
     * Every cell is formula-injection escaped via csvSafe().
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, scalar|null>> $rows
     */
    public function exportCsv(string $title, array $headers, array $rows): void
    {
        $exporter = ReportExporterFactory::create('csv');
        $exporter->export($title, $headers, $rows);
    }

    /**
     * Export report rows to printable HTML using the creational ReportExporter
     * factory (renders client-side window.print() / Save as PDF).
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, scalar|null>> $rows
     */
    public function exportHtml(string $title, array $headers, array $rows): void
    {
        $exporter = ReportExporterFactory::create('html');
        $exporter->export($title, $headers, $rows);
    }

    /**
     * Convenience: direct CSV stream export (self-contained, formula-safe).
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, scalar|null>> $rows
     */
    public function streamCsv(string $filename, array $headers, array $rows): void
    {
        if (!function_exists('csvSafe')) {
            require_once dirname(__DIR__, 3) . '/includes/functions.php';
        }

        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: no-cache, must-revalidate');
            header('Pragma: no-cache');
        }

        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new \RuntimeException('Unable to open output stream for CSV export.');
        }
        fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel compatibility
        fputcsv($output, array_map(static fn($cell): string => csvSafe($cell), $headers));
        foreach ($rows as $row) {
            fputcsv($output, array_map(static fn($cell): string => csvSafe(is_bool($cell) ? ($cell ? 'Yes' : 'No') : $cell), array_values($row)));
        }
        fclose($output);
    }
}
