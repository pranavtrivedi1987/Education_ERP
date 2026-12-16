-- Education ERP
-- Migration: 022_staff_attendance
-- Institution-scoped daily staff attendance.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_staff_attendance_sessions (
    attendance_session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    session_label VARCHAR(80) NOT NULL DEFAULT 'Daily',
    status ENUM('draft','finalized') NOT NULL DEFAULT 'draft',
    marked_by_user_id BIGINT UNSIGNED NOT NULL,
    finalized_by_user_id BIGINT UNSIGNED NULL,
    finalized_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (attendance_session_id),
    UNIQUE KEY uq_hr_attendance_period (tenant_id,institution_id,attendance_date,session_label),
    UNIQUE KEY uq_hr_attendance_scope (tenant_id,institution_id,attendance_session_id),
    KEY idx_hr_attendance_date (tenant_id,institution_id,attendance_date,status),
    CONSTRAINT fk_hr_attendance_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_attendance_marker FOREIGN KEY (tenant_id,marked_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_attendance_finalizer FOREIGN KEY (tenant_id,finalized_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Daily staff attendance sessions';

CREATE TABLE hr_staff_attendance_records (
    attendance_record_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    attendance_session_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    attendance_status ENUM('present','absent','late','half_day','excused') NOT NULL,
    check_in_time TIME NULL,
    check_out_time TIME NULL,
    note VARCHAR(500) NULL,
    marked_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (attendance_record_id),
    UNIQUE KEY uq_hr_staff_attendance_session (tenant_id,institution_id,attendance_session_id,staff_id),
    KEY idx_hr_staff_attendance_history (tenant_id,institution_id,staff_id,attendance_session_id),
    CONSTRAINT ck_hr_staff_attendance_times CHECK (check_out_time IS NULL OR check_in_time IS NULL OR check_out_time >= check_in_time),
    CONSTRAINT fk_hr_staff_attendance_session FOREIGN KEY (tenant_id,institution_id,attendance_session_id)
        REFERENCES hr_staff_attendance_sessions (tenant_id,institution_id,attendance_session_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_staff_attendance_member FOREIGN KEY (tenant_id,institution_id,staff_id)
        REFERENCES hr_staff_members (tenant_id,institution_id,staff_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_staff_attendance_marker FOREIGN KEY (tenant_id,marked_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Daily attendance results for institution staff';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('staff.attendance.view','hr','View staff attendance registers and history',1),
 ('staff.attendance.mark','hr','Record and update daily staff attendance',1),
 ('staff.attendance.finalize','hr','Finalize and lock a staff attendance session',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('staff.attendance.view','staff.attendance.mark','staff.attendance.finalize')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
