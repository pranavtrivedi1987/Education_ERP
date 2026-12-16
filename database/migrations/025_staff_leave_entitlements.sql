-- Education ERP
-- Migration: 025_staff_leave_entitlements
-- Institution-scoped annual paid-leave entitlements.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_staff_leave_entitlements (
    leave_entitlement_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    leave_type_id BIGINT UNSIGNED NOT NULL,
    leave_year SMALLINT UNSIGNED NOT NULL,
    entitled_days DECIMAL(7,2) NOT NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (leave_entitlement_id),
    UNIQUE KEY uq_hr_leave_entitlement_scope (tenant_id,institution_id,staff_id,leave_type_id,leave_year),
    UNIQUE KEY uq_hr_leave_entitlement_id_scope (tenant_id,institution_id,leave_entitlement_id),
    KEY idx_hr_leave_entitlement_year (tenant_id,institution_id,leave_year,staff_id),
    CONSTRAINT ck_hr_leave_entitlement_year CHECK (leave_year BETWEEN 2000 AND 2099),
    CONSTRAINT ck_hr_leave_entitlement_days CHECK (entitled_days >= 0),
    CONSTRAINT fk_hr_leave_entitlement_staff FOREIGN KEY (tenant_id,institution_id,staff_id)
        REFERENCES hr_staff_members (tenant_id,institution_id,staff_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_entitlement_type FOREIGN KEY (tenant_id,institution_id,leave_type_id)
        REFERENCES hr_staff_leave_types (tenant_id,institution_id,leave_type_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_entitlement_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_entitlement_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Annual paid-leave entitlements assigned to staff';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('staff.leave.balance.view','hr','View annual staff paid-leave entitlements and balances',1),
 ('staff.leave.balance.manage','hr','Assign and update annual staff paid-leave entitlements',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('staff.leave.balance.view','staff.leave.balance.manage')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
