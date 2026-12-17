-- Education ERP
-- Migration: 046_inventory_supplier_payment_settlement
-- Institution-scoped supplier disbursements against received inventory liabilities.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE inv_supplier_payments (
    supplier_payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    purchase_order_id BIGINT UNSIGNED NOT NULL,
    payment_method_id BIGINT UNSIGNED NOT NULL,
    payment_number VARCHAR(70) NOT NULL,
    external_transaction_reference VARCHAR(190) NULL,
    amount DECIMAL(13,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    status ENUM('posted') NOT NULL DEFAULT 'posted',
    paid_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    paid_by_user_id BIGINT UNSIGNED NOT NULL,
    notes VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (supplier_payment_id),
    UNIQUE KEY uq_inv_supplier_payment_scope (tenant_id,institution_id,supplier_payment_id),
    UNIQUE KEY uq_inv_supplier_payment_number (tenant_id,institution_id,payment_number),
    UNIQUE KEY uq_inv_supplier_payment_reference (tenant_id,institution_id,external_transaction_reference),
    KEY idx_inv_supplier_payment_order (tenant_id,institution_id,purchase_order_id,status,paid_at),
    CONSTRAINT ck_inv_supplier_payment_amount CHECK (amount > 0),
    CONSTRAINT fk_inv_supplier_payment_order FOREIGN KEY (tenant_id,institution_id,purchase_order_id)
        REFERENCES inv_purchase_orders (tenant_id,institution_id,purchase_order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_payment_method FOREIGN KEY (tenant_id,institution_id,payment_method_id)
        REFERENCES fin_payment_methods (tenant_id,institution_id,payment_method_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_payment_actor FOREIGN KEY (tenant_id,paid_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only institution supplier disbursements against received inventory orders';
