-- Education ERP
-- Migration: 001_create_platform_organization_auth
-- Target: MariaDB 10.11+
-- Engine: InnoDB | Charset: utf8mb4
--
-- IMPORTANT:
-- 1. Review this migration before running it.
-- 2. Run only on a new/disposable development database first.
-- 3. This script creates the Phase 0A tenant/organization/auth foundation only.
-- 4. It does not create or modify any live/production database.
-- 5. IDs are immutable; records are soft-deleted where applicable.
--
-- Scope model:
--   platform_tenants = customer / trust
--   org_institutions = school / college owned by a tenant
--   org_campuses = physical campus belonging to an institution
--   auth_user_institutions = institution membership
--   auth_user_campuses = optional selected-campus restriction
--   auth_tenant_user_roles = tenant-wide role assignments
--   auth_user_roles = institution-scoped role assignments

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE platform_tenants (
    tenant_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_code VARCHAR(40) NOT NULL,
    tenant_name VARCHAR(190) NOT NULL,
    tenant_slug VARCHAR(100) NOT NULL,
    contact_person VARCHAR(150) NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(40) NULL,
    status ENUM('active','suspended','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    PRIMARY KEY (tenant_id),
    UNIQUE KEY uq_platform_tenants_code (tenant_code),
    UNIQUE KEY uq_platform_tenants_slug (tenant_slug),
    KEY idx_platform_tenants_status (status),
    KEY idx_platform_tenants_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Customer accounts / educational trusts';

CREATE TABLE org_institutions (
    institution_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_code VARCHAR(40) NOT NULL,
    institution_name VARCHAR(190) NOT NULL,
    institution_type ENUM('school','college','other') NOT NULL,
    legal_name VARCHAR(190) NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(40) NULL,
    website VARCHAR(255) NULL,
    timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    default_language VARCHAR(10) NOT NULL DEFAULT 'en',
    status ENUM('active','inactive','suspended') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    PRIMARY KEY (institution_id),
    UNIQUE KEY uq_org_institutions_tenant_code (tenant_id, institution_code),
    UNIQUE KEY uq_org_institutions_tenant_id (tenant_id, institution_id),
    KEY idx_org_institutions_tenant_status (tenant_id, status),
    KEY idx_org_institutions_deleted_at (deleted_at),
    CONSTRAINT fk_org_institutions_tenant
        FOREIGN KEY (tenant_id) REFERENCES platform_tenants (tenant_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Schools, colleges, and other institutions owned by a tenant';

CREATE TABLE org_campuses (
    campus_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    campus_code VARCHAR(40) NOT NULL,
    campus_name VARCHAR(190) NOT NULL,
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
    deleted_at DATETIME(6) NULL,
    is_main_campus TINYINT(1) NOT NULL DEFAULT 0,
    main_campus_institution_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE WHEN is_main_campus = 1 AND deleted_at IS NULL THEN institution_id ELSE NULL END
        ) PERSISTENT,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (campus_id),
    UNIQUE KEY uq_org_campuses_institution_code (tenant_id, institution_id, campus_code),
    UNIQUE KEY uq_org_campuses_tenant_institution_campus (tenant_id, institution_id, campus_id),
    UNIQUE KEY uq_org_campuses_one_main (tenant_id, main_campus_institution_id),
    KEY idx_org_campuses_institution_status (tenant_id, institution_id, status),
    KEY idx_org_campuses_deleted_at (deleted_at),
    CONSTRAINT ck_org_campuses_main_flag CHECK (is_main_campus IN (0,1)),
    CONSTRAINT fk_org_campuses_institution
        FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Physical campuses belonging to an institution';

CREATE TABLE auth_users (
    user_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    username VARCHAR(100) NOT NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(40) NULL,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    middle_name VARCHAR(100) NULL,
    last_name VARCHAR(100) NULL,
    display_name VARCHAR(190) NULL,
    status ENUM('pending','active','inactive','locked') NOT NULL DEFAULT 'pending',
    last_login_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NULL,
    failed_login_count INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_auth_users_tenant_username (tenant_id, username),
    UNIQUE KEY uq_auth_users_tenant_email (tenant_id, email),
    UNIQUE KEY uq_auth_users_tenant_user (tenant_id, user_id),
    KEY idx_auth_users_tenant_status (tenant_id, status),
    KEY idx_auth_users_deleted_at (deleted_at),
    CONSTRAINT fk_auth_users_tenant
        FOREIGN KEY (tenant_id) REFERENCES platform_tenants (tenant_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Tenant-scoped user accounts; passwords are stored as hashes only';

CREATE TABLE auth_roles (
    role_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    role_key VARCHAR(80) NOT NULL,
    role_name VARCHAR(120) NOT NULL,
    role_scope ENUM('tenant','institution') NOT NULL,
    description VARCHAR(500) NULL,
    is_system_role TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    deleted_at DATETIME(6) NULL,
    PRIMARY KEY (role_id),
    UNIQUE KEY uq_auth_roles_tenant_key (tenant_id, role_key),
    UNIQUE KEY uq_auth_roles_tenant_role (tenant_id, role_id),
    UNIQUE KEY uq_auth_roles_tenant_role_scope (tenant_id, role_id, role_scope),
    KEY idx_auth_roles_tenant_scope_status (tenant_id, role_scope, status),
    CONSTRAINT ck_auth_roles_system_flag CHECK (is_system_role IN (0,1)),
    CONSTRAINT fk_auth_roles_tenant
        FOREIGN KEY (tenant_id) REFERENCES platform_tenants (tenant_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Tenant-owned role definitions; role_scope distinguishes tenant and institution roles';

CREATE TABLE auth_permissions (
    permission_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    permission_key VARCHAR(150) NOT NULL,
    module_key VARCHAR(80) NOT NULL,
    description VARCHAR(500) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (permission_id),
    UNIQUE KEY uq_auth_permissions_key (permission_key),
    KEY idx_auth_permissions_module_active (module_key, is_active),
    CONSTRAINT ck_auth_permissions_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Global catalogue of stable permission keys';

CREATE TABLE auth_role_permissions (
    tenant_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    permission_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tenant_id, role_id, permission_id),
    KEY idx_auth_role_permissions_permission (permission_id),
    CONSTRAINT fk_auth_role_permissions_role
        FOREIGN KEY (tenant_id, role_id)
        REFERENCES auth_roles (tenant_id, role_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auth_role_permissions_permission
        FOREIGN KEY (permission_id) REFERENCES auth_permissions (permission_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Permission grants attached to tenant-owned roles';

CREATE TABLE auth_user_institutions (
    user_institution_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    campus_access_mode ENUM('all','selected') NOT NULL DEFAULT 'all',
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    primary_user_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE WHEN is_primary = 1 THEN user_id ELSE NULL END
        ) PERSISTENT,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (user_institution_id),
    UNIQUE KEY uq_auth_user_institutions_membership (tenant_id, user_id, institution_id),
    UNIQUE KEY uq_auth_user_institutions_membership_ref (tenant_id, user_institution_id, institution_id),
    UNIQUE KEY uq_auth_user_institutions_one_primary (tenant_id, primary_user_id),
    KEY idx_auth_user_institutions_institution_status (tenant_id, institution_id, status),
    CONSTRAINT ck_auth_user_institutions_primary CHECK (is_primary IN (0,1)),
    CONSTRAINT fk_auth_user_institutions_user
        FOREIGN KEY (tenant_id, user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auth_user_institutions_institution
        FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution membership; campus access is either all campuses or an explicit selected set';

CREATE TABLE auth_user_campuses (
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_institution_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    campus_id BIGINT UNSIGNED NOT NULL,
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tenant_id, user_institution_id, campus_id),
    KEY idx_auth_user_campuses_campus (tenant_id, institution_id, campus_id),
    CONSTRAINT fk_auth_user_campuses_membership
        FOREIGN KEY (tenant_id, user_institution_id, institution_id)
        REFERENCES auth_user_institutions (tenant_id, user_institution_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auth_user_campuses_campus
        FOREIGN KEY (tenant_id, institution_id, campus_id)
        REFERENCES org_campuses (tenant_id, institution_id, campus_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Explicit campus grants for memberships whose campus_access_mode is selected';

CREATE TABLE auth_tenant_user_roles (
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    role_scope ENUM('tenant','institution') NOT NULL DEFAULT 'tenant',
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    assigned_by_user_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (tenant_id, user_id, role_id),
    CONSTRAINT ck_auth_tenant_user_roles_scope CHECK (role_scope = 'tenant'),
    KEY idx_auth_tenant_user_roles_role (tenant_id, role_id),
    KEY idx_auth_tenant_user_roles_assigned_by (tenant_id, assigned_by_user_id),
    CONSTRAINT fk_auth_tenant_user_roles_user
        FOREIGN KEY (tenant_id, user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auth_tenant_user_roles_role
        FOREIGN KEY (tenant_id, role_id, role_scope)
        REFERENCES auth_roles (tenant_id, role_id, role_scope)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auth_tenant_user_roles_assigner
        FOREIGN KEY (tenant_id, assigned_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Tenant-wide role assignments, including tenant administrators';

CREATE TABLE auth_user_roles (
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    role_scope ENUM('tenant','institution') NOT NULL DEFAULT 'institution',
    assigned_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    assigned_by_user_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (tenant_id, user_id, institution_id, role_id),
    CONSTRAINT ck_auth_user_roles_scope CHECK (role_scope = 'institution'),
    KEY idx_auth_user_roles_role (tenant_id, role_id),
    KEY idx_auth_user_roles_assigned_by (tenant_id, assigned_by_user_id),
    CONSTRAINT fk_auth_user_roles_membership
        FOREIGN KEY (tenant_id, user_id, institution_id)
        REFERENCES auth_user_institutions (tenant_id, user_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auth_user_roles_role
        FOREIGN KEY (tenant_id, role_id, role_scope)
        REFERENCES auth_roles (tenant_id, role_id, role_scope)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auth_user_roles_assigner
        FOREIGN KEY (tenant_id, assigned_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped role assignments; user must first have institution membership';

-- Permission catalogue seed. This is safe to re-run because permission_key is unique.
INSERT INTO auth_permissions (permission_key, module_key, description) VALUES
('platform.tenant.view', 'platform', 'View tenant configuration'),
('platform.tenant.manage', 'platform', 'Manage tenant configuration and tenant-wide settings'),
('organization.institution.view', 'institution', 'View institutions'),
('organization.institution.manage', 'institution', 'Create and manage institutions'),
('organization.campus.view', 'institution', 'View campuses'),
('organization.campus.manage', 'institution', 'Create and manage campuses'),
('auth.user.view', 'users', 'View user accounts'),
('auth.user.manage', 'users', 'Create and manage user accounts'),
('auth.role.view', 'users', 'View roles and permissions'),
('auth.role.manage', 'users', 'Create roles and manage permission grants'),
('admission.inquiry.view', 'admissions', 'View admission inquiries'),
('admission.inquiry.create', 'admissions', 'Create admission inquiries'),
('admission.inquiry.edit', 'admissions', 'Edit admission inquiries'),
('admission.application.view', 'admissions', 'View admission applications'),
('admission.application.approve', 'admissions', 'Approve admission applications'),
('student.profile.view', 'students', 'View student profiles'),
('student.profile.edit', 'students', 'Create and edit student profiles'),
('fees.payment.collect', 'fees', 'Collect student fee payments'),
('reports.admission.view', 'reports', 'View admission reports')
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description);

-- End of migration 001.
