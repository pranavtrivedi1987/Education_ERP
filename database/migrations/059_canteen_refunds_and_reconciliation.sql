-- Education ERP
-- Migration: 059_canteen_refunds_and_reconciliation
-- Dedicated permission-separated canteen refund workflow using shared finance refund history.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

INSERT INTO auth_permissions(permission_key,module_key,description,is_active) VALUES
('canteen.refund.view','canteen','View canteen payment refunds and audit history',1),
('canteen.refund.request','canteen','Request refunds against posted canteen order payments',1),
('canteen.refund.approve','canteen','Approve or reject canteen payment refunds',1),
('canteen.refund.process','canteen','Record completed canteen payment refunds',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions(tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN (
    'canteen.refund.view','canteen.refund.request','canteen.refund.approve','canteen.refund.process'
)
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
