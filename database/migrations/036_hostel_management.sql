-- Education ERP
-- Migration: 036_hostel_management
-- Institution-scoped buildings, rooms, beds, student stays and hostel billing.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE hst_buildings (
    building_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    building_code VARCHAR(40) NOT NULL,
    building_name VARCHAR(150) NOT NULL,
    gender_policy ENUM('any','male','female') NOT NULL DEFAULT 'any',
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (building_id),
    UNIQUE KEY uq_hst_buildings_scope (tenant_id,institution_id,building_id),
    UNIQUE KEY uq_hst_building_code (tenant_id,institution_id,building_code),
    KEY idx_hst_building_status (tenant_id,institution_id,status,building_name),
    CONSTRAINT fk_hst_building_institution FOREIGN KEY (tenant_id,institution_id) REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_building_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Institution hostel buildings';

CREATE TABLE hst_rooms (
    room_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    building_id BIGINT UNSIGNED NOT NULL,
    room_code VARCHAR(40) NOT NULL,
    floor_label VARCHAR(30) NULL,
    room_type ENUM('dormitory','shared','private','other') NOT NULL DEFAULT 'shared',
    status ENUM('active','inactive','maintenance') NOT NULL DEFAULT 'active',
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (room_id),
    UNIQUE KEY uq_hst_rooms_scope (tenant_id,institution_id,room_id),
    UNIQUE KEY uq_hst_room_code (tenant_id,institution_id,building_id,room_code),
    KEY idx_hst_room_building (tenant_id,institution_id,building_id,status),
    CONSTRAINT fk_hst_room_building FOREIGN KEY (tenant_id,institution_id,building_id) REFERENCES hst_buildings (tenant_id,institution_id,building_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_room_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel rooms within buildings';

CREATE TABLE hst_beds (
    bed_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    room_id BIGINT UNSIGNED NOT NULL,
    bed_code VARCHAR(40) NOT NULL,
    status ENUM('active','inactive','maintenance') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (bed_id),
    UNIQUE KEY uq_hst_beds_scope (tenant_id,institution_id,bed_id),
    UNIQUE KEY uq_hst_bed_code (tenant_id,institution_id,room_id,bed_code),
    KEY idx_hst_bed_room (tenant_id,institution_id,room_id,status),
    CONSTRAINT fk_hst_bed_room FOREIGN KEY (tenant_id,institution_id,room_id) REFERENCES hst_rooms (tenant_id,institution_id,room_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_bed_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Individually assignable hostel beds';

CREATE TABLE hst_allocations (
    allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    bed_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NULL,
    status ENUM('reserved','checked_in','checked_out','cancelled') NOT NULL DEFAULT 'reserved',
    active_bed_id BIGINT UNSIGNED AS (CASE WHEN status IN ('reserved','checked_in') THEN bed_id ELSE NULL END) PERSISTENT,
    active_student_id BIGINT UNSIGNED AS (CASE WHEN status IN ('reserved','checked_in') THEN student_id ELSE NULL END) PERSISTENT,
    notes VARCHAR(500) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (allocation_id),
    UNIQUE KEY uq_hst_allocations_scope (tenant_id,institution_id,allocation_id),
    UNIQUE KEY uq_hst_active_bed (tenant_id,institution_id,active_bed_id),
    UNIQUE KEY uq_hst_active_student (tenant_id,institution_id,active_student_id),
    KEY idx_hst_allocation_history (tenant_id,institution_id,student_id,start_date,status),
    CONSTRAINT ck_hst_allocation_dates CHECK (end_date IS NULL OR end_date >= start_date),
    CONSTRAINT fk_hst_allocation_bed FOREIGN KEY (tenant_id,institution_id,bed_id) REFERENCES hst_beds (tenant_id,institution_id,bed_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_allocation_student FOREIGN KEY (tenant_id,student_id) REFERENCES stu_students (tenant_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_allocation_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id) REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_allocation_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel reservations and student stays; one active bed and one active stay per student';

CREATE TABLE hst_fee_plans (
    fee_plan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    plan_code VARCHAR(40) NOT NULL,
    plan_name VARCHAR(150) NOT NULL,
    billing_cycle ENUM('monthly','term','annual','one_time') NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    effective_from DATE NULL,
    effective_to DATE NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (fee_plan_id),
    UNIQUE KEY uq_hst_fee_plans_scope (tenant_id,institution_id,fee_plan_id),
    UNIQUE KEY uq_hst_fee_plan_code (tenant_id,institution_id,plan_code),
    CONSTRAINT ck_hst_fee_amount CHECK (amount > 0),
    CONSTRAINT ck_hst_fee_dates CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from),
    CONSTRAINT fk_hst_fee_plan_institution FOREIGN KEY (tenant_id,institution_id) REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_fee_plan_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hostel fee plans';

CREATE TABLE hst_fee_demands (
    fee_demand_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    allocation_id BIGINT UNSIGNED NOT NULL,
    fee_plan_id BIGINT UNSIGNED NOT NULL,
    demand_number VARCHAR(70) NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    demand_date DATE NOT NULL,
    due_date DATE NOT NULL,
    amount DECIMAL(13,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'INR',
    status ENUM('issued','partially_paid','paid','overdue','cancelled') NOT NULL DEFAULT 'issued',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (fee_demand_id),
    UNIQUE KEY uq_hst_fee_demands_scope (tenant_id,institution_id,fee_demand_id),
    UNIQUE KEY uq_hst_demand_number (tenant_id,institution_id,demand_number),
    UNIQUE KEY uq_hst_demand_period (tenant_id,institution_id,allocation_id,fee_plan_id,period_start,period_end),
    KEY idx_hst_demand_due (tenant_id,institution_id,status,due_date),
    CONSTRAINT ck_hst_demand_dates CHECK (period_end >= period_start AND due_date >= demand_date),
    CONSTRAINT ck_hst_demand_amount CHECK (amount > 0),
    CONSTRAINT fk_hst_demand_allocation FOREIGN KEY (tenant_id,institution_id,allocation_id) REFERENCES hst_allocations (tenant_id,institution_id,allocation_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_demand_plan FOREIGN KEY (tenant_id,institution_id,fee_plan_id) REFERENCES hst_fee_plans (tenant_id,institution_id,fee_plan_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_demand_creator FOREIGN KEY (tenant_id,created_by_user_id) REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Period-based hostel fee demands';

CREATE TABLE hst_fee_payment_allocations (
    payment_allocation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    fee_demand_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(13,2) NOT NULL,
    allocated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payment_allocation_id),
    UNIQUE KEY uq_hst_payment_demand (tenant_id,institution_id,payment_id,fee_demand_id),
    KEY idx_hst_payment_demand (tenant_id,institution_id,fee_demand_id),
    CONSTRAINT ck_hst_payment_amount CHECK (allocated_amount > 0),
    CONSTRAINT fk_hst_payment_finance FOREIGN KEY (tenant_id,institution_id,payment_id) REFERENCES fin_payments (tenant_id,institution_id,payment_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_hst_payment_demand FOREIGN KEY (tenant_id,institution_id,fee_demand_id) REFERENCES hst_fee_demands (tenant_id,institution_id,fee_demand_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Shared posted payments allocated to hostel fee demands';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('hostel.view','hostel','View hostel facilities, occupancy and student stays',1),
 ('hostel.facilities.manage','hostel','Manage hostel buildings, rooms and beds',1),
 ('hostel.allocations.view','hostel','View student hostel allocations and history',1),
 ('hostel.allocations.manage','hostel','Allocate, transfer, check in and check out students',1),
 ('hostel.fees.view','hostel','View hostel fee plans, demands, balances and receipts',1),
 ('hostel.fees.manage','hostel','Manage hostel fee plans and issue demands',1),
 ('hostel.fees.collect','hostel','Collect hostel fees and issue receipts',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('hostel.view','hostel.facilities.manage','hostel.allocations.view','hostel.allocations.manage','hostel.fees.view','hostel.fees.manage','hostel.fees.collect')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
