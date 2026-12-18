-- Education ERP
-- Migration: 066_gst_return_workpapers
-- Institution-scoped monthly GST return workpapers with outward supply lines and immutable filing metadata.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE fin_gst_returns (
    gst_return_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    gstin CHAR(15) NOT NULL,
    financial_year CHAR(7) NOT NULL,
    tax_period_month TINYINT UNSIGNED NOT NULL,
    return_type ENUM('GSTR1','GSTR3B') NOT NULL,
    status ENUM('draft','reviewed','filed') NOT NULL DEFAULT 'draft',
    filing_arn VARCHAR(30) NULL,
    filed_on DATE NULL,
    payment_reference VARCHAR(100) NULL,
    tax_paid_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    prepared_by_user_id BIGINT UNSIGNED NOT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    filed_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (gst_return_id),
    UNIQUE KEY uq_fin_gst_return_scope (tenant_id,institution_id,gst_return_id),
    UNIQUE KEY uq_fin_gst_return_period (tenant_id,institution_id,gstin,financial_year,tax_period_month,return_type),
    KEY idx_fin_gst_return_status (tenant_id,institution_id,status,financial_year,tax_period_month),
    CONSTRAINT ck_fin_gst_return_gstin CHECK (gstin REGEXP '^[0-9A-Z]{15}$'),
    CONSTRAINT ck_fin_gst_return_year CHECK (financial_year REGEXP '^[0-9]{4}-[0-9]{2}$'),
    CONSTRAINT ck_fin_gst_return_month CHECK (tax_period_month BETWEEN 1 AND 12),
    CONSTRAINT ck_fin_gst_return_filing CHECK (
        (status <> 'filed' AND filing_arn IS NULL AND filed_on IS NULL AND filed_by_user_id IS NULL)
        OR (status = 'filed' AND filing_arn IS NOT NULL AND filed_on IS NOT NULL AND filed_by_user_id IS NOT NULL)
    ),
    CONSTRAINT ck_fin_gst_return_paid CHECK (tax_paid_amount >= 0),
    CONSTRAINT fk_fin_gst_return_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_gst_return_preparer FOREIGN KEY (tenant_id,prepared_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_gst_return_reviewer FOREIGN KEY (tenant_id,reviewed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_gst_return_filer FOREIGN KEY (tenant_id,filed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Monthly GST return workpapers and filing references';

CREATE TABLE fin_gst_outward_supply_lines (
    gst_outward_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    gst_return_id BIGINT UNSIGNED NOT NULL,
    supply_category ENUM('b2b','b2c','export','exempt','nil_rated','non_gst','credit_note','debit_note') NOT NULL,
    place_of_supply_state_code CHAR(2) NULL,
    tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    taxable_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    cgst_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    sgst_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    igst_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (gst_outward_line_id),
    UNIQUE KEY uq_fin_gst_outward_scope (tenant_id,institution_id,gst_outward_line_id),
    KEY idx_fin_gst_outward_return (tenant_id,institution_id,gst_return_id,supply_category),
    CONSTRAINT ck_fin_gst_outward_state CHECK (place_of_supply_state_code IS NULL OR place_of_supply_state_code REGEXP '^(0[1-9]|[1-2][0-9]|3[0-8]|97)$'),
    CONSTRAINT ck_fin_gst_outward_rate CHECK (tax_rate BETWEEN 0 AND 100),
    CONSTRAINT ck_fin_gst_outward_amounts CHECK (taxable_amount >= 0 AND cgst_amount >= 0 AND sgst_amount >= 0 AND igst_amount >= 0),
    CONSTRAINT ck_fin_gst_outward_split CHECK ((igst_amount = 0 OR (cgst_amount = 0 AND sgst_amount = 0)) AND cgst_amount = sgst_amount),
    CONSTRAINT fk_fin_gst_outward_return FOREIGN KEY (tenant_id,institution_id,gst_return_id)
        REFERENCES fin_gst_returns (tenant_id,institution_id,gst_return_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_gst_outward_actor FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='GST outward supply summaries grouped for return preparation';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('finance.gst.view','finance','View GST return workpapers and input credit reconciliation',1),
 ('finance.gst.manage','finance','Prepare and review GST return workpapers',1),
 ('finance.gst.file','finance','Record GST return filing and payment references',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=1;

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('finance.gst.view','finance.gst.manage','finance.gst.file')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
