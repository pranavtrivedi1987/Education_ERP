-- Education ERP
-- Migration: 064_hostel_room_inspections
-- Institution-scoped room/bed inspections with immutable completed checklists.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hst_inspections (
    inspection_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    room_id BIGINT UNSIGNED NULL,
    bed_id BIGINT UNSIGNED NULL,
    inspection_date DATE NOT NULL,
    inspection_type ENUM('routine','arrival','departure','follow_up','safety') NOT NULL DEFAULT 'routine',
    overall_condition ENUM('good','fair','poor','unsafe') NOT NULL DEFAULT 'good',
    status ENUM('open','completed') NOT NULL DEFAULT 'open',
    notes TEXT NULL,
    inspected_by_user_id BIGINT UNSIGNED NOT NULL,
    completed_by_user_id BIGINT UNSIGNED NULL,
    completed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (inspection_id),
    UNIQUE KEY uq_hst_inspections_scope (tenant_id,institution_id,inspection_id),
    KEY idx_hst_inspections_date (tenant_id,institution_id,inspection_date,status),
    KEY idx_hst_inspections_room (tenant_id,institution_id,room_id,inspection_date),
    KEY idx_hst_inspections_bed (tenant_id,institution_id,bed_id,inspection_date),
    CONSTRAINT chk_hst_inspection_location CHECK ((room_id IS NOT NULL AND bed_id IS NULL) OR (room_id IS NULL AND bed_id IS NOT NULL)),
    CONSTRAINT fk_hst_inspection_institution FOREIGN KEY (tenant_id,institution_id) REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_inspection_room FOREIGN KEY (tenant_id,institution_id,room_id) REFERENCES hst_rooms (tenant_id,institution_id,room_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_inspection_bed FOREIGN KEY (tenant_id,institution_id,bed_id) REFERENCES hst_beds (tenant_id,institution_id,bed_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_inspection_inspector FOREIGN KEY (tenant_id,inspected_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_inspection_completer FOREIGN KEY (tenant_id,completed_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel room and bed condition inspection register';

CREATE TABLE hst_inspection_items (
    inspection_item_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inspection_id BIGINT UNSIGNED NOT NULL,
    item_key VARCHAR(60) NOT NULL,
    item_label VARCHAR(150) NOT NULL,
    result ENUM('pending','pass','fail','not_applicable') NOT NULL DEFAULT 'pending',
    notes VARCHAR(1000) NULL,
    checked_by_user_id BIGINT UNSIGNED NULL,
    checked_at DATETIME(6) NULL,
    PRIMARY KEY (inspection_item_id),
    UNIQUE KEY uq_hst_inspection_item_key (tenant_id,institution_id,inspection_id,item_key),
    KEY idx_hst_inspection_items_result (tenant_id,institution_id,inspection_id,result),
    CONSTRAINT fk_hst_inspection_item_parent FOREIGN KEY (tenant_id,institution_id,inspection_id) REFERENCES hst_inspections (tenant_id,institution_id,inspection_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_inspection_item_actor FOREIGN KEY (tenant_id,checked_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Checklist results for hostel room and bed inspections';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('hostel.inspections.view','hostel','View hostel room and bed inspection history',1),
 ('hostel.inspections.create','hostel','Create hostel room and bed inspections',1),
 ('hostel.inspections.manage','hostel','Record checklist results and complete inspections',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=1;

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('hostel.inspections.view','hostel.inspections.create','hostel.inspections.manage')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
