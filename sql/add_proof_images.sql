-- ============================================================================
-- Online payment screenshots + expense bills, with admin approval.
-- Spec: docs/ONLINE_PAYMENT_PROOF_SPEC.md (locked 2026-12-20). Mock approved.
--
-- What it adds:
--   1. proof_images             one picture per online payment / expense, kept 7 days
--   2. online_payment_approvals admin/manager "I saw this money" per payment
--   3. proof_reminder_runs      one row per day the 10:00 reminder email went out
--   4. expenses.no_bill         staff ticked "No bill" (rickshaw, tip...)
--   5. permission ONLINE_PAYMENT_APPROVE -> ADMIN, MANAGER
--
-- Safe to re-run: CREATE TABLE IF NOT EXISTS, guarded ALTER, INSERT ... WHERE NOT EXISTS.
-- Nothing existing is changed or deleted. No money table is touched except one
-- new flag column on expenses (default 0 = old behaviour).
--
-- BEFORE RUNNING: take a backup (hPanel -> Databases -> phpMyAdmin -> Export).
-- Run the whole file in phpMyAdmin's SQL tab. The last SELECTs show the result.
-- ============================================================================

-- 1. Pictures. Bytes live in the database (in every backup, never a public file).
--    bytes becomes NULL when the 7 days are up; the sha256 stays so a reused
--    picture is still caught.
CREATE TABLE IF NOT EXISTS proof_images (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    source_type   ENUM('bill','procedure_bill','er_bill','admission_bill',
                       'dental_payment','ipd_advance','ipd_bill','expense') NOT NULL,
    source_id     INT NOT NULL,
    mime          VARCHAR(20) NOT NULL,
    bytes         MEDIUMBLOB NULL,
    size_bytes    INT UNSIGNED NOT NULL,
    sha256        CHAR(64) NOT NULL,
    added_by      INT NOT NULL,
    added_at      DATETIME NOT NULL,
    rejected_by   INT NULL,
    rejected_at   DATETIME NULL,
    reject_note   VARCHAR(255) NULL,
    delete_after  DATETIME NOT NULL,
    deleted_at    DATETIME NULL,
    KEY idx_proof_source (source_type, source_id),
    KEY idx_proof_sha (sha256),
    KEY idx_proof_sweep (deleted_at, delete_after),
    KEY idx_proof_added_by (added_by, added_at),
    CONSTRAINT fk_proof_added_by    FOREIGN KEY (added_by)    REFERENCES users(id),
    CONSTRAINT fk_proof_rejected_by FOREIGN KEY (rejected_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Approvals of online payments. Expenses keep using expenses.approval_status.
--    A row is "current" while undone_at IS NULL. Undo / reject set undone_* once.
CREATE TABLE IF NOT EXISTS online_payment_approvals (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    source_type   ENUM('bill','procedure_bill','er_bill','admission_bill',
                       'dental_payment','ipd_advance','ipd_bill') NOT NULL,
    source_id     INT NOT NULL,
    amount        DECIMAL(10,2) NOT NULL,
    approved_by   INT NOT NULL,
    approved_at   DATETIME NOT NULL,
    undone_by     INT NULL,
    undone_at     DATETIME NULL,
    undo_why      ENUM('undo','rejected') NULL,
    KEY idx_opa_source (source_type, source_id),
    CONSTRAINT fk_opa_approved_by FOREIGN KEY (approved_by) REFERENCES users(id),
    CONSTRAINT fk_opa_undone_by   FOREIGN KEY (undone_by)   REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. One row per day the reminder email was sent, so the hourly cron sends it once.
CREATE TABLE IF NOT EXISTS proof_reminder_runs (
    run_date      DATE PRIMARY KEY,
    sent_at       DATETIME NOT NULL,
    recipients    INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. expenses.no_bill (guarded: MySQL has no ADD COLUMN IF NOT EXISTS).
SET @c := (SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'expenses' AND column_name = 'no_bill');
SET @s := IF(@c = 0, 'ALTER TABLE expenses ADD COLUMN no_bill TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 5. Permission, granted to ADMIN and MANAGER (owner D4).
INSERT INTO permissions (`key`, label, category)
SELECT * FROM (
    SELECT 'ONLINE_PAYMENT_APPROVE' AS `key`,
           'Approve online payments (screenshots)' AS label,
           'financial' AS category
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = seed.`key`);

INSERT INTO role_permissions (base_role, permission_id)
SELECT r.base_role, p.id
FROM (SELECT 'ADMIN' AS base_role UNION ALL SELECT 'MANAGER') r
JOIN permissions p ON p.`key` = 'ONLINE_PAYMENT_APPROVE'
WHERE NOT EXISTS (
    SELECT 1 FROM role_permissions rp WHERE rp.base_role = r.base_role AND rp.permission_id = p.id
);

-- ---- Check: expect 3 tables, no_bill = 1, and two role rows (ADMIN, MANAGER) ----
SELECT table_name FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name IN ('proof_images', 'online_payment_approvals', 'proof_reminder_runs');
SELECT COUNT(*) AS no_bill_column FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'expenses' AND column_name = 'no_bill';
SELECT rp.base_role, p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
 WHERE p.`key` = 'ONLINE_PAYMENT_APPROVE' ORDER BY rp.base_role;
