-- Education ERP
-- Migration: 043_payroll_accrual_accounting
-- Institution-scoped payroll accrual account mapping and immutable accrual records.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acc_payroll_accrual_mappings (
    mapping_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    salary_expense_account_id BIGINT UNSIGNED NOT NULL,
    salary_payable_account_id BIGINT UNSIGNED NOT NULL,
    deductions_payable_account_id BIGINT UNSIGNED NOT NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (mapping_id),
    UNIQUE KEY uq_acc_payroll_accrual_mapping (tenant_id,institution_id),
    UNIQUE KEY uq_acc_payroll_accrual_mapping_scope (tenant_id,institution_id,mapping_id),
    KEY idx_acc_payroll_accrual_mapping_accounts (tenant_id,institution_id,salary_expense_account_id,salary_payable_account_id,deductions_payable_account_id),
    CONSTRAINT ck_acc_payroll_accrual_mapping_distinct CHECK (
        salary_expense_account_id<>salary_payable_account_id
        AND salary_expense_account_id<>deductions_payable_account_id
        AND salary_payable_account_id<>deductions_payable_account_id
    ),
    CONSTRAINT fk_acc_payroll_accrual_mapping_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_payroll_accrual_mapping_expense FOREIGN KEY (tenant_id,institution_id,salary_expense_account_id)
        REFERENCES acc_accounts (tenant_id,institution_id,account_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_payroll_accrual_mapping_salary FOREIGN KEY (tenant_id,institution_id,salary_payable_account_id)
        REFERENCES acc_accounts (tenant_id,institution_id,account_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_payroll_accrual_mapping_deductions FOREIGN KEY (tenant_id,institution_id,deductions_payable_account_id)
        REFERENCES acc_accounts (tenant_id,institution_id,account_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_payroll_accrual_mapping_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_payroll_accrual_mapping_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-specific salary expense and payroll liability account mapping';

CREATE TABLE acc_payroll_accruals (
    accrual_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payroll_run_id BIGINT UNSIGNED NOT NULL,
    journal_id BIGINT UNSIGNED NULL,
    status ENUM('posted','not_required') NOT NULL,
    salary_expense_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    deductions_payable_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    net_payable_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (accrual_id),
    UNIQUE KEY uq_acc_payroll_accrual_run (tenant_id,institution_id,payroll_run_id),
    UNIQUE KEY uq_acc_payroll_accrual_journal (tenant_id,institution_id,journal_id),
    KEY idx_acc_payroll_accrual_status (tenant_id,institution_id,status,created_at),
    CONSTRAINT ck_acc_payroll_accrual_amounts CHECK (
        salary_expense_amount>=0 AND deductions_payable_amount>=0 AND net_payable_amount>=0
        AND salary_expense_amount=deductions_payable_amount+net_payable_amount
    ),
    CONSTRAINT ck_acc_payroll_accrual_journal CHECK (
        (status='posted' AND journal_id IS NOT NULL AND salary_expense_amount>0)
        OR (status='not_required' AND journal_id IS NULL AND salary_expense_amount=0)
    ),
    CONSTRAINT fk_acc_payroll_accrual_run FOREIGN KEY (tenant_id,institution_id,payroll_run_id)
        REFERENCES hr_payroll_runs (tenant_id,institution_id,payroll_run_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_payroll_accrual_journal FOREIGN KEY (tenant_id,institution_id,journal_id)
        REFERENCES acc_journals (tenant_id,institution_id,journal_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_payroll_accrual_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable payroll accrual posting linked to a finalized payroll run';

-- Existing payroll payment mappings that expense salaries a second time are disabled.
-- Reconfigure them to debit a payroll liability and credit a cash/bank asset account.
UPDATE acc_source_mappings m
INNER JOIN acc_accounts debit
    ON debit.tenant_id=m.tenant_id AND debit.institution_id=m.institution_id AND debit.account_id=m.debit_account_id
INNER JOIN acc_accounts credit
    ON credit.tenant_id=m.tenant_id AND credit.institution_id=m.institution_id AND credit.account_id=m.credit_account_id
SET m.status='inactive'
WHERE m.source_key='payroll_payment'
  AND (debit.account_type<>'liability' OR credit.account_type<>'asset');

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES ('accounting.payroll_accrual.manage','fees','Configure salary expense and payroll liability accounts for payroll accrual posting',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='accounting.payroll_accrual.manage'
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
