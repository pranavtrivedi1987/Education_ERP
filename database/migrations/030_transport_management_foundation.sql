-- Education ERP
-- Migration: 030_transport_management_foundation
-- Target: MariaDB 10.11+
-- Institution-scoped transport settings, fleet, drivers, routes, and stops.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE trn_institution_settings (
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    emergency_contact_name VARCHAR(150) NULL,
    emergency_contact_phone VARCHAR(40) NULL,
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (tenant_id,institution_id),
    CONSTRAINT fk_trn_settings_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_settings_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_settings_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution transport module settings';

CREATE TABLE trn_vehicles (
    vehicle_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    registration_number VARCHAR(40) NOT NULL,
    vehicle_type ENUM('bus','minibus','van','car','other') NOT NULL DEFAULT 'bus',
    make VARCHAR(100) NULL,
    model VARCHAR(100) NULL,
    manufacture_year SMALLINT UNSIGNED NULL,
    seating_capacity SMALLINT UNSIGNED NOT NULL,
    insurance_expiry DATE NULL,
    fitness_expiry DATE NULL,
    permit_expiry DATE NULL,
    status ENUM('active','maintenance','inactive','retired') NOT NULL DEFAULT 'active',
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (vehicle_id),
    UNIQUE KEY uq_trn_vehicles_scope (tenant_id,institution_id,vehicle_id),
    UNIQUE KEY uq_trn_vehicle_registration (tenant_id,institution_id,registration_number),
    KEY idx_trn_vehicles_status (tenant_id,institution_id,status,registration_number),
    CONSTRAINT ck_trn_vehicle_capacity CHECK (seating_capacity BETWEEN 1 AND 100),
    CONSTRAINT ck_trn_vehicle_year CHECK (manufacture_year IS NULL OR manufacture_year BETWEEN 1900 AND 2100),
    CONSTRAINT fk_trn_vehicle_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_vehicle_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-owned transport fleet vehicles';

CREATE TABLE trn_drivers (
    driver_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NULL,
    full_name VARCHAR(190) NOT NULL,
    phone VARCHAR(40) NOT NULL,
    email VARCHAR(190) NULL,
    license_number VARCHAR(80) NOT NULL,
    license_class VARCHAR(60) NULL,
    license_expiry DATE NOT NULL,
    status ENUM('active','on_leave','suspended','inactive') NOT NULL DEFAULT 'active',
    emergency_contact_name VARCHAR(150) NULL,
    emergency_contact_phone VARCHAR(40) NULL,
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (driver_id),
    UNIQUE KEY uq_trn_drivers_scope (tenant_id,institution_id,driver_id),
    UNIQUE KEY uq_trn_driver_license (tenant_id,institution_id,license_number),
    UNIQUE KEY uq_trn_driver_staff (tenant_id,institution_id,staff_id),
    KEY idx_trn_drivers_status (tenant_id,institution_id,status,full_name),
    CONSTRAINT fk_trn_driver_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_driver_staff FOREIGN KEY (tenant_id,institution_id,staff_id)
        REFERENCES hr_staff_members (tenant_id,institution_id,staff_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_driver_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution transport drivers and licence records';

CREATE TABLE trn_routes (
    route_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    route_code VARCHAR(40) NOT NULL,
    route_name VARCHAR(150) NOT NULL,
    start_location VARCHAR(190) NOT NULL,
    end_location VARCHAR(190) NOT NULL,
    estimated_duration_minutes SMALLINT UNSIGNED NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (route_id),
    UNIQUE KEY uq_trn_routes_scope (tenant_id,institution_id,route_id),
    UNIQUE KEY uq_trn_route_code (tenant_id,institution_id,route_code),
    KEY idx_trn_routes_status (tenant_id,institution_id,status,route_name),
    CONSTRAINT ck_trn_route_duration CHECK (estimated_duration_minutes IS NULL OR estimated_duration_minutes BETWEEN 1 AND 1440),
    CONSTRAINT fk_trn_route_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_route_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution transport routes';

CREATE TABLE trn_route_stops (
    route_stop_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    route_id BIGINT UNSIGNED NOT NULL,
    stop_sequence SMALLINT UNSIGNED NOT NULL,
    stop_name VARCHAR(190) NOT NULL,
    landmark VARCHAR(255) NULL,
    pickup_time TIME NULL,
    dropoff_time TIME NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (route_stop_id),
    UNIQUE KEY uq_trn_route_stops_scope (tenant_id,institution_id,route_stop_id),
    UNIQUE KEY uq_trn_route_stop_sequence (tenant_id,institution_id,route_id,stop_sequence),
    KEY idx_trn_route_stops_order (tenant_id,institution_id,route_id,status,stop_sequence),
    CONSTRAINT ck_trn_stop_sequence CHECK (stop_sequence BETWEEN 1 AND 500),
    CONSTRAINT fk_trn_stop_route FOREIGN KEY (tenant_id,institution_id,route_id)
        REFERENCES trn_routes (tenant_id,institution_id,route_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Ordered pickup and drop-off stops for institution routes';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('transport.settings.view','transport','View institution transport settings',1),
 ('transport.settings.manage','transport','Manage institution transport settings',1),
 ('transport.vehicles.view','transport','View institution transport vehicles',1),
 ('transport.vehicles.manage','transport','Create and update institution transport vehicles',1),
 ('transport.drivers.view','transport','View institution transport drivers',1),
 ('transport.drivers.manage','transport','Create and update institution transport drivers',1),
 ('transport.routes.view','transport','View institution transport routes and stops',1),
 ('transport.routes.manage','transport','Create and update institution transport routes and stops',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN (
 'transport.settings.view','transport.settings.manage',
 'transport.vehicles.view','transport.vehicles.manage',
 'transport.drivers.view','transport.drivers.manage',
 'transport.routes.view','transport.routes.manage'
)
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
