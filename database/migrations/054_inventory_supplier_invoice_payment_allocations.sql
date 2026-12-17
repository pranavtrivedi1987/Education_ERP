-- Education ERP
-- Migration: 054_inventory_supplier_invoice_payment_allocations
-- Persist institution-scoped allocations of posted supplier payments to verified invoices.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE inv_supplier_payment_allocations (
    supplier_payment_allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    supplier_payment_id BIGINT UNSIGNED NOT NULL,
    supplier_invoice_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    allocated_by_user_id BIGINT UNSIGNED NOT NULL,
    allocated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (supplier_payment_allocation_id),
    UNIQUE KEY uq_inv_supplier_payment_allocation_pair (tenant_id,institution_id,supplier_payment_id,supplier_invoice_id),
    KEY idx_inv_supplier_payment_allocation_invoice (tenant_id,institution_id,supplier_invoice_id),
    CONSTRAINT ck_inv_supplier_payment_allocation_amount CHECK (amount > 0),
    CONSTRAINT fk_inv_supplier_payment_allocation_payment FOREIGN KEY (tenant_id,institution_id,supplier_payment_id)
        REFERENCES inv_supplier_payments (tenant_id,institution_id,supplier_payment_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_payment_allocation_invoice FOREIGN KEY (tenant_id,institution_id,supplier_invoice_id)
        REFERENCES inv_supplier_invoices (tenant_id,institution_id,supplier_invoice_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_payment_allocation_actor FOREIGN KEY (tenant_id,allocated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only allocations of supplier disbursements to verified supplier invoices';
