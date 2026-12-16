-- Education ERP
-- Migration: 027_staff_payroll_payments
-- Append-only manual records of payroll disbursements.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hr_payroll_payments (
    payroll_payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payroll_item_id BIGINT UNSIGNED NOT NULL,
    payment_reference VARCHAR(100) NOT NULL,
    payment_method ENUM('bank_transfer','upi','cheque','cash','other') NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    paid_on DATE NOT NULL,
    notes VARCHAR(500) NULL,
    recorded_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payroll_payment_id),
    UNIQUE KEY uq_hr_payroll_payment_reference (tenant_id,institution_id,payment_reference),
    UNIQUE KEY uq_hr_payroll_payment_scope (tenant_id,institution_id,payroll_payment_id),
    KEY idx_hr_payroll_payment_item (tenant_id,institution_id,payroll_item_id,paid_on),
    CONSTRAINT ck_hr_payroll_payment_amount CHECK (amount > 0),
    CONSTRAINT fk_hr_payroll_payment_item FOREIGN KEY (tenant_id,institution_id,payroll_item_id)
        REFERENCES hr_payroll_items (tenant_id,institution_id,payroll_item_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hr_payroll_payment_recorder FOREIGN KEY (tenant_id,recorded_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only manual records of finalized staff payroll disbursements';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES ('staff.payroll.pay','hr','Record and view staff payroll disbursements',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='staff.payroll.pay'
WHERE r.role_key IN ('tenant_admin','institution_admin')
 AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
