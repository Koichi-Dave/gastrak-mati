-- Migration: Standardize discrepancy report statuses and closure reason support
-- Target database: gastrak_mati

USE `gastrak_mati`;

-- 1. Temporarily widen status column so legacy enum values can be converted without truncation
ALTER TABLE `price_discrepancy_reports`
  MODIFY COLUMN `status` VARCHAR(40) NOT NULL DEFAULT 'Submitted';

-- 2. Map legacy status values to the 6 canonical statuses
UPDATE `price_discrepancy_reports`
SET `status` = CASE LOWER(TRIM(`status`))
  WHEN 'pending' THEN 'Submitted'
  WHEN 'submitted' THEN 'Submitted'
  WHEN 'under_review' THEN 'Under Review'
  WHEN 'under review' THEN 'Under Review'
  WHEN 'clarification_requested' THEN 'Contacted Station'
  WHEN 'contacted station' THEN 'Contacted Station'
  WHEN 'verified' THEN 'Referred to DOE'
  WHEN 'referred to doe' THEN 'Referred to DOE'
  WHEN 'resolved' THEN 'Resolved'
  WHEN 'closed' THEN 'Dismissed'
  WHEN 'dismissed' THEN 'Dismissed'
  ELSE 'Submitted'
END;

-- 3. Enforce canonical ENUM and default 'Submitted'
ALTER TABLE `price_discrepancy_reports`
  MODIFY COLUMN `status` ENUM(
    'Submitted',
    'Under Review',
    'Contacted Station',
    'Resolved',
    'Referred to DOE',
    'Dismissed'
  ) NOT NULL DEFAULT 'Submitted';

-- 4. Ensure closure_reason exists on price_discrepancy_reports (safe for MySQL 8.0+ / MariaDB 10.4+)
SET @has_closure_col := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'price_discrepancy_reports'
    AND COLUMN_NAME = 'closure_reason'
);
SET @add_closure_sql := IF(
  @has_closure_col = 0,
  'ALTER TABLE `price_discrepancy_reports` ADD COLUMN `closure_reason` TEXT NULL AFTER `bplo_notes`',
  'SELECT 1'
);
PREPARE stmt_closure FROM @add_closure_sql;
EXECUTE stmt_closure;
DEALLOCATE PREPARE stmt_closure;

-- 5. Normalize historical status labels in report_status_history
ALTER TABLE `report_status_history`
  MODIFY COLUMN `previous_status` VARCHAR(40) DEFAULT NULL,
  MODIFY COLUMN `new_status` VARCHAR(40) NOT NULL;

UPDATE `report_status_history`
SET
  `previous_status` = CASE
    WHEN `previous_status` IS NULL OR TRIM(`previous_status`) = '' THEN NULL
    ELSE CASE LOWER(TRIM(`previous_status`))
      WHEN 'pending' THEN 'Submitted'
      WHEN 'submitted' THEN 'Submitted'
      WHEN 'under_review' THEN 'Under Review'
      WHEN 'under review' THEN 'Under Review'
      WHEN 'clarification_requested' THEN 'Contacted Station'
      WHEN 'contacted station' THEN 'Contacted Station'
      WHEN 'verified' THEN 'Referred to DOE'
      WHEN 'referred to doe' THEN 'Referred to DOE'
      WHEN 'resolved' THEN 'Resolved'
      WHEN 'closed' THEN 'Dismissed'
      WHEN 'dismissed' THEN 'Dismissed'
      ELSE `previous_status`
    END
  END,
  `new_status` = CASE LOWER(TRIM(`new_status`))
    WHEN 'pending' THEN 'Submitted'
    WHEN 'submitted' THEN 'Submitted'
    WHEN 'under_review' THEN 'Under Review'
    WHEN 'under review' THEN 'Under Review'
    WHEN 'clarification_requested' THEN 'Contacted Station'
    WHEN 'contacted station' THEN 'Contacted Station'
    WHEN 'verified' THEN 'Referred to DOE'
    WHEN 'referred to doe' THEN 'Referred to DOE'
    WHEN 'resolved' THEN 'Resolved'
    WHEN 'closed' THEN 'Dismissed'
    WHEN 'dismissed' THEN 'Dismissed'
    ELSE `new_status`
  END;
