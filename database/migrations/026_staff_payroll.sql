-- Education ERP
-- Migration: 026_staff_payroll
-- Institution-scoped salary assignments and monthly payroll snapshots.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_staff_salary_assignments (
    salary_assignment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    monthly_basic DECIMAL(13,2) NOT NULL,
    monthly_allowances DECIMAL(13,2) NOT NULL DEFAULT 0,
    monthly_deductions DECIMAL(13,2) NOT NULL DEFAULT 0,
    status ENUM('active','ended') NOT NULL DEFAULT 'active',
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (salary_assignment_id),
    UNIQUE KEY uq_hr_salary_assignment_scope (tenant_id,institution_id,salary_assignment_id),
    KEY idx_hr_salary_assignment_staff (tenant_id,institution_id,staff_id,effective_from,effective_to,status),
    CONSTRAINT ck_hr_salary_assignment_dates CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT ck_hr_salary_assignment_amounts CHECK (monthly_basic >= 0 AND monthly_allowances >= 0 AND monthly_deductions >= 0 AND monthly_deductions <= monthly_basic + monthly_allowances),
    CONSTRAINT fk_hr_salary_assignment_staff FOREIGN KEY (tenant_id,institution_id,staff_id)
        REFERENCES hr_staff_members (tenant_id,institution_id,staff_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_salary_assignment_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_salary_assignment_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Effective-dated monthly salary assignments for institution staff';

CREATE TABLE hr_payroll_runs (
    payroll_run_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    run_number VARCHAR(80) NOT NULL,
    status ENUM('draft','finalized') NOT NULL DEFAULT 'draft',
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    staff_count INT UNSIGNED NOT NULL DEFAULT 0,
    gross_total DECIMAL(15,2) NOT NULL DEFAULT 0,
    deduction_total DECIMAL(15,2) NOT NULL DEFAULT 0,
    net_total DECIMAL(15,2) NOT NULL DEFAULT 0,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    finalized_by_user_id BIGINT UNSIGNED NULL,
    finalized_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payroll_run_id),
    UNIQUE KEY uq_hr_payroll_period (tenant_id,institution_id,period_start,period_end),
    UNIQUE KEY uq_hr_payroll_run_number (tenant_id,institution_id,run_number),
    UNIQUE KEY uq_hr_payroll_run_scope (tenant_id,institution_id,payroll_run_id),
    KEY idx_hr_payroll_status (tenant_id,institution_id,status,period_start),
    CONSTRAINT ck_hr_payroll_period CHECK (period_end >= period_start),
    CONSTRAINT fk_hr_payroll_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_payroll_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_payroll_finalizer FOREIGN KEY (tenant_id,finalized_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Monthly institution payroll runs';

CREATE TABLE hr_payroll_items (
    payroll_item_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payroll_run_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    salary_assignment_id BIGINT UNSIGNED NOT NULL,
    employee_number VARCHAR(60) NOT NULL,
    staff_name VARCHAR(302) NOT NULL,
    designation VARCHAR(150) NOT NULL,
    calendar_days SMALLINT UNSIGNED NOT NULL,
    paid_days DECIMAL(6,2) NOT NULL,
    basic_amount DECIMAL(13,2) NOT NULL,
    allowance_amount DECIMAL(13,2) NOT NULL,
    deduction_amount DECIMAL(13,2) NOT NULL,
    gross_amount DECIMAL(13,2) NOT NULL,
    net_amount DECIMAL(13,2) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payroll_item_id),
    UNIQUE KEY uq_hr_payroll_staff_item (tenant_id,institution_id,payroll_run_id,staff_id),
    UNIQUE KEY uq_hr_payroll_item_scope (tenant_id,institution_id,payroll_item_id),
    KEY idx_hr_payroll_item_staff (tenant_id,institution_id,staff_id,payroll_run_id),
    CONSTRAINT ck_hr_payroll_item_amounts CHECK (paid_days <= calendar_days AND basic_amount >= 0 AND allowance_amount >= 0 AND deduction_amount >= 0 AND gross_amount = basic_amount + allowance_amount AND net_amount = gross_amount - deduction_amount),
    CONSTRAINT fk_hr_payroll_item_run FOREIGN KEY (tenant_id,institution_id,payroll_run_id)
        REFERENCES hr_payroll_runs (tenant_id,institution_id,payroll_run_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_payroll_item_staff FOREIGN KEY (tenant_id,institution_id,staff_id)
        REFERENCES hr_staff_members (tenant_id,institution_id,staff_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_payroll_item_assignment FOREIGN KEY (tenant_id,institution_id,salary_assignment_id)
        REFERENCES hr_staff_salary_assignments (tenant_id,institution_id,salary_assignment_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable salary snapshots for each payroll run';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('staff.payroll.view','hr','View salary assignments, payroll runs, and payslips',1),
 ('staff.payroll.manage','hr','Manage salary assignments and prepare payroll runs',1),
 ('staff.payroll.finalize','hr','Finalize payroll runs and lock payslips',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('staff.payroll.view','staff.payroll.manage','staff.payroll.finalize')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
