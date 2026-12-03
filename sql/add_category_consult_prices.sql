-- =============================================================================
-- Typed consultation prices per discount category (Follow-up Pricing page).
-- Spec: docs/CONSULT_PRICE_TABLE_SPEC.md
--
-- A row applies only when the doctor's consultation fee equals base_fee; any
-- other fee keeps using the category's consultation percentage. No seed rows.
--
-- Run in phpMyAdmin. Safe to run BEFORE or AFTER the code deploy. Idempotent.
-- =============================================================================

CREATE TABLE IF NOT EXISTS category_consult_prices (
    category_id  INT NOT NULL PRIMARY KEY,
    base_fee     INT UNSIGNED NOT NULL,
    full_price   INT UNSIGNED NOT NULL,
    first_price  INT UNSIGNED NOT NULL,
    repeat_price INT UNSIGNED NOT NULL,
    late_price   INT UNSIGNED NOT NULL,
    other_price  INT UNSIGNED NOT NULL,
    updated_by_id INT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Verify
SELECT * FROM category_consult_prices;
