-- Education ERP
-- Migration: 031_student_transport_allocations
-- Target: MariaDB 10.11+
-- Institution-scoped student-to-route/stop allocations linked to active enrolments.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE trn_route_stops
    ADD UNIQUE KEY uq_trn_route_stops_route_id (tenant_id,institution_id,route_id,route_stop_id);

CREATE TABLE trn_student_allocations (
    allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    route_id BIGINT UNSIGNED NOT NULL,
    route_stop_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NULL,
    driver_id BIGINT UNSIGNED NULL,
    trip_type ENUM('both','pickup_only','dropoff_only') NOT NULL DEFAULT 'both',
    start_date DATE NOT NULL,
    end_date DATE NULL,
    status ENUM('active','suspended','ended') NOT NULL DEFAULT 'active',
    active_enrollment_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status='active' THEN enrollment_id ELSE NULL END
    ) PERSISTENT,
    pickup_authorized_name VARCHAR(190) NULL,
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (allocation_id),
    UNIQUE KEY uq_trn_student_allocations_scope (tenant_id,institution_id,allocation_id),
    UNIQUE KEY uq_trn_student_allocation_active_enrollment (tenant_id,institution_id,active_enrollment_id),
    KEY idx_trn_student_allocations_student (tenant_id,institution_id,student_id,status),
    KEY idx_trn_student_allocations_route_stop (tenant_id,institution_id,route_id,route_stop_id,status),
    KEY idx_trn_student_allocations_dates (tenant_id,institution_id,start_date,end_date),
    CONSTRAINT ck_trn_student_allocation_dates CHECK (end_date IS NULL OR end_date >= start_date),
    CONSTRAINT fk_trn_student_allocation_student FOREIGN KEY (tenant_id,student_id)
        REFERENCES stu_students (tenant_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_route FOREIGN KEY (tenant_id,institution_id,route_id)
        REFERENCES trn_routes (tenant_id,institution_id,route_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_stop FOREIGN KEY (tenant_id,institution_id,route_id,route_stop_id)
        REFERENCES trn_route_stops (tenant_id,institution_id,route_id,route_stop_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_vehicle FOREIGN KEY (tenant_id,institution_id,vehicle_id)
        REFERENCES trn_vehicles (tenant_id,institution_id,vehicle_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_driver FOREIGN KEY (tenant_id,institution_id,driver_id)
        REFERENCES trn_drivers (tenant_id,institution_id,driver_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_updater FOREIGN KEY (tenant_id,updated_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Student transport allocation to an active institution enrolment, route, and stop';

CREATE TABLE trn_student_allocation_history (
    history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    event_type ENUM('created','status_changed','details_updated') NOT NULL,
    old_status ENUM('active','suspended','ended') NULL,
    new_status ENUM('active','suspended','ended') NULL,
    event_notes VARCHAR(500) NULL,
    changed_by_user_id BIGINT UNSIGNED NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (history_id),
    KEY idx_trn_student_allocation_history (tenant_id,institution_id,allocation_id,occurred_at),
    CONSTRAINT fk_trn_student_allocation_history_allocation FOREIGN KEY (tenant_id,institution_id,allocation_id)
        REFERENCES trn_student_allocations (tenant_id,institution_id,allocation_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_trn_student_allocation_history_user FOREIGN KEY (tenant_id,changed_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Append-only history of student transport allocation changes';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('transport.allocations.view','transport','View student transport allocations',1),
 ('transport.allocations.manage','transport','Create and update student transport allocations',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('transport.allocations.view','transport.allocations.manage')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
