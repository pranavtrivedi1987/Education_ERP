-- Education ERP
-- Migration: 017_examinations_and_results
-- Target: MariaDB 10.11+
-- Depends on migrations 001-016.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE acad_academic_offering_subjects
    ADD UNIQUE KEY uq_acad_offering_subject_full_scope
        (tenant_id,institution_id,academic_year_id,offering_id,offering_subject_id,subject_id);

ALTER TABLE stu_student_enrollments
    ADD UNIQUE KEY uq_stu_enrollment_full_scope
        (tenant_id,institution_id,academic_year_id,offering_id,enrollment_id,student_id);

CREATE TABLE exam_assessments (
    exam_assessment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    exam_name VARCHAR(160) NOT NULL,
    exam_code VARCHAR(60) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    status ENUM('draft','published') NOT NULL DEFAULT 'draft',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    published_by_user_id BIGINT UNSIGNED NULL,
    published_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (exam_assessment_id),
    UNIQUE KEY uq_exam_assessment_code (tenant_id,institution_id,academic_year_id,offering_id,exam_code),
    UNIQUE KEY uq_exam_assessment_scope (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_id),
    CONSTRAINT ck_exam_assessment_dates CHECK (end_date >= start_date),
    CONSTRAINT fk_exam_assessment_offering FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id)
        REFERENCES acad_academic_offerings (tenant_id,institution_id,academic_year_id,offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_exam_assessment_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_exam_assessment_publisher FOREIGN KEY (tenant_id,published_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped examination events for one academic offering';

CREATE TABLE exam_assessment_subjects (
    exam_assessment_subject_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    exam_assessment_id BIGINT UNSIGNED NOT NULL,
    offering_subject_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    exam_date DATE NOT NULL,
    start_time TIME NULL,
    end_time TIME NULL,
    maximum_marks DECIMAL(8,2) NOT NULL,
    passing_marks DECIMAL(8,2) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (exam_assessment_subject_id),
    UNIQUE KEY uq_exam_assessment_subject (tenant_id,institution_id,exam_assessment_id,subject_id),
    UNIQUE KEY uq_exam_assessment_subject_scope (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_subject_id),
    CONSTRAINT ck_exam_subject_marks CHECK (maximum_marks > 0 AND passing_marks >= 0 AND passing_marks <= maximum_marks),
    CONSTRAINT ck_exam_subject_times CHECK (start_time IS NULL OR end_time IS NULL OR end_time > start_time),
    CONSTRAINT fk_exam_subject_assessment FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_id)
        REFERENCES exam_assessments (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_exam_subject_offering_subject FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id,offering_subject_id,subject_id)
        REFERENCES acad_academic_offering_subjects (tenant_id,institution_id,academic_year_id,offering_id,offering_subject_id,subject_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Subject-wise exam schedule and grading thresholds';

CREATE TABLE exam_student_results (
    exam_student_result_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    exam_assessment_subject_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    result_status ENUM('present','absent','exempt') NOT NULL DEFAULT 'present',
    marks_obtained DECIMAL(8,2) NULL,
    remarks VARCHAR(500) NULL,
    entered_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (exam_student_result_id),
    UNIQUE KEY uq_exam_student_result (tenant_id,institution_id,exam_assessment_subject_id,enrollment_id),
    KEY idx_exam_student_result_student (tenant_id,institution_id,student_id,exam_assessment_subject_id),
    CONSTRAINT ck_exam_result_marks CHECK (
        (result_status='present' AND marks_obtained IS NOT NULL AND marks_obtained >= 0) OR
        (result_status IN ('absent','exempt') AND marks_obtained IS NULL)
    ),
    CONSTRAINT fk_exam_result_subject FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_subject_id)
        REFERENCES exam_assessment_subjects (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_subject_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_exam_result_enrollment FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id,enrollment_id,student_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,academic_year_id,offering_id,enrollment_id,student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_exam_result_entered_by FOREIGN KEY (tenant_id,entered_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Student marks linked to the exact offering enrollment and exam subject';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('exams.view','exams','View examination schedules and published results',1),
    ('exams.manage','exams','Create examinations and configure subject schedules',1),
    ('exams.marks','exams','Enter and update student examination marks',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('exams.view','exams.manage','exams.marks')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
