-- Education ERP
-- Migration: 037_hostel_visitor_management
-- Institution-scoped visitor registration, warden authorization and visit lifecycle.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hst_visitors (
    visitor_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    visitor_name VARCHAR(150) NOT NULL,
    phone VARCHAR(30) NOT NULL,
    relationship_label VARCHAR(80) NOT NULL,
    purpose VARCHAR(250) NOT NULL,
    expected_at DATETIME NOT NULL,
    expected_until DATETIME NULL,
    approval_status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    visit_status ENUM('not_arrived','checked_in','checked_out') NOT NULL DEFAULT 'not_arrived',
    approved_by_user_id BIGINT UNSIGNED NULL,
    approved_at DATETIME(6) NULL,
    checked_in_by_user_id BIGINT UNSIGNED NULL,
    checked_in_at DATETIME(6) NULL,
    checked_out_by_user_id BIGINT UNSIGNED NULL,
    checked_out_at DATETIME(6) NULL,
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (visitor_id),
    UNIQUE KEY uq_hst_visitors_scope (tenant_id,institution_id,visitor_id),
    KEY idx_hst_visitors_queue (tenant_id,institution_id,approval_status,expected_at),
    KEY idx_hst_visitors_resident (tenant_id,institution_id,allocation_id,created_at),
    KEY idx_hst_visitors_active (tenant_id,institution_id,visit_status,checked_in_at),
    CONSTRAINT ck_hst_visitor_expected_dates CHECK (expected_until IS NULL OR expected_until >= expected_at),
    CONSTRAINT fk_hst_visitor_allocation FOREIGN KEY (tenant_id,institution_id,allocation_id) REFERENCES hst_allocations (tenant_id,institution_id,allocation_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_visitor_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_visitor_approver FOREIGN KEY (tenant_id,approved_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_visitor_checkin_user FOREIGN KEY (tenant_id,checked_in_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_visitor_checkout_user FOREIGN KEY (tenant_id,checked_out_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel visitor requests, warden decisions and gate visit log';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('hostel.visitors.view','hostel','View hostel visitor requests and visit logs',1),
 ('hostel.visitors.create','hostel','Register visitors for active hostel residents',1),
 ('hostel.visitors.approve','hostel','Approve or reject hostel visitor requests',1),
 ('hostel.visitors.checkin','hostel','Record visitor gate check-in and check-out',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('hostel.visitors.view','hostel.visitors.create','hostel.visitors.approve','hostel.visitors.checkin')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
