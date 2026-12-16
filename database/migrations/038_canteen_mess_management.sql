-- Education ERP
-- Migration: 038_canteen_mess_management
-- Institution-scoped menus, meal sessions, orders and sales lines.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE can_categories (
 category_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id BIGINT UNSIGNED NOT NULL, institution_id BIGINT UNSIGNED NOT NULL,
 category_name VARCHAR(120) NOT NULL, status ENUM('active','inactive') NOT NULL DEFAULT 'active', created_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), PRIMARY KEY(category_id),
 UNIQUE KEY uq_can_category_scope(tenant_id,institution_id,category_id), UNIQUE KEY uq_can_category_name(tenant_id,institution_id,category_name),
 CONSTRAINT fk_can_category_institution FOREIGN KEY(tenant_id,institution_id) REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_can_category_creator FOREIGN KEY(tenant_id,created_by_user_id) REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE can_items (
 item_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id BIGINT UNSIGNED NOT NULL, institution_id BIGINT UNSIGNED NOT NULL, category_id BIGINT UNSIGNED NULL,
 item_name VARCHAR(160) NOT NULL, description VARCHAR(500) NULL, unit_price DECIMAL(12,2) NOT NULL, status ENUM('active','inactive') NOT NULL DEFAULT 'active',
 created_by_user_id BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), PRIMARY KEY(item_id),
 UNIQUE KEY uq_can_item_scope(tenant_id,institution_id,item_id), KEY idx_can_item_category(tenant_id,institution_id,category_id,status),
 CONSTRAINT ck_can_item_price CHECK(unit_price>=0),
 CONSTRAINT fk_can_item_category FOREIGN KEY(tenant_id,institution_id,category_id) REFERENCES can_categories(tenant_id,institution_id,category_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_can_item_institution FOREIGN KEY(tenant_id,institution_id) REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_can_item_creator FOREIGN KEY(tenant_id,created_by_user_id) REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE can_meal_sessions (
 session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id BIGINT UNSIGNED NOT NULL, institution_id BIGINT UNSIGNED NOT NULL,
 session_name VARCHAR(100) NOT NULL, service_date DATE NOT NULL, starts_at TIME NOT NULL, ends_at TIME NOT NULL,
 status ENUM('scheduled','open','closed','cancelled') NOT NULL DEFAULT 'scheduled', created_by_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), PRIMARY KEY(session_id),
 UNIQUE KEY uq_can_session_scope(tenant_id,institution_id,session_id), KEY idx_can_session_date(tenant_id,institution_id,service_date,status),
 CONSTRAINT ck_can_session_times CHECK(ends_at>starts_at),
 CONSTRAINT fk_can_session_institution FOREIGN KEY(tenant_id,institution_id) REFERENCES org_institutions(tenant_id,institution_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_can_session_creator FOREIGN KEY(tenant_id,created_by_user_id) REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE can_orders (
 order_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id BIGINT UNSIGNED NOT NULL, institution_id BIGINT UNSIGNED NOT NULL, session_id BIGINT UNSIGNED NOT NULL,
 order_number VARCHAR(50) NOT NULL, customer_label VARCHAR(150) NULL, order_status ENUM('placed','cancelled','fulfilled') NOT NULL DEFAULT 'placed',
 total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00, created_by_user_id BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY(order_id), UNIQUE KEY uq_can_order_scope(tenant_id,institution_id,order_id), UNIQUE KEY uq_can_order_number(tenant_id,institution_id,order_number),
 KEY idx_can_orders_session(tenant_id,institution_id,session_id,created_at),
 CONSTRAINT ck_can_order_total CHECK(total_amount>=0),
 CONSTRAINT fk_can_order_session FOREIGN KEY(tenant_id,institution_id,session_id) REFERENCES can_meal_sessions(tenant_id,institution_id,session_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_can_order_creator FOREIGN KEY(tenant_id,created_by_user_id) REFERENCES auth_users(tenant_id,user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE can_order_lines (
 order_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id BIGINT UNSIGNED NOT NULL, institution_id BIGINT UNSIGNED NOT NULL,
 order_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, item_name_snapshot VARCHAR(160) NOT NULL,
 quantity SMALLINT UNSIGNED NOT NULL, unit_price DECIMAL(12,2) NOT NULL, line_total DECIMAL(14,2) AS (quantity*unit_price) PERSISTENT,
 PRIMARY KEY(order_line_id), UNIQUE KEY uq_can_order_line_scope(tenant_id,institution_id,order_line_id),
 KEY idx_can_order_lines_order(tenant_id,institution_id,order_id),
 CONSTRAINT ck_can_order_line_values CHECK(quantity>0 AND unit_price>=0),
 CONSTRAINT fk_can_order_line_order FOREIGN KEY(tenant_id,institution_id,order_id) REFERENCES can_orders(tenant_id,institution_id,order_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 CONSTRAINT fk_can_order_line_item FOREIGN KEY(tenant_id,institution_id,item_id) REFERENCES can_items(tenant_id,institution_id,item_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO auth_permissions(permission_key,module_key,description,is_active) VALUES
('canteen.view','canteen','View canteen menu, meal sessions and sales',1),
('canteen.catalog.manage','canteen','Manage canteen categories and menu items',1),
('canteen.sessions.manage','canteen','Manage meal sessions',1),
('canteen.orders.create','canteen','Place canteen orders',1),
('canteen.orders.manage','canteen','Manage and fulfil canteen orders',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions(tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id FROM auth_roles r INNER JOIN auth_permissions p
ON p.permission_key IN ('canteen.view','canteen.catalog.manage','canteen.sessions.manage','canteen.orders.create','canteen.orders.manage')
WHERE r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
