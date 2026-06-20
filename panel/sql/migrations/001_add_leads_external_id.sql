-- ==========================================================
-- Migration 001 — add leads.external_id for lead import de-dup
-- Safe to run once on an existing database.
-- (The Import Leads page also adds this column automatically.)
-- ==========================================================

ALTER TABLE `leads`
  ADD COLUMN `external_id` VARCHAR(64) NULL
    COMMENT 'External lead id (e.g. Meta/Facebook lead id) for import de-duplication'
    AFTER `expected_value`,
  ADD INDEX `idx_leads_external` (`external_id`);

-- Optional: add a Facebook source if you do not have one yet
INSERT INTO `lead_sources` (`name`)
SELECT 'Facebook Lead Ads'
WHERE NOT EXISTS (SELECT 1 FROM `lead_sources` WHERE `name` = 'Facebook Lead Ads');
