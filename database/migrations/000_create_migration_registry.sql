-- Education ERP
-- Migration: 000_create_migration_registry
-- Target: MariaDB 10.11+
-- This database-wide registry is intentionally created before tenant tables.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS sys_migrations (
    migration_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    migration_name VARCHAR(190) NOT NULL,
    checksum_sha256 CHAR(64) NOT NULL,
    batch_number INT UNSIGNED NOT NULL,
    executed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    execution_time_ms BIGINT UNSIGNED NULL,
    PRIMARY KEY (migration_id),
    UNIQUE KEY uq_sys_migrations_name (migration_name),
    KEY idx_sys_migrations_batch (batch_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Database-wide applied migration registry';
