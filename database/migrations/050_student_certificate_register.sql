-- Education ERP
-- Migration: 050_student_certificate_register
-- Adds an institution-scoped, append-only student certificate register.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE stu_student_certificates (
    certificate_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    certificate_number VARCHAR(80) NOT NULL,
    certificate_type ENUM('bonafide','study','character','transfer') NOT NULL,
    purpose VARCHAR(500) NOT NULL,
    issue_date DATE NOT NULL,
    issued_by_user_id BIGINT UNSIGNED NOT NULL,
    revoked_at DATETIME(6) NULL,
    revoked_by_user_id BIGINT UNSIGNED NULL,
    revocation_reason VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (certificate_id),
    UNIQUE KEY uq_stu_certificates_number (tenant_id,institution_id,certificate_number),
    UNIQUE KEY uq_stu_certificates_scope (tenant_id,institution_id,certificate_id),
    KEY idx_stu_certificates_student (tenant_id,institution_id,student_id,issue_date),
    CONSTRAINT ck_stu_certificates_revocation CHECK (
        (revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL)
        OR (revoked_at IS NOT NULL AND revoked_by_user_id IS NOT NULL AND revocation_reason IS NOT NULL)
    ),
    CONSTRAINT fk_stu_certificates_student FOREIGN KEY (tenant_id,student_id)
        REFERENCES stu_students (tenant_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_certificates_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_certificates_issuer FOREIGN KEY (tenant_id,issued_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_certificates_revoker FOREIGN KEY (tenant_id,revoked_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_stu_certificates_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES platform_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped issued student certificates; revocation is retained for audit';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('student.certificates.view','students','View issued student certificates and printable copies',1),
    ('student.certificates.issue','students','Issue and print institution-scoped student certificates',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('student.certificates.view','student.certificates.issue')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
