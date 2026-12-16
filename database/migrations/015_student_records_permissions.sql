-- Education ERP
-- Migration: 015_student_records_permissions
-- Adds explicit permissions for institution-scoped student records.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('student.records.view','students','View student identities, profiles, guardians, and enrollment history',1),
    ('student.records.edit','students','Edit student contact and extended profile information',1),
    ('student.records.status','students','Change student lifecycle status with an audit reason',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN ('student.records.view','student.records.edit','student.records.status')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1
  AND r.status='active'
  AND r.deleted_at IS NULL;
