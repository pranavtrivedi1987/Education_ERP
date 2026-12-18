-- Education ERP
-- Migration: 062_hostel_roll_call_and_curfew
-- Institution-scoped daily roll-call and curfew checks with resident-level attendance.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hst_roll_call_sessions (
    session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    session_type ENUM('roll_call','curfew') NOT NULL,
    session_date DATE NOT NULL,
    session_label VARCHAR(100) NOT NULL,
    scheduled_at DATETIME NOT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    notes VARCHAR(1000) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    closed_by_user_id BIGINT UNSIGNED NULL,
    closed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (session_id),
    UNIQUE KEY uq_hst_roll_call_scope (tenant_id,institution_id,session_id),
    UNIQUE KEY uq_hst_roll_call_slot (tenant_id,institution_id,session_type,session_date,session_label),
    KEY idx_hst_roll_call_queue (tenant_id,institution_id,session_type,status,scheduled_at),
    CONSTRAINT fk_hst_roll_call_institution FOREIGN KEY (tenant_id,institution_id) REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_roll_call_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_roll_call_closer FOREIGN KEY (tenant_id,closed_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Daily hostel roll-call and curfew check sessions';

CREATE TABLE hst_roll_call_entries (
    entry_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    attendance_status ENUM('pending','present','absent','late','excused') NOT NULL DEFAULT 'pending',
    remarks VARCHAR(500) NULL,
    marked_by_user_id BIGINT UNSIGNED NULL,
    marked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (entry_id),
    UNIQUE KEY uq_hst_roll_call_entry_scope (tenant_id,institution_id,entry_id),
    UNIQUE KEY uq_hst_roll_call_resident (tenant_id,institution_id,session_id,allocation_id),
    KEY idx_hst_roll_call_entry_status (tenant_id,institution_id,session_id,attendance_status),
    CONSTRAINT fk_hst_roll_call_entry_session FOREIGN KEY (tenant_id,institution_id,session_id) REFERENCES hst_roll_call_sessions (tenant_id,institution_id,session_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_roll_call_entry_allocation FOREIGN KEY (tenant_id,institution_id,allocation_id) REFERENCES hst_allocations (tenant_id,institution_id,allocation_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_roll_call_entry_marker FOREIGN KEY (tenant_id,marked_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Resident attendance and curfew observations for each hostel check';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('hostel.rollcall.view','hostel','View hostel roll-call and curfew registers',1),
 ('hostel.rollcall.manage','hostel','Create and manage hostel roll-call and curfew checks',1),
 ('hostel.curfew.view','hostel','View hostel curfew compliance records',1),
 ('hostel.curfew.manage','hostel','Create and manage hostel curfew checks',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=1;

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('hostel.rollcall.view','hostel.rollcall.manage','hostel.curfew.view','hostel.curfew.manage')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
