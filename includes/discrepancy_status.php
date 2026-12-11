<?php
/**
 * Canonical Discrepancy Report Status Constants, Normalization & Schema Sync
 */

declare(strict_types=1);

const DISCREPANCY_STATUS_SUBMITTED         = 'Submitted';
const DISCREPANCY_STATUS_UNDER_REVIEW      = 'Under Review';
const DISCREPANCY_STATUS_CONTACTED_STATION = 'Contacted Station';
const DISCREPANCY_STATUS_RESOLVED          = 'Resolved';
const DISCREPANCY_STATUS_REFERRED_TO_DOE   = 'Referred to DOE';
const DISCREPANCY_STATUS_DISMISSED         = 'Dismissed';

/**
 * Return the 6 canonical discrepancy report statuses in lifecycle order.
 *
 * @return array<int, string>
 */
function canonicalDiscrepancyStatuses(): array
{
    return [
        DISCREPANCY_STATUS_SUBMITTED,
        DISCREPANCY_STATUS_UNDER_REVIEW,
        DISCREPANCY_STATUS_CONTACTED_STATION,
        DISCREPANCY_STATUS_RESOLVED,
        DISCREPANCY_STATUS_REFERRED_TO_DOE,
        DISCREPANCY_STATUS_DISMISSED,
    ];
}

/**
 * Normalize legacy or canonical discrepancy status values to the 6 canonical labels.
 */
function normalizeDiscrepancyStatus(?string $status): string
{
    $raw = trim((string) ($status ?? ''));
    if ($raw === '') {
        return DISCREPANCY_STATUS_SUBMITTED;
    }

    return match (strtolower($raw)) {
        'pending', 'submitted'                              => DISCREPANCY_STATUS_SUBMITTED,
        'under_review', 'under review'                      => DISCREPANCY_STATUS_UNDER_REVIEW,
        'clarification_requested', 'contacted station'      => DISCREPANCY_STATUS_CONTACTED_STATION,
        'resolved'                                          => DISCREPANCY_STATUS_RESOLVED,
        'verified', 'referred to doe', 'referred_to_doe'    => DISCREPANCY_STATUS_REFERRED_TO_DOE,
        'closed', 'dismissed'                               => DISCREPANCY_STATUS_DISMISSED,
        default                                             => $raw,
    };
}

/**
 * Check if a status value is one of the 6 canonical statuses.
 */
function isValidCanonicalDiscrepancyStatus(string $status): bool
{
    return in_array($status, canonicalDiscrepancyStatuses(), true);
}

/**
 * Safely migrate existing gastrak_mati databases to canonical discrepancy statuses and closure_reason.
 */
function ensureDiscrepancySchema(PDO $pdo): void
{
    static $verified = false;
    if ($verified) {
        return;
    }

    $tableCheck = $pdo->query("SHOW TABLES LIKE 'price_discrepancy_reports'");
    if ($tableCheck === false || $tableCheck->fetchColumn() === false) {
        $verified = true;
        return;
    }

    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `price_discrepancy_reports`')->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $columns[(string) $col['Field']] = $col;
    }

    $expectedEnum = "enum('Submitted','Under Review','Contacted Station','Resolved','Referred to DOE','Dismissed')";
    $currentType = strtolower((string) ($columns['status']['Type'] ?? ''));
    $currentDefault = (string) ($columns['status']['Default'] ?? '');

    if ($currentType !== strtolower($expectedEnum) || $currentDefault !== DISCREPANCY_STATUS_SUBMITTED) {
        $pdo->exec("ALTER TABLE `price_discrepancy_reports` MODIFY COLUMN `status` VARCHAR(40) NOT NULL DEFAULT 'Submitted'");

        $legacyMap = [
            'pending'                 => DISCREPANCY_STATUS_SUBMITTED,
            'submitted'               => DISCREPANCY_STATUS_SUBMITTED,
            'under_review'            => DISCREPANCY_STATUS_UNDER_REVIEW,
            'under review'            => DISCREPANCY_STATUS_UNDER_REVIEW,
            'clarification_requested' => DISCREPANCY_STATUS_CONTACTED_STATION,
            'contacted station'       => DISCREPANCY_STATUS_CONTACTED_STATION,
            'verified'                => DISCREPANCY_STATUS_REFERRED_TO_DOE,
            'referred to doe'         => DISCREPANCY_STATUS_REFERRED_TO_DOE,
            'resolved'                => DISCREPANCY_STATUS_RESOLVED,
            'closed'                  => DISCREPANCY_STATUS_DISMISSED,
            'dismissed'               => DISCREPANCY_STATUS_DISMISSED,
        ];

        $updateStmt = $pdo->prepare('UPDATE `price_discrepancy_reports` SET `status` = :canonical WHERE LOWER(TRIM(`status`)) = :legacy');
        foreach ($legacyMap as $legacy => $canonical) {
            $updateStmt->execute([
                ':canonical' => $canonical,
                ':legacy'    => $legacy,
            ]);
        }

        $pdo->exec(
            "ALTER TABLE `price_discrepancy_reports`
             MODIFY COLUMN `status` ENUM('Submitted','Under Review','Contacted Station','Resolved','Referred to DOE','Dismissed')
             NOT NULL DEFAULT 'Submitted'"
        );
    }

    if (!isset($columns['closure_reason'])) {
        $pdo->exec('ALTER TABLE `price_discrepancy_reports` ADD COLUMN `closure_reason` TEXT NULL AFTER `bplo_notes`');
    }

    $historyTableCheck = $pdo->query("SHOW TABLES LIKE 'report_status_history'");
    if ($historyTableCheck !== false && $historyTableCheck->fetchColumn() !== false) {
        $historyCols = [];
        foreach ($pdo->query('SHOW COLUMNS FROM `report_status_history`')->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $historyCols[(string) $col['Field']] = $col;
        }
        if (isset($historyCols['new_status']) && stripos((string) $historyCols['new_status']['Type'], 'varchar(30)') !== false) {
            $pdo->exec(
                'ALTER TABLE `report_status_history`
                 MODIFY COLUMN `previous_status` VARCHAR(40) DEFAULT NULL,
                 MODIFY COLUMN `new_status` VARCHAR(40) NOT NULL'
            );
        }
        $pdo->exec(
            "UPDATE `report_status_history`
             SET `previous_status` = 'Dismissed'
             WHERE LOWER(TRIM(COALESCE(`previous_status`, ''))) IN ('closed', 'dismissed')"
        );
        $pdo->exec(
            "UPDATE `report_status_history`
             SET `new_status` = 'Dismissed'
             WHERE LOWER(TRIM(`new_status`)) IN ('closed', 'dismissed')"
        );
    }

    $verified = true;
}
