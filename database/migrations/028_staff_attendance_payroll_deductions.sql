-- Education ERP
-- Migration: 028_staff_attendance_payroll_deductions
-- Institution-specific attendance deduction policy and immutable payroll snapshots.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';
CREATE TABLE hr_institution_payroll_attendance_policies (
 tenant_id BIGINT UNSIGNED NOT NULL, institution_id BIGINT UNSIGNED NOT NULL,
 is_enabled TINYINT(1) NOT NULL DEFAULT 1,
 absent_factor DECIMAL(5,4) NOT NULL DEFAULT 1.0000,
 half_day_factor DECIMAL(5,4) NOT NULL DEFAULT 0.5000,
 late_factor DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
 excused_factor DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
 updated_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
 PRIMARY KEY (tenant_id,institution_id),
 CONSTRAINT ck_hr_payroll_attendance_factors CHECK (absent_factor BETWEEN 0 AND 1 AND half_day_factor BETWEEN 0 AND 1 AND late_factor BETWEEN 0 AND 1 AND excused_factor BETWEEN 0 AND 1),
 CONSTRAINT fk_hr_payroll_attendance_policy_institution FOREIGN KEY (tenant_id,institution_id) REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
 CONSTRAINT fk_hr_payroll_attendance_policy_updater FOREIGN KEY (tenant_id,updated_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Institution-configured finalized attendance payroll deduction factors';
ALTER TABLE hr_payroll_items
 ADD COLUMN base_deduction_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00 AFTER deduction_amount,
 ADD COLUMN attendance_absent_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER base_deduction_amount,
 ADD COLUMN attendance_half_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER attendance_absent_days,
 ADD COLUMN attendance_late_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER attendance_half_days,
 ADD COLUMN attendance_excused_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER attendance_late_days,
 ADD COLUMN attendance_absent_factor DECIMAL(5,4) NOT NULL DEFAULT 1.0000 AFTER attendance_excused_days,
 ADD COLUMN attendance_half_day_factor DECIMAL(5,4) NOT NULL DEFAULT 0.5000 AFTER attendance_absent_factor,
 ADD COLUMN attendance_late_factor DECIMAL(5,4) NOT NULL DEFAULT 0.0000 AFTER attendance_half_day_factor,
 ADD COLUMN attendance_excused_factor DECIMAL(5,4) NOT NULL DEFAULT 0.0000 AFTER attendance_late_factor,
 ADD COLUMN attendance_deduction_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00 AFTER attendance_excused_factor;

-- Preserve pre-existing payroll deductions as base salary deductions.
UPDATE hr_payroll_items SET base_deduction_amount=deduction_amount;

ALTER TABLE hr_payroll_items
 ADD CONSTRAINT ck_hr_payroll_item_attendance_values CHECK (base_deduction_amount >= 0 AND attendance_absent_days >= 0 AND attendance_half_days >= 0 AND attendance_late_days >= 0 AND attendance_excused_days >= 0 AND attendance_deduction_amount >= 0 AND attendance_absent_factor BETWEEN 0 AND 1 AND attendance_half_day_factor BETWEEN 0 AND 1 AND attendance_late_factor BETWEEN 0 AND 1 AND attendance_excused_factor BETWEEN 0 AND 1 AND deduction_amount = base_deduction_amount + attendance_deduction_amount);
INSERT INTO auth_permissions (permission_key,module_key,description,is_active) VALUES ('staff.payroll.attendance_policy.manage','hr','Configure institution attendance-based payroll deduction factors',1) ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);
INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id FROM auth_roles r INNER JOIN auth_permissions p ON p.permission_key='staff.payroll.attendance_policy.manage'
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
