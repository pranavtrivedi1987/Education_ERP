-- Education ERP
-- Migration: 061_hostel_incident_register
-- Institution-scoped resident safety incidents and audited warden resolution.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hst_incidents (
    incident_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    category VARCHAR(80) NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    severity ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
    status ENUM('open','investigating','resolved','closed') NOT NULL DEFAULT 'open',
    occurred_at DATETIME NOT NULL,
    resolution_notes TEXT NULL,
    closure_notes TEXT NULL,
    reported_by_user_id BIGINT UNSIGNED NOT NULL,
    assigned_to_user_id BIGINT UNSIGNED NULL,
    resolved_by_user_id BIGINT UNSIGNED NULL,
    resolved_at DATETIME(6) NULL,
    closed_by_user_id BIGINT UNSIGNED NULL,
    closed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (incident_id),
    UNIQUE KEY uq_hst_incidents_scope (tenant_id,institution_id,incident_id),
    KEY idx_hst_incidents_queue (tenant_id,institution_id,status,severity,occurred_at),
    KEY idx_hst_incidents_resident (tenant_id,institution_id,allocation_id,occurred_at),
    CONSTRAINT fk_hst_incident_allocation FOREIGN KEY (tenant_id,institution_id,allocation_id) REFERENCES hst_allocations (tenant_id,institution_id,allocation_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_incident_reporter FOREIGN KEY (tenant_id,reported_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_incident_assignee FOREIGN KEY (tenant_id,assigned_to_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_incident_resolver FOREIGN KEY (tenant_id,resolved_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_incident_closer FOREIGN KEY (tenant_id,closed_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel resident safety incidents and auditable resolution workflow';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('hostel.incidents.view','hostel','View hostel resident safety incidents',1),
 ('hostel.incidents.create','hostel','Report a hostel resident safety incident',1),
 ('hostel.incidents.manage','hostel','Manage and investigate hostel incidents',1),
 ('hostel.incidents.resolve','hostel','Resolve and close hostel incidents',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('hostel.incidents.view','hostel.incidents.create','hostel.incidents.manage','hostel.incidents.resolve')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
