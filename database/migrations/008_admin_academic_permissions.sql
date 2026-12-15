-- Education ERP
-- Migration: 008_admin_academic_permissions
-- Target: MariaDB 10.11+
-- Adds explicit academic setup permissions and grants them to the initial
-- system administrator roles for both new and existing installations.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('academic.setup.view', 'academics', 'View institution academic configuration', 1),
    ('academic.setup.manage', 'academics', 'Create and manage institution academic configuration', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN ('academic.setup.view', 'academic.setup.manage')
WHERE r.role_key IN ('tenant_admin', 'institution_admin')
  AND r.is_system_role = 1
  AND r.status = 'active'
  AND r.deleted_at IS NULL;
