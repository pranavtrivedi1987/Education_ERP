-- Education ERP
-- Migration: 063_hostel_maintenance_register
-- Institution-scoped hostel room/bed maintenance requests and auditable resolution.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hst_maintenance_requests (
    maintenance_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    room_id BIGINT UNSIGNED NULL,
    bed_id BIGINT UNSIGNED NULL,
    category VARCHAR(80) NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
    status ENUM('open','in_progress','resolved','closed') NOT NULL DEFAULT 'open',
    reported_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    reported_by_user_id BIGINT UNSIGNED NOT NULL,
    resolution_notes TEXT NULL,
    resolved_by_user_id BIGINT UNSIGNED NULL,
    resolved_at DATETIME(6) NULL,
    closed_by_user_id BIGINT UNSIGNED NULL,
    closed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (maintenance_request_id),
    UNIQUE KEY uq_hst_maintenance_scope (tenant_id,institution_id,maintenance_request_id),
    KEY idx_hst_maintenance_queue (tenant_id,institution_id,status,priority,reported_at),
    KEY idx_hst_maintenance_room (tenant_id,institution_id,room_id,status),
    KEY idx_hst_maintenance_bed (tenant_id,institution_id,bed_id,status),
    CONSTRAINT chk_hst_maintenance_location CHECK ((room_id IS NOT NULL AND bed_id IS NULL) OR (room_id IS NULL AND bed_id IS NOT NULL)),
    CONSTRAINT fk_hst_maintenance_institution FOREIGN KEY (tenant_id,institution_id) REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_maintenance_room FOREIGN KEY (tenant_id,institution_id,room_id) REFERENCES hst_rooms (tenant_id,institution_id,room_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_maintenance_bed FOREIGN KEY (tenant_id,institution_id,bed_id) REFERENCES hst_beds (tenant_id,institution_id,bed_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_maintenance_reporter FOREIGN KEY (tenant_id,reported_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_maintenance_resolver FOREIGN KEY (tenant_id,resolved_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_maintenance_closer FOREIGN KEY (tenant_id,closed_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel room and bed repair requests with auditable resolution';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('hostel.maintenance.view','hostel','View hostel maintenance and repair requests',1),
 ('hostel.maintenance.create','hostel','Report hostel room and bed maintenance issues',1),
 ('hostel.maintenance.manage','hostel','Manage hostel maintenance work orders',1),
 ('hostel.maintenance.resolve','hostel','Resolve and close hostel maintenance requests',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=1;

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('hostel.maintenance.view','hostel.maintenance.create','hostel.maintenance.manage','hostel.maintenance.resolve')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
