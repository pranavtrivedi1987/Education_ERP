-- Education ERP
-- Migration: 056_audited_payroll_payment_reversals
-- Full, append-only payment reversals with matching ledger correction.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE acc_source_events
    MODIFY status ENUM('pending','posted','cancelled') NOT NULL DEFAULT 'pending';

CREATE TABLE hr_payroll_payment_reversals (
    payroll_payment_reversal_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payroll_payment_id BIGINT UNSIGNED NOT NULL,
    reversal_reference VARCHAR(100) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    reversed_on DATE NOT NULL,
    reversal_journal_id BIGINT UNSIGNED NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payroll_payment_reversal_id),
    UNIQUE KEY uq_hr_payroll_payment_reversal_payment (tenant_id,institution_id,payroll_payment_id),
    UNIQUE KEY uq_hr_payroll_payment_reversal_reference (tenant_id,institution_id,reversal_reference),
    UNIQUE KEY uq_hr_payroll_payment_reversal_scope (tenant_id,institution_id,payroll_payment_reversal_id),
    KEY idx_hr_payroll_payment_reversal_journal (tenant_id,institution_id,reversal_journal_id),
    CONSTRAINT ck_hr_payroll_payment_reversal_reason CHECK (CHAR_LENGTH(TRIM(reason))>=10),
    CONSTRAINT fk_hr_payroll_payment_reversal_payment FOREIGN KEY (tenant_id,institution_id,payroll_payment_id)
        REFERENCES hr_payroll_payments (tenant_id,institution_id,payroll_payment_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_payroll_payment_reversal_journal FOREIGN KEY (tenant_id,institution_id,reversal_journal_id)
        REFERENCES acc_journals (tenant_id,institution_id,journal_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_payroll_payment_reversal_actor FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable audited full reversals of staff payroll payment records';
