-- Education ERP
-- Migration: 024_staff_holiday_calendar
-- Institution-scoped holiday calendar for HR leave planning.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_institution_holidays (
    holiday_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    holiday_date DATE NOT NULL,
    holiday_name VARCHAR(150) NOT NULL,
    holiday_type ENUM('public','institutional','optional') NOT NULL DEFAULT 'institutional',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (holiday_id),
    UNIQUE KEY uq_hr_holiday_date (tenant_id,institution_id,holiday_date),
    UNIQUE KEY uq_hr_holiday_scope (tenant_id,institution_id,holiday_id),
    KEY idx_hr_holiday_calendar (tenant_id,institution_id,holiday_date,is_active),
    CONSTRAINT fk_hr_holiday_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_holiday_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution holiday calendar used by staff leave planning';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('staff.holidays.view','hr','View the institution holiday calendar',1),
 ('staff.holidays.manage','hr','Create and deactivate institution holidays',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('staff.holidays.view','staff.holidays.manage')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
