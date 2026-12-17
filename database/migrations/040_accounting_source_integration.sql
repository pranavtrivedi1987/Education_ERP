-- Education ERP
-- Migration: 040_accounting_source_integration
-- Institution-scoped source mappings and idempotent source references for automated postings.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE acc_journals
 ADD COLUMN source_key VARCHAR(40) NULL AFTER narration,
 ADD COLUMN source_id BIGINT UNSIGNED NULL AFTER source_key,
 ADD UNIQUE KEY uq_acc_journal_source(tenant_id,institution_id,source_key,source_id),
 ADD KEY idx_acc_journal_source_lookup(tenant_id,institution_id,source_key,source_id);

CREATE TABLE acc_source_mappings (
 mapping_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 source_key VARCHAR(40) NOT NULL,
 debit_account_id BIGINT UNSIGNED NOT NULL,
 credit_account_id BIGINT UNSIGNED NOT NULL,
 status ENUM('active','inactive') NOT NULL DEFAULT 'active',
 created_by_user_id BIGINT UNSIGNED NOT NULL,
 updated_by_user_id BIGINT UNSIGNED NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
 PRIMARY KEY(mapping_id),
 UNIQUE KEY uq_acc_source_mapping(tenant_id,institution_id,source_key),
 UNIQUE KEY uq_acc_source_mapping_scope(tenant_id,institution_id,mapping_id),
 KEY idx_acc_source_mapping_accounts(tenant_id,institution_id,debit_account_id,credit_account_id,status),
 CONSTRAINT ck_acc_source_mapping_distinct_accounts CHECK(debit_account_id<>credit_account_id),
 CONSTRAINT fk_acc_source_mapping_institution FOREIGN KEY(tenant_id,institution_id)
  REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_source_mapping_debit FOREIGN KEY(tenant_id,institution_id,debit_account_id)
  REFERENCES acc_accounts(tenant_id,institution_id,account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_source_mapping_credit FOREIGN KEY(tenant_id,institution_id,credit_account_id)
  REFERENCES acc_accounts(tenant_id,institution_id,account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_source_mapping_creator FOREIGN KEY(tenant_id,created_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_source_mapping_updater FOREIGN KEY(tenant_id,updated_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_source_events (
 event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 source_key VARCHAR(40) NOT NULL,
 source_id BIGINT UNSIGNED NOT NULL,
 event_date DATE NOT NULL,
 narration VARCHAR(500) NOT NULL,
 amount DECIMAL(14,2) NOT NULL,
 currency_code CHAR(3) NOT NULL DEFAULT 'INR',
 status ENUM('pending','posted') NOT NULL DEFAULT 'pending',
 journal_id BIGINT UNSIGNED NULL,
 created_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 posted_at DATETIME(6) NULL,
 PRIMARY KEY(event_id),
 UNIQUE KEY uq_acc_source_event(tenant_id,institution_id,source_key,source_id),
 UNIQUE KEY uq_acc_source_event_scope(tenant_id,institution_id,event_id),
 KEY idx_acc_source_event_pending(tenant_id,institution_id,status,event_date,event_id),
 CONSTRAINT ck_acc_source_event_amount CHECK(amount>0),
 CONSTRAINT fk_acc_source_event_institution FOREIGN KEY(tenant_id,institution_id)
  REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_source_event_journal FOREIGN KEY(tenant_id,institution_id,journal_id)
  REFERENCES acc_journals(tenant_id,institution_id,journal_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_acc_source_event_creator FOREIGN KEY(tenant_id,created_by_user_id)
  REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions(permission_key,module_key,description,is_active) VALUES
('accounting.mappings.manage','fees','Configure institution source-to-ledger account mappings',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions(tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='accounting.mappings.manage'
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
