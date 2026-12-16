-- Education ERP
-- Migration: 032_transport_fees_and_collections
-- Target: MariaDB 10.11+
-- Transport fee plans, period demands, and allocations to shared posted payments/receipts.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE trn_transport_fee_plans (
    fee_plan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    plan_code VARCHAR(40) NOT NULL,
    plan_name VARCHAR(150) NOT NULL,
    billing_cycle ENUM('monthly','term','annual','one_time') NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    effective_from DATE NULL,
    effective_to DATE NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (fee_plan_id),
    UNIQUE KEY uq_trn_transport_fee_plan_scope (tenant_id,institution_id,fee_plan_id),
    UNIQUE KEY uq_trn_transport_fee_plan_code (tenant_id,institution_id,plan_code),
    KEY idx_trn_transport_fee_plan_status (tenant_id,institution_id,status,billing_cycle),
    CONSTRAINT ck_trn_transport_fee_plan_amount CHECK (amount > 0),
    CONSTRAINT ck_trn_transport_fee_plan_dates CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from),
    CONSTRAINT fk_trn_transport_fee_plan_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_transport_fee_plan_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_transport_fee_plan_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution transport charges and billing frequency';

CREATE TABLE trn_transport_fee_demands (
    fee_demand_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    fee_plan_id BIGINT UNSIGNED NOT NULL,
    demand_number VARCHAR(70) NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    demand_date DATE NOT NULL,
    due_date DATE NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    status ENUM('issued','partially_paid','paid','overdue','cancelled') NOT NULL DEFAULT 'issued',
    remarks VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (fee_demand_id),
    UNIQUE KEY uq_trn_transport_fee_demand_scope (tenant_id,institution_id,fee_demand_id),
    UNIQUE KEY uq_trn_transport_fee_demand_number (tenant_id,institution_id,demand_number),
    UNIQUE KEY uq_trn_transport_fee_demand_period (tenant_id,institution_id,allocation_id,fee_plan_id,period_start,period_end),
    KEY idx_trn_transport_fee_demand_due (tenant_id,institution_id,status,due_date),
    CONSTRAINT ck_trn_transport_fee_demand_dates CHECK (period_end >= period_start AND due_date >= demand_date),
    CONSTRAINT ck_trn_transport_fee_demand_amount CHECK (amount > 0),
    CONSTRAINT fk_trn_transport_fee_demand_allocation FOREIGN KEY (tenant_id,institution_id,allocation_id)
        REFERENCES trn_student_allocations (tenant_id,institution_id,allocation_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_transport_fee_demand_plan FOREIGN KEY (tenant_id,institution_id,fee_plan_id)
        REFERENCES trn_transport_fee_plans (tenant_id,institution_id,fee_plan_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_transport_fee_demand_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Transport charge demand snapshot for one student allocation and billing period';

CREATE TABLE trn_transport_fee_payment_allocations (
    payment_allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    fee_demand_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    allocated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payment_allocation_id),
    UNIQUE KEY uq_trn_transport_payment_demand (tenant_id,institution_id,payment_id,fee_demand_id),
    KEY idx_trn_transport_payment_demand (tenant_id,institution_id,fee_demand_id),
    CONSTRAINT ck_trn_transport_payment_allocation_amount CHECK (allocated_amount > 0),
    CONSTRAINT fk_trn_transport_payment_allocation_payment FOREIGN KEY (tenant_id,institution_id,payment_id)
        REFERENCES fin_payments (tenant_id,institution_id,payment_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_transport_payment_allocation_demand FOREIGN KEY (tenant_id,institution_id,fee_demand_id)
        REFERENCES trn_transport_fee_demands (tenant_id,institution_id,fee_demand_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Allocation of shared posted payments to transport fee demands';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('transport.fees.view','transport','View transport fee plans, demands, balances, and receipts',1),
 ('transport.fees.manage','transport','Manage transport fee plans and issue transport fee demands',1),
 ('transport.fees.collect','transport','Collect transport fees and issue receipts',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('transport.fees.view','transport.fees.manage','transport.fees.collect')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
