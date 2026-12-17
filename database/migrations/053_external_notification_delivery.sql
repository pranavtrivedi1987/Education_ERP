-- Education ERP
-- Migration: 053_external_notification_delivery
-- Adds consent-controlled external notification preferences and an encrypted, retryable delivery outbox.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE sys_notifications
    ADD UNIQUE KEY uq_sys_notifications_tenant_notification (tenant_id,notification_id);

CREATE TABLE sys_notification_channel_preferences (
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    channel ENUM('email','sms','whatsapp') NOT NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 0,
    consented_at DATETIME(6) NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tenant_id,institution_id,user_id,channel),
    KEY idx_sys_notification_preferences_enabled (tenant_id,institution_id,channel,is_enabled),
    CONSTRAINT ck_sys_notification_preferences_enabled CHECK (is_enabled IN (0,1)),
    CONSTRAINT fk_sys_notification_preferences_membership FOREIGN KEY (tenant_id,user_id,institution_id)
        REFERENCES auth_user_institutions (tenant_id,user_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Per-institution user consent for external notification channels; disabled by default';

CREATE TABLE sys_notification_deliveries (
    delivery_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    notification_id BIGINT UNSIGNED NOT NULL,
    channel ENUM('email','sms','whatsapp') NOT NULL,
    recipient_ciphertext VARBINARY(1024) NOT NULL,
    recipient_hash CHAR(64) NOT NULL,
    status ENUM('queued','processing','sent','failed') NOT NULL DEFAULT 'queued',
    attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5,
    next_attempt_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    locked_until DATETIME(6) NULL,
    provider_message_id VARCHAR(190) NULL,
    last_http_status SMALLINT UNSIGNED NULL,
    last_error VARCHAR(500) NULL,
    sent_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (delivery_id),
    UNIQUE KEY uq_sys_notification_delivery_channel (tenant_id,notification_id,channel),
    KEY idx_sys_notification_delivery_queue (status,next_attempt_at,locked_until,delivery_id),
    KEY idx_sys_notification_delivery_tenant (tenant_id,status,created_at),
    CONSTRAINT ck_sys_notification_delivery_attempts CHECK (attempt_count <= max_attempts AND max_attempts BETWEEN 1 AND 10),
    CONSTRAINT fk_sys_notification_delivery_notification FOREIGN KEY (tenant_id,notification_id)
        REFERENCES sys_notifications (tenant_id,notification_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Encrypted recipient outbox with bounded retries and provider delivery receipts';
