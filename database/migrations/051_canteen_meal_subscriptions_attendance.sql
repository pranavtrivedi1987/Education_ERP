-- Education ERP
-- Migration: 051_canteen_meal_subscriptions_attendance
-- Adds institution-scoped meal entitlements and session attendance registers.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE can_meal_sessions
    ADD COLUMN meal_slot ENUM('breakfast','lunch','dinner') NOT NULL DEFAULT 'lunch' AFTER session_name,
    ADD KEY idx_can_session_slot_date (tenant_id,institution_id,meal_slot,service_date,status);

CREATE TABLE can_meal_subscriptions (
    subscription_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    subscription_number VARCHAR(60) NOT NULL,
    meal_slot ENUM('breakfast','lunch','dinner') NOT NULL,
    valid_from DATE NOT NULL,
    valid_until DATE NOT NULL,
    status ENUM('active','suspended','ended') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (subscription_id),
    UNIQUE KEY uq_can_subscription_scope (tenant_id,institution_id,subscription_id),
    UNIQUE KEY uq_can_subscription_number (tenant_id,institution_id,subscription_number),
    UNIQUE KEY uq_can_subscription_student (tenant_id,institution_id,subscription_id,enrollment_id,student_id),
    KEY idx_can_subscription_eligibility (tenant_id,institution_id,meal_slot,status,valid_from,valid_until),
    CONSTRAINT ck_can_subscription_dates CHECK (valid_until>=valid_from),
    CONSTRAINT fk_can_subscription_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_can_subscription_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_can_subscription_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Date-bounded student meal entitlements; billing is handled separately';

CREATE TABLE can_meal_attendance (
    attendance_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    attendance_status ENUM('served','absent','excused') NOT NULL,
    marked_by_user_id BIGINT UNSIGNED NOT NULL,
    marked_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (attendance_id),
    UNIQUE KEY uq_can_attendance_scope (tenant_id,institution_id,attendance_id),
    UNIQUE KEY uq_can_attendance_once (tenant_id,institution_id,session_id,subscription_id),
    KEY idx_can_attendance_session (tenant_id,institution_id,session_id,attendance_status),
    KEY idx_can_attendance_student (tenant_id,institution_id,student_id,marked_at),
    CONSTRAINT fk_can_attendance_session FOREIGN KEY (tenant_id,institution_id,session_id)
        REFERENCES can_meal_sessions (tenant_id,institution_id,session_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_can_attendance_subscription FOREIGN KEY (tenant_id,institution_id,subscription_id,enrollment_id,student_id)
        REFERENCES can_meal_subscriptions (tenant_id,institution_id,subscription_id,enrollment_id,student_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_can_attendance_marker FOREIGN KEY (tenant_id,marked_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One auditable meal attendance outcome per subscription and meal session';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
    ('canteen.subscriptions.manage','canteen','Create and manage student meal subscriptions',1),
    ('canteen.attendance.manage','canteen','Record meal attendance for eligible subscriptions',1),
    ('canteen.attendance.view','canteen','View meal attendance registers and summaries',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('canteen.subscriptions.manage','canteen.attendance.manage','canteen.attendance.view')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
