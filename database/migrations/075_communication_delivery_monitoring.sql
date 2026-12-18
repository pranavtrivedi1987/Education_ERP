-- Education ERP
-- Migration: 075_communication_delivery_monitoring
-- Adds immutable per-attempt delivery history and institution-scoped monitoring/retry permissions.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE sys_notification_deliveries
    ADD UNIQUE KEY uq_sys_notification_deliveries_tenant_id (tenant_id,delivery_id);

CREATE TABLE sys_notification_delivery_attempts (
    delivery_attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    delivery_id BIGINT UNSIGNED NOT NULL,
    attempt_number TINYINT UNSIGNED NOT NULL,
    status ENUM('processing','sent','failed','cancelled') NOT NULL,
    http_status SMALLINT UNSIGNED NULL,
    provider_message_id VARCHAR(190) NULL,
    error_message VARCHAR(500) NULL,
    started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    finished_at DATETIME(6) NULL,
    PRIMARY KEY (delivery_attempt_id),
    UNIQUE KEY uq_sys_delivery_attempt_number (tenant_id,delivery_id,attempt_number),
    KEY idx_sys_delivery_attempt_history (tenant_id,delivery_id,started_at),
    KEY idx_sys_delivery_attempt_status (tenant_id,status,started_at),
    CONSTRAINT ck_sys_delivery_attempt_finish CHECK (
        (status='processing' AND finished_at IS NULL)
        OR (status<>'processing' AND finished_at IS NOT NULL)
    ),
    CONSTRAINT fk_sys_delivery_attempt_delivery FOREIGN KEY (tenant_id,delivery_id)
        REFERENCES sys_notification_deliveries (tenant_id,delivery_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only provider attempt history for external notification delivery';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('notifications.delivery.view','communications','View institution external notification delivery monitoring and attempt history',1),
    ('notifications.delivery.retry','communications','Manually retry failed institution notification deliveries',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('notifications.delivery.view','notifications.delivery.retry')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
