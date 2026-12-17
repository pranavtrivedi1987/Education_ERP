-- Education ERP
-- Migration: 042_bank_reconciliation_allocations
-- Extend one-to-one bank matches to controlled split and partial allocations.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE acc_bank_statement_lines
 MODIFY status ENUM('unmatched','partially_matched','matched') NOT NULL DEFAULT 'unmatched';

ALTER TABLE acc_bank_matches
 DROP FOREIGN KEY fk_acc_bank_match_journal_line,
 DROP INDEX uq_acc_bank_match_journal_line,
 ADD KEY idx_acc_bank_match_journal_line(tenant_id,institution_id,journal_line_id),
 MODIFY journal_line_id BIGINT UNSIGNED NULL,
 ADD CONSTRAINT fk_acc_bank_match_journal_line FOREIGN KEY(tenant_id,institution_id,journal_line_id)
  REFERENCES acc_journal_lines(tenant_id,institution_id,journal_line_id) ON DELETE RESTRICT ON UPDATE RESTRICT;

CREATE TABLE acc_bank_match_allocations (
 allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 match_id BIGINT UNSIGNED NOT NULL,
 statement_line_id BIGINT UNSIGNED NOT NULL,
 journal_line_id BIGINT UNSIGNED NOT NULL,
 allocated_amount DECIMAL(14,2) NOT NULL,
 created_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(allocation_id),
 UNIQUE KEY uq_acc_bank_allocation_scope(tenant_id,institution_id,allocation_id),
 UNIQUE KEY uq_acc_bank_allocation_match_line(tenant_id,institution_id,match_id,journal_line_id),
 KEY idx_acc_bank_allocation_statement(tenant_id,institution_id,statement_line_id),
 KEY idx_acc_bank_allocation_journal(tenant_id,institution_id,journal_line_id),
 CONSTRAINT ck_acc_bank_allocation_amount CHECK(allocated_amount<>0),
 CONSTRAINT fk_acc_bank_allocation_match FOREIGN KEY(tenant_id,institution_id,match_id)
  REFERENCES acc_bank_matches(tenant_id,institution_id,match_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_allocation_statement FOREIGN KEY(tenant_id,institution_id,statement_line_id)
  REFERENCES acc_bank_statement_lines(tenant_id,institution_id,statement_line_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_allocation_journal_line FOREIGN KEY(tenant_id,institution_id,journal_line_id)
  REFERENCES acc_journal_lines(tenant_id,institution_id,journal_line_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_allocation_creator FOREIGN KEY(tenant_id,created_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO acc_bank_match_allocations
 (tenant_id,institution_id,match_id,statement_line_id,journal_line_id,allocated_amount,created_by_user_id)
SELECT m.tenant_id,m.institution_id,m.match_id,m.statement_line_id,m.journal_line_id,s.signed_amount,m.matched_by_user_id
FROM acc_bank_matches m
INNER JOIN acc_bank_statement_lines s
 ON s.tenant_id=m.tenant_id AND s.institution_id=m.institution_id
 AND s.statement_line_id=m.statement_line_id;

UPDATE acc_bank_matches SET journal_line_id=NULL;
