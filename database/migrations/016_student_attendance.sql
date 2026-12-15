-- Education ERP
-- Migration: 016_student_attendance
-- Target: MariaDB 10.11+
-- Depends on migrations 001-015.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE att_attendance_sessions (
    attendance_session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    session_label VARCHAR(80) NOT NULL DEFAULT 'Daily',
    status ENUM('draft','finalized') NOT NULL DEFAULT 'draft',
    marked_by_user_id BIGINT UNSIGNED NOT NULL,
    finalized_by_user_id BIGINT UNSIGNED NULL,
    finalized_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (attendance_session_id),
    UNIQUE KEY uq_attendance_session_period (tenant_id,institution_id,academic_year_id,offering_id,attendance_date,session_label),
    UNIQUE KEY uq_attendance_session_scope (tenant_id,institution_id,attendance_session_id),
    UNIQUE KEY uq_attendance_session_offering (tenant_id,institution_id,academic_year_id,offering_id,attendance_session_id),
    KEY idx_attendance_session_date (tenant_id,institution_id,attendance_date,status),
    CONSTRAINT fk_attendance_session_offering FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id)
        REFERENCES acad_academic_offerings (tenant_id,institution_id,academic_year_id,offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_session_marker FOREIGN KEY (tenant_id,marked_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_session_finalizer FOREIGN KEY (tenant_id,finalized_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Daily or period attendance sessions for institution academic offerings';

CREATE TABLE att_student_attendance (
    attendance_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    attendance_session_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    attendance_status ENUM('present','absent','late','excused') NOT NULL,
    note VARCHAR(500) NULL,
    marked_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (attendance_id),
    UNIQUE KEY uq_attendance_student_session (tenant_id,institution_id,attendance_session_id,enrollment_id),
    KEY idx_attendance_student_history (tenant_id,institution_id,student_id,attendance_session_id),
    CONSTRAINT fk_attendance_record_session FOREIGN KEY (tenant_id,institution_id,attendance_session_id)
        REFERENCES att_attendance_sessions (tenant_id,institution_id,attendance_session_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_record_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id,student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_record_marker FOREIGN KEY (tenant_id,marked_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Per-student attendance result tied to the exact institution enrollment';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('attendance.view','attendance','View offering attendance and attendance history',1),
    ('attendance.mark','attendance','Record and update student attendance',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('attendance.view','attendance.mark')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
