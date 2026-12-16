-- Education ERP
-- Migration: 033_vehicle_maintenance_and_compliance
-- Target: MariaDB 10.11+
-- Institution-scoped vehicle maintenance and driver/vehicle compliance records.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE trn_vehicle_maintenance (
    maintenance_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    service_type ENUM('preventive','repair','inspection','tyre','other') NOT NULL DEFAULT 'preventive',
    service_title VARCHAR(190) NOT NULL,
    scheduled_date DATE NOT NULL,
    completed_date DATE NULL,
    odometer_km INT UNSIGNED NULL,
    next_service_due_date DATE NULL,
    next_service_odometer_km INT UNSIGNED NULL,
    vendor_name VARCHAR(190) NULL,
    invoice_reference VARCHAR(120) NULL,
    cost_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    status ENUM('scheduled','in_progress','completed','cancelled') NOT NULL DEFAULT 'scheduled',
    notes VARCHAR(1000) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (maintenance_id),
    UNIQUE KEY uq_trn_vehicle_maintenance_scope (tenant_id,institution_id,maintenance_id),
    KEY idx_trn_vehicle_maintenance_due (tenant_id,institution_id,status,scheduled_date),
    KEY idx_trn_vehicle_maintenance_vehicle (tenant_id,institution_id,vehicle_id,scheduled_date),
    CONSTRAINT ck_trn_vehicle_maintenance_cost CHECK (cost_amount >= 0),
    CONSTRAINT ck_trn_vehicle_maintenance_odometer CHECK (odometer_km IS NULL OR odometer_km <= 9999999),
    CONSTRAINT ck_trn_vehicle_maintenance_next_odometer CHECK (next_service_odometer_km IS NULL OR next_service_odometer_km <= 9999999),
    CONSTRAINT ck_trn_vehicle_maintenance_dates CHECK (completed_date IS NULL OR completed_date >= scheduled_date),
    CONSTRAINT ck_trn_vehicle_maintenance_next_date CHECK (next_service_due_date IS NULL OR next_service_due_date >= scheduled_date),
    CONSTRAINT fk_trn_vehicle_maintenance_vehicle FOREIGN KEY (tenant_id,institution_id,vehicle_id)
        REFERENCES trn_vehicles (tenant_id,institution_id,vehicle_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_vehicle_maintenance_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_vehicle_maintenance_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Vehicle service, repair, inspection and maintenance history';

CREATE TABLE trn_compliance_documents (
    document_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NULL,
    driver_id BIGINT UNSIGNED NULL,
    document_type ENUM('vehicle_registration','insurance','fitness_certificate','route_permit','pollution_certificate','driver_license','other') NOT NULL,
    document_number VARCHAR(120) NULL,
    issuing_authority VARCHAR(190) NULL,
    issue_date DATE NULL,
    expiry_date DATE NULL,
    storage_key VARCHAR(500) NULL,
    status ENUM('active','revoked') NOT NULL DEFAULT 'active',
    notes VARCHAR(1000) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (document_id),
    UNIQUE KEY uq_trn_compliance_document_scope (tenant_id,institution_id,document_id),
    UNIQUE KEY uq_trn_compliance_document_storage (tenant_id,institution_id,storage_key),
    KEY idx_trn_compliance_vehicle_expiry (tenant_id,institution_id,vehicle_id,status,expiry_date),
    KEY idx_trn_compliance_driver_expiry (tenant_id,institution_id,driver_id,status,expiry_date),
    CONSTRAINT ck_trn_compliance_document_owner CHECK ((vehicle_id IS NOT NULL AND driver_id IS NULL) OR (vehicle_id IS NULL AND driver_id IS NOT NULL)),
    CONSTRAINT ck_trn_compliance_document_dates CHECK (issue_date IS NULL OR expiry_date IS NULL OR expiry_date >= issue_date),
    CONSTRAINT fk_trn_compliance_vehicle FOREIGN KEY (tenant_id,institution_id,vehicle_id)
        REFERENCES trn_vehicles (tenant_id,institution_id,vehicle_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_compliance_driver FOREIGN KEY (tenant_id,institution_id,driver_id)
        REFERENCES trn_drivers (tenant_id,institution_id,driver_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_compliance_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_compliance_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Vehicle and driver compliance documents and expiry register';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('transport.maintenance.view','transport','View vehicle maintenance history and schedules',1),
 ('transport.maintenance.manage','transport','Create and update vehicle maintenance records',1),
 ('transport.compliance.view','transport','View vehicle and driver compliance records',1),
 ('transport.compliance.manage','transport','Register and update vehicle and driver compliance documents',1),
 ('transport.compliance.download','transport','Download security-cleared transport compliance files',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN (
 'transport.maintenance.view','transport.maintenance.manage',
 'transport.compliance.view','transport.compliance.manage','transport.compliance.download'
)
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
