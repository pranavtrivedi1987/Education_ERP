-- Education ERP
-- Migration: 014_admission_recurring_installments
-- Adds idempotent installment generation for active student enrollments.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE fin_fee_structure_items
    ADD UNIQUE KEY uq_fin_fee_structure_items_scope (tenant_id,institution_id,fee_structure_item_id);

CREATE TABLE fin_fee_installment_schedule (
    installment_schedule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    fee_structure_item_id BIGINT UNSIGNED NOT NULL,
    fee_demand_id BIGINT UNSIGNED NOT NULL,
    frequency ENUM('one_time','monthly','quarterly','annual') NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    due_date DATE NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (installment_schedule_id),
    UNIQUE KEY uq_fin_installment_period (tenant_id,institution_id,enrollment_id,fee_structure_item_id,period_start),
    KEY idx_fin_installment_demand (tenant_id,institution_id,fee_demand_id),
    CONSTRAINT ck_fin_installment_dates CHECK (period_end >= period_start AND due_date >= period_start),
    CONSTRAINT fk_fin_installment_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_installment_item FOREIGN KEY (tenant_id,institution_id,fee_structure_item_id)
        REFERENCES fin_fee_structure_items (tenant_id,institution_id,fee_structure_item_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_fin_installment_demand FOREIGN KEY (tenant_id,institution_id,fee_demand_id)
        REFERENCES fin_fee_demands (tenant_id,institution_id,fee_demand_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Idempotency ledger linking each enrollment fee item and billing period to its demand';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES ('admission.finance.installments','admissions','Generate scheduled fee installments for active enrollments',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key='admission.finance.installments'
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
