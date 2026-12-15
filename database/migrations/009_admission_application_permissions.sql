-- Education ERP
-- Migration: 009_admission_application_permissions
-- Target: MariaDB 10.11+
-- Adds explicit application workflow permissions for existing and new tenants.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('admission.application.create', 'admissions', 'Create admission applications from inquiries', 1),
    ('admission.application.edit', 'admissions', 'Edit and progress admission applications', 1),
    ('admission.application.assess', 'admissions', 'Record eligibility checks and assessments', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN (
        'admission.application.view',
        'admission.application.create',
        'admission.application.edit',
        'admission.application.assess',
        'admission.application.approve'
    )
WHERE r.role_key IN ('tenant_admin', 'institution_admin')
  AND r.is_system_role = 1
  AND r.status = 'active'
  AND r.deleted_at IS NULL;
