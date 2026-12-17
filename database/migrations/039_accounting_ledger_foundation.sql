-- Education ERP
-- Migration: 039_accounting_ledger_foundation
-- Institution-scoped chart of accounts and double-entry journals.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acc_accounts (
 account_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 account_code VARCHAR(30) NOT NULL,
 account_name VARCHAR(160) NOT NULL,
 account_type ENUM('asset','liability','equity','income','expense') NOT NULL,
 status ENUM('active','inactive') NOT NULL DEFAULT 'active',
 created_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(account_id),
 UNIQUE KEY uq_acc_account_scope(tenant_id,institution_id,account_id),
 UNIQUE KEY uq_acc_account_code(tenant_id,institution_id,account_code),
 KEY idx_acc_accounts_type(tenant_id,institution_id,account_type,status),
 CONSTRAINT fk_acc_account_institution FOREIGN KEY(tenant_id,institution_id)
  REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_account_creator FOREIGN KEY(tenant_id,created_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_journals (
 journal_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 voucher_number VARCHAR(50) NOT NULL,
 journal_date DATE NOT NULL,
 narration VARCHAR(500) NOT NULL,
 status ENUM('draft','posted','reversed') NOT NULL DEFAULT 'draft',
 reversal_journal_id BIGINT UNSIGNED NULL,
 created_by_user_id BIGINT UNSIGNED NOT NULL,
 posted_by_user_id BIGINT UNSIGNED NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 posted_at DATETIME(6) NULL,
 PRIMARY KEY(journal_id),
 UNIQUE KEY uq_acc_journal_scope(tenant_id,institution_id,journal_id),
 UNIQUE KEY uq_acc_journal_voucher(tenant_id,institution_id,voucher_number),
 UNIQUE KEY uq_acc_journal_reversal(tenant_id,institution_id,reversal_journal_id),
 KEY idx_acc_journal_date_status(tenant_id,institution_id,journal_date,status),
 CONSTRAINT fk_acc_journal_institution FOREIGN KEY(tenant_id,institution_id)
  REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_journal_creator FOREIGN KEY(tenant_id,created_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_journal_poster FOREIGN KEY(tenant_id,posted_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_journal_reversal FOREIGN KEY(tenant_id,institution_id,reversal_journal_id)
  REFERENCES acc_journals(tenant_id,institution_id,journal_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_journal_lines (
 journal_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 journal_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 line_description VARCHAR(255) NULL,
 debit_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
 credit_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(journal_line_id),
 UNIQUE KEY uq_acc_journal_line_scope(tenant_id,institution_id,journal_line_id),
 KEY idx_acc_journal_lines_journal(tenant_id,institution_id,journal_id),
 KEY idx_acc_journal_lines_account(tenant_id,institution_id,account_id),
 CONSTRAINT ck_acc_journal_line_amounts CHECK(
  debit_amount>=0 AND credit_amount>=0 AND
  ((debit_amount>0 AND credit_amount=0) OR (credit_amount>0 AND debit_amount=0))
 ),
 CONSTRAINT fk_acc_journal_line_journal FOREIGN KEY(tenant_id,institution_id,journal_id)
  REFERENCES acc_journals(tenant_id,institution_id,journal_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_journal_line_account FOREIGN KEY(tenant_id,institution_id,account_id)
  REFERENCES acc_accounts(tenant_id,institution_id,account_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions(permission_key,module_key,description,is_active) VALUES
('accounting.view','accounting','View chart of accounts, journals and trial balance',1),
('accounting.accounts.manage','accounting','Create and manage institution chart of accounts',1),
('accounting.journals.create','accounting','Create balanced draft journal vouchers',1),
('accounting.journals.post','accounting','Post draft journal vouchers to the ledger',1),
('accounting.journals.reverse','accounting','Reverse posted journal vouchers',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions(tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN (
 'accounting.view','accounting.accounts.manage','accounting.journals.create',
 'accounting.journals.post','accounting.journals.reverse'
)
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
