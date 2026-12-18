-- Education ERP
-- Migration: 073_student_parent_leave_absence_requests
-- Adds linked student/parent absence requests and institution review workflow.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE stu_student_leave_requests (
    student_leave_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    absence_type ENUM('illness','family','personal','other') NOT NULL DEFAULT 'other',
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    reason VARCHAR(1000) NOT NULL,
    status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    requested_by_user_id BIGINT UNSIGNED NOT NULL,
    decided_by_user_id BIGINT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    decision_note VARCHAR(1000) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (student_leave_request_id),
    UNIQUE KEY uq_stu_leave_request_scope (tenant_id,institution_id,student_leave_request_id),
    KEY idx_stu_leave_enrollment_period (tenant_id,institution_id,enrollment_id,start_date,end_date,status),
    KEY idx_stu_leave_review_queue (tenant_id,institution_id,status,start_date),
    KEY idx_stu_leave_student_history (tenant_id,institution_id,student_id,created_at),
    CONSTRAINT ck_stu_leave_dates CHECK (end_date >= start_date),
    CONSTRAINT ck_stu_leave_decision CHECK (
        (status='pending' AND decided_by_user_id IS NULL AND decided_at IS NULL)
        OR (status IN ('approved','rejected') AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL)
        OR status='cancelled'
    ),
    CONSTRAINT fk_stu_leave_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id,student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_leave_requester FOREIGN KEY (tenant_id,requested_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_leave_decider FOREIGN KEY (tenant_id,decided_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_leave_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Student and parent absence requests tied to the exact active enrollment';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('student.leave.view','students','View student and parent absence requests',1),
    ('student.leave.decide','students','Approve or reject student and parent absence requests',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('student.leave.view','student.leave.decide')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
