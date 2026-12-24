-- ============================================================================
-- AI-Powered Library Discovery & Recommendation System (Next-Gen AI OPAC)
-- Migration: 005_phase3_ux_engagement.sql
-- Purpose: Phase 3 UX & Engagement — Library News, Reader Reviews with Admin
--          Moderation, User Tags, and Shelf Map / Floor Guide Zones
-- Target: MySQL 8.0+ (InnoDB, utf8mb4_unicode_ci)
-- Idempotent: Safe to execute multiple times
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- 1. library_news: ข่าวสารและประกาศจากห้องสมุด (Discovery Hub)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `library_news` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title_th` VARCHAR(255) NOT NULL,
    `title_en` VARCHAR(255) NULL,
    `body_th` TEXT NOT NULL,
    `body_en` TEXT NULL,
    `category` ENUM('announcement', 'event', 'new_service', 'maintenance') NOT NULL DEFAULT 'announcement',
    `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
    `is_published` TINYINT(1) NOT NULL DEFAULT 1,
    `published_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_library_news_published` (`is_published`, `is_pinned`, `published_at`),
    INDEX `idx_library_news_category` (`category`),
    CONSTRAINT `fk_library_news_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. book_reviews: รีวิวหนังสือจากผู้อ่าน พร้อมระบบกลั่นกรองโดยผู้ดูแล (Moderation)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `book_reviews` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `rating` TINYINT UNSIGNED NOT NULL,
    `review_text` TEXT NOT NULL,
    `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    `moderated_by` BIGINT UNSIGNED NULL,
    `moderated_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_book_reviews_user_biblio` (`user_id`, `biblio_id`),
    INDEX `idx_book_reviews_biblio_status` (`biblio_id`, `status`),
    INDEX `idx_book_reviews_status_created` (`status`, `created_at`),
    CONSTRAINT `chk_book_reviews_rating` CHECK (`rating` BETWEEN 1 AND 5),
    CONSTRAINT `fk_book_reviews_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_book_reviews_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_book_reviews_moderator`
        FOREIGN KEY (`moderated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. book_tags: แท็กหนังสือโดยผู้ใช้งาน (Folksonomy / Social Tagging)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `book_tags` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `tag` VARCHAR(64) NOT NULL,
    `status` ENUM('approved', 'hidden') NOT NULL DEFAULT 'approved',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_book_tags_biblio_user_tag` (`biblio_id`, `user_id`, `tag`),
    INDEX `idx_book_tags_tag` (`tag`),
    INDEX `idx_book_tags_biblio_status` (`biblio_id`, `status`),
    CONSTRAINT `fk_book_tags_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_book_tags_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. shelf_map_zones: แผนผังชั้นวางหนังสือและโซนบริการแต่ละชั้น (Shelf Map)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `shelf_map_zones` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `branch_code` VARCHAR(64) NULL,
    `floor_number` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `zone_code` VARCHAR(32) NOT NULL,
    `zone_name_th` VARCHAR(128) NOT NULL,
    `zone_name_en` VARCHAR(128) NULL,
    `call_prefix_start` VARCHAR(32) NOT NULL,
    `call_prefix_end` VARCHAR(32) NOT NULL,
    `location_keyword` VARCHAR(128) NULL,
    `map_x` SMALLINT UNSIGNED NOT NULL DEFAULT 50,
    `map_y` SMALLINT UNSIGNED NOT NULL DEFAULT 50,
    `description_th` TEXT NULL,
    `description_en` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_shelf_map_zones_code` (`zone_code`),
    INDEX `idx_shelf_map_zones_floor` (`floor_number`, `is_active`),
    INDEX `idx_shelf_map_zones_branch` (`branch_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Seed Default Shelf Map Zones (Idempotent via INSERT IGNORE)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `shelf_map_zones` (
    `branch_code`, `floor_number`, `zone_code`, `zone_name_th`, `zone_name_en`,
    `call_prefix_start`, `call_prefix_end`, `location_keyword`,
    `map_x`, `map_y`, `description_th`, `description_en`, `is_active`
) VALUES
(
    NULL, 1, 'FL1-LC-AH',
    'โซนหนังสือหมวด A–H (มนุษยศาสตร์และสังคมศาสตร์)',
    'LC Zone A–H (General Works, History & Social Sciences)',
    'A', 'H', 'FL1,FLOOR1,GENERAL,SOCIAL',
    25, 42,
    'ชั้น 1 ฝั่งตะวันตก: หมวด A–H ครอบคลุมความรู้ทั่วไป ปรัชญา ศาสนา ประวัติศาสตร์ และสังคมศาสตร์',
    'Floor 1 West Wing: LC Classes A–H covering General Works, Philosophy, History, and Social Sciences.',
    1
),
(
    NULL, 1, 'FL1-REF-THESIS',
    'โซนหนังสืออ้างอิงและวิทยานิพนธ์',
    'Reference & Thesis Zone',
    'REF', 'THESIS', 'REF,REFERENCE,THESIS,DISSERTATION,อ้างอิง,วิทยานิพนธ์',
    75, 42,
    'ชั้น 1 ฝั่งตะวันออก: หนังสืออ้างอิง พจนานุกรม สารานุกรม วิทยานิพนธ์ และงานวิจัย (ใช้ภายในห้องสมุด)',
    'Floor 1 East Wing: Reference materials, encyclopedias, theses, and dissertations (in-library use).',
    1
),
(
    NULL, 2, 'FL2-LC-JQ',
    'โซนหนังสือหมวด J–Q (รัฐศาสตร์ กฎหมาย ภาษา และวิทยาศาสตร์)',
    'LC Zone J–Q (Political Science, Law, Literature & Science)',
    'J', 'Q', 'FL2,FLOOR2,SCIENCE,LAW',
    28, 48,
    'ชั้น 2 ฝั่งตะวันตก: หมวด J–Q ครอบคลุมรัฐศาสตร์ กฎหมาย การศึกษา ดนตรี ศิลปกรรม ภาษา และวิทยาศาสตร์',
    'Floor 2 West Wing: LC Classes J–Q covering Political Science, Law, Education, Arts, Literature, and Science.',
    1
),
(
    NULL, 2, 'FL2-DDC-04',
    'โซนระบบดิวอี้ 000–499 (วิทยาการคอมพิวเตอร์ ปรัชญา และสังคมศาสตร์)',
    'Dewey Zone 000–499 (CS, Philosophy, Social Sciences & Language)',
    '000', '499', 'DDC1,DEWEY000',
    72, 48,
    'ชั้น 2 ฝั่งตะวันออก: หมวดทศนิยมดิวอี้ 000–499 วิทยาการคอมพิวเตอร์ สารสนเทศ ปรัชญา ศาสนา และภาษาศาสตร์',
    'Floor 2 East Wing: Dewey Decimal 000–499 covering Computer Science, Philosophy, Religion, Social Sciences, and Language.',
    1
),
(
    NULL, 3, 'FL3-LC-RZ',
    'โซนหนังสือหมวด R–Z (แพทยศาสตร์ เกษตรศาสตร์ วิศวกรรมศาสตร์ และเทคโนโลยี)',
    'LC Zone R–Z (Medicine, Agriculture, Engineering & Technology)',
    'R', 'Z', 'FL3,FLOOR3,TECH,ENGINEERING,MED',
    28, 52,
    'ชั้น 3 ฝั่งตะวันตก: หมวด R–Z ครอบคลุมแพทยศาสตร์ เกษตรศาสตร์ วิศวกรรมศาสตร์ เทคโนโลยี และบรรณารักษศาสตร์',
    'Floor 3 West Wing: LC Classes R–Z covering Medicine, Agriculture, Engineering, Technology, and Bibliography.',
    1
),
(
    NULL, 3, 'FL3-DDC-59',
    'โซนระบบดิวอี้ 500–999 (วิทยาศาสตร์ เทคโนโลยี ศิลปะ วรรณคดี และประวัติศาสตร์)',
    'Dewey Zone 500–999 (Science, Technology, Arts & History)',
    '500', '999', 'DDC2,DEWEY500',
    72, 52,
    'ชั้น 3 ฝั่งตะวันออก: หมวดทศนิยมดิวอี้ 500–999 วิทยาศาสตร์บริสุทธิ์ เทคโนโลยี แพทยศาสตร์ ศิลปะ และประวัติศาสตร์',
    'Floor 3 East Wing: Dewey Decimal 500–999 covering Pure Science, Technology, Arts, Literature, and History.',
    1
);
