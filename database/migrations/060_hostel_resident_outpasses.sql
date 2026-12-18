-- Education ERP
-- Migration: 060_hostel_resident_outpasses
-- Audited resident leave/outpass requests, warden decisions and gate movement.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hst_outpasses (
    outpass_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(500) NOT NULL,
    destination VARCHAR(250) NOT NULL,
    guardian_name VARCHAR(150) NOT NULL,
    guardian_phone VARCHAR(30) NOT NULL,
    expected_departure DATETIME NOT NULL,
    expected_return DATETIME NOT NULL,
    approval_status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    movement_status ENUM('not_departed','departed','returned') NOT NULL DEFAULT 'not_departed',
    decided_by_user_id BIGINT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    departure_by_user_id BIGINT UNSIGNED NULL,
    departed_at DATETIME(6) NULL,
    return_by_user_id BIGINT UNSIGNED NULL,
    returned_at DATETIME(6) NULL,
    decision_note VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (outpass_id),
    UNIQUE KEY uq_hst_outpasses_scope (tenant_id,institution_id,outpass_id),
    KEY idx_hst_outpass_queue (tenant_id,institution_id,approval_status,expected_departure),
    KEY idx_hst_outpass_resident (tenant_id,institution_id,allocation_id,created_at),
    KEY idx_hst_outpass_movement (tenant_id,institution_id,movement_status,expected_return),
    CONSTRAINT ck_hst_outpass_schedule CHECK (expected_return > expected_departure),
    CONSTRAINT fk_hst_outpass_allocation FOREIGN KEY (tenant_id,institution_id,allocation_id) REFERENCES hst_allocations (tenant_id,institution_id,allocation_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_outpass_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_outpass_decider FOREIGN KEY (tenant_id,decided_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_outpass_departure_user FOREIGN KEY (tenant_id,departure_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_outpass_return_user FOREIGN KEY (tenant_id,return_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel resident outpass requests and auditable gate movement';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('hostel.outpasses.view','hostel','View resident outpass requests and gate movements',1),
 ('hostel.outpasses.create','hostel','Request an outpass for a current hostel resident',1),
 ('hostel.outpasses.approve','hostel','Approve or reject resident outpass requests',1),
 ('hostel.outpasses.gate','hostel','Record resident outpass departure and return',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('hostel.outpasses.view','hostel.outpasses.create','hostel.outpasses.approve','hostel.outpasses.gate')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
