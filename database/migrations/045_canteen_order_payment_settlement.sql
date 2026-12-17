-- Education ERP
-- Migration: 045_canteen_order_payment_settlement
-- Institution-scoped payment allocations for canteen orders.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE can_order_payment_allocations (
    allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (allocation_id),
    UNIQUE KEY uq_can_order_payment_scope (tenant_id,institution_id,allocation_id),
    UNIQUE KEY uq_can_order_payment_once (tenant_id,institution_id,payment_id),
    KEY idx_can_order_payment_order (tenant_id,institution_id,order_id),
    CONSTRAINT ck_can_order_payment_amount CHECK (allocated_amount > 0),
    CONSTRAINT fk_can_order_payment_order FOREIGN KEY (tenant_id,institution_id,order_id)
        REFERENCES can_orders (tenant_id,institution_id,order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_can_order_payment_payment FOREIGN KEY (tenant_id,institution_id,payment_id)
        REFERENCES fin_payments (tenant_id,institution_id,payment_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Posted customer payments allocated to canteen orders';
