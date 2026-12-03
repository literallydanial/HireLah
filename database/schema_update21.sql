-- =========================================================================
-- schema_update21.sql  --  Admin-Generated Event Codes
--
-- Adds support for Keria-issued "event codes" (e.g. printed/shared at a
-- career fair or webinar) that any candidate can redeem for bonus AI
-- Screening / Builder credits. Distinct from the peer-to-peer referral
-- codes added in schema_update19.sql:
--   - An event code is created by an admin, not tied to one candidate.
--   - Many different candidates can redeem the SAME event code (each
--     candidate can redeem a given code only once, enforced by the
--     unique key on event_code_redemptions).
--   - Redeeming an event code is independent of the friend-referral
--     system -- redeeming one never blocks redeeming the other.
--
-- Safe and idempotent: can be executed repeatedly in MySQL CLI, PuTTY,
-- phpMyAdmin, or auto-run by the system.
--
-- Command to run manually via PuTTY / SSH on Ubuntu:
--   mysql -u [db_user] -p [db_name] < database/schema_update21.sql
-- =========================================================================

CREATE TABLE IF NOT EXISTS `event_codes` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `code` varchar(40) NOT NULL,
    `screening_credits` int(11) NOT NULL DEFAULT 3,
    `builder_credits` int(11) NOT NULL DEFAULT 3,
    `is_active` tinyint(1) NOT NULL DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_event_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `event_code_redemptions` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `event_code_id` int(11) NOT NULL,
    `user_id` int(11) NOT NULL,
    `redeemed_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_event_redeem_unique` (`event_code_id`, `user_id`),
    KEY `idx_event_code` (`event_code_id`),
    KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
