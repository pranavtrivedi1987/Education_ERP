-- Education ERP
-- Migration: 068_pf_contributions_challans_ecr
-- Institution-scoped provident-fund contribution, challan and ECR evidence registers.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE fin_pf_contributions (
    pf_contribution_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payroll_item_id BIGINT UNSIGNED NOT NULL,
    uan CHAR(12) NOT NULL,
    member_name VARCHAR(200) NOT NULL,
    wage_month DATE NOT NULL,
    financial_year CHAR(7) NOT NULL,
    employee_wages DECIMAL(13,2) NOT NULL,
    employer_wages DECIMAL(13,2) NOT NULL,
    employee_share DECIMAL(13,2) NOT NULL,
    employer_epf_share DECIMAL(13,2) NOT NULL,
    employer_eps_share DECIMAL(13,2) NOT NULL DEFAULT 0,
    employer_edli_share DECIMAL(13,2) NOT NULL DEFAULT 0,
    admin_charges DECIMAL(13,2) NOT NULL DEFAULT 0,
    total_contribution DECIMAL(13,2) NOT NULL,
    status ENUM('recorded','partially_paid','paid') NOT NULL DEFAULT 'recorded',
    recorded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (pf_contribution_id),
    UNIQUE KEY uq_fin_pf_contribution_scope (tenant_id,institution_id,pf_contribution_id),
    UNIQUE KEY uq_fin_pf_payroll_item (tenant_id,institution_id,payroll_item_id),
    KEY idx_fin_pf_period (tenant_id,institution_id,wage_month,status),
    KEY idx_fin_pf_uan (tenant_id,institution_id,uan,wage_month),
    CONSTRAINT ck_fin_pf_uan CHECK (uan REGEXP '^[0-9]{12}$'),
    CONSTRAINT ck_fin_pf_amounts CHECK (employee_wages>=0 AND employer_wages>=0 AND employee_share>=0 AND employer_epf_share>=0 AND employer_eps_share>=0 AND employer_edli_share>=0 AND admin_charges>=0 AND total_contribution=employee_share+employer_epf_share+employer_eps_share+employer_edli_share+admin_charges),
    CONSTRAINT fk_fin_pf_payroll_item FOREIGN KEY (tenant_id,institution_id,payroll_item_id)
        REFERENCES hr_payroll_items (tenant_id,institution_id,payroll_item_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_pf_recorder FOREIGN KEY (tenant_id,recorded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Provident fund member contribution register recorded against finalized payroll';

CREATE TABLE fin_pf_challans (
    pf_challan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    challan_reference VARCHAR(50) NOT NULL,
    trrn VARCHAR(30) NULL,
    challan_date DATE NOT NULL,
    wage_month DATE NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    status ENUM('recorded','allocated','reconciled') NOT NULL DEFAULT 'recorded',
    recorded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (pf_challan_id),
    UNIQUE KEY uq_fin_pf_challan_scope (tenant_id,institution_id,pf_challan_id),
    UNIQUE KEY uq_fin_pf_challan_ref (tenant_id,institution_id,challan_reference),
    KEY idx_fin_pf_challan_period (tenant_id,institution_id,wage_month,status),
    CONSTRAINT ck_fin_pf_challan_amount CHECK (amount>0),
    CONSTRAINT fk_fin_pf_challan_recorder FOREIGN KEY (tenant_id,recorded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='EPFO electronic challan-cum-return payment evidence';

CREATE TABLE fin_pf_challan_allocations (
    pf_challan_allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    pf_challan_id BIGINT UNSIGNED NOT NULL,
    pf_contribution_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    allocated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (pf_challan_allocation_id),
    UNIQUE KEY uq_fin_pf_allocation_scope (tenant_id,institution_id,pf_challan_allocation_id),
    UNIQUE KEY uq_fin_pf_allocation_pair (tenant_id,institution_id,pf_challan_id,pf_contribution_id),
    KEY idx_fin_pf_allocation_contribution (tenant_id,institution_id,pf_contribution_id),
    CONSTRAINT ck_fin_pf_allocation_amount CHECK (allocated_amount>0),
    CONSTRAINT fk_fin_pf_allocation_challan FOREIGN KEY (tenant_id,institution_id,pf_challan_id)
        REFERENCES fin_pf_challans (tenant_id,institution_id,pf_challan_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_pf_allocation_contribution FOREIGN KEY (tenant_id,institution_id,pf_contribution_id)
        REFERENCES fin_pf_contributions (tenant_id,institution_id,pf_contribution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_pf_allocation_actor FOREIGN KEY (tenant_id,allocated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='EPFO challan amount allocations against individual PF member contributions';

CREATE TABLE fin_pf_ecr_returns (
    pf_ecr_return_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    wage_month DATE NOT NULL,
    financial_year CHAR(7) NOT NULL,
    status ENUM('draft','reviewed','filed') NOT NULL DEFAULT 'draft',
    member_count INT UNSIGNED NOT NULL DEFAULT 0,
    total_wages DECIMAL(15,2) NOT NULL DEFAULT 0,
    total_contribution DECIMAL(15,2) NOT NULL DEFAULT 0,
    ecr_file_reference VARCHAR(255) NULL,
    trrn VARCHAR(30) NULL,
    filed_on DATE NULL,
    prepared_by_user_id BIGINT UNSIGNED NOT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    filed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (pf_ecr_return_id),
    UNIQUE KEY uq_fin_pf_ecr_scope (tenant_id,institution_id,pf_ecr_return_id),
    UNIQUE KEY uq_fin_pf_ecr_month (tenant_id,institution_id,wage_month),
    KEY idx_fin_pf_ecr_status (tenant_id,institution_id,financial_year,status),
    CONSTRAINT ck_fin_pf_ecr_filing CHECK ((status='filed' AND ecr_file_reference IS NOT NULL AND filed_on IS NOT NULL AND filed_by_user_id IS NOT NULL) OR (status<>'filed' AND filed_on IS NULL AND filed_by_user_id IS NULL)),
    CONSTRAINT fk_fin_pf_ecr_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_pf_ecr_preparer FOREIGN KEY (tenant_id,prepared_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_pf_ecr_reviewer FOREIGN KEY (tenant_id,reviewed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_pf_ecr_filer FOREIGN KEY (tenant_id,filed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Monthly EPFO ECR preparation and filing evidence';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('finance.pf.view','finance','View PF contributions, challans and ECR workpapers',1),
 ('finance.pf.manage','finance','Record PF contributions, challans and allocations',1),
 ('finance.pf.file','finance','Review and record EPFO ECR filing evidence',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('finance.pf.view','finance.pf.manage','finance.pf.file')
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
