-- Education ERP
-- Migration: 023_staff_leave_management
-- Institution-scoped leave types, requests, and approval decisions.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_staff_leave_types (
    leave_type_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    leave_code VARCHAR(40) NOT NULL,
    leave_name VARCHAR(100) NOT NULL,
    is_paid TINYINT(1) NOT NULL DEFAULT 1,
    requires_approval TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (leave_type_id),
    UNIQUE KEY uq_hr_leave_code (tenant_id,institution_id,leave_code),
    UNIQUE KEY uq_hr_leave_type_scope (tenant_id,institution_id,leave_type_id),
    KEY idx_hr_leave_type_active (tenant_id,institution_id,is_active,leave_name),
    CONSTRAINT fk_hr_leave_type_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_type_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-configured staff leave categories';

CREATE TABLE hr_staff_leave_requests (
    leave_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    leave_type_id BIGINT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    day_part ENUM('full_day','first_half','second_half') NOT NULL DEFAULT 'full_day',
    reason VARCHAR(1000) NOT NULL,
    status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    requested_by_user_id BIGINT UNSIGNED NOT NULL,
    decided_by_user_id BIGINT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    decision_note VARCHAR(1000) NULL,
    cancelled_by_user_id BIGINT UNSIGNED NULL,
    cancelled_at DATETIME(6) NULL,
    cancellation_note VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (leave_request_id),
    UNIQUE KEY uq_hr_leave_request_scope (tenant_id,institution_id,leave_request_id),
    KEY idx_hr_leave_staff_period (tenant_id,institution_id,staff_id,start_date,end_date,status),
    KEY idx_hr_leave_review_queue (tenant_id,institution_id,status,start_date),
    CONSTRAINT ck_hr_leave_dates CHECK (end_date >= start_date),
    CONSTRAINT ck_hr_leave_half_day CHECK (day_part = 'full_day' OR start_date = end_date),
    CONSTRAINT fk_hr_leave_request_staff FOREIGN KEY (tenant_id,institution_id,staff_id)
        REFERENCES hr_staff_members (tenant_id,institution_id,staff_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_request_type FOREIGN KEY (tenant_id,institution_id,leave_type_id)
        REFERENCES hr_staff_leave_types (tenant_id,institution_id,leave_type_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_request_creator FOREIGN KEY (tenant_id,requested_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_request_decider FOREIGN KEY (tenant_id,decided_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_leave_request_canceller FOREIGN KEY (tenant_id,cancelled_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Staff leave requests and approval decisions';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('staff.leave.view','hr','View staff leave types, requests, and review queue',1),
 ('staff.leave.create','hr','Create staff leave requests',1),
 ('staff.leave.manage_types','hr','Create and maintain institution leave types',1),
 ('staff.leave.decide','hr','Approve or reject staff leave requests',1),
 ('staff.leave.cancel','hr','Cancel pending or approved staff leave requests',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('staff.leave.view','staff.leave.create','staff.leave.manage_types','staff.leave.decide','staff.leave.cancel')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
