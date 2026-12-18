-- Education ERP
-- Migration: 070_professional_tax_deductions_challans_returns
-- Institution-scoped professional tax records; amounts and state treatment are reviewed by finance staff.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE fin_professional_tax_deductions (
 professional_tax_deduction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 payroll_item_id BIGINT UNSIGNED NOT NULL,
 state_code CHAR(2) NOT NULL,
 member_name VARCHAR(200) NOT NULL,
 wage_month DATE NOT NULL,
 financial_year CHAR(7) NOT NULL,
 gross_salary DECIMAL(13,2) NOT NULL,
 tax_amount DECIMAL(13,2) NOT NULL,
 status ENUM('recorded','partially_paid','paid') NOT NULL DEFAULT 'recorded',
 recorded_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY (professional_tax_deduction_id),
 UNIQUE KEY uq_fin_pt_scope (tenant_id,institution_id,professional_tax_deduction_id),
 UNIQUE KEY uq_fin_pt_payroll (tenant_id,institution_id,payroll_item_id),
 KEY idx_fin_pt_period (tenant_id,institution_id,state_code,wage_month,status),
 CONSTRAINT ck_fin_pt_state CHECK (state_code REGEXP '^[A-Z]{2}$'),
 CONSTRAINT ck_fin_pt_amounts CHECK (gross_salary>=0 AND tax_amount>0),
 CONSTRAINT fk_fin_pt_payroll FOREIGN KEY (tenant_id,institution_id,payroll_item_id) REFERENCES hr_payroll_items (tenant_id,institution_id,payroll_item_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
 CONSTRAINT fk_fin_pt_recorder FOREIGN KEY (tenant_id,recorded_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='State-wise professional tax recorded against finalized payroll';

CREATE TABLE fin_professional_tax_challans (
 professional_tax_challan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 state_code CHAR(2) NOT NULL,
 challan_reference VARCHAR(60) NOT NULL,
 challan_date DATE NOT NULL,
 wage_month DATE NOT NULL,
 amount DECIMAL(13,2) NOT NULL,
 status ENUM('recorded','allocated','reconciled') NOT NULL DEFAULT 'recorded',
 recorded_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY (professional_tax_challan_id),
 UNIQUE KEY uq_fin_pt_challan_scope (tenant_id,institution_id,professional_tax_challan_id),
 UNIQUE KEY uq_fin_pt_challan_ref (tenant_id,institution_id,state_code,challan_reference),
 KEY idx_fin_pt_challan_period (tenant_id,institution_id,state_code,wage_month,status),
 CONSTRAINT ck_fin_pt_challan_state CHECK (state_code REGEXP '^[A-Z]{2}$'),
 CONSTRAINT ck_fin_pt_challan_amount CHECK (amount>0),
 CONSTRAINT fk_fin_pt_challan_recorder FOREIGN KEY (tenant_id,recorded_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='State professional tax payment challan evidence';

CREATE TABLE fin_professional_tax_allocations (
 professional_tax_allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 professional_tax_challan_id BIGINT UNSIGNED NOT NULL,
 professional_tax_deduction_id BIGINT UNSIGNED NOT NULL,
 allocated_amount DECIMAL(13,2) NOT NULL,
 allocated_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY (professional_tax_allocation_id),
 UNIQUE KEY uq_fin_pt_allocation_scope (tenant_id,institution_id,professional_tax_allocation_id),
 UNIQUE KEY uq_fin_pt_allocation_pair (tenant_id,institution_id,professional_tax_challan_id,professional_tax_deduction_id),
 KEY idx_fin_pt_allocation_deduction (tenant_id,institution_id,professional_tax_deduction_id),
 CONSTRAINT ck_fin_pt_allocation_amount CHECK (allocated_amount>0),
 CONSTRAINT fk_fin_pt_allocation_challan FOREIGN KEY (tenant_id,institution_id,professional_tax_challan_id) REFERENCES fin_professional_tax_challans (tenant_id,institution_id,professional_tax_challan_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
 CONSTRAINT fk_fin_pt_allocation_deduction FOREIGN KEY (tenant_id,institution_id,professional_tax_deduction_id) REFERENCES fin_professional_tax_deductions (tenant_id,institution_id,professional_tax_deduction_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
 CONSTRAINT fk_fin_pt_allocation_actor FOREIGN KEY (tenant_id,allocated_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Professional tax challan allocation ledger';

CREATE TABLE fin_professional_tax_returns (
 professional_tax_return_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 institution_id BIGINT UNSIGNED NOT NULL,
 state_code CHAR(2) NOT NULL,
 wage_month DATE NOT NULL,
 financial_year CHAR(7) NOT NULL,
 deduction_count INT UNSIGNED NOT NULL,
 total_salary DECIMAL(15,2) NOT NULL,
 total_tax DECIMAL(15,2) NOT NULL,
 status ENUM('draft','reviewed','filed') NOT NULL DEFAULT 'draft',
 filing_reference VARCHAR(255) NULL,
 filed_on DATE NULL,
 filed_by_user_id BIGINT UNSIGNED NULL,
 prepared_by_user_id BIGINT UNSIGNED NOT NULL,
 reviewed_by_user_id BIGINT UNSIGNED NULL,
 reviewed_at DATETIME(6) NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
 PRIMARY KEY (professional_tax_return_id),
 UNIQUE KEY uq_fin_pt_return_scope (tenant_id,institution_id,professional_tax_return_id),
 UNIQUE KEY uq_fin_pt_return_period (tenant_id,institution_id,state_code,wage_month),
 KEY idx_fin_pt_return_status (tenant_id,institution_id,state_code,wage_month,status),
 CONSTRAINT ck_fin_pt_return_state CHECK (state_code REGEXP '^[A-Z]{2}$'),
 CONSTRAINT ck_fin_pt_return_amounts CHECK (total_salary>=0 AND total_tax>0 AND deduction_count>0),
 CONSTRAINT ck_fin_pt_return_filing CHECK ((status='filed' AND filing_reference IS NOT NULL AND filed_on IS NOT NULL AND filed_by_user_id IS NOT NULL) OR (status<>'filed' AND filed_on IS NULL AND filed_by_user_id IS NULL)),
 CONSTRAINT fk_fin_pt_return_institution FOREIGN KEY (tenant_id,institution_id) REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
 CONSTRAINT fk_fin_pt_return_preparer FOREIGN KEY (tenant_id,prepared_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
 CONSTRAINT fk_fin_pt_return_reviewer FOREIGN KEY (tenant_id,reviewed_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
 CONSTRAINT fk_fin_pt_return_filer FOREIGN KEY (tenant_id,filed_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Monthly state professional tax return workpapers';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active) VALUES
 ('finance.professional_tax.view','finance','View professional tax deductions, challans and monthly returns',1),
 ('finance.professional_tax.manage','finance','Record professional tax deductions, challans and allocations',1),
 ('finance.professional_tax.file','finance','Review and record professional tax return filing evidence',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('finance.professional_tax.view','finance.professional_tax.manage','finance.professional_tax.file')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
