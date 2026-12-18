-- Education ERP
-- Migration: 072_homework_submissions_attachments_grading
-- Adds student homework submissions, private attachments and teacher grading.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acad_homework_submissions (
    homework_submission_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    homework_assignment_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    submission_text TEXT NULL,
    status ENUM('submitted','graded','returned') NOT NULL DEFAULT 'submitted',
    submitted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    submitted_by_user_id BIGINT UNSIGNED NOT NULL,
    marks_obtained DECIMAL(8,2) NULL,
    max_marks DECIMAL(8,2) NULL,
    feedback TEXT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (homework_submission_id),
    UNIQUE KEY uq_acad_homework_submission_scope (tenant_id,institution_id,homework_submission_id),
    UNIQUE KEY uq_acad_homework_student_assignment (tenant_id,institution_id,homework_assignment_id,enrollment_id),
    KEY idx_acad_homework_submissions_review (tenant_id,institution_id,homework_assignment_id,status,submitted_at),
    KEY idx_acad_homework_submissions_student (tenant_id,institution_id,student_id,submitted_at),
    CONSTRAINT ck_acad_homework_submission_marks CHECK (
        (marks_obtained IS NULL AND max_marks IS NULL)
        OR (marks_obtained IS NOT NULL AND max_marks IS NOT NULL AND marks_obtained >= 0 AND max_marks > 0 AND marks_obtained <= max_marks)
    ),
    CONSTRAINT ck_acad_homework_submission_review CHECK (
        (status='submitted' AND reviewed_by_user_id IS NULL AND reviewed_at IS NULL AND marks_obtained IS NULL AND max_marks IS NULL)
        OR (status='graded' AND reviewed_by_user_id IS NOT NULL AND reviewed_at IS NOT NULL AND marks_obtained IS NOT NULL AND max_marks IS NOT NULL)
        OR (status='returned' AND reviewed_by_user_id IS NOT NULL AND reviewed_at IS NOT NULL)
    ),
    CONSTRAINT fk_acad_homework_submission_assignment FOREIGN KEY (tenant_id,institution_id,homework_assignment_id)
        REFERENCES acad_homework_assignments (tenant_id,institution_id,homework_assignment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_submission_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id,student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_submission_user FOREIGN KEY (tenant_id,submitted_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_submission_reviewer FOREIGN KEY (tenant_id,reviewed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_submission_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Student homework submissions and teacher grading, scoped to the exact enrollment';

CREATE TABLE acad_homework_submission_files (
    submission_file_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    homework_submission_id BIGINT UNSIGNED NOT NULL,
    storage_key VARCHAR(500) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    checksum_sha256 CHAR(64) NOT NULL,
    uploaded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (submission_file_id),
    UNIQUE KEY uq_acad_homework_submission_file_scope (tenant_id,institution_id,submission_file_id),
    UNIQUE KEY uq_acad_homework_submission_storage (tenant_id,storage_key),
    KEY idx_acad_homework_submission_files (tenant_id,institution_id,homework_submission_id,created_at),
    CONSTRAINT ck_acad_homework_submission_file_size CHECK (file_size_bytes BETWEEN 1 AND 10485760),
    CONSTRAINT fk_acad_homework_submission_file_submission FOREIGN KEY (tenant_id,institution_id,homework_submission_id)
        REFERENCES acad_homework_submissions (tenant_id,institution_id,homework_submission_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_submission_file_registry FOREIGN KEY (tenant_id,storage_key)
        REFERENCES sys_file_registry (tenant_id,storage_key)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_submission_file_user FOREIGN KEY (tenant_id,uploaded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_submission_file_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Private attachments for student homework submissions; downloads require a clean scan';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES ('homework.grade','academics','Review homework submissions, assign marks and return feedback',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT rp.tenant_id,rp.role_id,grade.permission_id
FROM auth_role_permissions rp
INNER JOIN auth_permissions manage ON manage.permission_id=rp.permission_id AND manage.permission_key='homework.manage'
INNER JOIN auth_permissions grade ON grade.permission_key='homework.grade';
