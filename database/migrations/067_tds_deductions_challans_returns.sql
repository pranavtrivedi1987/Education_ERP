-- Education ERP
-- Migration: 067_tds_deductions_challans_returns
-- Institution-scoped TDS deduction register, challan deposits, allocations and quarterly return workpapers.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE fin_tds_deductions (
    tds_deduction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payroll_item_id BIGINT UNSIGNED NOT NULL,
    section_code VARCHAR(8) NOT NULL DEFAULT '192',
    deductee_pan CHAR(10) NOT NULL,
    deductee_name VARCHAR(200) NOT NULL,
    payment_date DATE NOT NULL,
    financial_year CHAR(7) NOT NULL,
    quarter TINYINT UNSIGNED NOT NULL,
    gross_payment DECIMAL(13,2) NOT NULL,
    taxable_payment DECIMAL(13,2) NOT NULL,
    tds_rate DECIMAL(7,4) NOT NULL DEFAULT 0,
    tax_amount DECIMAL(13,2) NOT NULL,
    surcharge_amount DECIMAL(13,2) NOT NULL DEFAULT 0,
    cess_amount DECIMAL(13,2) NOT NULL DEFAULT 0,
    total_deducted DECIMAL(13,2) NOT NULL,
    status ENUM('deducted','partially_deposited','deposited') NOT NULL DEFAULT 'deducted',
    recorded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tds_deduction_id),
    UNIQUE KEY uq_fin_tds_deduction_scope (tenant_id,institution_id,tds_deduction_id),
    UNIQUE KEY uq_fin_tds_payroll_item (tenant_id,institution_id,payroll_item_id,section_code),
    KEY idx_fin_tds_period (tenant_id,institution_id,financial_year,quarter,status),
    KEY idx_fin_tds_pan (tenant_id,institution_id,deductee_pan,payment_date),
    CONSTRAINT ck_fin_tds_pan CHECK (deductee_pan REGEXP '^[A-Z]{5}[0-9]{4}[A-Z]$'),
    CONSTRAINT ck_fin_tds_quarter CHECK (quarter BETWEEN 1 AND 4),
    CONSTRAINT ck_fin_tds_amounts CHECK (gross_payment>=0 AND taxable_payment>=0 AND taxable_payment<=gross_payment AND tds_rate>=0 AND tds_rate<=100 AND tax_amount>=0 AND surcharge_amount>=0 AND cess_amount>=0 AND total_deducted=tax_amount+surcharge_amount+cess_amount),
    CONSTRAINT fk_fin_tds_payroll_item FOREIGN KEY (tenant_id,institution_id,payroll_item_id)
        REFERENCES hr_payroll_items (tenant_id,institution_id,payroll_item_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_tds_recorder FOREIGN KEY (tenant_id,recorded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='TDS deductions recorded against finalized payroll items';

CREATE TABLE fin_tds_challans (
    tds_challan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    challan_number VARCHAR(40) NOT NULL,
    bsr_code CHAR(7) NOT NULL,
    challan_date DATE NOT NULL,
    financial_year CHAR(7) NOT NULL,
    quarter TINYINT UNSIGNED NOT NULL,
    tax_amount DECIMAL(13,2) NOT NULL,
    interest_amount DECIMAL(13,2) NOT NULL DEFAULT 0,
    fee_amount DECIMAL(13,2) NOT NULL DEFAULT 0,
    status ENUM('recorded','allocated','reconciled') NOT NULL DEFAULT 'recorded',
    recorded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tds_challan_id),
    UNIQUE KEY uq_fin_tds_challan_scope (tenant_id,institution_id,tds_challan_id),
    UNIQUE KEY uq_fin_tds_challan_number (tenant_id,institution_id,challan_number),
    KEY idx_fin_tds_challan_period (tenant_id,institution_id,financial_year,quarter,status),
    CONSTRAINT ck_fin_tds_challan_quarter CHECK (quarter BETWEEN 1 AND 4),
    CONSTRAINT ck_fin_tds_challan_amounts CHECK (tax_amount>0 AND interest_amount>=0 AND fee_amount>=0),
    CONSTRAINT fk_fin_tds_challan_recorder FOREIGN KEY (tenant_id,recorded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='TDS tax payment challan evidence';

CREATE TABLE fin_tds_challan_allocations (
    tds_challan_allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    tds_challan_id BIGINT UNSIGNED NOT NULL,
    tds_deduction_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    allocated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tds_challan_allocation_id),
    UNIQUE KEY uq_fin_tds_allocation_scope (tenant_id,institution_id,tds_challan_allocation_id),
    UNIQUE KEY uq_fin_tds_allocation_pair (tenant_id,institution_id,tds_challan_id,tds_deduction_id),
    KEY idx_fin_tds_allocation_deduction (tenant_id,institution_id,tds_deduction_id),
    CONSTRAINT ck_fin_tds_allocation_amount CHECK (allocated_amount>0),
    CONSTRAINT fk_fin_tds_allocation_challan FOREIGN KEY (tenant_id,institution_id,tds_challan_id)
        REFERENCES fin_tds_challans (tenant_id,institution_id,tds_challan_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_tds_allocation_deduction FOREIGN KEY (tenant_id,institution_id,tds_deduction_id)
        REFERENCES fin_tds_deductions (tenant_id,institution_id,tds_deduction_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_tds_allocation_actor FOREIGN KEY (tenant_id,allocated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Allocation of paid TDS challan amounts to individual deductions';

CREATE TABLE fin_tds_returns (
    tds_return_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    form_type ENUM('24Q','26Q','27Q','27EQ') NOT NULL DEFAULT '24Q',
    financial_year CHAR(7) NOT NULL,
    quarter TINYINT UNSIGNED NOT NULL,
    status ENUM('draft','reviewed','filed') NOT NULL DEFAULT 'draft',
    acknowledgement_number VARCHAR(30) NULL,
    filed_on DATE NULL,
    filed_by_user_id BIGINT UNSIGNED NULL,
    prepared_by_user_id BIGINT UNSIGNED NOT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tds_return_id),
    UNIQUE KEY uq_fin_tds_return_scope (tenant_id,institution_id,tds_return_id),
    UNIQUE KEY uq_fin_tds_return_period (tenant_id,institution_id,form_type,financial_year,quarter),
    KEY idx_fin_tds_return_status (tenant_id,institution_id,financial_year,quarter,status),
    CONSTRAINT ck_fin_tds_return_quarter CHECK (quarter BETWEEN 1 AND 4),
    CONSTRAINT ck_fin_tds_return_filing CHECK ((status='filed' AND acknowledgement_number IS NOT NULL AND filed_on IS NOT NULL AND filed_by_user_id IS NOT NULL) OR (status<>'filed' AND acknowledgement_number IS NULL AND filed_on IS NULL AND filed_by_user_id IS NULL)),
    CONSTRAINT fk_fin_tds_return_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_tds_return_preparer FOREIGN KEY (tenant_id,prepared_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_tds_return_reviewer FOREIGN KEY (tenant_id,reviewed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_tds_return_filer FOREIGN KEY (tenant_id,filed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Quarterly TDS return preparation and filing evidence';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('finance.tds.view','finance','View TDS deductions, challans and quarterly returns',1),
 ('finance.tds.manage','finance','Record TDS deductions, challans and challan allocations',1),
 ('finance.tds.file','finance','Review and record filing evidence for quarterly TDS returns',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('finance.tds.view','finance.tds.manage','finance.tds.file')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
