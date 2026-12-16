-- Education ERP
-- Migration: 003_academic_foundation
-- Target: MariaDB 10.11+
-- Depends on: 001_create_platform_organization_auth.sql and 002_platform_tenant_settings_and_auth_security.sql
-- Run only after migrations 001 and 002 on a disposable development database.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acad_academic_years (
    academic_year_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    year_code VARCHAR(40) NOT NULL,
    year_name VARCHAR(100) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    status ENUM('planned','active','completed','archived') NOT NULL DEFAULT 'planned',
    is_current TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    PRIMARY KEY (academic_year_id),
    UNIQUE KEY uq_acad_year_code (tenant_id, institution_id, year_code),
    UNIQUE KEY uq_acad_year_scope (tenant_id, institution_id, academic_year_id),
    KEY idx_acad_year_dates (tenant_id, institution_id, start_date, end_date),
    CONSTRAINT ck_acad_year_dates CHECK (end_date >= start_date),
    CONSTRAINT ck_acad_year_current CHECK (is_current IN (0,1)),
    CONSTRAINT fk_acad_year_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-specific academic calendar years';

CREATE TABLE acad_academic_terms (
    term_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    term_code VARCHAR(40) NOT NULL,
    term_name VARCHAR(100) NOT NULL,
    term_type ENUM('term','semester','trimester','quarter','other') NOT NULL DEFAULT 'term',
    sequence_no SMALLINT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    status ENUM('planned','active','completed','archived') NOT NULL DEFAULT 'planned',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (term_id),
    UNIQUE KEY uq_acad_terms_code (tenant_id, institution_id, academic_year_id, term_code),
    UNIQUE KEY uq_acad_terms_sequence (tenant_id, institution_id, academic_year_id, sequence_no),
    UNIQUE KEY uq_acad_terms_scope (tenant_id, institution_id, academic_year_id, term_id),
    CONSTRAINT ck_acad_terms_dates CHECK (end_date >= start_date),
    CONSTRAINT fk_acad_terms_year FOREIGN KEY (tenant_id, institution_id, academic_year_id)
        REFERENCES acad_academic_years (tenant_id, institution_id, academic_year_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Terms, semesters, trimesters, or quarters within an academic year';

CREATE TABLE acad_education_levels (
    education_level_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    level_code VARCHAR(40) NOT NULL,
    level_name VARCHAR(120) NOT NULL,
    level_type ENUM('school','college','vocational','other') NOT NULL DEFAULT 'school',
    sequence_no SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (education_level_id),
    UNIQUE KEY uq_acad_levels_code (tenant_id, institution_id, level_code),
    UNIQUE KEY uq_acad_levels_scope (tenant_id, institution_id, education_level_id),
    KEY idx_acad_levels_order (tenant_id, institution_id, sequence_no),
    CONSTRAINT ck_acad_levels_active CHECK (is_active IN (0,1)),
    CONSTRAINT fk_acad_levels_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable school and college education levels';

CREATE TABLE acad_departments (
    department_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    department_code VARCHAR(40) NOT NULL,
    department_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (department_id),
    UNIQUE KEY uq_acad_departments_code (tenant_id, institution_id, department_code),
    UNIQUE KEY uq_acad_departments_scope (tenant_id, institution_id, department_id),
    CONSTRAINT fk_acad_departments_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Academic departments such as Science, Commerce, Arts, or college faculties';

CREATE TABLE acad_programs (
    program_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    education_level_id BIGINT UNSIGNED NULL,
    department_id BIGINT UNSIGNED NULL,
    program_code VARCHAR(50) NOT NULL,
    program_name VARCHAR(160) NOT NULL,
    program_type ENUM('school','degree','diploma','certificate','vocational','other') NOT NULL DEFAULT 'other',
    duration_years DECIMAL(4,1) NULL,
    status ENUM('active','inactive','archived') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (program_id),
    UNIQUE KEY uq_acad_programs_code (tenant_id, institution_id, program_code),
    UNIQUE KEY uq_acad_programs_scope (tenant_id, institution_id, program_id),
    KEY idx_acad_programs_level (tenant_id, institution_id, education_level_id),
    CONSTRAINT ck_acad_programs_duration CHECK (duration_years IS NULL OR duration_years > 0),
    CONSTRAINT fk_acad_programs_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_programs_level FOREIGN KEY (tenant_id, institution_id, education_level_id)
        REFERENCES acad_education_levels (tenant_id, institution_id, education_level_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_programs_department FOREIGN KEY (tenant_id, institution_id, department_id)
        REFERENCES acad_departments (tenant_id, institution_id, department_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable academic programs such as Std 1-12, B.Com, B.A., B.Sc., and B.Ed.';

CREATE TABLE acad_classes (
    class_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    education_level_id BIGINT UNSIGNED NULL,
    class_code VARCHAR(40) NOT NULL,
    class_name VARCHAR(120) NOT NULL,
    sequence_no SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (class_id),
    UNIQUE KEY uq_acad_classes_code (tenant_id, institution_id, class_code),
    UNIQUE KEY uq_acad_classes_scope (tenant_id, institution_id, class_id),
    KEY idx_acad_classes_order (tenant_id, institution_id, sequence_no),
    CONSTRAINT fk_acad_classes_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_classes_level FOREIGN KEY (tenant_id, institution_id, education_level_id)
        REFERENCES acad_education_levels (tenant_id, institution_id, education_level_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable school classes; no fixed Nursery-to-12 values are hardcoded';

CREATE TABLE acad_mediums (
    medium_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    medium_code VARCHAR(30) NOT NULL,
    medium_name VARCHAR(100) NOT NULL,
    language_code VARCHAR(10) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    PRIMARY KEY (medium_id),
    UNIQUE KEY uq_acad_mediums_code (tenant_id, institution_id, medium_code),
    UNIQUE KEY uq_acad_mediums_scope (tenant_id, institution_id, medium_id),
    CONSTRAINT fk_acad_mediums_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable instruction mediums such as English, Gujarati, and Hindi';

CREATE TABLE acad_streams (
    stream_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    stream_code VARCHAR(40) NOT NULL,
    stream_name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    PRIMARY KEY (stream_id),
    UNIQUE KEY uq_acad_streams_code (tenant_id, institution_id, stream_code),
    UNIQUE KEY uq_acad_streams_scope (tenant_id, institution_id, stream_id),
    CONSTRAINT fk_acad_streams_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable streams such as Science, Commerce, and Arts';

CREATE TABLE acad_subjects (
    subject_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    department_id BIGINT UNSIGNED NULL,
    subject_code VARCHAR(50) NOT NULL,
    subject_name VARCHAR(160) NOT NULL,
    subject_type ENUM('core','elective','optional','practical','other') NOT NULL DEFAULT 'core',
    credit_value DECIMAL(6,2) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (subject_id),
    UNIQUE KEY uq_acad_subjects_code (tenant_id, institution_id, subject_code),
    UNIQUE KEY uq_acad_subjects_scope (tenant_id, institution_id, subject_id),
    CONSTRAINT ck_acad_subjects_credits CHECK (credit_value IS NULL OR credit_value >= 0),
    CONSTRAINT fk_acad_subjects_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_subjects_department FOREIGN KEY (tenant_id, institution_id, department_id)
        REFERENCES acad_departments (tenant_id, institution_id, department_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-specific subject and course catalogue';

CREATE TABLE acad_sections (
    section_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    class_id BIGINT UNSIGNED NOT NULL,
    section_code VARCHAR(30) NOT NULL,
    section_name VARCHAR(80) NOT NULL,
    capacity SMALLINT UNSIGNED NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (section_id),
    UNIQUE KEY uq_acad_sections_code (tenant_id, institution_id, academic_year_id, class_id, section_code),
    UNIQUE KEY uq_acad_sections_scope (tenant_id, institution_id, academic_year_id, class_id, section_id),
    CONSTRAINT fk_acad_sections_year FOREIGN KEY (tenant_id, institution_id, academic_year_id)
        REFERENCES acad_academic_years (tenant_id, institution_id, academic_year_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_sections_class FOREIGN KEY (tenant_id, institution_id, class_id)
        REFERENCES acad_classes (tenant_id, institution_id, class_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Year-specific divisions such as A, B, and C';

CREATE TABLE acad_program_subjects (
    program_subject_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    program_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    term_sequence_no SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_mandatory TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (program_subject_id),
    UNIQUE KEY uq_acad_program_subject (tenant_id, institution_id, program_id, subject_id, term_sequence_no),
    CONSTRAINT ck_acad_program_subject_mandatory CHECK (is_mandatory IN (0,1)),
    CONSTRAINT fk_acad_program_subject_program FOREIGN KEY (tenant_id, institution_id, program_id)
        REFERENCES acad_programs (tenant_id, institution_id, program_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_program_subject_subject FOREIGN KEY (tenant_id, institution_id, subject_id)
        REFERENCES acad_subjects (tenant_id, institution_id, subject_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Subjects assigned to academic programs and optional semester sequence';

CREATE TABLE acad_academic_offerings (
    offering_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    term_id BIGINT UNSIGNED NULL,
    program_id BIGINT UNSIGNED NULL,
    class_id BIGINT UNSIGNED NULL,
    section_id BIGINT UNSIGNED NULL,
    medium_id BIGINT UNSIGNED NULL,
    stream_id BIGINT UNSIGNED NULL,
    offering_code VARCHAR(80) NOT NULL,
    offering_name VARCHAR(160) NOT NULL,
    batch_name VARCHAR(100) NULL,
    capacity INT UNSIGNED NULL,
    status ENUM('planned','active','closed','cancelled') NOT NULL DEFAULT 'planned',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (offering_id),
    UNIQUE KEY uq_acad_offerings_code (tenant_id, institution_id, academic_year_id, offering_code),
    UNIQUE KEY uq_acad_offerings_scope (tenant_id, institution_id, academic_year_id, offering_id),
    CONSTRAINT ck_acad_offerings_academic_target CHECK (
        (program_id IS NOT NULL AND class_id IS NULL) OR
        (program_id IS NULL AND class_id IS NOT NULL)
    ),
    CONSTRAINT fk_acad_offerings_year FOREIGN KEY (tenant_id, institution_id, academic_year_id)
        REFERENCES acad_academic_years (tenant_id, institution_id, academic_year_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_offerings_term FOREIGN KEY (tenant_id, institution_id, academic_year_id, term_id)
        REFERENCES acad_academic_terms (tenant_id, institution_id, academic_year_id, term_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_offerings_program FOREIGN KEY (tenant_id, institution_id, program_id)
        REFERENCES acad_programs (tenant_id, institution_id, program_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_offerings_class FOREIGN KEY (tenant_id, institution_id, class_id)
        REFERENCES acad_classes (tenant_id, institution_id, class_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_offerings_section FOREIGN KEY (tenant_id, institution_id, academic_year_id, class_id, section_id)
        REFERENCES acad_sections (tenant_id, institution_id, academic_year_id, class_id, section_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_offerings_medium FOREIGN KEY (tenant_id, institution_id, medium_id)
        REFERENCES acad_mediums (tenant_id, institution_id, medium_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_offerings_stream FOREIGN KEY (tenant_id, institution_id, stream_id)
        REFERENCES acad_streams (tenant_id, institution_id, stream_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Academic-year offerings for a school class/division or college program/semester';

CREATE TABLE acad_academic_offering_subjects (
    offering_subject_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    is_mandatory TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (offering_subject_id),
    UNIQUE KEY uq_acad_offering_subject (tenant_id, institution_id, academic_year_id, offering_id, subject_id),
    CONSTRAINT ck_acad_offering_subject_mandatory CHECK (is_mandatory IN (0,1)),
    CONSTRAINT fk_acad_offering_subject_offering FOREIGN KEY (tenant_id, institution_id, academic_year_id, offering_id)
        REFERENCES acad_academic_offerings (tenant_id, institution_id, academic_year_id, offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_acad_offering_subject_subject FOREIGN KEY (tenant_id, institution_id, subject_id)
        REFERENCES acad_subjects (tenant_id, institution_id, subject_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Subjects actually taught within a configured academic offering';
