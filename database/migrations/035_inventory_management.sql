-- Education ERP
-- Migration: 035_inventory_management
-- Target: MariaDB 10.11+
-- Institution-scoped suppliers, stock catalogues, purchasing and append-only stock movements.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE inv_suppliers (
    supplier_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    supplier_code VARCHAR(40) NOT NULL,
    supplier_name VARCHAR(190) NOT NULL,
    contact_name VARCHAR(150) NULL,
    phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    tax_registration_number VARCHAR(40) NULL,
    address VARCHAR(1000) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (supplier_id),
    UNIQUE KEY uq_inv_suppliers_scope (tenant_id,institution_id,supplier_id),
    UNIQUE KEY uq_inv_supplier_code (tenant_id,institution_id,supplier_code),
    KEY idx_inv_suppliers_status (tenant_id,institution_id,status,supplier_name),
    CONSTRAINT fk_inv_supplier_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_supplier_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped inventory suppliers';

CREATE TABLE inv_categories (
    category_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    parent_category_id BIGINT UNSIGNED NULL,
    category_code VARCHAR(40) NOT NULL,
    category_name VARCHAR(150) NOT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (category_id),
    UNIQUE KEY uq_inv_categories_scope (tenant_id,institution_id,category_id),
    UNIQUE KEY uq_inv_category_code (tenant_id,institution_id,category_code),
    KEY idx_inv_categories_parent (tenant_id,institution_id,parent_category_id,status),
    CONSTRAINT fk_inv_category_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_category_parent FOREIGN KEY (tenant_id,institution_id,parent_category_id)
        REFERENCES inv_categories (tenant_id,institution_id,category_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_category_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped stock item categories';

CREATE TABLE inv_items (
    item_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    category_id BIGINT UNSIGNED NULL,
    sku VARCHAR(80) NOT NULL,
    item_name VARCHAR(190) NOT NULL,
    description VARCHAR(1000) NULL,
    unit_of_measure VARCHAR(30) NOT NULL DEFAULT 'unit',
    reorder_level DECIMAL(13,3) NOT NULL DEFAULT 0.000,
    default_unit_cost DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (item_id),
    UNIQUE KEY uq_inv_items_scope (tenant_id,institution_id,item_id),
    UNIQUE KEY uq_inv_item_sku (tenant_id,institution_id,sku),
    KEY idx_inv_items_category (tenant_id,institution_id,category_id,status),
    KEY idx_inv_items_name (tenant_id,institution_id,status,item_name),
    CONSTRAINT ck_inv_item_reorder CHECK (reorder_level >= 0),
    CONSTRAINT ck_inv_item_cost CHECK (default_unit_cost >= 0),
    CONSTRAINT fk_inv_item_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_item_category FOREIGN KEY (tenant_id,institution_id,category_id)
        REFERENCES inv_categories (tenant_id,institution_id,category_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_item_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution stock catalogue and reorder thresholds';

CREATE TABLE inv_locations (
    location_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    location_code VARCHAR(40) NOT NULL,
    location_name VARCHAR(150) NOT NULL,
    location_type ENUM('store','warehouse','laboratory','library','office','other') NOT NULL DEFAULT 'store',
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (location_id),
    UNIQUE KEY uq_inv_locations_scope (tenant_id,institution_id,location_id),
    UNIQUE KEY uq_inv_location_code (tenant_id,institution_id,location_code),
    KEY idx_inv_locations_status (tenant_id,institution_id,status,location_name),
    CONSTRAINT fk_inv_location_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_location_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution stock rooms, stores and issue locations';

CREATE TABLE inv_purchase_orders (
    purchase_order_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    supplier_id BIGINT UNSIGNED NOT NULL,
    order_number VARCHAR(60) NOT NULL,
    order_date DATE NOT NULL,
    expected_date DATE NULL,
    status ENUM('requested','approved','ordered','partially_received','received','cancelled') NOT NULL DEFAULT 'requested',
    notes VARCHAR(1000) NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    approved_by_user_id BIGINT UNSIGNED NULL,
    approved_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (purchase_order_id),
    UNIQUE KEY uq_inv_purchase_orders_scope (tenant_id,institution_id,purchase_order_id),
    UNIQUE KEY uq_inv_purchase_order_number (tenant_id,institution_id,order_number),
    KEY idx_inv_purchase_orders_status (tenant_id,institution_id,status,order_date),
    CONSTRAINT ck_inv_purchase_order_dates CHECK (expected_date IS NULL OR expected_date >= order_date),
    CONSTRAINT ck_inv_purchase_order_approval CHECK ((status IN ('requested','cancelled') AND approved_by_user_id IS NULL AND approved_at IS NULL) OR (status IN ('approved','ordered','partially_received','received') AND approved_by_user_id IS NOT NULL AND approved_at IS NOT NULL) OR status='cancelled'),
    CONSTRAINT fk_inv_purchase_order_supplier FOREIGN KEY (tenant_id,institution_id,supplier_id)
        REFERENCES inv_suppliers (tenant_id,institution_id,supplier_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_purchase_order_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_purchase_order_approver FOREIGN KEY (tenant_id,approved_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Inventory purchase requests and approved supplier orders';

CREATE TABLE inv_purchase_order_lines (
    purchase_order_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    purchase_order_id BIGINT UNSIGNED NOT NULL,
    item_id BIGINT UNSIGNED NOT NULL,
    quantity DECIMAL(13,3) NOT NULL,
    received_quantity DECIMAL(13,3) NOT NULL DEFAULT 0.000,
    unit_cost DECIMAL(13,2) NOT NULL,
    line_total DECIMAL(24,2) AS (ROUND(quantity * unit_cost,2)) PERSISTENT,
    notes VARCHAR(500) NULL,
    PRIMARY KEY (purchase_order_line_id),
    UNIQUE KEY uq_inv_purchase_order_lines_scope (tenant_id,institution_id,purchase_order_line_id),
    UNIQUE KEY uq_inv_purchase_order_item (tenant_id,institution_id,purchase_order_id,item_id),
    KEY idx_inv_purchase_order_lines_order (tenant_id,institution_id,purchase_order_id),
    KEY idx_inv_purchase_order_lines_item (tenant_id,institution_id,item_id),
    CONSTRAINT ck_inv_po_line_quantity CHECK (quantity > 0 AND received_quantity >= 0 AND received_quantity <= quantity),
    CONSTRAINT ck_inv_po_line_cost CHECK (unit_cost >= 0),
    CONSTRAINT fk_inv_po_line_order FOREIGN KEY (tenant_id,institution_id,purchase_order_id)
        REFERENCES inv_purchase_orders (tenant_id,institution_id,purchase_order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_po_line_item FOREIGN KEY (tenant_id,institution_id,item_id)
        REFERENCES inv_items (tenant_id,institution_id,item_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Line items requested from inventory suppliers';

CREATE TABLE inv_stock_transactions (
    transaction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    transaction_number VARCHAR(60) NOT NULL,
    transaction_type ENUM('opening','receipt','adjustment_in','adjustment_out','issue','return') NOT NULL,
    transaction_date DATE NOT NULL,
    purchase_order_id BIGINT UNSIGNED NULL,
    source_reference VARCHAR(120) NULL,
    notes VARCHAR(1000) NULL,
    status ENUM('posted') NOT NULL DEFAULT 'posted',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (transaction_id),
    UNIQUE KEY uq_inv_stock_transactions_scope (tenant_id,institution_id,transaction_id),
    UNIQUE KEY uq_inv_stock_transaction_number (tenant_id,institution_id,transaction_number),
    KEY idx_inv_stock_transactions_type_date (tenant_id,institution_id,transaction_type,transaction_date),
    KEY idx_inv_stock_transactions_order (tenant_id,institution_id,purchase_order_id),
    CONSTRAINT fk_inv_stock_transaction_order FOREIGN KEY (tenant_id,institution_id,purchase_order_id)
        REFERENCES inv_purchase_orders (tenant_id,institution_id,purchase_order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_stock_transaction_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Posted inventory receipts, adjustments, issues and returns';

CREATE TABLE inv_stock_transaction_lines (
    transaction_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    transaction_id BIGINT UNSIGNED NOT NULL,
    item_id BIGINT UNSIGNED NOT NULL,
    location_id BIGINT UNSIGNED NOT NULL,
    quantity DECIMAL(13,3) NOT NULL,
    unit_cost DECIMAL(13,2) NOT NULL DEFAULT 0.00,
    purchase_order_line_id BIGINT UNSIGNED NULL,
    related_transaction_line_id BIGINT UNSIGNED NULL,
    is_opening_balance TINYINT(1) NOT NULL DEFAULT 0,
    opening_balance_item_id BIGINT UNSIGNED AS (CASE WHEN is_opening_balance=1 THEN item_id ELSE NULL END) PERSISTENT,
    notes VARCHAR(500) NULL,
    PRIMARY KEY (transaction_line_id),
    UNIQUE KEY uq_inv_stock_transaction_lines_scope (tenant_id,institution_id,transaction_line_id),
    KEY idx_inv_stock_lines_transaction (tenant_id,institution_id,transaction_id),
    KEY idx_inv_stock_lines_item_location (tenant_id,institution_id,item_id,location_id),
    KEY idx_inv_stock_lines_po_line (tenant_id,institution_id,purchase_order_line_id),
    KEY idx_inv_stock_lines_related (tenant_id,institution_id,related_transaction_line_id),
    UNIQUE KEY uq_inv_opening_stock_once (tenant_id,institution_id,location_id,opening_balance_item_id),
    CONSTRAINT ck_inv_stock_line_quantity CHECK (quantity > 0 AND unit_cost >= 0),
    CONSTRAINT ck_inv_stock_line_opening CHECK (is_opening_balance IN (0,1)),
    CONSTRAINT fk_inv_stock_line_transaction FOREIGN KEY (tenant_id,institution_id,transaction_id)
        REFERENCES inv_stock_transactions (tenant_id,institution_id,transaction_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_stock_line_item FOREIGN KEY (tenant_id,institution_id,item_id)
        REFERENCES inv_items (tenant_id,institution_id,item_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_stock_line_location FOREIGN KEY (tenant_id,institution_id,location_id)
        REFERENCES inv_locations (tenant_id,institution_id,location_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_stock_line_po_line FOREIGN KEY (tenant_id,institution_id,purchase_order_line_id)
        REFERENCES inv_purchase_order_lines (tenant_id,institution_id,purchase_order_line_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_stock_line_related FOREIGN KEY (tenant_id,institution_id,related_transaction_line_id)
        REFERENCES inv_stock_transaction_lines (tenant_id,institution_id,transaction_line_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable item/location quantity lines for posted stock transactions';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('inventory.catalog.view','inventory','View inventory suppliers, categories, items and locations',1),
 ('inventory.catalog.manage','inventory','Manage inventory suppliers, categories, items and locations',1),
 ('inventory.purchases.view','inventory','View purchase requests, orders and receiving history',1),
 ('inventory.purchases.manage','inventory','Create inventory purchase requests and supplier orders',1),
 ('inventory.purchases.approve','inventory','Approve inventory purchase requests and orders',1),
 ('inventory.stock.view','inventory','View institution stock balances and movement registers',1),
 ('inventory.stock.adjust','inventory','Post inventory stock adjustments',1),
 ('inventory.stock.issue','inventory','Issue stock to institution departments or users',1),
 ('inventory.stock.return','inventory','Record returns against previously issued stock',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN (
 'inventory.catalog.view','inventory.catalog.manage',
 'inventory.purchases.view','inventory.purchases.manage','inventory.purchases.approve',
 'inventory.stock.view','inventory.stock.adjust','inventory.stock.issue','inventory.stock.return'
)
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
