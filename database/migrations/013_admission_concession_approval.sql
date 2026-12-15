-- Education ERP
-- Migration: 013_admission_concession_approval
-- Adds controlled admission fee concession requests and decision history.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE fin_concession_requests (
    concession_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    fee_demand_id BIGINT UNSIGNED NOT NULL,
    request_number VARCHAR(70) NOT NULL,
    calculation_type ENUM('fixed','percentage') NOT NULL,
    requested_value DECIMAL(13,2) NOT NULL,
    approved_amount DECIMAL(13,2) NULL,
    reason TEXT NOT NULL,
    status ENUM('requested','approved','rejected') NOT NULL DEFAULT 'requested',
    requested_by_user_id BIGINT UNSIGNED NOT NULL,
    decided_by_user_id BIGINT UNSIGNED NULL,
    decision_notes TEXT NULL,
    requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_at DATETIME(6) NULL,
    PRIMARY KEY (concession_request_id),
    UNIQUE KEY uq_fin_concession_requests_number (tenant_id, institution_id, request_number),
    UNIQUE KEY uq_fin_concession_requests_scope (tenant_id, institution_id, concession_request_id),
    KEY idx_fin_concession_requests_demand (tenant_id, institution_id, fee_demand_id, status),
    CONSTRAINT ck_fin_concession_requests_value CHECK (requested_value > 0 AND (calculation_type <> 'percentage' OR requested_value <= 100)),
    CONSTRAINT ck_fin_concession_requests_approved CHECK (approved_amount IS NULL OR approved_amount >= 0),
    CONSTRAINT fk_fin_concession_requests_demand FOREIGN KEY (tenant_id, institution_id, fee_demand_id)
        REFERENCES fin_fee_demands (tenant_id, institution_id, fee_demand_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_concession_requests_requester FOREIGN KEY (tenant_id, requested_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_concession_requests_decider FOREIGN KEY (tenant_id, decided_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Approval workflow for fixed or percentage admission fee concessions';

CREATE TABLE fin_concession_history (
    concession_history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    concession_request_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    event_key ENUM('requested','approved','rejected') NOT NULL,
    old_status VARCHAR(24) NULL,
    new_status VARCHAR(24) NOT NULL,
    comments TEXT NULL,
    approved_amount DECIMAL(13,2) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (concession_history_id),
    KEY idx_fin_concession_history_request (tenant_id, institution_id, concession_request_id, created_at),
    CONSTRAINT fk_fin_concession_history_request FOREIGN KEY (tenant_id, institution_id, concession_request_id)
        REFERENCES fin_concession_requests (tenant_id, institution_id, concession_request_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_concession_history_actor FOREIGN KEY (tenant_id, actor_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only audit events for admission fee concession decisions';

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('admission.concession.view', 'admissions', 'View admission fee concession requests and history', 1),
    ('admission.concession.request', 'admissions', 'Request fixed or percentage admission fee concessions', 1),
    ('admission.concession.approve', 'admissions', 'Approve or reject admission fee concession requests', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN (
        'admission.concession.view',
        'admission.concession.request',
        'admission.concession.approve'
    )
WHERE r.role_key IN ('tenant_admin', 'institution_admin')
  AND r.is_system_role = 1
  AND r.status = 'active'
  AND r.deleted_at IS NULL;
