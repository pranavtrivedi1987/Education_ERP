-- Education ERP
-- Migration: 046_inventory_supplier_payment_settlement
-- Institution-scoped allocations of posted supplier payments to inventory purchase orders.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE inv_supplier_payment_allocations (
    allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    purchase_order_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (allocation_id),
    UNIQUE KEY uq_inv_supplier_payment_scope (tenant_id,institution_id,allocation_id),
    UNIQUE KEY uq_inv_supplier_payment_once (tenant_id,institution_id,payment_id),
    KEY idx_inv_supplier_payment_order (tenant_id,institution_id,purchase_order_id),
    CONSTRAINT ck_inv_supplier_payment_amount CHECK (allocated_amount > 0),
    CONSTRAINT fk_inv_supplier_payment_order FOREIGN KEY (tenant_id,institution_id,purchase_order_id)
        REFERENCES inv_purchase_orders (tenant_id,institution_id,purchase_order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_payment_payment FOREIGN KEY (tenant_id,institution_id,payment_id)
        REFERENCES fin_payments (tenant_id,institution_id,payment_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Posted supplier payments allocated to inventory purchase orders';
