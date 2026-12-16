-- Education ERP
-- Migration: 020_student_fee_management
-- Adds student fee workflow permissions; financial tables already support enrollment targets.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('student.finance.view', 'admissions', 'View enrolled-student fee demands, balances, and payments', 1),
    ('student.finance.demand', 'admissions', 'Issue fee demands to active student enrollments', 1),
    ('student.finance.collect', 'admissions', 'Collect enrolled-student fees and issue receipts', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN ('student.finance.view','student.finance.demand','student.finance.collect')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
