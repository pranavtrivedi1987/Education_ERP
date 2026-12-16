-- Education ERP
-- Migration: 010_admission_document_permissions
-- Adds institution-scoped permissions for private admission document handling.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

INSERT INTO auth_permissions (permission_key, module_key, description, is_active)
VALUES
    ('admission.document.view', 'admissions', 'View admission document metadata and verification history', 1),
    ('admission.document.upload', 'admissions', 'Upload private admission application documents', 1),
    ('admission.document.verify', 'admissions', 'Verify admission documents and request resubmission', 1),
    ('admission.document.download', 'admissions', 'Download security-cleared admission documents', 1)
ON DUPLICATE KEY UPDATE
    module_key = VALUES(module_key),
    description = VALUES(description),
    is_active = VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id, role_id, permission_id)
SELECT r.tenant_id, r.role_id, p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p
    ON p.permission_key IN (
        'admission.document.view',
        'admission.document.upload',
        'admission.document.verify',
        'admission.document.download'
    )
WHERE r.role_key IN ('tenant_admin', 'institution_admin')
  AND r.is_system_role = 1
  AND r.status = 'active'
  AND r.deleted_at IS NULL;
