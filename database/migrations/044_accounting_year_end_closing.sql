-- Education ERP
-- Migration: 044_accounting_year_end_closing
-- Immutable institution-scoped year-end closing records and permission.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acc_year_end_closings (
    closing_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    retained_earnings_account_id BIGINT UNSIGNED NOT NULL,
    journal_id BIGINT UNSIGNED NULL,
    income_total DECIMAL(14,2) NOT NULL,
    expense_total DECIMAL(14,2) NOT NULL,
    net_result DECIMAL(14,2) NOT NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (closing_id),
    UNIQUE KEY uq_acc_year_end_period (tenant_id,institution_id,period_start,period_end),
    UNIQUE KEY uq_acc_year_end_journal (tenant_id,institution_id,journal_id),
    UNIQUE KEY uq_acc_year_end_scope (tenant_id,institution_id,closing_id),
    KEY idx_acc_year_end_period_end (tenant_id,institution_id,period_end),
    CONSTRAINT ck_acc_year_end_period CHECK (period_end >= period_start),
    CONSTRAINT fk_acc_year_end_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_year_end_equity FOREIGN KEY (tenant_id,institution_id,retained_earnings_account_id)
        REFERENCES acc_accounts (tenant_id,institution_id,account_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_year_end_journal FOREIGN KEY (tenant_id,institution_id,journal_id)
        REFERENCES acc_journals (tenant_id,institution_id,journal_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_year_end_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES ('accounting.year_end.close','fees','Close a completed accounting period and transfer its result to retained earnings',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='accounting.year_end.close'
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
