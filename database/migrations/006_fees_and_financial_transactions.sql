-- Education ERP
-- Migration: 006_fees_and_financial_transactions
-- Target: MariaDB 10.11+
-- Depends on migrations 001 through 005.
-- Run only after the preceding migrations on a disposable development database.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE fin_fee_categories (
    fee_category_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    category_code VARCHAR(50) NOT NULL,
    category_name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_refundable TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (fee_category_id),
    UNIQUE KEY uq_fin_fee_categories_code (tenant_id, institution_id, category_code),
    UNIQUE KEY uq_fin_fee_categories_scope (tenant_id, institution_id, fee_category_id),
    CONSTRAINT ck_fin_fee_categories_flags CHECK (is_refundable IN (0,1) AND is_active IN (0,1)),
    CONSTRAINT fk_fin_fee_categories_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable fee heads such as tuition, admission, transport, and examination';

CREATE TABLE fin_fee_structures (
    fee_structure_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    structure_code VARCHAR(60) NOT NULL,
    structure_name VARCHAR(150) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    status ENUM('draft','active','inactive','archived') NOT NULL DEFAULT 'draft',
    effective_from DATE NULL,
    effective_to DATE NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (fee_structure_id),
    UNIQUE KEY uq_fin_fee_structures_code (tenant_id, institution_id, academic_year_id, structure_code),
    UNIQUE KEY uq_fin_fee_structures_scope (tenant_id, institution_id, fee_structure_id),
    CONSTRAINT ck_fin_fee_structures_dates CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from),
    CONSTRAINT fk_fin_fee_structures_offering FOREIGN KEY (tenant_id, institution_id, academic_year_id, offering_id)
        REFERENCES acad_academic_offerings (tenant_id, institution_id, academic_year_id, offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Academic-year fee schedules for class/program offerings';

CREATE TABLE fin_fee_structure_items (
    fee_structure_item_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    fee_structure_id BIGINT UNSIGNED NOT NULL,
    fee_category_id BIGINT UNSIGNED NOT NULL,
    item_name VARCHAR(150) NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    frequency ENUM('one_time','monthly','quarterly','term','annual','custom') NOT NULL DEFAULT 'annual',
    due_day TINYINT UNSIGNED NULL,
    is_mandatory TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (fee_structure_item_id),
    UNIQUE KEY uq_fin_fee_structure_category (tenant_id, institution_id, fee_structure_id, fee_category_id),
    CONSTRAINT ck_fin_fee_structure_items_amount CHECK (amount >= 0),
    CONSTRAINT ck_fin_fee_structure_items_mandatory CHECK (is_mandatory IN (0,1)),
    CONSTRAINT ck_fin_fee_structure_items_due_day CHECK (due_day IS NULL OR due_day BETWEEN 1 AND 31),
    CONSTRAINT fk_fin_fee_structure_items_structure FOREIGN KEY (tenant_id, institution_id, fee_structure_id)
        REFERENCES fin_fee_structures (tenant_id, institution_id, fee_structure_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_fee_structure_items_category FOREIGN KEY (tenant_id, institution_id, fee_category_id)
        REFERENCES fin_fee_categories (tenant_id, institution_id, fee_category_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Line items and collection frequency for a fee structure';

CREATE TABLE fin_fee_demands (
    fee_demand_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    fee_structure_id BIGINT UNSIGNED NULL,
    application_id BIGINT UNSIGNED NULL,
    enrollment_id BIGINT UNSIGNED NULL,
    demand_number VARCHAR(70) NOT NULL,
    demand_date DATE NOT NULL,
    due_date DATE NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    gross_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    concession_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    net_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    status ENUM('draft','issued','partially_paid','paid','overdue','cancelled') NOT NULL DEFAULT 'draft',
    remarks TEXT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (fee_demand_id),
    UNIQUE KEY uq_fin_fee_demands_number (tenant_id, institution_id, demand_number),
    UNIQUE KEY uq_fin_fee_demands_scope (tenant_id, institution_id, fee_demand_id),
    KEY idx_fin_fee_demands_status_due (tenant_id, institution_id, status, due_date),
    CONSTRAINT ck_fin_fee_demands_target CHECK (
        (application_id IS NOT NULL AND enrollment_id IS NULL) OR
        (application_id IS NULL AND enrollment_id IS NOT NULL)
    ),
    CONSTRAINT ck_fin_fee_demands_amounts CHECK (
        gross_amount >= 0 AND concession_amount >= 0 AND net_amount >= 0 AND
        concession_amount <= gross_amount AND net_amount = gross_amount - concession_amount
    ),
    CONSTRAINT ck_fin_fee_demands_dates CHECK (due_date IS NULL OR due_date >= demand_date),
    CONSTRAINT fk_fin_fee_demands_structure FOREIGN KEY (tenant_id, institution_id, fee_structure_id)
        REFERENCES fin_fee_structures (tenant_id, institution_id, fee_structure_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_fee_demands_application FOREIGN KEY (tenant_id, institution_id, application_id)
        REFERENCES adm_applications (tenant_id, institution_id, application_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_fee_demands_enrollment FOREIGN KEY (tenant_id, institution_id, enrollment_id)
        REFERENCES stu_student_enrollments (tenant_id, institution_id, enrollment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_fee_demands_created_by FOREIGN KEY (tenant_id, created_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Fee demand can be raised before enrollment for an application or after enrollment';

CREATE TABLE fin_fee_demand_items (
    fee_demand_item_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    fee_demand_id BIGINT UNSIGNED NOT NULL,
    fee_category_id BIGINT UNSIGNED NOT NULL,
    item_description VARCHAR(190) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    unit_amount DECIMAL(13,2) NOT NULL,
    line_amount DECIMAL(13,2) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (fee_demand_item_id),
    UNIQUE KEY uq_fin_fee_demand_items_scope (tenant_id, institution_id, fee_demand_id, fee_demand_item_id),
    KEY idx_fin_fee_demand_items_category (tenant_id, institution_id, fee_category_id),
    CONSTRAINT ck_fin_fee_demand_items_amount CHECK (quantity > 0 AND unit_amount >= 0 AND line_amount >= 0),
    CONSTRAINT fk_fin_fee_demand_items_demand FOREIGN KEY (tenant_id, institution_id, fee_demand_id)
        REFERENCES fin_fee_demands (tenant_id, institution_id, fee_demand_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_fee_demand_items_category FOREIGN KEY (tenant_id, institution_id, fee_category_id)
        REFERENCES fin_fee_categories (tenant_id, institution_id, fee_category_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Snapshot of fee demand line items and prices at issue time';

CREATE TABLE fin_payment_methods (
    payment_method_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    method_code VARCHAR(40) NOT NULL,
    method_name VARCHAR(100) NOT NULL,
    requires_reference TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (payment_method_id),
    UNIQUE KEY uq_fin_payment_methods_code (tenant_id, institution_id, method_code),
    UNIQUE KEY uq_fin_payment_methods_scope (tenant_id, institution_id, payment_method_id),
    CONSTRAINT ck_fin_payment_methods_flags CHECK (requires_reference IN (0,1) AND is_active IN (0,1)),
    CONSTRAINT fk_fin_payment_methods_institution FOREIGN KEY (tenant_id, institution_id)
        REFERENCES org_institutions (tenant_id, institution_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Configurable cash, bank, cheque, card, UPI, and online payment methods';

CREATE TABLE fin_payments (
    payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payment_method_id BIGINT UNSIGNED NOT NULL,
    payment_number VARCHAR(70) NOT NULL,
    external_transaction_reference VARCHAR(190) NULL,
    amount DECIMAL(13,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    status ENUM('pending','posted','failed','reversed') NOT NULL DEFAULT 'pending',
    paid_at DATETIME(6) NULL,
    received_by_user_id BIGINT UNSIGNED NULL,
    payer_name VARCHAR(190) NULL,
    payer_phone VARCHAR(40) NULL,
    notes TEXT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payment_id),
    UNIQUE KEY uq_fin_payments_number (tenant_id, institution_id, payment_number),
    UNIQUE KEY uq_fin_payments_scope (tenant_id, institution_id, payment_id),
    UNIQUE KEY uq_fin_payments_external_ref (tenant_id, institution_id, external_transaction_reference),
    KEY idx_fin_payments_status_date (tenant_id, institution_id, status, paid_at),
    CONSTRAINT ck_fin_payments_amount CHECK (amount > 0),
    CONSTRAINT fk_fin_payments_method FOREIGN KEY (tenant_id, institution_id, payment_method_id)
        REFERENCES fin_payment_methods (tenant_id, institution_id, payment_method_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_payments_receiver FOREIGN KEY (tenant_id, received_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Payment transaction header; only verified successful transactions are posted';

CREATE TABLE fin_payment_allocations (
    allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    fee_demand_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    allocated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (allocation_id),
    UNIQUE KEY uq_fin_payment_allocation (tenant_id, institution_id, payment_id, fee_demand_id),
    KEY idx_fin_payment_allocations_demand (tenant_id, institution_id, fee_demand_id),
    CONSTRAINT ck_fin_payment_allocations_amount CHECK (allocated_amount > 0),
    CONSTRAINT fk_fin_payment_allocations_payment FOREIGN KEY (tenant_id, institution_id, payment_id)
        REFERENCES fin_payments (tenant_id, institution_id, payment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_payment_allocations_demand FOREIGN KEY (tenant_id, institution_id, fee_demand_id)
        REFERENCES fin_fee_demands (tenant_id, institution_id, fee_demand_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Allocation of one payment across one or more fee demands';

CREATE TABLE fin_receipts (
    receipt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(70) NOT NULL,
    issued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    issued_by_user_id BIGINT UNSIGNED NULL,
    status ENUM('issued','cancelled') NOT NULL DEFAULT 'issued',
    document_storage_key VARCHAR(500) NULL,
    PRIMARY KEY (receipt_id),
    UNIQUE KEY uq_fin_receipts_number (tenant_id, institution_id, receipt_number),
    UNIQUE KEY uq_fin_receipts_payment (tenant_id, institution_id, payment_id),
    CONSTRAINT fk_fin_receipts_payment FOREIGN KEY (tenant_id, institution_id, payment_id)
        REFERENCES fin_payments (tenant_id, institution_id, payment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_receipts_issuer FOREIGN KEY (tenant_id, issued_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Numbered receipt for a posted payment';

CREATE TABLE fin_refunds (
    refund_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    refund_number VARCHAR(70) NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('requested','approved','processed','rejected','cancelled') NOT NULL DEFAULT 'requested',
    requested_by_user_id BIGINT UNSIGNED NULL,
    processed_by_user_id BIGINT UNSIGNED NULL,
    requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    processed_at DATETIME(6) NULL,
    external_reference VARCHAR(190) NULL,
    PRIMARY KEY (refund_id),
    UNIQUE KEY uq_fin_refunds_number (tenant_id, institution_id, refund_number),
    UNIQUE KEY uq_fin_refunds_scope (tenant_id, institution_id, refund_id),
    KEY idx_fin_refunds_status (tenant_id, institution_id, status, requested_at),
    CONSTRAINT ck_fin_refunds_amount CHECK (amount > 0),
    CONSTRAINT fk_fin_refunds_payment FOREIGN KEY (tenant_id, institution_id, payment_id)
        REFERENCES fin_payments (tenant_id, institution_id, payment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_refunds_requested_by FOREIGN KEY (tenant_id, requested_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_refunds_processed_by FOREIGN KEY (tenant_id, processed_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Refund requests and processed refund transactions';

CREATE TABLE fin_concessions (
    concession_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    fee_demand_id BIGINT UNSIGNED NOT NULL,
    concession_number VARCHAR(70) NOT NULL,
    concession_type ENUM('fixed','percentage') NOT NULL,
    requested_value DECIMAL(13,2) NOT NULL,
    approved_amount DECIMAL(13,2) NULL,
    reason TEXT NOT NULL,
    status ENUM('requested','pending_approval','approved','rejected','cancelled') NOT NULL DEFAULT 'requested',
    requested_by_user_id BIGINT UNSIGNED NULL,
    requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    resolved_at DATETIME(6) NULL,
    PRIMARY KEY (concession_id),
    UNIQUE KEY uq_fin_concessions_number (tenant_id, institution_id, concession_number),
    UNIQUE KEY uq_fin_concessions_scope (tenant_id, institution_id, concession_id),
    KEY idx_fin_concessions_demand (tenant_id, institution_id, fee_demand_id, status),
    CONSTRAINT ck_fin_concessions_value CHECK (requested_value > 0 AND (approved_amount IS NULL OR approved_amount >= 0)),
    CONSTRAINT fk_fin_concessions_demand FOREIGN KEY (tenant_id, institution_id, fee_demand_id)
        REFERENCES fin_fee_demands (tenant_id, institution_id, fee_demand_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_concessions_requester FOREIGN KEY (tenant_id, requested_by_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Concession requests with fixed or percentage values';

CREATE TABLE fin_concession_approvals (
    concession_approval_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    concession_id BIGINT UNSIGNED NOT NULL,
    approval_level SMALLINT UNSIGNED NOT NULL,
    approver_user_id BIGINT UNSIGNED NULL,
    decision ENUM('pending','approved','rejected','returned') NOT NULL DEFAULT 'pending',
    comments TEXT NULL,
    decided_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (concession_approval_id),
    UNIQUE KEY uq_fin_concession_approval_level (tenant_id, institution_id, concession_id, approval_level),
    CONSTRAINT fk_fin_concession_approvals_concession FOREIGN KEY (tenant_id, institution_id, concession_id)
        REFERENCES fin_concessions (tenant_id, institution_id, concession_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_concession_approvals_user FOREIGN KEY (tenant_id, approver_user_id)
        REFERENCES auth_users (tenant_id, user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Multi-level concession approval workflow';
