-- ==============================================================================
-- School Grievance and Communication System
-- Institution: Shrinath Vidyalay, Tarangphal
-- Database Schema: schema.sql
-- ==============================================================================

-- Disable foreign key checks for clean teardown and rebuilding
SET FOREIGN_KEY_CHECKS = 0;

-- Drop tables in reverse dependency order
DROP TABLE IF EXISTS `biometric_attendance_records`;
DROP TABLE IF EXISTS `biometric_raw_scans`;
DROP TABLE IF EXISTS `biometric_date_coverage`;
DROP TABLE IF EXISTS `biometric_import_batches`;
DROP TABLE IF EXISTS `biometric_student_map`;
DROP TABLE IF EXISTS `biometric_settings`;
DROP TABLE IF EXISTS `remember_tokens`;
DROP TABLE IF EXISTS `activity_logs`;
DROP TABLE IF EXISTS `feedback`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `announcements`;
DROP TABLE IF EXISTS `attachments`;
DROP TABLE IF EXISTS `homework`;
DROP TABLE IF EXISTS `grievance_updates`;
DROP TABLE IF EXISTS `grievances`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `parent_student`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `sections`;
DROP TABLE IF EXISTS `classes`;
DROP TABLE IF EXISTS `roles`;

-- Re-enable foreign key checks
SET FOREIGN_KEY_CHECKS = 1;

-- Create Database if not exists and switch context
CREATE DATABASE IF NOT EXISTS `school_grievance` 
CHARACTER SET utf8mb4 
COLLATE utf8mb4_unicode_ci;

USE `school_grievance`;

-- ==============================================================================
-- 1. Table: roles
-- Viva Concept: Role-Based Access Control (RBAC) metadata dictionary
-- ==============================================================================
CREATE TABLE `roles` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(50) NOT NULL UNIQUE,
    `description` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 2. Table: classes
