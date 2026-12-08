-- ==============================================================================
-- Biometric Attendance Management Module Schema
-- Institution: Shrinath Vidyalay, Tarangphal
-- Integrates directly with existing `school_grievance` database & `users` table
-- ==============================================================================

USE `school_grievance`;

-- 1. Biometric Settings (configurable cutoffs and rules)
CREATE TABLE IF NOT EXISTS `biometric_settings` (
    `setting_key` VARCHAR(64) PRIMARY KEY,
    `setting_value` VARCHAR(255) NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `biometric_settings` (`setting_key`, `setting_value`) VALUES
('school_start_time', '09:00:00'),
('late_cutoff_time',  '09:15:00'),
('half_day_minutes',  '240');

-- 2. Student Biometric ID Mapping (maps machine codes e.g. 101 to users.id)
CREATE TABLE IF NOT EXISTS `biometric_student_map` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL UNIQUE,
    `biometric_code` VARCHAR(50) NOT NULL UNIQUE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_bsm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Import Batches (audit trail of every Excel/CSV upload)
CREATE TABLE IF NOT EXISTS `biometric_import_batches` (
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

-- 4. Date Completeness Coverage (prevents false Absent marking on partial/missing uploads)
CREATE TABLE IF NOT EXISTS `biometric_date_coverage` (
    `attendance_date` DATE PRIMARY KEY,
    `is_complete` TINYINT(1) NOT NULL DEFAULT 1,
    `last_batch_id` INT NULL,
    `updated_by` INT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_bdc_batch` FOREIGN KEY (`last_batch_id`) REFERENCES `biometric_import_batches` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_bdc_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Preserved Raw Biometric Fingerprint Scans
CREATE TABLE IF NOT EXISTS `biometric_raw_scans` (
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

-- 6. Daily Consolidated Student Attendance Records
CREATE TABLE IF NOT EXISTS `biometric_attendance_records` (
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
