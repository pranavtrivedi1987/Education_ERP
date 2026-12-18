-- Education ERP
-- Migration: 074_staff_profile_change_requests
-- Allows linked staff to request controlled updates to their own contact details.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_staff_profile_change_requests (
    profile_change_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    requested_by_user_id BIGINT UNSIGNED NOT NULL,
    requested_work_email VARCHAR(190) NULL,
    requested_phone VARCHAR(40) NULL,
    reason VARCHAR(1000) NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    decision_note VARCHAR(1000) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (profile_change_request_id),
    UNIQUE KEY uq_hr_profile_change_scope (tenant_id,institution_id,profile_change_request_id),
    KEY idx_hr_profile_change_queue (tenant_id,institution_id,status,created_at),
    KEY idx_hr_profile_change_staff (tenant_id,institution_id,staff_id,created_at),
    CONSTRAINT ck_hr_profile_change_requested_field CHECK (requested_work_email IS NOT NULL OR requested_phone IS NOT NULL),
    CONSTRAINT ck_hr_profile_change_review CHECK (
        (status='pending' AND reviewed_by_user_id IS NULL AND reviewed_at IS NULL)
        OR (status IN ('approved','rejected') AND reviewed_by_user_id IS NOT NULL AND reviewed_at IS NOT NULL)
    ),
    CONSTRAINT fk_hr_profile_change_staff FOREIGN KEY (tenant_id,institution_id,staff_id)
        REFERENCES hr_staff_members (tenant_id,institution_id,staff_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_profile_change_requester FOREIGN KEY (tenant_id,requested_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_profile_change_reviewer FOREIGN KEY (tenant_id,reviewed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_profile_change_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Staff-requested contact profile changes with institution review';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES ('staff.profile.review','hr','Review staff self-service profile change requests',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='staff.profile.review'
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
