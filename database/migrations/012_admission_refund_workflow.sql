-- Education ERP
-- Migration: 012_admission_refund_workflow
-- Adds approval metadata and immutable events for admission payment refunds.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE fin_refunds
    ADD COLUMN approved_by_user_id BIGINT UNSIGNED NULL AFTER requested_by_user_id,
    ADD COLUMN decision_notes TEXT NULL AFTER reason,
    ADD COLUMN updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    ADD UNIQUE KEY uq_fin_refunds_external_reference (tenant_id, institution_id, external_reference),
    ADD CONSTRAINT fk_fin_refunds_approved_by
        FOREIGN KEY (tenant_id, approved_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

CREATE TABLE fin_refund_history (
    refund_history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    refund_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    event_key ENUM('requested','approved','rejected','processed','cancelled') NOT NULL,
    old_status VARCHAR(24) NULL,
    new_status VARCHAR(24) NOT NULL,
    comments TEXT NULL,
    external_reference VARCHAR(190) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (refund_history_id),
    KEY idx_fin_refund_history_refund (tenant_id, institution_id, refund_id, created_at),
    CONSTRAINT fk_fin_refund_history_refund
        FOREIGN KEY (tenant_id, institution_id, refund_id)
        REFERENCES fin_refunds (tenant_id, institution_id, refund_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_refund_history_actor
        FOREIGN KEY (tenant_id, actor_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only audit history for admission payment refund workflow';

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('admission.refund.view', 'admissions', 'View admission payment refunds and refund history', 1),
    ('admission.refund.request', 'admissions', 'Request refunds against posted admission payments', 1),
    ('admission.refund.approve', 'admissions', 'Approve or reject admission payment refund requests', 1),
    ('admission.refund.process', 'admissions', 'Record completed admission payment refunds', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN (
        'admission.refund.view',
        'admission.refund.request',
        'admission.refund.approve',
        'admission.refund.process'
    )
WHERE r.role_key IN ('tenant_admin', 'institution_admin')
  AND r.is_system_role = 1
  AND r.status = 'active'
  AND r.deleted_at IS NULL;
