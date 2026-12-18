-- Education ERP
-- Migration: 065_hostel_inspection_maintenance_links
-- Idempotent linkage from a failed inspection checklist item to its repair work order.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE hst_inspection_items
    ADD UNIQUE KEY uq_hst_inspection_item_scope (tenant_id,institution_id,inspection_item_id);

CREATE TABLE hst_inspection_maintenance_links (
    inspection_maintenance_link_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    inspection_item_id BIGINT UNSIGNED NOT NULL,
    maintenance_request_id BIGINT UNSIGNED NOT NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (inspection_maintenance_link_id),
    UNIQUE KEY uq_hst_inspection_maintenance_item (tenant_id,institution_id,inspection_item_id),
    UNIQUE KEY uq_hst_inspection_maintenance_request (tenant_id,institution_id,maintenance_request_id),
    KEY idx_hst_inspection_maintenance_created (tenant_id,institution_id,created_at),
    CONSTRAINT fk_hst_inspection_maintenance_item FOREIGN KEY (tenant_id,institution_id,inspection_item_id)
        REFERENCES hst_inspection_items (tenant_id,institution_id,inspection_item_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_inspection_maintenance_request FOREIGN KEY (tenant_id,institution_id,maintenance_request_id)
        REFERENCES hst_maintenance_requests (tenant_id,institution_id,maintenance_request_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_inspection_maintenance_actor FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='One repair work order linked to each failed hostel inspection item';
