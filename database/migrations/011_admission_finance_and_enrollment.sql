-- Education ERP
-- Migration: 011_admission_finance_and_enrollment
-- Adds central student identity linkage and admission finance permissions.
-- Financial tables were created in migration 006.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE adm_inquiry_students
    ADD COLUMN student_id BIGINT UNSIGNED NULL AFTER inquiry_id,
    ADD KEY idx_adm_inquiry_students_student (tenant_id, student_id),
    ADD CONSTRAINT fk_adm_inquiry_students_student
        FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('admission.finance.view', 'admissions', 'View admission fee structures, demands, payments, and receipts', 1),
    ('admission.finance.configure', 'admissions', 'Configure admission fee categories, structures, and payment methods', 1),
    ('admission.finance.demand', 'admissions', 'Issue admission fee demands to approved applications', 1),
    ('admission.finance.collect', 'admissions', 'Record received admission fee payments and issue receipts', 1),
    ('admission.enrollment.create', 'admissions', 'Confirm enrollment after admission approval and full fee payment', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN (
        'admission.finance.view',
        'admission.finance.configure',
        'admission.finance.demand',
        'admission.finance.collect',
        'admission.enrollment.create'
    )
WHERE r.role_key IN ('tenant_admin', 'institution_admin')
  AND r.is_system_role = 1
  AND r.status = 'active'
  AND r.deleted_at IS NULL;
