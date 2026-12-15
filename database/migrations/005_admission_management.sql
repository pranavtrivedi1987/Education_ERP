-- Education ERP
-- Migration: 005_admission_management
-- Target: MariaDB 10.11+
-- Depends on migrations 001 through 004.
-- Run only after the preceding migrations on a disposable development database.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE adm_inquiry_sources (
    source_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    source_code VARCHAR(50) NOT NULL,
    source_name VARCHAR(120) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (source_id),
    UNIQUE KEY uq_adm_sources_code (tenant_id, institution_id, source_code),
    UNIQUE KEY uq_adm_sources_scope (tenant_id, institution_id, source_id),
    CONSTRAINT ck_adm_sources_active CHECK (is_active IN (0,1)),
    CONSTRAINT fk_adm_sources_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable inquiry sources such as walk-in, phone, website, WhatsApp, and referral';

CREATE TABLE adm_workflow_stages (
    stage_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    stage_code VARCHAR(50) NOT NULL,
    stage_name VARCHAR(120) NOT NULL,
    sequence_no SMALLINT UNSIGNED NOT NULL,
    is_terminal TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (stage_id),
    UNIQUE KEY uq_adm_stages_code (tenant_id, institution_id, stage_code),
    UNIQUE KEY uq_adm_stages_scope (tenant_id, institution_id, stage_id),
    UNIQUE KEY uq_adm_stages_sequence (tenant_id, institution_id, sequence_no),
    CONSTRAINT ck_adm_stages_flags CHECK (is_terminal IN (0,1) AND is_active IN (0,1)),
    CONSTRAINT fk_adm_stages_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable process stages, separate from business milestone statuses';

CREATE TABLE adm_business_statuses (
    business_status_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    status_code VARCHAR(50) NOT NULL,
    status_name VARCHAR(120) NOT NULL,
    is_terminal TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (business_status_id),
    UNIQUE KEY uq_adm_business_status_code (tenant_id, institution_id, status_code),
    UNIQUE KEY uq_adm_business_status_scope (tenant_id, institution_id, business_status_id),
    CONSTRAINT ck_adm_business_status_flags CHECK (is_terminal IN (0,1) AND is_active IN (0,1)),
    CONSTRAINT fk_adm_business_status_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable business milestones such as Interested, Approved, Fee Pending, Lost, and Enrolled';

CREATE TABLE adm_inquiries (
    inquiry_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    campus_id BIGINT UNSIGNED NULL,
    academic_year_id BIGINT UNSIGNED NULL,
    source_id BIGINT UNSIGNED NULL,
    stage_id BIGINT UNSIGNED NOT NULL,
    business_status_id BIGINT UNSIGNED NOT NULL,
    inquiry_number VARCHAR(70) NOT NULL,
    inquiry_date DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    subject TEXT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    PRIMARY KEY (inquiry_id),
    UNIQUE KEY uq_adm_inquiries_number (tenant_id, institution_id, inquiry_number),
    UNIQUE KEY uq_adm_inquiries_scope (tenant_id, institution_id, inquiry_id),
    KEY idx_adm_inquiries_pipeline (tenant_id, institution_id, stage_id, business_status_id, inquiry_date),
    KEY idx_adm_inquiries_year (tenant_id, institution_id, academic_year_id, inquiry_date),
    CONSTRAINT fk_adm_inquiries_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiries_campus FOREIGN KEY (tenant_id, institution_id, campus_id)
        REFERENCES org_campuses (tenant_id, institution_id, campus_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiries_year FOREIGN KEY (tenant_id, institution_id, academic_year_id)
        REFERENCES acad_academic_years (tenant_id, institution_id, academic_year_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiries_source FOREIGN KEY (tenant_id, institution_id, source_id)
        REFERENCES adm_inquiry_sources (tenant_id, institution_id, source_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiries_stage FOREIGN KEY (tenant_id, institution_id, stage_id)
        REFERENCES adm_workflow_stages (tenant_id, institution_id, stage_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiries_business_status FOREIGN KEY (tenant_id, institution_id, business_status_id)
        REFERENCES adm_business_statuses (tenant_id, institution_id, business_status_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiries_created_by FOREIGN KEY (tenant_id, created_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Family inquiry header; process stage and business milestone are stored independently';

CREATE TABLE adm_inquiry_contacts (
    contact_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    contact_type ENUM('father','mother','guardian','other') NOT NULL DEFAULT 'guardian',
    relationship_label VARCHAR(60) NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NULL,
    phone VARCHAR(40) NULL,
    alternate_phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    occupation VARCHAR(120) NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (contact_id),
    KEY idx_adm_inquiry_contacts_inquiry (tenant_id, institution_id, inquiry_id),
    CONSTRAINT ck_adm_inquiry_contacts_primary CHECK (is_primary IN (0,1)),
    CONSTRAINT fk_adm_inquiry_contacts_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One or more parent and family contacts per inquiry';

CREATE TABLE adm_inquiry_students (
    inquiry_student_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    middle_name VARCHAR(100) NULL,
    last_name VARCHAR(100) NULL,
    date_of_birth DATE NULL,
    gender ENUM('female','male','other','undisclosed') NOT NULL DEFAULT 'undisclosed',
    target_class_id BIGINT UNSIGNED NULL,
    target_program_id BIGINT UNSIGNED NULL,
    target_medium_id BIGINT UNSIGNED NULL,
    target_stream_id BIGINT UNSIGNED NULL,
    previous_school_name VARCHAR(190) NULL,
    notes TEXT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (inquiry_student_id),
    UNIQUE KEY uq_adm_inquiry_students_scope (tenant_id, institution_id, inquiry_id, inquiry_student_id),
    KEY idx_adm_inquiry_students_name (tenant_id, institution_id, last_name, first_name),
    CONSTRAINT ck_adm_inquiry_students_target CHECK (
        (target_class_id IS NOT NULL AND target_program_id IS NULL) OR
        (target_class_id IS NULL AND target_program_id IS NOT NULL)
    ),
    CONSTRAINT fk_adm_inquiry_students_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_students_class FOREIGN KEY (tenant_id, institution_id, target_class_id)
        REFERENCES acad_classes (tenant_id, institution_id, class_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_students_program FOREIGN KEY (tenant_id, institution_id, target_program_id)
        REFERENCES acad_programs (tenant_id, institution_id, program_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_students_medium FOREIGN KEY (tenant_id, institution_id, target_medium_id)
        REFERENCES acad_mediums (tenant_id, institution_id, medium_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_students_stream FOREIGN KEY (tenant_id, institution_id, target_stream_id)
        REFERENCES acad_streams (tenant_id, institution_id, stream_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One or more prospective students attached to a family inquiry';

CREATE TABLE adm_inquiry_assignments (
    assignment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    counsellor_user_id BIGINT UNSIGNED NOT NULL,
    assigned_by_user_id BIGINT UNSIGNED NULL,
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    unassigned_at DATETIME(6) NULL,
    is_current TINYINT(1) NOT NULL DEFAULT 1,
    current_inquiry_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN is_current = 1 THEN inquiry_id ELSE NULL END
    ) PERSISTENT,
    PRIMARY KEY (assignment_id),
    UNIQUE KEY uq_adm_inquiry_current_assignment (tenant_id, institution_id, current_inquiry_id),
    KEY idx_adm_inquiry_assignments_counsellor (tenant_id, institution_id, counsellor_user_id, is_current),
    CONSTRAINT ck_adm_inquiry_assignments_current CHECK (is_current IN (0,1)),
    CONSTRAINT fk_adm_inquiry_assignments_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_assignments_counsellor FOREIGN KEY (tenant_id, counsellor_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_assignments_assigned_by FOREIGN KEY (tenant_id, assigned_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Assignment history with at most one current counsellor per inquiry';

CREATE TABLE adm_inquiry_status_history (
    history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    old_stage_id BIGINT UNSIGNED NULL,
    new_stage_id BIGINT UNSIGNED NULL,
    old_business_status_id BIGINT UNSIGNED NULL,
    new_business_status_id BIGINT UNSIGNED NULL,
    changed_by_user_id BIGINT UNSIGNED NULL,
    change_reason TEXT NULL,
    changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (history_id),
    KEY idx_adm_inquiry_status_history (tenant_id, institution_id, inquiry_id, changed_at),
    CONSTRAINT fk_adm_inquiry_status_history_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_status_history_old_stage FOREIGN KEY (tenant_id, institution_id, old_stage_id)
        REFERENCES adm_workflow_stages (tenant_id, institution_id, stage_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_status_history_new_stage FOREIGN KEY (tenant_id, institution_id, new_stage_id)
        REFERENCES adm_workflow_stages (tenant_id, institution_id, stage_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_status_history_old_status FOREIGN KEY (tenant_id, institution_id, old_business_status_id)
        REFERENCES adm_business_statuses (tenant_id, institution_id, business_status_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_status_history_new_status FOREIGN KEY (tenant_id, institution_id, new_business_status_id)
        REFERENCES adm_business_statuses (tenant_id, institution_id, business_status_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_status_history_user FOREIGN KEY (tenant_id, changed_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Audit history for both process-stage and business-status transitions';

CREATE TABLE adm_inquiry_notes (
    note_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    note_type ENUM('general','call','email','whatsapp','counselling','internal') NOT NULL DEFAULT 'general',
    note_text TEXT NOT NULL,
    is_private TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (note_id),
    KEY idx_adm_inquiry_notes (tenant_id, institution_id, inquiry_id, created_at),
    CONSTRAINT ck_adm_inquiry_notes_private CHECK (is_private IN (0,1)),
    CONSTRAINT fk_adm_inquiry_notes_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_inquiry_notes_user FOREIGN KEY (tenant_id, created_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Counsellor notes and communication history';

CREATE TABLE adm_followups (
    followup_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    inquiry_student_id BIGINT UNSIGNED NULL,
    assigned_user_id BIGINT UNSIGNED NULL,
    followup_type ENUM('call','message','email','meeting','other') NOT NULL DEFAULT 'call',
    due_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) NULL,
    status ENUM('pending','completed','cancelled','missed') NOT NULL DEFAULT 'pending',
    outcome TEXT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (followup_id),
    KEY idx_adm_followups_due (tenant_id, institution_id, assigned_user_id, status, due_at),
    KEY idx_adm_followups_inquiry (tenant_id, institution_id, inquiry_id, due_at),
    CONSTRAINT fk_adm_followups_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_followups_inquiry_student FOREIGN KEY (tenant_id, institution_id, inquiry_id, inquiry_student_id)
        REFERENCES adm_inquiry_students (tenant_id, institution_id, inquiry_id, inquiry_student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_followups_assigned_user FOREIGN KEY (tenant_id, assigned_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_followups_created_by FOREIGN KEY (tenant_id, created_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Scheduled and completed follow-up actions';

CREATE TABLE adm_counselling_sessions (
    counselling_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    inquiry_student_id BIGINT UNSIGNED NULL,
    counsellor_user_id BIGINT UNSIGNED NULL,
    scheduled_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) NULL,
    mode ENUM('in_person','phone','video','other') NOT NULL DEFAULT 'in_person',
    discussion_notes TEXT NULL,
    recommendation TEXT NULL,
    next_action TEXT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (counselling_id),
    KEY idx_adm_counselling_schedule (tenant_id, institution_id, counsellor_user_id, scheduled_at),
    CONSTRAINT fk_adm_counselling_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_counselling_inquiry_student FOREIGN KEY (tenant_id, institution_id, inquiry_id, inquiry_student_id)
        REFERENCES adm_inquiry_students (tenant_id, institution_id, inquiry_id, inquiry_student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_counselling_user FOREIGN KEY (tenant_id, counsellor_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Counselling session notes and recommendations';

CREATE TABLE adm_campus_visits (
    visit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    campus_id BIGINT UNSIGNED NOT NULL,
    scheduled_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) NULL,
    status ENUM('scheduled','completed','cancelled','missed') NOT NULL DEFAULT 'scheduled',
    visitor_notes TEXT NULL,
    hosted_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (visit_id),
    KEY idx_adm_campus_visits_schedule (tenant_id, institution_id, campus_id, scheduled_at),
    CONSTRAINT fk_adm_campus_visits_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_campus_visits_campus FOREIGN KEY (tenant_id, institution_id, campus_id)
        REFERENCES org_campuses (tenant_id, institution_id, campus_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_campus_visits_host FOREIGN KEY (tenant_id, hosted_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Scheduled campus tours and visit outcomes';

CREATE TABLE adm_applications (
    application_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    inquiry_student_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    application_number VARCHAR(70) NOT NULL,
    application_status ENUM('draft','submitted','under_review','approved','rejected','withdrawn','waitlisted','confirmed','enrolled') NOT NULL DEFAULT 'draft',
    submitted_at DATETIME(6) NULL,
    reviewed_at DATETIME(6) NULL,
    decision_at DATETIME(6) NULL,
    remarks TEXT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (application_id),
    UNIQUE KEY uq_adm_applications_number (tenant_id, institution_id, application_number),
    UNIQUE KEY uq_adm_applications_scope (tenant_id, institution_id, application_id),
    UNIQUE KEY uq_adm_applications_inquiry_student_year (tenant_id, institution_id, academic_year_id, inquiry_student_id),
    UNIQUE KEY uq_adm_applications_scope_student (tenant_id, institution_id, application_id, inquiry_student_id),
    KEY idx_adm_applications_status (tenant_id, institution_id, application_status, submitted_at),
    CONSTRAINT fk_adm_applications_inquiry FOREIGN KEY (tenant_id, institution_id, inquiry_id)
        REFERENCES adm_inquiries (tenant_id, institution_id, inquiry_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_applications_inquiry_student FOREIGN KEY (tenant_id, institution_id, inquiry_id, inquiry_student_id)
        REFERENCES adm_inquiry_students (tenant_id, institution_id, inquiry_id, inquiry_student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_applications_year FOREIGN KEY (tenant_id, institution_id, academic_year_id)
        REFERENCES acad_academic_years (tenant_id, institution_id, academic_year_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_applications_created_by FOREIGN KEY (tenant_id, created_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Separate admission application record for each prospective student';

CREATE TABLE adm_document_types (
    document_type_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    document_code VARCHAR(60) NOT NULL,
    document_name VARCHAR(150) NOT NULL,
    is_mandatory TINYINT(1) NOT NULL DEFAULT 0,
    applies_to ENUM('all','school','college','program','class') NOT NULL DEFAULT 'all',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (document_type_id),
    UNIQUE KEY uq_adm_document_types_code (tenant_id, institution_id, document_code),
    UNIQUE KEY uq_adm_document_types_scope (tenant_id, institution_id, document_type_id),
    CONSTRAINT ck_adm_document_types_flags CHECK (is_mandatory IN (0,1) AND is_active IN (0,1)),
    CONSTRAINT fk_adm_document_types_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable admission document checklist';

CREATE TABLE adm_application_documents (
    application_document_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    document_type_id BIGINT UNSIGNED NOT NULL,
    storage_key VARCHAR(500) NOT NULL,
    original_filename VARCHAR(255) NULL,
    mime_type VARCHAR(120) NULL,
    file_size_bytes BIGINT UNSIGNED NULL,
    checksum_sha256 CHAR(64) NULL,
    submitted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (application_document_id),
    UNIQUE KEY uq_adm_application_document_type (tenant_id, institution_id, application_id, document_type_id),
    UNIQUE KEY uq_adm_application_documents_scope (tenant_id, institution_id, application_id, application_document_id),
    CONSTRAINT fk_adm_application_documents_application FOREIGN KEY (tenant_id, institution_id, application_id)
        REFERENCES adm_applications (tenant_id, institution_id, application_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_application_documents_type FOREIGN KEY (tenant_id, institution_id, document_type_id)
        REFERENCES adm_document_types (tenant_id, institution_id, document_type_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Private file metadata submitted with an admission application';

CREATE TABLE adm_document_verifications (
    verification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    application_document_id BIGINT UNSIGNED NOT NULL,
    verification_status ENUM('pending','verified','rejected','resubmission_required') NOT NULL DEFAULT 'pending',
    verification_notes TEXT NULL,
    verified_by_user_id BIGINT UNSIGNED NULL,
    verified_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (verification_id),
    KEY idx_adm_document_verifications_status (tenant_id, institution_id, application_id, verification_status),
    CONSTRAINT fk_adm_document_verifications_document FOREIGN KEY (tenant_id, institution_id, application_id, application_document_id)
        REFERENCES adm_application_documents (tenant_id, institution_id, application_id, application_document_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_document_verifications_user FOREIGN KEY (tenant_id, verified_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Auditable admission document verification decisions';

CREATE TABLE adm_eligibility_checks (
    eligibility_check_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    rule_code VARCHAR(80) NOT NULL,
    rule_name VARCHAR(150) NOT NULL,
    result ENUM('pass','fail','manual_review','not_applicable') NOT NULL,
    evaluated_value TEXT NULL,
    rule_snapshot LONGTEXT NULL,
    checked_by_user_id BIGINT UNSIGNED NULL,
    checked_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (eligibility_check_id),
    KEY idx_adm_eligibility_application (tenant_id, institution_id, application_id, checked_at),
    CONSTRAINT fk_adm_eligibility_application FOREIGN KEY (tenant_id, institution_id, application_id)
        REFERENCES adm_applications (tenant_id, institution_id, application_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_eligibility_user FOREIGN KEY (tenant_id, checked_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Rule-based and manual eligibility evaluation history';

CREATE TABLE adm_assessments (
    assessment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    assessment_type ENUM('test','interview','audition','other') NOT NULL DEFAULT 'test',
    assessment_name VARCHAR(150) NOT NULL,
    scheduled_at DATETIME(6) NULL,
    completed_at DATETIME(6) NULL,
    maximum_score DECIMAL(8,2) NULL,
    obtained_score DECIMAL(8,2) NULL,
    result ENUM('pending','pass','fail','deferred','not_required') NOT NULL DEFAULT 'pending',
    assessor_user_id BIGINT UNSIGNED NULL,
    notes TEXT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (assessment_id),
    KEY idx_adm_assessments_schedule (tenant_id, institution_id, scheduled_at, result),
    CONSTRAINT ck_adm_assessments_score CHECK (
        (maximum_score IS NULL OR maximum_score >= 0) AND
        (obtained_score IS NULL OR obtained_score >= 0) AND
        (maximum_score IS NULL OR obtained_score IS NULL OR obtained_score <= maximum_score)
    ),
    CONSTRAINT fk_adm_assessments_application FOREIGN KEY (tenant_id, institution_id, application_id)
        REFERENCES adm_applications (tenant_id, institution_id, application_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_assessments_assessor FOREIGN KEY (tenant_id, assessor_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Admission tests, interviews, auditions, scores, and outcomes';

CREATE TABLE adm_approvals (
    approval_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    approval_level SMALLINT UNSIGNED NOT NULL,
    approval_role_key VARCHAR(80) NULL,
    approver_user_id BIGINT UNSIGNED NULL,
    decision ENUM('pending','approved','rejected','returned') NOT NULL DEFAULT 'pending',
    decision_notes TEXT NULL,
    decided_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (approval_id),
    UNIQUE KEY uq_adm_approvals_level (tenant_id, institution_id, application_id, approval_level),
    UNIQUE KEY uq_adm_approvals_scope (tenant_id, institution_id, application_id, approval_id),
    KEY idx_adm_approvals_pending (tenant_id, institution_id, decision, approver_user_id),
    CONSTRAINT fk_adm_approvals_application FOREIGN KEY (tenant_id, institution_id, application_id)
        REFERENCES adm_applications (tenant_id, institution_id, application_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_approvals_approver FOREIGN KEY (tenant_id, approver_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable multi-level admission approval decisions';

CREATE TABLE adm_approval_history (
    approval_history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    approval_id BIGINT UNSIGNED NOT NULL,
    old_decision VARCHAR(30) NULL,
    new_decision VARCHAR(30) NOT NULL,
    comments TEXT NULL,
    changed_by_user_id BIGINT UNSIGNED NULL,
    changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (approval_history_id),
    KEY idx_adm_approval_history (tenant_id, institution_id, approval_id, changed_at),
    CONSTRAINT fk_adm_approval_history_approval FOREIGN KEY (tenant_id, institution_id, application_id, approval_id)
        REFERENCES adm_approvals (tenant_id, institution_id, application_id, approval_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_approval_history_user FOREIGN KEY (tenant_id, changed_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable history of approval decisions and comments';

CREATE TABLE adm_waiting_list (
    waiting_list_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NULL,
    queue_position INT UNSIGNED NOT NULL,
    priority_score DECIMAL(10,2) NULL,
    status ENUM('waiting','offered','accepted','declined','expired','removed') NOT NULL DEFAULT 'waiting',
    added_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    offered_at DATETIME(6) NULL,
    resolved_at DATETIME(6) NULL,
    notes TEXT NULL,
    PRIMARY KEY (waiting_list_id),
    UNIQUE KEY uq_adm_waiting_position (tenant_id, institution_id, offering_id, queue_position),
    UNIQUE KEY uq_adm_waiting_application (tenant_id, institution_id, application_id),
    CONSTRAINT fk_adm_waiting_application FOREIGN KEY (tenant_id, institution_id, application_id)
        REFERENCES adm_applications (tenant_id, institution_id, application_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_waiting_year FOREIGN KEY (tenant_id, institution_id, academic_year_id)
        REFERENCES acad_academic_years (tenant_id, institution_id, academic_year_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_waiting_offering FOREIGN KEY (tenant_id, institution_id, academic_year_id, offering_id)
        REFERENCES acad_academic_offerings (tenant_id, institution_id, academic_year_id, offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable waiting list with queue position and offer lifecycle';

CREATE TABLE adm_enrollment_links (
    enrollment_link_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    inquiry_student_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    linked_by_user_id BIGINT UNSIGNED NULL,
    linked_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (enrollment_link_id),
    UNIQUE KEY uq_adm_enrollment_links_application (tenant_id, institution_id, application_id),
    UNIQUE KEY uq_adm_enrollment_links_enrollment (tenant_id, institution_id, enrollment_id),
    CONSTRAINT fk_adm_enrollment_links_application FOREIGN KEY (tenant_id, institution_id, application_id, inquiry_student_id)
        REFERENCES adm_applications (tenant_id, institution_id, application_id, inquiry_student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_enrollment_links_student FOREIGN KEY (tenant_id, student_id)
        REFERENCES stu_students (tenant_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_enrollment_links_enrollment FOREIGN KEY (tenant_id, institution_id, enrollment_id, student_id)
        REFERENCES stu_student_enrollments (tenant_id, institution_id, enrollment_id, student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_adm_enrollment_links_user FOREIGN KEY (tenant_id, linked_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Final link from confirmed admission application to central student and enrollment';