-- Viva Concept: Academic hierarchy master data (Classes 5 to 12)
-- ==============================================================================
CREATE TABLE `classes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(50) NOT NULL UNIQUE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 3. Table: sections
-- Viva Concept: Academic classroom division master data (Divisions A, B, C)
-- ==============================================================================
CREATE TABLE `sections` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(10) NOT NULL UNIQUE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 4. Table: users
-- Viva Concept: Unified authentication entity with role discrimination,
-- credential storage (bcrypt hash), and polymorphic academic associations
-- ==============================================================================
CREATE TABLE `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `email` VARCHAR(150) NULL UNIQUE,
    `mobile` VARCHAR(15) NULL UNIQUE,
    `roll_number` VARCHAR(50) NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('student', 'parent', 'teacher', 'principal', 'admin') NOT NULL,
    `class_id` INT NULL,
    `section_id` INT NULL,
    `profile_photo` VARCHAR(255) NULL,
    `is_active` TINYINT NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_users_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_users_section` FOREIGN KEY (`section_id`) REFERENCES `sections` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Explicit indexes for high performance lookup on login & query filters
CREATE INDEX `idx_users_email` ON `users` (`email`);
CREATE INDEX `idx_users_mobile` ON `users` (`mobile`);
CREATE INDEX `idx_users_roll_number` ON `users` (`roll_number`);
CREATE INDEX `idx_users_role` ON `users` (`role`);

-- ==============================================================================
-- 5. Table: parent_student
-- Viva Concept: Many-to-Many relational junction between Parent and Student entities
-- ==============================================================================
CREATE TABLE `parent_student` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `parent_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_ps_parent` FOREIGN KEY (`parent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ps_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    UNIQUE KEY `uk_parent_student` (`parent_id`, `student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 6. Table: categories
-- Viva Concept: Grievance classification taxonomies with auto-routing defaults
-- ==============================================================================
CREATE TABLE `categories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `description` TEXT NULL,
    `default_assignee_role` ENUM('teacher', 'principal') NOT NULL DEFAULT 'teacher',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 7. Table: grievances
-- Viva Concept: Core grievance tracking system entity supporting anonymous mode,
-- priority levels, state lifecycle, escalation flag, and full auditability
-- ==============================================================================
CREATE TABLE `grievances` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ticket_id` VARCHAR(50) NOT NULL UNIQUE,
    `user_id` INT NOT NULL,
    `submitted_by` INT NULL,
    `category_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NOT NULL,
    `description_encrypted` TINYINT NOT NULL DEFAULT 0,
    `incident_date` DATE NULL,
    `priority` ENUM('Low', 'Medium', 'High', 'Critical') NOT NULL DEFAULT 'Medium',
    `status` ENUM('Submitted', 'Under Review', 'In Progress', 'Resolved', 'Closed', 'Rejected') NOT NULL DEFAULT 'Submitted',
    `is_anonymous` TINYINT NOT NULL DEFAULT 0,
    `assigned_to` INT NULL,
    `escalated` TINYINT NOT NULL DEFAULT 0,
    `class_id` INT NULL,
    `section_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_grievances_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_grievances_submitted_by` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_grievances_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`),
    CONSTRAINT `fk_grievances_assigned_to` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_grievances_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_grievances_section` FOREIGN KEY (`section_id`) REFERENCES `sections` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Performance indexes for ticket search, filtering, and student dashboard queries
CREATE INDEX `idx_grievances_ticket_id` ON `grievances` (`ticket_id`);
CREATE INDEX `idx_grievances_status` ON `grievances` (`status`);
CREATE INDEX `idx_grievances_user_id` ON `grievances` (`user_id`);
CREATE INDEX `idx_grievances_assigned_to` ON `grievances` (`assigned_to`);

-- ==============================================================================
-- 8. Table: grievance_updates
-- Viva Concept: Audit Trail and Resolution Timeline pattern (immutable history)
-- ==============================================================================
CREATE TABLE `grievance_updates` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `grievance_id` INT NOT NULL,
    `updated_by` INT NULL,
    `status` VARCHAR(50) NOT NULL,
    `remarks` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_gu_grievance` FOREIGN KEY (`grievance_id`) REFERENCES `grievances` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_gu_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 9. Table: homework
-- Viva Concept: Academic communication submodule for homework, notes, and study material
-- ==============================================================================
CREATE TABLE `homework` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `teacher_id` INT NOT NULL,
    `class_id` INT NOT NULL,
    `section_id` INT NULL,
    `subject` VARCHAR(100) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `due_date` DATE NULL,
    `type` ENUM('Homework', 'Notes', 'Announcement') NOT NULL DEFAULT 'Homework',
    `is_active` TINYINT NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_homework_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_homework_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_homework_section` FOREIGN KEY (`section_id`) REFERENCES `sections` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX `idx_homework_class_id` ON `homework` (`class_id`);

-- ==============================================================================
-- 10. Table: attachments
-- Viva Concept: Polymorphic File Storage metadata with MIME validation & security attributes
-- ==============================================================================
CREATE TABLE `attachments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `grievance_id` INT NULL,
    `homework_id` INT NULL,
    `filename_stored` VARCHAR(255) NOT NULL,
    `filename_original` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `file_size` BIGINT NOT NULL,
    `subdir` VARCHAR(100) NULL,
    `uploaded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_att_grievance` FOREIGN KEY (`grievance_id`) REFERENCES `grievances` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_att_homework` FOREIGN KEY (`homework_id`) REFERENCES `homework` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_att_uploader` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 11. Table: announcements
-- Viva Concept: Broadcast Communication pattern supporting global and targetted notices
-- ==============================================================================
CREATE TABLE `announcements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `created_by` INT NOT NULL,
    `class_id` INT NULL,
    `section_id` INT NULL,
    `title` VARCHAR(255) NOT NULL,
    `content` TEXT NOT NULL,
    `is_active` TINYINT NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_announcements_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_announcements_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_announcements_section` FOREIGN KEY (`section_id`) REFERENCES `sections` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 12. Table: notifications
-- Viva Concept: Asynchronous In-App Notification Center with read tracking
-- ==============================================================================
CREATE TABLE `notifications` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `message` TEXT NOT NULL,
    `link` VARCHAR(500) NULL,
    `is_read` TINYINT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX `idx_notifications_user_read` ON `notifications` (`user_id`, `is_read`);

-- ==============================================================================
-- 13. Table: feedback
-- Viva Concept: Closed-loop satisfaction measurement & Quality Assurance metric
-- ==============================================================================
CREATE TABLE `feedback` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `grievance_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `rating` INT NOT NULL,
    `comments` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_feedback_grievance` FOREIGN KEY (`grievance_id`) REFERENCES `grievances` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_feedback_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `chk_feedback_rating` CHECK (`rating` BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 14. Table: activity_logs
-- Viva Concept: Security Audit Logging & Non-Repudiation for Compliance
-- ==============================================================================
CREATE TABLE `activity_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NULL,
    `action` VARCHAR(100) NOT NULL,
    `details` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX `idx_activity_logs_user_id` ON `activity_logs` (`user_id`);
CREATE INDEX `idx_activity_logs_created_at` ON `activity_logs` (`created_at`);

-- ==============================================================================
-- 15. Table: remember_tokens
-- Viva Concept: Persistent Authentication (Remember Me) using Cryptographic Token rotation
-- ==============================================================================
CREATE TABLE `remember_tokens` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `token` VARCHAR(64) NOT NULL UNIQUE,
    `expires_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_remember_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- 16-21. Biometric Attendance Management Tables
-- ==============================================================================
CREATE TABLE `biometric_settings` (
    `setting_key` VARCHAR(64) PRIMARY KEY,
    `setting_value` VARCHAR(255) NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `biometric_settings` (`setting_key`, `setting_value`) VALUES
('school_start_time', '09:00:00'),
('late_cutoff_time',  '09:15:00'),
('half_day_minutes',  '240');

CREATE TABLE `biometric_student_map` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL UNIQUE,
    `biometric_code` VARCHAR(50) NOT NULL UNIQUE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_bsm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `biometric_import_batches` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `file_name` VARCHAR(255) NOT NULL,
    `stored_file_name` VARCHAR(255) NULL,
    `file_type` VARCHAR(20) NOT NULL,
    `file_hash` VARCHAR(64) NOT NULL,
    `uploaded_by` INT NOT NULL,
    `upload_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `date_range_start` DATE NULL,
    `date_range_end` DATE NULL,
    `is_complete_export` TINYINT(1) NOT NULL DEFAULT 0,
    `column_mapping_json` TEXT NULL,
    `total_raw_rows` INT NOT NULL DEFAULT 0,
    `processed_records` INT NOT NULL DEFAULT 0,
    `inserted_records` INT NOT NULL DEFAULT 0,
    `updated_records` INT NOT NULL DEFAULT 0,
    `skipped_duplicates` INT NOT NULL DEFAULT 0,
    `unknown_students` INT NOT NULL DEFAULT 0,
    `late_cutoff_time` TIME NOT NULL DEFAULT '09:15:00',
    `notes` TEXT NULL,
    `status` ENUM('confirmed', 'rolled_back') NOT NULL DEFAULT 'confirmed',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_bib_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX `idx_bib_hash` ON `biometric_import_batches` (`file_hash`);
CREATE INDEX `idx_bib_dates` ON `biometric_import_batches` (`date_range_start`, `date_range_end`);

CREATE TABLE `biometric_date_coverage` (
    `attendance_date` DATE PRIMARY KEY,
    `is_complete` TINYINT(1) NOT NULL DEFAULT 1,
    `last_batch_id` INT NULL,
    `updated_by` INT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_bdc_batch` FOREIGN KEY (`last_batch_id`) REFERENCES `biometric_import_batches` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_bdc_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `biometric_raw_scans` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `batch_id` INT NOT NULL,
    `student_id` INT NULL,
    `raw_student_identifier` VARCHAR(100) NOT NULL,
    `raw_student_name` VARCHAR(150) NULL,
    `scan_date` DATE NOT NULL,
    `scan_time` TIME NOT NULL,
    `scan_direction` ENUM('AUTO', 'IN', 'OUT') NOT NULL DEFAULT 'AUTO',
    `scan_hash` VARCHAR(64) NOT NULL,
    `raw_row_json` TEXT NULL,
    `is_duplicate` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_brs_batch` FOREIGN KEY (`batch_id`) REFERENCES `biometric_import_batches` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_brs_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX `idx_brs_batch` ON `biometric_raw_scans` (`batch_id`);
CREATE INDEX `idx_brs_student_date` ON `biometric_raw_scans` (`student_id`, `scan_date`);
CREATE INDEX `idx_brs_hash` ON `biometric_raw_scans` (`scan_hash`);

CREATE TABLE `biometric_attendance_records` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `external_student_id` VARCHAR(100) NOT NULL,
    `attendance_date` DATE NOT NULL,
    `in_time` TIME NULL,
    `out_time` TIME NULL,
    `total_minutes` INT NULL,
    `scan_count` INT NOT NULL DEFAULT 1,
    `is_late` TINYINT(1) NOT NULL DEFAULT 0,
    `status` ENUM('Present', 'Late', 'Incomplete', 'Half Day', 'Absent') NOT NULL DEFAULT 'Present',
    `source_mode` ENUM('first_last', 'explicit_io') NOT NULL DEFAULT 'first_last',
    `remarks` VARCHAR(255) NULL,
    `batch_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_bar_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_bar_batch` FOREIGN KEY (`batch_id`) REFERENCES `biometric_import_batches` (`id`) ON DELETE SET NULL,
    UNIQUE KEY `uk_student_attendance_date` (`student_id`, `attendance_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX `idx_bar_date` ON `biometric_attendance_records` (`attendance_date`);
CREATE INDEX `idx_bar_status` ON `biometric_attendance_records` (`status`);
