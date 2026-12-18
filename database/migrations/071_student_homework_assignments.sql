-- Education ERP
-- Migration: 071_student_homework_assignments
-- Adds institution-scoped homework assignments for academic offerings.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acad_homework_assignments (
    homework_assignment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    instructions TEXT NOT NULL,
    assigned_date DATE NOT NULL,
    due_date DATE NOT NULL,
    status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    published_by_user_id BIGINT UNSIGNED NULL,
    published_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (homework_assignment_id),
    UNIQUE KEY uq_acad_homework_scope (tenant_id,institution_id,homework_assignment_id),
    KEY idx_acad_homework_offering (tenant_id,institution_id,academic_year_id,offering_id,status,due_date),
    CONSTRAINT ck_acad_homework_dates CHECK (due_date>=assigned_date),
    CONSTRAINT fk_acad_homework_offering FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id)
        REFERENCES acad_academic_offerings (tenant_id,institution_id,academic_year_id,offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_subject FOREIGN KEY (tenant_id,institution_id,subject_id)
        REFERENCES acad_subjects (tenant_id,institution_id,subject_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_offering_subject FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id,subject_id)
        REFERENCES acad_academic_offering_subjects (tenant_id,institution_id,academic_year_id,offering_id,subject_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_publisher FOREIGN KEY (tenant_id,published_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_homework_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Draft and published homework assignments scoped to an academic offering and subject';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('homework.manage','academics','Create, publish and archive homework assignments',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='homework.manage'
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
