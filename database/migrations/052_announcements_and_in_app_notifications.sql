-- Education ERP
-- Migration: 052_announcements_and_in_app_notifications
-- Adds institution-scoped announcements and recipient-linked in-app notification history.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE sys_announcements (
    announcement_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    body TEXT NOT NULL,
    priority ENUM('normal','important','urgent') NOT NULL DEFAULT 'normal',
    status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    expires_at DATETIME(6) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    published_at DATETIME(6) NULL,
    archived_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (announcement_id),
    UNIQUE KEY uq_sys_announcements_tenant_institution_id (tenant_id,institution_id,announcement_id),
    KEY idx_sys_announcements_status (tenant_id,institution_id,status,created_at),
    CONSTRAINT fk_sys_announcements_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_sys_announcements_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped announcement drafts and published notices';

ALTER TABLE sys_notifications
    ADD COLUMN announcement_id BIGINT UNSIGNED NULL AFTER template_id,
    ADD UNIQUE KEY uq_sys_notifications_announcement_recipient (tenant_id,announcement_id,user_id),
    ADD KEY idx_sys_notifications_institution_user (tenant_id,institution_id,user_id,created_at),
    ADD CONSTRAINT fk_sys_notifications_announcement FOREIGN KEY (tenant_id,institution_id,announcement_id)
        REFERENCES sys_announcements (tenant_id,institution_id,announcement_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('announcements.manage','communications','Create, publish, and archive institution announcements',1),
    ('announcements.view','communications','View institution announcement registers and delivery totals',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('announcements.manage','announcements.view')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
