-- Education ERP
-- Migration: 019_student_parent_portal
-- Target: MariaDB 10.11+
-- Depends on migrations 001-018.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE portal_account_links (
    portal_account_link_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    link_type ENUM('student','guardian') NOT NULL,
    guardian_id BIGINT UNSIGNED NULL,
    status ENUM('active','revoked') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_at DATETIME(6) NULL,
    PRIMARY KEY (portal_account_link_id),
    UNIQUE KEY uq_portal_account_link (tenant_id,institution_id,user_id,student_id,link_type),
    KEY idx_portal_student_links (tenant_id,institution_id,student_id,status),
    KEY idx_portal_user_links (tenant_id,institution_id,user_id,status),
    CONSTRAINT ck_portal_link_guardian CHECK (
        (link_type='student' AND guardian_id IS NULL) OR
        (link_type='guardian' AND guardian_id IS NOT NULL)
    ),
    CONSTRAINT fk_portal_link_membership FOREIGN KEY (tenant_id,user_id,institution_id)
        REFERENCES auth_user_institutions (tenant_id,user_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_portal_link_student FOREIGN KEY (tenant_id,student_id)
        REFERENCES stu_students (tenant_id,student_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_portal_link_guardian FOREIGN KEY (tenant_id,student_id,guardian_id)
        REFERENCES stu_student_guardians (tenant_id,student_id,guardian_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_portal_link_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_portal_link_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Explicit institution-scoped mapping from authenticated accounts to student/guardian identities';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('portal.links.manage','students','Link and revoke student/guardian portal accounts',1)
ON DUPLICATE KEY UPDATE
    module_key=VALUES(module_key),
    description=VALUES(description),
    is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='portal.links.manage'
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
