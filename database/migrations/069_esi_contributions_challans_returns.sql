-- Education ERP
-- Migration: 069_esi_contributions_challans_returns
-- Institution-scoped ESI contribution, challan and monthly return evidence registers.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE fin_esi_contributions (
    esi_contribution_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payroll_item_id BIGINT UNSIGNED NOT NULL,
    insurance_number CHAR(10) NOT NULL,
    member_name VARCHAR(200) NOT NULL,
    wage_month DATE NOT NULL,
    financial_year CHAR(7) NOT NULL,
    esi_wages DECIMAL(13,2) NOT NULL,
    employee_contribution DECIMAL(13,2) NOT NULL,
    employer_contribution DECIMAL(13,2) NOT NULL,
    total_contribution DECIMAL(13,2) NOT NULL,
    status ENUM('recorded','partially_paid','paid') NOT NULL DEFAULT 'recorded',
    recorded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (esi_contribution_id),
    UNIQUE KEY uq_fin_esi_scope (tenant_id,institution_id,esi_contribution_id),
    UNIQUE KEY uq_fin_esi_payroll_item (tenant_id,institution_id,payroll_item_id),
    KEY idx_fin_esi_period (tenant_id,institution_id,wage_month,status),
    KEY idx_fin_esi_insurance (tenant_id,institution_id,insurance_number,wage_month),
    CONSTRAINT ck_fin_esi_insurance CHECK (insurance_number REGEXP '^[0-9]{10}$'),
    CONSTRAINT ck_fin_esi_amounts CHECK (esi_wages>=0 AND employee_contribution>=0 AND employer_contribution>=0 AND total_contribution=employee_contribution+employer_contribution AND total_contribution>0),
    CONSTRAINT fk_fin_esi_payroll_item FOREIGN KEY (tenant_id,institution_id,payroll_item_id)
        REFERENCES hr_payroll_items (tenant_id,institution_id,payroll_item_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_esi_recorder FOREIGN KEY (tenant_id,recorded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Employee and employer ESI contributions recorded against finalized payroll';

CREATE TABLE fin_esi_challans (
    esi_challan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    challan_reference VARCHAR(50) NOT NULL,
    challan_date DATE NOT NULL,
    wage_month DATE NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    status ENUM('recorded','allocated','reconciled') NOT NULL DEFAULT 'recorded',
    recorded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (esi_challan_id),
    UNIQUE KEY uq_fin_esi_challan_scope (tenant_id,institution_id,esi_challan_id),
    UNIQUE KEY uq_fin_esi_challan_ref (tenant_id,institution_id,challan_reference),
    KEY idx_fin_esi_challan_period (tenant_id,institution_id,wage_month,status),
    CONSTRAINT ck_fin_esi_challan_amount CHECK (amount>0),
    CONSTRAINT fk_fin_esi_challan_recorder FOREIGN KEY (tenant_id,recorded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='ESIC challan payment evidence';

CREATE TABLE fin_esi_challan_allocations (
    esi_challan_allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    esi_challan_id BIGINT UNSIGNED NOT NULL,
    esi_contribution_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    allocated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (esi_challan_allocation_id),
    UNIQUE KEY uq_fin_esi_allocation_scope (tenant_id,institution_id,esi_challan_allocation_id),
    UNIQUE KEY uq_fin_esi_allocation_pair (tenant_id,institution_id,esi_challan_id,esi_contribution_id),
    KEY idx_fin_esi_allocation_contribution (tenant_id,institution_id,esi_contribution_id),
    CONSTRAINT ck_fin_esi_allocation_amount CHECK (allocated_amount>0),
    CONSTRAINT fk_fin_esi_allocation_challan FOREIGN KEY (tenant_id,institution_id,esi_challan_id)
        REFERENCES fin_esi_challans (tenant_id,institution_id,esi_challan_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_esi_allocation_contribution FOREIGN KEY (tenant_id,institution_id,esi_contribution_id)
        REFERENCES fin_esi_contributions (tenant_id,institution_id,esi_contribution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_esi_allocation_actor FOREIGN KEY (tenant_id,allocated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='ESIC challan allocations against individual employee contributions';

CREATE TABLE fin_esi_returns (
    esi_return_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    wage_month DATE NOT NULL,
    financial_year CHAR(7) NOT NULL,
    status ENUM('draft','reviewed','filed') NOT NULL DEFAULT 'draft',
    member_count INT UNSIGNED NOT NULL DEFAULT 0,
    total_wages DECIMAL(15,2) NOT NULL DEFAULT 0,
    total_contribution DECIMAL(15,2) NOT NULL DEFAULT 0,
    filing_reference VARCHAR(255) NULL,
    filed_on DATE NULL,
    prepared_by_user_id BIGINT UNSIGNED NOT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    filed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (esi_return_id),
    UNIQUE KEY uq_fin_esi_return_scope (tenant_id,institution_id,esi_return_id),
    UNIQUE KEY uq_fin_esi_return_month (tenant_id,institution_id,wage_month),
    KEY idx_fin_esi_return_status (tenant_id,institution_id,financial_year,status),
    CONSTRAINT ck_fin_esi_return_filing CHECK ((status='filed' AND filing_reference IS NOT NULL AND filed_on IS NOT NULL AND filed_by_user_id IS NOT NULL) OR (status<>'filed' AND filed_on IS NULL AND filed_by_user_id IS NULL)),
    CONSTRAINT fk_fin_esi_return_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_esi_return_preparer FOREIGN KEY (tenant_id,prepared_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_esi_return_reviewer FOREIGN KEY (tenant_id,reviewed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_esi_return_filer FOREIGN KEY (tenant_id,filed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Monthly ESIC return preparation and filing evidence';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('finance.esi.view','finance','View ESI contributions, challans and returns',1),
 ('finance.esi.manage','finance','Record ESI contributions, challans and allocations',1),
 ('finance.esi.file','finance','Review and record ESI return filing evidence',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('finance.esi.view','finance.esi.manage','finance.esi.file')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
