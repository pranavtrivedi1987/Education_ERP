-- Education ERP
-- Migration: 047_inventory_supplier_invoice_register
-- Institution-scoped supplier invoices matched to received purchase-order value.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE inv_supplier_invoices (
    supplier_invoice_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    supplier_id BIGINT UNSIGNED NOT NULL,
    purchase_order_id BIGINT UNSIGNED NOT NULL,
    supplier_invoice_number VARCHAR(100) NOT NULL,
    invoice_date DATE NOT NULL,
    due_date DATE NULL,
    invoice_amount DECIMAL(13,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    status ENUM('verified') NOT NULL DEFAULT 'verified',
    notes VARCHAR(500) NULL,
    verified_by_user_id BIGINT UNSIGNED NOT NULL,
    verified_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (supplier_invoice_id),
    UNIQUE KEY uq_inv_supplier_invoice_scope (tenant_id,institution_id,supplier_invoice_id),
    UNIQUE KEY uq_inv_supplier_invoice_number (tenant_id,institution_id,supplier_id,supplier_invoice_number),
    KEY idx_inv_supplier_invoice_order (tenant_id,institution_id,purchase_order_id,status,invoice_date),
    CONSTRAINT ck_inv_supplier_invoice_amount CHECK (invoice_amount > 0),
    CONSTRAINT ck_inv_supplier_invoice_dates CHECK (due_date IS NULL OR due_date >= invoice_date),
    CONSTRAINT fk_inv_supplier_invoice_supplier FOREIGN KEY (tenant_id,institution_id,supplier_id)
        REFERENCES inv_suppliers (tenant_id,institution_id,supplier_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_invoice_order FOREIGN KEY (tenant_id,institution_id,purchase_order_id)
        REFERENCES inv_purchase_orders (tenant_id,institution_id,purchase_order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_invoice_actor FOREIGN KEY (tenant_id,verified_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Verified supplier invoices matched to received purchase-order value';
