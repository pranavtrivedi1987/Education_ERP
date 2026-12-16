-- Migration: 018_timetable_management
-- Target: MariaDB 10.11+

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE acad_timetable_entries (
    timetable_entry_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    offering_id BIGINT UNSIGNED NOT NULL,
    offering_subject_id BIGINT UNSIGNED NOT NULL,
    weekday TINYINT UNSIGNED NOT NULL,
    period_number SMALLINT UNSIGNED NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    room_label VARCHAR(100) NULL,
    notes VARCHAR(500) NULL,
    status ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (timetable_entry_id),
    UNIQUE KEY uq_timetable_offering_slot (tenant_id,institution_id,academic_year_id,offering_id,weekday,period_number),
    KEY idx_timetable_week_view (tenant_id,institution_id,academic_year_id,weekday,start_time),
    KEY idx_timetable_room_conflict (tenant_id,institution_id,weekday,room_label,start_time,end_time,status),
    CONSTRAINT ck_timetable_weekday CHECK (weekday BETWEEN 1 AND 7),
    CONSTRAINT ck_timetable_period CHECK (period_number BETWEEN 1 AND 30),
    CONSTRAINT ck_timetable_time CHECK (end_time > start_time),
    CONSTRAINT fk_timetable_offering FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id)
        REFERENCES acad_academic_offerings (tenant_id,institution_id,academic_year_id,offering_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_timetable_offering_subject FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id,offering_subject_id)
        REFERENCES acad_academic_offering_subjects (tenant_id,institution_id,academic_year_id,offering_id,offering_subject_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_timetable_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Weekly timetable slots scoped to an academic offering and assigned subject';

INSERT INTO auth_permissions (permission_key, permission_name, module_key, description, is_active)
VALUES
 ('timetable.view','View timetable','academics','View weekly academic timetables',1),
 ('timetable.manage','Manage timetable','academics','Create and cancel weekly timetable slots',1);

INSERT INTO auth_role_permissions (tenant_id,role_id,permission_id,granted_by_user_id)
SELECT r.tenant_id,r.role_id,p.permission_id,NULL
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN ('timetable.view','timetable.manage')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL
  AND NOT EXISTS (
    SELECT 1 FROM auth_role_permissions rp
    WHERE rp.tenant_id=r.tenant_id AND rp.role_id=r.role_id AND rp.permission_id=p.permission_id
  );
