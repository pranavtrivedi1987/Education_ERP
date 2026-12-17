-- Education ERP
-- Migration: 057_payroll_reversal_source_event_state
-- Distinguish cancelled pending events from posted events that were reversed.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE acc_source_events
    MODIFY status ENUM('pending','posted','cancelled','reversed') NOT NULL DEFAULT 'pending';
