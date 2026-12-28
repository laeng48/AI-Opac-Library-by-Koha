-- ============================================================================
-- Migration 007: Purchase Suggestions (Patron Book Acquisition Requests)
-- Idempotent MySQL 8.0 schema (utf8mb4_unicode_ci)
-- ============================================================================

CREATE TABLE IF NOT EXISTS purchase_suggestions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(500) NOT NULL,
    author VARCHAR(255) NULL,
    isbn VARCHAR(32) NULL,
    publisher VARCHAR(255) NULL,
    pub_year VARCHAR(16) NULL,
    item_type VARCHAR(32) NOT NULL DEFAULT 'BOOK',
    reason TEXT NULL,
    source_query VARCHAR(255) NULL,
    status ENUM('pending', 'reviewing', 'approved', 'ordered', 'available', 'rejected') NOT NULL DEFAULT 'pending',
    admin_note TEXT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ps_user_created (user_id, created_at),
    KEY idx_ps_status_created (status, created_at),
    KEY idx_ps_isbn (isbn),
    CONSTRAINT fk_ps_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_ps_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
