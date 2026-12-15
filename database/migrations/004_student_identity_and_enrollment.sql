-- Education ERP
-- Migration: 004_student_identity_and_enrollment
-- Target: MariaDB 10.11+
-- Depends on migrations 001, 002, and 003.
-- Run only after the preceding migrations on a disposable development database.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE stu_students (
    student_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    student_number VARCHAR(60) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    middle_name VARCHAR(100) NULL,
    last_name VARCHAR(100) NULL,
    preferred_name VARCHAR(150) NULL,
    date_of_birth DATE NULL,
    gender ENUM('female','male','other','undisclosed') NOT NULL DEFAULT 'undisclosed',
    primary_phone VARCHAR(40) NULL,
    primary_email VARCHAR(190) NULL,
    identity_reference_hash CHAR(64) NULL,
    status ENUM('prospective','active','inactive','graduated','withdrawn','archived') NOT NULL DEFAULT 'prospective',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    PRIMARY KEY (student_id),
    UNIQUE KEY uq_stu_students_number (tenant_id, student_number),
    UNIQUE KEY uq_stu_students_scope (tenant_id, student_id),
    UNIQUE KEY uq_stu_students_identity_hash (tenant_id, identity_reference_hash),
    KEY idx_stu_students_name (tenant_id, last_name, first_name),
    KEY idx_stu_students_status (tenant_id, status),
    KEY idx_stu_students_dob (tenant_id, date_of_birth),
    CONSTRAINT fk_stu_students_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Central student identity within a tenant, separate from admission applications';

CREATE TABLE stu_student_profiles (
    profile_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    birth_place VARCHAR(150) NULL,
    nationality VARCHAR(80) NULL,
    religion VARCHAR(80) NULL,
    category_name VARCHAR(80) NULL,
    blood_group VARCHAR(8) NULL,
    medical_notes_private TEXT NULL,
    previous_school_name VARCHAR(190) NULL,
    previous_school_board VARCHAR(120) NULL,
    additional_data LONGTEXT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (profile_id),
    UNIQUE KEY uq_stu_student_profiles_student (tenant_id, student_id),
    CONSTRAINT fk_stu_student_profiles_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Optional extended student profile; sensitive fields require restricted permissions';

CREATE TABLE stu_student_addresses (
    address_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    address_type ENUM('current','permanent','other') NOT NULL DEFAULT 'current',
    address_line_1 VARCHAR(190) NOT NULL,
    address_line_2 VARCHAR(190) NULL,
    area VARCHAR(120) NULL,
    city VARCHAR(120) NULL,
    district VARCHAR(120) NULL,
    state_region VARCHAR(120) NULL,
    postal_code VARCHAR(20) NULL,
    country_code CHAR(2) NOT NULL DEFAULT 'IN',
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (address_id),
    KEY idx_stu_addresses_student (tenant_id, student_id, address_type),
    CONSTRAINT ck_stu_addresses_primary CHECK (is_primary IN (0,1)),
    CONSTRAINT fk_stu_addresses_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Current and permanent student addresses';

CREATE TABLE stu_guardians (
    guardian_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    guardian_number VARCHAR(60) NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NULL,
    phone VARCHAR(40) NULL,
    alternate_phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    occupation VARCHAR(120) NULL,
    employer_name VARCHAR(160) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (guardian_id),
    UNIQUE KEY uq_stu_guardians_number (tenant_id, guardian_number),
    UNIQUE KEY uq_stu_guardians_scope (tenant_id, guardian_id),
    KEY idx_stu_guardians_phone (tenant_id, phone),
    CONSTRAINT fk_stu_guardians_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Guardian identities may be related to multiple students within one tenant';

CREATE TABLE stu_student_guardians (
    tenant_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    guardian_id BIGINT UNSIGNED NOT NULL,
    relationship_type VARCHAR(50) NOT NULL,
    is_primary_contact TINYINT(1) NOT NULL DEFAULT 0,
    is_emergency_contact TINYINT(1) NOT NULL DEFAULT 0,
    is_financial_responsible TINYINT(1) NOT NULL DEFAULT 0,
    can_pick_up TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tenant_id, student_id, guardian_id),
    KEY idx_stu_student_guardians_guardian (tenant_id, guardian_id),
    CONSTRAINT ck_stu_student_guardians_flags CHECK (
        is_primary_contact IN (0,1) AND is_emergency_contact IN (0,1) AND
        is_financial_responsible IN (0,1) AND can_pick_up IN (0,1)
    ),
    CONSTRAINT fk_stu_student_guardians_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_student_guardians_guardian FOREIGN KEY (tenant_id, guardian_id)
        REFERENCES stu_guardians (tenant_id, guardian_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Many-to-many student and guardian relationship with role flags';

CREATE TABLE stu_student_documents (
    document_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    document_type_code VARCHAR(60) NOT NULL,
    storage_key VARCHAR(500) NOT NULL,
    original_filename VARCHAR(255) NULL,
    mime_type VARCHAR(120) NULL,
    file_size_bytes BIGINT UNSIGNED NULL,
    checksum_sha256 CHAR(64) NULL,
    verification_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
    uploaded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    verified_at DATETIME(6) NULL,
    PRIMARY KEY (document_id),
    UNIQUE KEY uq_stu_student_documents_scope (tenant_id, student_id, document_id),
    KEY idx_stu_student_documents_status (tenant_id, student_id, verification_status),
    CONSTRAINT fk_stu_student_documents_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Private student document metadata; file bytes remain outside public web root';

CREATE TABLE stu_student_enrollments (
    enrollment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    enrollment_number VARCHAR(60) NOT NULL,
    enrollment_date DATE NOT NULL,
    status ENUM('active','completed','withdrawn','cancelled','transferred') NOT NULL DEFAULT 'active',
    active_student_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status = 'active' THEN student_id ELSE NULL END
    ) PERSISTENT,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (enrollment_id),
    UNIQUE KEY uq_stu_enrollments_number (tenant_id, institution_id, enrollment_number),
    UNIQUE KEY uq_stu_enrollments_scope (tenant_id, institution_id, enrollment_id),
    UNIQUE KEY uq_stu_enrollments_scope_student (tenant_id, institution_id, enrollment_id, student_id),
    UNIQUE KEY uq_stu_enrollments_one_active (tenant_id, institution_id, academic_year_id, active_student_id),
    KEY idx_stu_enrollments_student_history (tenant_id, student_id, enrollment_date),
    KEY idx_stu_enrollments_offering (tenant_id, institution_id, academic_year_id, offering_id, status),
    CONSTRAINT fk_stu_enrollments_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_enrollments_offering FOREIGN KEY (tenant_id, institution_id, academic_year_id, offering_id)
        REFERENCES acad_academic_offerings (tenant_id, institution_id, academic_year_id, offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-specific enrollment; one active enrollment per student/institution/year';

CREATE TABLE stu_student_enrollment_history (
    history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    event_type ENUM('created','updated','promoted','transferred','withdrawn','completed','cancelled') NOT NULL,
    old_status VARCHAR(30) NULL,
    new_status VARCHAR(30) NULL,
    event_notes TEXT NULL,
    changed_by_user_id BIGINT UNSIGNED NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (history_id),
    KEY idx_stu_enrollment_history (tenant_id, institution_id, enrollment_id, occurred_at),
    CONSTRAINT fk_stu_enrollment_history_enrollment FOREIGN KEY (tenant_id, institution_id, enrollment_id)
        REFERENCES stu_student_enrollments (tenant_id, institution_id, enrollment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_enrollment_history_user FOREIGN KEY (tenant_id, changed_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable audit trail for enrollment lifecycle changes';

CREATE TABLE stu_student_status_history (
    status_history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    old_status VARCHAR(30) NULL,
    new_status VARCHAR(30) NOT NULL,
    reason TEXT NULL,
    changed_by_user_id BIGINT UNSIGNED NULL,
    changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (status_history_id),
    KEY idx_stu_status_history_student (tenant_id, student_id, changed_at),
    CONSTRAINT fk_stu_status_history_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_status_history_user FOREIGN KEY (tenant_id, changed_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Student lifecycle status history';

CREATE TABLE stu_student_custom_fields (
    custom_field_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    field_key VARCHAR(80) NOT NULL,
    field_label VARCHAR(150) NOT NULL,
    field_type ENUM('text','number','date','boolean','select','multiselect') NOT NULL DEFAULT 'text',
    is_required TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (custom_field_id),
    UNIQUE KEY uq_stu_custom_fields_key (tenant_id, institution_id, field_key),
    UNIQUE KEY uq_stu_custom_fields_scope (tenant_id, institution_id, custom_field_id),
    CONSTRAINT ck_stu_custom_fields_flags CHECK (is_required IN (0,1) AND is_active IN (0,1)),
    CONSTRAINT fk_stu_custom_fields_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-configurable student data field definitions';

CREATE TABLE stu_student_custom_field_values (
    custom_field_value_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    custom_field_id BIGINT UNSIGNED NOT NULL,
    value_text LONGTEXT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (custom_field_value_id),
    UNIQUE KEY uq_stu_custom_field_value (tenant_id, institution_id, student_id, custom_field_id),
    CONSTRAINT fk_stu_custom_field_values_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_custom_field_values_definition FOREIGN KEY (tenant_id, institution_id, custom_field_id)
        REFERENCES stu_student_custom_fields (tenant_id, institution_id, custom_field_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_custom_field_values_user FOREIGN KEY (tenant_id, updated_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-specific student custom field values';
