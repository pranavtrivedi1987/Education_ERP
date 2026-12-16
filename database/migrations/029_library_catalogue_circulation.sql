-- Education ERP
-- Migration: 029_library_catalogue_circulation
-- Target: MariaDB 10.11+
-- Adds institution-scoped library catalogue, physical copies, and student circulation.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE lib_books (
    book_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    isbn VARCHAR(20) NULL,
    title VARCHAR(255) NOT NULL,
    author VARCHAR(190) NULL,
    publisher VARCHAR(190) NULL,
    edition VARCHAR(80) NULL,
    subject_name VARCHAR(120) NULL,
    category VARCHAR(120) NULL,
    publication_year SMALLINT UNSIGNED NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (book_id),
    UNIQUE KEY uq_lib_books_scope (tenant_id,institution_id,book_id),
    UNIQUE KEY uq_lib_books_isbn (tenant_id,institution_id,isbn),
    KEY idx_lib_books_search (tenant_id,institution_id,status,title),
    CONSTRAINT ck_lib_books_year CHECK (publication_year IS NULL OR publication_year BETWEEN 1000 AND 9999),
    CONSTRAINT fk_lib_books_institution FOREIGN KEY (tenant_id,institution_id)
        REFERENCES org_institutions (tenant_id,institution_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_lib_books_creator FOREIGN KEY (tenant_id,created_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Institution-scoped library catalogue records';

CREATE TABLE lib_book_copies (
    book_copy_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    book_id BIGINT UNSIGNED NOT NULL,
    accession_number VARCHAR(80) NOT NULL,
    shelf_location VARCHAR(120) NULL,
    status ENUM('available','issued','lost','damaged','withdrawn') NOT NULL DEFAULT 'available',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (book_copy_id),
    UNIQUE KEY uq_lib_book_copies_scope (tenant_id,institution_id,book_copy_id),
    UNIQUE KEY uq_lib_book_copies_accession (tenant_id,institution_id,accession_number),
    KEY idx_lib_book_copies_book_status (tenant_id,institution_id,book_id,status),
    CONSTRAINT fk_lib_book_copies_book FOREIGN KEY (tenant_id,institution_id,book_id)
        REFERENCES lib_books (tenant_id,institution_id,book_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Individually tracked physical library copies';

CREATE TABLE lib_loans (
    loan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id BIGINT UNSIGNED NOT NULL,
    institution_id BIGINT UNSIGNED NOT NULL,
    book_copy_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    issue_date DATE NOT NULL,
    due_date DATE NOT NULL,
    returned_at DATETIME(6) NULL,
    status ENUM('issued','returned','lost') NOT NULL DEFAULT 'issued',
    active_copy_id BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN status='issued' AND returned_at IS NULL THEN book_copy_id ELSE NULL END
    ) PERSISTENT,
    issued_by_user_id BIGINT UNSIGNED NOT NULL,
    returned_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (loan_id),
    UNIQUE KEY uq_lib_loans_scope (tenant_id,institution_id,loan_id),
    UNIQUE KEY uq_lib_loans_one_active_copy (tenant_id,institution_id,active_copy_id),
    KEY idx_lib_loans_student_status (tenant_id,institution_id,enrollment_id,status,due_date),
    KEY idx_lib_loans_copy_history (tenant_id,institution_id,book_copy_id,created_at),
    CONSTRAINT ck_lib_loans_due_date CHECK (due_date >= issue_date),
    CONSTRAINT ck_lib_loans_return_state CHECK ((status='issued' AND returned_at IS NULL AND returned_by_user_id IS NULL) OR (status='returned' AND returned_at IS NOT NULL AND returned_by_user_id IS NOT NULL) OR status='lost'),
    CONSTRAINT fk_lib_loans_copy FOREIGN KEY (tenant_id,institution_id,book_copy_id)
        REFERENCES lib_book_copies (tenant_id,institution_id,book_copy_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_lib_loans_enrollment FOREIGN KEY (tenant_id,institution_id,enrollment_id)
        REFERENCES stu_student_enrollments (tenant_id,institution_id,enrollment_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_lib_loans_issuer FOREIGN KEY (tenant_id,issued_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_lib_loans_returner FOREIGN KEY (tenant_id,returned_by_user_id)
        REFERENCES auth_users (tenant_id,user_id) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Student book issue and return history; at most one active loan per physical copy';

INSERT INTO auth_permissions (permission_key,module_key,description,is_active)
VALUES
 ('library.catalog.view','library','View the institution library catalogue and copy availability',1),
 ('library.catalog.manage','library','Add library catalogue titles and physical copies',1),
 ('library.circulation.issue','library','Issue available library copies to active students',1),
 ('library.circulation.return','library','Record returns of issued library copies',1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),description=VALUES(description),is_active=VALUES(is_active);

INSERT IGNORE INTO auth_role_permissions (tenant_id,role_id,permission_id)
SELECT r.tenant_id,r.role_id,p.permission_id
FROM auth_roles r
INNER JOIN auth_permissions p ON p.permission_key IN
 ('library.catalog.view','library.catalog.manage','library.circulation.issue','library.circulation.return')
WHERE r.role_key IN ('tenant_admin','institution_admin')
  AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL;
