-- Education ERP
-- Migration: 034_transport_registers_and_reports
-- Target: MariaDB 10.11+
-- Fine-grained access to institution-scoped transport reports and CSV exports.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('transport.reports.view','transport','View institution transport registers and operational reports',1),
 ('transport.reports.export','transport','Export institution transport registers as CSV',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('transport.reports.view','transport.reports.export')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
