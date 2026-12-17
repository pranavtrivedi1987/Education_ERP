-- Education ERP
-- Migration: 055_accounting_cash_flow_classifications
-- Institution-scoped cash-flow statement account classifications.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acc_cash_flow_classifications (
    classification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    flow_category ENUM('cash','operating','investing','financing','excluded') NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (classification_id),
    UNIQUE KEY uq_acc_cash_flow_account (tenant_id,institution_id,account_id),
    CONSTRAINT fk_acc_cash_flow_account FOREIGN KEY (tenant_id,institution_id,account_id)
        REFERENCES acc_accounts (tenant_id,institution_id,account_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acc_cash_flow_actor FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES ('accounting.cash_flow.manage','fees','Classify accounts for institution cash-flow statements',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='accounting.cash_flow.manage'
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
