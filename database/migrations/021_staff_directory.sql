-- Education ERP
-- Migration: 021_staff_directory
-- Staff directory and employment records, institution-scoped.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_staff_members (
    staff_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    department_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,
    employee_number VARCHAR(60) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    middle_name VARCHAR(100) NULL,
    last_name VARCHAR(100) NULL,
    work_email VARCHAR(190) NULL,
    phone VARCHAR(40) NULL,
    designation VARCHAR(150) NOT NULL,
    employment_type ENUM('permanent','contract','temporary','visiting','part_time','intern') NOT NULL DEFAULT 'permanent',
    hire_date DATE NOT NULL,
    exit_date DATE NULL,
    status ENUM('active','on_leave','suspended','resigned','terminated','retired') NOT NULL DEFAULT 'active',
    notes TEXT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (staff_id),
    UNIQUE KEY uq_hr_staff_employee_number (tenant_id, institution_id, employee_number),
    UNIQUE KEY uq_hr_staff_scope (tenant_id, institution_id, staff_id),
    UNIQUE KEY uq_hr_staff_user (tenant_id, institution_id, user_id),
    KEY idx_hr_staff_directory (tenant_id, institution_id, status, last_name, first_name),
    KEY idx_hr_staff_department (tenant_id, institution_id, department_id),
    CONSTRAINT ck_hr_staff_dates CHECK (exit_date IS NULL OR exit_date >= hire_date),
    CONSTRAINT fk_hr_staff_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_staff_department FOREIGN KEY (tenant_id, institution_id, department_id)
        REFERENCES acad_departments (tenant_id, institution_id, department_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_staff_user FOREIGN KEY (tenant_id, user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped staff directory and employment status';

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('staff.records.view', 'staff', 'View institution staff directory and employment records', 1),
    ('staff.records.create', 'staff', 'Create institution staff records', 1),
    ('staff.records.edit', 'staff', 'Edit institution staff details and employment status', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN ('staff.records.view','staff.records.create','staff.records.edit')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
