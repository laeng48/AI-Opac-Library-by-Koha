-- ============================================================================
-- AI-Powered Library Discovery & Recommendation System (Next-Gen AI OPAC)
-- Migration: 001_init_schema.sql
-- Target: MySQL 8.0+ (InnoDB, utf8mb4_unicode_ci)
-- Idempotent: Safe to execute multiple times (CREATE TABLE IF NOT EXISTS)
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- 1. users: ข้อมูลสมาชิกจาก LDAP, สิทธิ์การใช้งาน และการยินยอม PDPA
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ldap_uid` VARCHAR(128) NOT NULL,
    `username` VARCHAR(128) NOT NULL,
    `full_name` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255) NULL,
    `faculty` VARCHAR(255) NULL,
    `department` VARCHAR(255) NULL,
    `user_type` VARCHAR(50) NOT NULL DEFAULT 'student',
    `role` ENUM('member', 'admin') NOT NULL DEFAULT 'member',
    `koha_patron_id` BIGINT UNSIGNED NULL,
    `koha_cardnumber` VARCHAR(100) NULL,
    `koha_linked_at` DATETIME NULL,
    `qdrant_user_point_id` CHAR(36) NULL,
    `onboarding_completed` TINYINT(1) NOT NULL DEFAULT 0,
    `pdpa_consent_at` DATETIME NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_login_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_ldap_uid` (`ldap_uid`),
    UNIQUE KEY `uq_users_username` (`username`),
    INDEX `idx_users_role` (`role`),
    INDEX `idx_users_faculty` (`faculty`),
    INDEX `idx_users_koha_patron_id` (`koha_patron_id`),
    INDEX `idx_users_koha_cardnumber` (`koha_cardnumber`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. user_sessions: Persistent Session สำหรับสมาชิก (Sliding Expiration)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_sessions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` VARCHAR(512) NULL,
    `expires_at` DATETIME NOT NULL,
    `last_activity_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sessions_token_hash` (`token_hash`),
    INDEX `idx_sessions_expires` (`expires_at`),
    CONSTRAINT `fk_user_sessions_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. user_interests: คีย์เวิร์ดหรือหัวข้อที่ผู้ใช้ระบุความสนใจเอง
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_interests` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `keyword` VARCHAR(255) NOT NULL,
    `qdrant_interest_point_id` CHAR(36) NULL,
    `notify_new_arrivals` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_keyword` (`user_id`, `keyword`),
    CONSTRAINT `fk_user_interests_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. biblios: ข้อมูลบรรณานุกรมที่นำเข้าจากไฟล์ MARC 21 (.mrc)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `biblios` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `control_number` VARCHAR(100) NOT NULL,
    `isbn` VARCHAR(64) NULL,
    `title` TEXT NOT NULL,
    `subtitle` TEXT NULL,
    `author` TEXT NULL,
    `additional_authors` JSON NULL,
    `publisher` TEXT NULL,
    `pub_year` SMALLINT UNSIGNED NULL,
    `edition` VARCHAR(100) NULL,
    `call_number` VARCHAR(128) NULL,
    `subjects` JSON NULL,
    `abstract` TEXT NULL,
    `language` VARCHAR(20) NULL,
    `cover_url` TEXT NULL,
    `ils_biblio_id` VARCHAR(100) NULL,
    `raw_marc_json` LONGTEXT NOT NULL,
    `searchable_tokenized_text` MEDIUMTEXT NOT NULL COMMENT 'ข้อความที่ผ่าน PyThaiNLP ตัดคำด้วยช่องว่างเพื่อให้ MySQL FULLTEXT ค้นหาภาษาไทยได้แม่นยำ',
    `qdrant_point_id` CHAR(36) NULL,
    `popularity_score` DOUBLE NOT NULL DEFAULT 0.0,
    `avg_rating` DECIMAL(3,2) NOT NULL DEFAULT 0.00,
    `rating_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `imported_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_biblios_control_number` (`control_number`),
    FULLTEXT INDEX `ft_biblios_search` (`title`, `author`, `searchable_tokenized_text`),
    INDEX `idx_biblios_isbn` (`isbn`),
    INDEX `idx_biblios_pub_year` (`pub_year`),
    INDEX `idx_biblios_language` (`language`),
    INDEX `idx_biblios_call_number` (`call_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. marc_import_jobs: ประวัติและสถานะการนำเข้าไฟล์ .mrc
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `marc_import_jobs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filename` VARCHAR(255) NOT NULL,
    `stored_path` VARCHAR(512) NOT NULL,
    `uploaded_by` BIGINT UNSIGNED NULL,
    `status` ENUM('pending', 'processing', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    `total_records` INT UNSIGNED NOT NULL DEFAULT 0,
    `inserted_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `updated_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `error_details` JSON NULL,
    `started_at` DATETIME NULL,
    `finished_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_marc_jobs_status_created` (`status`, `created_at`),
    CONSTRAINT `fk_marc_import_jobs_user`
        FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. search_logs: ประวัติการสืบค้นของทั้ง Guest และ Member
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `search_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NULL,
    `session_hash` CHAR(64) NOT NULL,
    `query_text` TEXT NOT NULL,
    `normalized_query` TEXT NULL,
    `search_mode` ENUM('hybrid', 'keyword_fallback', 'rag_chat') NOT NULL DEFAULT 'hybrid',
    `filters_json` JSON NULL,
    `result_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `top_biblio_ids` JSON NULL,
    `ai_response_text` MEDIUMTEXT NULL,
    `response_time_ms` INT UNSIGNED NULL,
    `is_anonymized` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_search_logs_user` (`user_id`, `created_at`),
    INDEX `idx_search_logs_zero` (`result_count`, `created_at`),
    INDEX `idx_search_logs_created` (`created_at`),
    CONSTRAINT `fk_search_logs_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. interaction_events: พฤติกรรมแฝงของผู้ใช้ (Implicit Feedback)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `interaction_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NULL,
    `session_hash` CHAR(64) NOT NULL,
    `search_log_id` BIGINT UNSIGNED NULL,
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `event_type` ENUM('click', 'dwell', 'bookmark', 'unbookmark', 'check_availability', 'borrow_click', 'rec_click') NOT NULL,
    `dwell_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `rank_position` SMALLINT UNSIGNED NULL,
    `metadata_json` JSON NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_interactions_user_biblio` (`user_id`, `biblio_id`),
    INDEX `idx_interactions_type_date` (`event_type`, `created_at`),
    CONSTRAINT `fk_interactions_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_interactions_search_log`
        FOREIGN KEY (`search_log_id`) REFERENCES `search_logs` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_interactions_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. ai_ratings: คะแนนความพึงพอใจและความแม่นยำที่ผู้ใช้ประเมินให้ AI
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ai_ratings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NULL,
    `session_hash` CHAR(64) NULL,
    `search_log_id` BIGINT UNSIGNED NULL,
    `biblio_id` BIGINT UNSIGNED NULL,
    `feedback_target` ENUM('search_result', 'recommendation', 'rag_answer') NOT NULL,
    `rating` TINYINT UNSIGNED NOT NULL,
    `comment` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_ratings_target_date` (`feedback_target`, `created_at`),
    CONSTRAINT `chk_ai_ratings_range` CHECK (`rating` BETWEEN 1 AND 5),
    CONSTRAINT `fk_ai_ratings_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ai_ratings_search_log`
        FOREIGN KEY (`search_log_id`) REFERENCES `search_logs` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_ai_ratings_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. bookmarks: รายการหนังสือที่สมาชิกบันทึกไว้
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bookmarks` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `note` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_bookmark` (`user_id`, `biblio_id`),
    CONSTRAINT `fk_bookmarks_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_bookmarks_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. notifications: การแจ้งเตือนหนังสือใหม่ที่ตรงกับความสนใจของสมาชิก
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `biblio_id` BIGINT UNSIGNED NULL,
    `matched_keyword` VARCHAR(255) NULL,
    `similarity_score` DOUBLE NULL,
    `title` VARCHAR(255) NOT NULL,
    `message` TEXT NOT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_notif_user_unread` (`user_id`, `is_read`, `created_at`),
    CONSTRAINT `fk_notifications_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_notifications_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. ai_training_runs: บันทึกประวัติการเทรนโมเดลและค่าความแม่นยำของ AI
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ai_training_runs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `model_version` VARCHAR(64) NOT NULL,
    `trigger_type` ENUM('scheduled', 'manual') NOT NULL,
    `triggered_by` BIGINT UNSIGNED NULL,
    `training_samples_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `metrics_json` JSON NOT NULL,
    `status` ENUM('running', 'completed', 'failed') NOT NULL DEFAULT 'running',
    `artifact_path` VARCHAR(512) NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_ai_training_status_started` (`status`, `started_at`),
    CONSTRAINT `fk_ai_training_runs_user`
        FOREIGN KEY (`triggered_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. ils_availability_cache: แคชสถานะการยืม-คืนหนังสือจากระบบ ILS (Koha)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ils_availability_cache` (
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `status_json` JSON NOT NULL,
    `available_copies` INT UNSIGNED NOT NULL DEFAULT 0,
    `total_copies` INT UNSIGNED NOT NULL DEFAULT 0,
    `cached_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`biblio_id`),
    INDEX `idx_ils_cache_cached_at` (`cached_at`),
    CONSTRAINT `fk_ils_cache_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. job_queue: PHP Background Job Queue (MARC import triggers, AI retrain, etc.)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `job_queue` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `job_type` VARCHAR(100) NOT NULL,
    `payload_json` JSON NOT NULL,
    `status` ENUM('pending', 'processing', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `last_error` TEXT NULL,
    `available_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reserved_at` DATETIME NULL,
    `finished_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_job_queue_status_avail` (`status`, `available_at`),
    INDEX `idx_job_queue_type` (`job_type`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
