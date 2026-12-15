-- Education ERP
-- Migration: 007_system_infrastructure
-- Target: MariaDB 10.11+
-- Depends on migrations 001 through 006.
-- Run only after the preceding migrations on a disposable development database.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE sys_settings (
    setting_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    setting_key VARCHAR(150) NOT NULL,
    setting_value LONGTEXT NULL,
    value_type ENUM('string','number','boolean','json','date') NOT NULL DEFAULT 'string',
    is_sensitive TINYINT(1) NOT NULL DEFAULT 0,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (setting_id),
    UNIQUE KEY uq_sys_settings_tenant_key (tenant_id, setting_key),
    CONSTRAINT ck_sys_settings_sensitive CHECK (is_sensitive IN (0,1)),
    CONSTRAINT fk_sys_settings_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_settings_user FOREIGN KEY (tenant_id, updated_by_user_id)
        REFERENCES auth_users (tenant_id, user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Tenant-wide typed settings; sensitive values must be encrypted by application services';

CREATE TABLE sys_number_sequences (
    sequence_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    sequence_key VARCHAR(100) NOT NULL,
    prefix VARCHAR(40) NULL,
    suffix VARCHAR(40) NULL,
    padding_length TINYINT UNSIGNED NOT NULL DEFAULT 6,
    next_value BIGINT UNSIGNED NOT NULL DEFAULT 1,
    reset_period ENUM('never','yearly','monthly','daily') NOT NULL DEFAULT 'yearly',
    period_key VARCHAR(20) NOT NULL DEFAULT '',
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (sequence_id),
    UNIQUE KEY uq_sys_number_sequences_key (tenant_id, institution_id, sequence_key),
    CONSTRAINT ck_sys_number_sequences_padding CHECK (padding_length BETWEEN 1 AND 20),
    CONSTRAINT ck_sys_number_sequences_next CHECK (next_value >= 1),
    CONSTRAINT fk_sys_number_sequences_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Atomic tenant/institution-specific numbering for inquiries, applications, students, fees, and receipts';

CREATE TABLE sys_languages (
    language_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    language_code VARCHAR(10) NOT NULL,
    language_name VARCHAR(80) NOT NULL,
    native_name VARCHAR(100) NOT NULL,
    is_rtl TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (language_id),
    UNIQUE KEY uq_sys_languages_code (language_code),
    CONSTRAINT ck_sys_languages_flags CHECK (is_rtl IN (0,1) AND is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Global language catalogue';

CREATE TABLE sys_translations (
    translation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    language_code VARCHAR(10) NOT NULL,
    translation_key VARCHAR(190) NOT NULL,
    module_key VARCHAR(80) NOT NULL DEFAULT 'core',
    translation_text TEXT NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (translation_id),
    UNIQUE KEY uq_sys_translations_language_key (language_code, translation_key),
    KEY idx_sys_translations_module (module_key, language_code),
    CONSTRAINT fk_sys_translations_language FOREIGN KEY (language_code)
        REFERENCES sys_languages (language_code) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Translation-key catalogue; application UI must not hardcode translated labels';

CREATE TABLE sys_file_registry (
    file_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NULL,
    storage_key VARCHAR(500) NOT NULL,
    original_filename VARCHAR(255) NULL,
    detected_mime_type VARCHAR(120) NOT NULL,
    file_extension VARCHAR(20) NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    checksum_sha256 CHAR(64) NOT NULL,
    owner_module VARCHAR(80) NOT NULL,
    owner_record_id BIGINT UNSIGNED NULL,
    uploaded_by_user_id BIGINT UNSIGNED NULL,
    scan_status ENUM('pending','clean','rejected','error') NOT NULL DEFAULT 'pending',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (file_id),
    UNIQUE KEY uq_sys_file_registry_storage_key (tenant_id, storage_key),
    KEY idx_sys_file_registry_owner (tenant_id, institution_id, owner_module, owner_record_id),
    KEY idx_sys_file_registry_scan (tenant_id, scan_status, created_at),
    CONSTRAINT fk_sys_file_registry_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_file_registry_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_file_registry_user FOREIGN KEY (tenant_id, uploaded_by_user_id)
        REFERENCES auth_users (tenant_id, user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Private file metadata; storage keys must resolve outside public document root';

CREATE TABLE sys_notification_templates (
    template_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NULL,
    institution_scope_id BIGINT UNSIGNED GENERATED ALWAYS AS (COALESCE(institution_id, 0)) PERSISTENT,
    template_key VARCHAR(120) NOT NULL,
    channel ENUM('in_app','email','sms','whatsapp','push') NOT NULL,
    language_code VARCHAR(10) NOT NULL DEFAULT 'en',
    subject_template VARCHAR(255) NULL,
    body_template TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (template_id),
    UNIQUE KEY uq_sys_notification_templates_scope (tenant_id, institution_scope_id, template_key, channel, language_code),
    UNIQUE KEY uq_sys_notification_templates_tenant_id (tenant_id, template_id),
    CONSTRAINT ck_sys_notification_templates_active CHECK (is_active IN (0,1)),
    CONSTRAINT fk_sys_notification_templates_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_notification_templates_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_notification_templates_language FOREIGN KEY (language_code)
        REFERENCES sys_languages (language_code) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution or tenant notification templates per delivery channel and language';

CREATE TABLE sys_notifications (
    notification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    template_id BIGINT UNSIGNED NULL,
    notification_type VARCHAR(80) NOT NULL,
    subject VARCHAR(255) NULL,
    body TEXT NOT NULL,
    action_url VARCHAR(500) NULL,
    status ENUM('queued','sent','failed','read') NOT NULL DEFAULT 'queued',
    sent_at DATETIME(6) NULL,
    read_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (notification_id),
    KEY idx_sys_notifications_user_status (tenant_id, user_id, status, created_at),
    CONSTRAINT fk_sys_notifications_user FOREIGN KEY (tenant_id, user_id)
        REFERENCES auth_users (tenant_id, user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_notifications_template FOREIGN KEY (tenant_id, template_id)
        REFERENCES sys_notification_templates (tenant_id, template_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_notifications_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='User notification queue and read state';

CREATE TABLE sys_audit_logs (
    audit_log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    event_key VARCHAR(120) NOT NULL,
    module_key VARCHAR(80) NOT NULL,
    entity_type VARCHAR(100) NOT NULL,
    entity_id VARCHAR(100) NULL,
    request_id CHAR(36) NULL,
    ip_address VARBINARY(16) NULL,
    user_agent VARCHAR(500) NULL,
    before_data LONGTEXT NULL,
    after_data LONGTEXT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (audit_log_id),
    KEY idx_sys_audit_tenant_time (tenant_id, occurred_at),
    KEY idx_sys_audit_entity (tenant_id, institution_id, entity_type, entity_id, occurred_at),
    KEY idx_sys_audit_actor (tenant_id, actor_user_id, occurred_at),
    CONSTRAINT fk_sys_audit_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_audit_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_audit_actor FOREIGN KEY (tenant_id, actor_user_id)
        REFERENCES auth_users (tenant_id, user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only security and business audit trail; application must prevent update/delete';

CREATE TABLE sys_api_tokens (
    api_token_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    token_name VARCHAR(120) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    scopes LONGTEXT NULL,
    last_used_at DATETIME(6) NULL,
    expires_at DATETIME(6) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (api_token_id),
    UNIQUE KEY uq_sys_api_tokens_hash (token_hash),
    KEY idx_sys_api_tokens_user (tenant_id, user_id, expires_at, revoked_at),
    CONSTRAINT fk_sys_api_tokens_user FOREIGN KEY (tenant_id, user_id)
        REFERENCES auth_users (tenant_id, user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Hashed personal API tokens with explicit scopes and expiry';

CREATE TABLE sys_webhook_events (
    webhook_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    provider_key VARCHAR(80) NOT NULL,
    event_id VARCHAR(190) NOT NULL,
    event_type VARCHAR(120) NOT NULL,
    payload LONGTEXT NOT NULL,
    signature_valid TINYINT(1) NOT NULL DEFAULT 0,
    processing_status ENUM('received','processing','processed','failed','ignored') NOT NULL DEFAULT 'received',
    received_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    processed_at DATETIME(6) NULL,
    error_message TEXT NULL,
    PRIMARY KEY (webhook_event_id),
    UNIQUE KEY uq_sys_webhook_provider_event (tenant_id, provider_key, event_id),
    KEY idx_sys_webhook_status (tenant_id, processing_status, received_at),
    CONSTRAINT ck_sys_webhook_signature CHECK (signature_valid IN (0,1)),
    CONSTRAINT fk_sys_webhook_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Idempotent webhook inbox; signatures must be verified before processing';

CREATE TABLE sys_migrations (
    migration_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    migration_name VARCHAR(190) NOT NULL,
    checksum_sha256 CHAR(64) NOT NULL,
    batch_number INT UNSIGNED NOT NULL,
    executed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    execution_time_ms BIGINT UNSIGNED NULL,
    PRIMARY KEY (migration_id),
    UNIQUE KEY uq_sys_migrations_name (migration_name),
    KEY idx_sys_migrations_batch (batch_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Applied database migration registry';

CREATE TABLE sys_backup_logs (
    backup_log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NULL,
    backup_type ENUM('full','tenant','database','files','incremental') NOT NULL,
    storage_key VARCHAR(500) NULL,
    checksum_sha256 CHAR(64) NULL,
    status ENUM('started','completed','failed','verified') NOT NULL DEFAULT 'started',
    started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    completed_at DATETIME(6) NULL,
    size_bytes BIGINT UNSIGNED NULL,
    notes TEXT NULL,
    PRIMARY KEY (backup_log_id),
    KEY idx_sys_backup_logs_tenant_time (tenant_id, started_at, status),
    CONSTRAINT fk_sys_backup_logs_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Backup execution and verification history; backups stored outside public web root';

CREATE TABLE sys_cron_logs (
    cron_log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NULL,
    job_key VARCHAR(120) NOT NULL,
    status ENUM('started','completed','failed','skipped') NOT NULL DEFAULT 'started',
    started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    completed_at DATETIME(6) NULL,
    duration_ms BIGINT UNSIGNED NULL,
    output_summary TEXT NULL,
    error_summary TEXT NULL,
    PRIMARY KEY (cron_log_id),
    KEY idx_sys_cron_logs_job_time (job_key, started_at, status),
    KEY idx_sys_cron_logs_tenant_time (tenant_id, started_at),
    CONSTRAINT fk_sys_cron_logs_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Scheduled job execution telemetry';

INSERT INTO sys_languages (language_code, language_name, native_name, is_rtl, is_active)
VALUES
    ('en', 'English', 'English', 0, 1),
    ('gu', 'Gujarati', 'ગુજરાતી', 0, 1),
    ('hi', 'Hindi', 'हिन्दी', 0, 1)
ON DUPLICATE KEY UPDATE
    language_name = VALUES(language_name),
    native_name = VALUES(native_name),
    is_rtl = VALUES(is_rtl),
    is_active = VALUES(is_active);
