-- Education ERP
-- Migration: 002_platform_tenant_settings_and_auth_security
-- Target: MariaDB 10.11+
-- Depends on: 001_create_platform_organization_auth.sql
-- This migration extends the independent white-label ERP foundation.
-- Run only after migration 001 on a fresh disposable development database.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE platform_domains (
    domain_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    domain_name VARCHAR(253) NOT NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    verification_status ENUM('pending','verified','failed') NOT NULL DEFAULT 'pending',
    verified_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (domain_id),
    UNIQUE KEY uq_platform_domains_domain (domain_name),
    UNIQUE KEY uq_platform_domains_tenant_domain (tenant_id, domain_id),
    KEY idx_platform_domains_tenant_status (tenant_id, verification_status),
    CONSTRAINT ck_platform_domains_primary CHECK (is_primary IN (0,1)),
    CONSTRAINT fk_platform_domains_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Verified hostnames mapped to customer tenants';

CREATE TABLE platform_plans (
    plan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    plan_code VARCHAR(60) NOT NULL,
    plan_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    billing_interval ENUM('monthly','quarterly','yearly','one_time','custom') NOT NULL DEFAULT 'yearly',
    base_price DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    trial_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (plan_id),
    UNIQUE KEY uq_platform_plans_code (plan_code),
    KEY idx_platform_plans_active (is_active),
    CONSTRAINT ck_platform_plans_price CHECK (base_price >= 0),
    CONSTRAINT ck_platform_plans_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Commercial subscription plans; pricing is configurable';

CREATE TABLE platform_modules (
    module_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    module_key VARCHAR(80) NOT NULL,
    module_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    is_core TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (module_id),
    UNIQUE KEY uq_platform_modules_key (module_key),
    CONSTRAINT ck_platform_modules_core CHECK (is_core IN (0,1)),
    CONSTRAINT ck_platform_modules_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Independently configurable and licensable ERP modules';

CREATE TABLE platform_plan_modules (
    plan_id BIGINT UNSIGNED NOT NULL,
    module_id BIGINT UNSIGNED NOT NULL,
    is_included TINYINT(1) NOT NULL DEFAULT 1,
    usage_limit BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (plan_id, module_id),
    CONSTRAINT ck_platform_plan_modules_included CHECK (is_included IN (0,1)),
    CONSTRAINT fk_platform_plan_modules_plan FOREIGN KEY (plan_id)
        REFERENCES platform_plans (plan_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_platform_plan_modules_module FOREIGN KEY (module_id)
        REFERENCES platform_modules (module_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Module entitlements included in each commercial plan';

CREATE TABLE platform_subscriptions (
    subscription_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    status ENUM('trialing','active','past_due','suspended','cancelled','expired') NOT NULL DEFAULT 'trialing',
    starts_at DATETIME(6) NOT NULL,
    trial_ends_at DATETIME(6) NULL,
    current_period_starts_at DATETIME(6) NULL,
    current_period_ends_at DATETIME(6) NULL,
    cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
    cancelled_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (subscription_id),
    UNIQUE KEY uq_platform_subscriptions_tenant_subscription (tenant_id, subscription_id),
    KEY idx_platform_subscriptions_tenant_status (tenant_id, status),
    KEY idx_platform_subscriptions_period (status, current_period_ends_at),
    CONSTRAINT ck_platform_subscriptions_cancel CHECK (cancel_at_period_end IN (0,1)),
    CONSTRAINT fk_platform_subscriptions_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_platform_subscriptions_plan FOREIGN KEY (plan_id)
        REFERENCES platform_plans (plan_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Tenant subscription history; expiry never deletes tenant data';

CREATE TABLE platform_licenses (
    license_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NULL,
    license_key_hash CHAR(64) NOT NULL,
    license_type ENUM('subscription','perpetual','trial','enterprise') NOT NULL DEFAULT 'subscription',
    status ENUM('pending','active','suspended','revoked','expired') NOT NULL DEFAULT 'pending',
    issued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    starts_at DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NULL,
    last_validated_at DATETIME(6) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (license_id),
    UNIQUE KEY uq_platform_licenses_key_hash (license_key_hash),
    UNIQUE KEY uq_platform_licenses_tenant_license (tenant_id, license_id),
    KEY idx_platform_licenses_tenant_status (tenant_id, status, expires_at),
    CONSTRAINT fk_platform_licenses_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_platform_licenses_subscription FOREIGN KEY (tenant_id, subscription_id)
        REFERENCES platform_subscriptions (tenant_id, subscription_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Hashed license credentials and entitlement period; no customer data deletion';

CREATE TABLE platform_tenant_modules (
    tenant_id BIGINT UNSIGNED NOT NULL,
    module_id BIGINT UNSIGNED NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    enabled_at DATETIME(6) NULL,
    disabled_at DATETIME(6) NULL,
    source ENUM('plan','manual','trial','enterprise') NOT NULL DEFAULT 'plan',
    PRIMARY KEY (tenant_id, module_id),
    KEY idx_platform_tenant_modules_enabled (tenant_id, enabled),
    CONSTRAINT ck_platform_tenant_modules_enabled CHECK (enabled IN (0,1)),
    CONSTRAINT fk_platform_tenant_modules_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_platform_tenant_modules_module FOREIGN KEY (module_id)
        REFERENCES platform_modules (module_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Effective module entitlements for each tenant';

CREATE TABLE org_institution_profiles (
    profile_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    short_name VARCHAR(80) NULL,
    legal_name VARCHAR(190) NULL,
    registration_number VARCHAR(100) NULL,
    board_or_university VARCHAR(190) NULL,
    address_line_1 VARCHAR(190) NULL,
    address_line_2 VARCHAR(190) NULL,
    area VARCHAR(120) NULL,
    city VARCHAR(120) NULL,
    district VARCHAR(120) NULL,
    state_region VARCHAR(120) NULL,
    postal_code VARCHAR(20) NULL,
    country_code CHAR(2) NOT NULL DEFAULT 'IN',
    phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    website VARCHAR(255) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (profile_id),
    UNIQUE KEY uq_org_institution_profiles_institution (tenant_id, institution_id),
    CONSTRAINT fk_org_institution_profiles_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution legal, contact, and address profile';

CREATE TABLE org_institution_settings (
    setting_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    setting_key VARCHAR(120) NOT NULL,
    setting_value LONGTEXT NULL,
    value_type ENUM('string','number','boolean','json','date') NOT NULL DEFAULT 'string',
    is_sensitive TINYINT(1) NOT NULL DEFAULT 0,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (setting_id),
    UNIQUE KEY uq_org_institution_settings_key (tenant_id, institution_id, setting_key),
    KEY idx_org_institution_settings_sensitive (tenant_id, is_sensitive),
    CONSTRAINT ck_org_institution_settings_sensitive CHECK (is_sensitive IN (0,1)),
    CONSTRAINT fk_org_institution_settings_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_org_institution_settings_updated_by FOREIGN KEY (tenant_id, updated_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Typed institution configuration; secrets must be encrypted by application services';

CREATE TABLE org_institution_branding (
    branding_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    product_name VARCHAR(120) NULL,
    institution_display_name VARCHAR(190) NULL,
    logo_storage_key VARCHAR(500) NULL,
    favicon_storage_key VARCHAR(500) NULL,
    primary_color CHAR(7) NULL,
    secondary_color CHAR(7) NULL,
    accent_color CHAR(7) NULL,
    custom_css_storage_key VARCHAR(500) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (branding_id),
    UNIQUE KEY uq_org_institution_branding_institution (tenant_id, institution_id),
    CONSTRAINT ck_org_institution_branding_active CHECK (is_active IN (0,1)),
    CONSTRAINT fk_org_institution_branding_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='White-label product and institution appearance configuration';

CREATE TABLE auth_user_sessions (
    session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    session_token_hash CHAR(64) NOT NULL,
    ip_address VARBINARY(16) NULL,
    user_agent VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_activity_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    PRIMARY KEY (session_id),
    UNIQUE KEY uq_auth_user_sessions_token (session_token_hash),
    KEY idx_auth_user_sessions_user_expiry (tenant_id, user_id, expires_at),
    CONSTRAINT fk_auth_user_sessions_user FOREIGN KEY (tenant_id, user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Server-side sessions; only a cryptographic token hash is stored';

CREATE TABLE auth_login_attempts (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NULL,
    identifier_hash CHAR(64) NOT NULL,
    ip_address VARBINARY(16) NULL,
    was_successful TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    failure_reason VARCHAR(80) NULL,
    PRIMARY KEY (attempt_id),
    KEY idx_auth_login_attempts_identifier_time (identifier_hash, attempted_at),
    KEY idx_auth_login_attempts_ip_time (ip_address, attempted_at),
    KEY idx_auth_login_attempts_tenant_time (tenant_id, attempted_at),
    CONSTRAINT ck_auth_login_attempts_success CHECK (was_successful IN (0,1)),
    CONSTRAINT fk_auth_login_attempts_tenant FOREIGN KEY (tenant_id)
        REFERENCES platform_tenants (tenant_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Rate-limit and security telemetry; identifier values are hashed';

CREATE TABLE auth_password_resets (
    reset_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    used_at DATETIME(6) NULL,
    request_ip VARBINARY(16) NULL,
    PRIMARY KEY (reset_id),
    UNIQUE KEY uq_auth_password_resets_token (token_hash),
    KEY idx_auth_password_resets_user_expiry (tenant_id, user_id, expires_at),
    CONSTRAINT fk_auth_password_resets_user FOREIGN KEY (tenant_id, user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Single-use password reset tokens stored only as hashes';

INSERT INTO platform_modules (module_key, module_name, description, is_core, is_active)
VALUES
    ('platform', 'Platform', 'Tenant provisioning and platform administration', 1, 1),
    ('institution', 'Institution Management', 'Institutions, campuses, settings, and branding', 1, 1),
    ('users', 'User Management', 'Users, roles, permissions, and access assignments', 1, 1),
    ('academics', 'Academic Foundation', 'Academic years, programs, classes, and offerings', 1, 1),
    ('admissions', 'Admission Management', 'Inquiry-to-enrollment workflow', 0, 1),
    ('students', 'Student Management', 'Central student identity and enrollment history', 0, 1),
    ('fees', 'Fees Management', 'Fee structures, demands, receipts, and concessions', 0, 1),
    ('attendance', 'Attendance', 'Student and staff attendance', 0, 1),
    ('examinations', 'Examinations', 'Assessments, examinations, results, and grading', 0, 1),
    ('hr', 'Human Resources', 'Staff, HR, and payroll', 0, 1),
    ('library', 'Library', 'Library catalog and circulation', 0, 1),
    ('transport', 'Transport', 'Routes, vehicles, and student transport', 0, 1),
    ('inventory', 'Inventory', 'Inventory and procurement', 0, 1),
    ('reports', 'Reports and Analytics', 'Operational reports and dashboards', 0, 1)
ON DUPLICATE KEY UPDATE
    module_name = VALUES(module_name),
    description = VALUES(description),
    is_core = VALUES(is_core),
    is_active = VALUES(is_active);
