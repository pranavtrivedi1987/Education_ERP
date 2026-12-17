-- Education ERP
-- Migration: 041_bank_reconciliation
-- Institution-scoped bank statement periods, statement lines, and exact ledger matches.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acc_bank_reconciliations (
 reconciliation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 period_start DATE NOT NULL,
 period_end DATE NOT NULL,
 opening_balance DECIMAL(14,2) NOT NULL,
 closing_balance DECIMAL(14,2) NOT NULL,
 status ENUM('draft','completed') NOT NULL DEFAULT 'draft',
 created_by_user_id BIGINT UNSIGNED NOT NULL,
 completed_by_user_id BIGINT UNSIGNED NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 completed_at DATETIME(6) NULL,
 PRIMARY KEY(reconciliation_id),
 UNIQUE KEY uq_acc_bank_reconciliation_scope(tenant_id,institution_id,reconciliation_id),
 UNIQUE KEY uq_acc_bank_reconciliation_period(tenant_id,institution_id,account_id,period_start,period_end),
 KEY idx_acc_bank_reconciliation_status(tenant_id,institution_id,status,period_end),
 CONSTRAINT ck_acc_bank_reconciliation_dates CHECK(period_end>=period_start),
 CONSTRAINT fk_acc_bank_reconciliation_account FOREIGN KEY(tenant_id,institution_id,account_id)
  REFERENCES acc_accounts(tenant_id,institution_id,account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_reconciliation_institution FOREIGN KEY(tenant_id,institution_id)
  REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_reconciliation_creator FOREIGN KEY(tenant_id,created_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_reconciliation_completer FOREIGN KEY(tenant_id,completed_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_bank_statement_lines (
 statement_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 reconciliation_id BIGINT UNSIGNED NOT NULL,
 transaction_date DATE NOT NULL,
 description VARCHAR(255) NOT NULL,
 bank_reference VARCHAR(100) NULL,
 signed_amount DECIMAL(14,2) NOT NULL,
 status ENUM('unmatched','matched') NOT NULL DEFAULT 'unmatched',
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(statement_line_id),
 UNIQUE KEY uq_acc_bank_statement_line_scope(tenant_id,institution_id,statement_line_id),
 UNIQUE KEY uq_acc_bank_statement_reference(tenant_id,institution_id,reconciliation_id,bank_reference),
 KEY idx_acc_bank_statement_reconciliation(tenant_id,institution_id,reconciliation_id,transaction_date,status),
 CONSTRAINT ck_acc_bank_statement_amount CHECK(signed_amount<>0),
 CONSTRAINT fk_acc_bank_statement_reconciliation FOREIGN KEY(tenant_id,institution_id,reconciliation_id)
  REFERENCES acc_bank_reconciliations(tenant_id,institution_id,reconciliation_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_bank_matches (
 match_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 reconciliation_id BIGINT UNSIGNED NOT NULL,
 statement_line_id BIGINT UNSIGNED NOT NULL,
 journal_line_id BIGINT UNSIGNED NOT NULL,
 matched_by_user_id BIGINT UNSIGNED NOT NULL,
 matched_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(match_id),
 UNIQUE KEY uq_acc_bank_match_statement(tenant_id,institution_id,statement_line_id),
 UNIQUE KEY uq_acc_bank_match_journal_line(tenant_id,institution_id,journal_line_id),
 KEY idx_acc_bank_match_reconciliation(tenant_id,institution_id,reconciliation_id),
 CONSTRAINT fk_acc_bank_match_reconciliation FOREIGN KEY(tenant_id,institution_id,reconciliation_id)
  REFERENCES acc_bank_reconciliations(tenant_id,institution_id,reconciliation_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_match_statement FOREIGN KEY(tenant_id,institution_id,statement_line_id)
  REFERENCES acc_bank_statement_lines(tenant_id,institution_id,statement_line_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_match_journal_line FOREIGN KEY(tenant_id,institution_id,journal_line_id)
  REFERENCES acc_journal_lines(tenant_id,institution_id,journal_line_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_bank_match_user FOREIGN KEY(tenant_id,matched_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions(permission_key,module_key,description,is_active) VALUES
('accounting.bank_reconciliation.view','fees','View institution bank reconciliations and matching status',1),
('accounting.bank_reconciliation.manage','fees','Create statement periods, enter statement lines, match ledger entries and complete reconciliations',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions(tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN (
 'accounting.bank_reconciliation.view','accounting.bank_reconciliation.manage'
)
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
