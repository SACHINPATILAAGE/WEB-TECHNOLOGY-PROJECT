<?php
/**
 * BiometricService.php
 * Core business logic for Biometric Attendance Management:
 *  - Schema initialization (idempotent)
 *  - Column mapping & auto-detection
 *  - Flexible Date/Time & IN/OUT parsing + validation
 *  - Multi-scan consolidation (1 scan, 2 scans, N scans, explicit IN/OUT, missing IN/OUT)
 *  - Duplicate detection (file hash, intra-file scans, existing DB records)
 *  - Unknown student ID detection & on-the-fly mapping
 *  - Transactional import with overwrite confirmation & raw scan preservation
 *  - Dashboard & Report queries respecting upload completeness (never false-absent)
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/functions.php';

class BiometricService
{
    public const ALLOWED_EXTENSIONS = ['xlsx', 'xls', 'csv'];
    public const MAX_IMPORT_BYTES   = 10 * 1024 * 1024; // 10 MB

    /**
     * Ensure biometric tables exist even if SQL migration wasn't manually imported yet.
     */
    public static function ensureTables(PDO $pdo): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `biometric_settings` (
                `setting_key` VARCHAR(64) PRIMARY KEY,
                `setting_value` VARCHAR(255) NOT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            INSERT IGNORE INTO `biometric_settings` (`setting_key`, `setting_value`) VALUES
            ('school_start_time', '09:00:00'),
            ('late_cutoff_time',  '09:15:00'),
            ('half_day_minutes',  '240')
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `biometric_student_map` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL UNIQUE,
                `biometric_code` VARCHAR(50) NOT NULL UNIQUE,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT `fk_bsm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
                INDEX `idx_bib_hash` (`file_hash`),
                INDEX `idx_bib_dates` (`date_range_start`, `date_range_end`),
                CONSTRAINT `fk_bib_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `biometric_date_coverage` (
                `attendance_date` DATE PRIMARY KEY,
                `is_complete` TINYINT(1) NOT NULL DEFAULT 1,
                `last_batch_id` INT NULL,
                `updated_by` INT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT `fk_bdc_batch` FOREIGN KEY (`last_batch_id`) REFERENCES `biometric_import_batches` (`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_bdc_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
                INDEX `idx_brs_batch` (`batch_id`),
                INDEX `idx_brs_student_date` (`student_id`, `scan_date`),
                INDEX `idx_brs_hash` (`scan_hash`),
                CONSTRAINT `fk_brs_batch` FOREIGN KEY (`batch_id`) REFERENCES `biometric_import_batches` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_brs_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
                UNIQUE KEY `uk_student_attendance_date` (`student_id`, `attendance_date`),
                INDEX `idx_bar_date` (`attendance_date`),
                INDEX `idx_bar_status` (`status`),
                CONSTRAINT `fk_bar_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_bar_batch` FOREIGN KEY (`batch_id`) REFERENCES `biometric_import_batches` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    public static function getSettings(PDO $pdo): array
    {
        self::ensureTables($pdo);
        $rows = $pdo->query("SELECT setting_key, setting_value FROM biometric_settings")->fetchAll();
        $settings = [
            'school_start_time' => '09:00:00',
            'late_cutoff_time'  => '09:15:00',
            'half_day_minutes'  => '240',
        ];
        foreach ($rows as $r) {
            $settings[$r['setting_key']] = $r['setting_value'];
        }
        return $settings;
    }

    /**
     * Auto-detect column indices from header names.
     */
    public static function autoDetectColumns(array $headers): array
    {
        $mapping = [
            'student_id'   => null,
            'student_name' => null,
            'date'         => null,
            'time'         => null,
            'in_out'       => null,
        ];

        $patterns = [
            'student_id'   => ['student id', 'student_id', 'roll number', 'roll no', 'roll_number', 'rollno', 'enroll', 'biometric id', 'emp code', 'user id', 'card no', 'id'],
            'student_name' => ['student name', 'student_name', 'full name', 'name', 'employee name'],
            'date'         => ['attendance date', 'att date', 'scan date', 'punch date', 'log date', 'date', 'datetime', 'timestamp'],
            'time'         => ['scan time', 'punch time', 'log time', 'clock time', 'att time', 'time'],
            'in_out'       => ['in/out', 'in_out', 'in out', 'direction', 'punch type', 'io', 'mode', 'type', 'state', 'status'],
        ];

        foreach ($patterns as $field => $candidates) {
            foreach ($candidates as $cand) {
                foreach ($headers as $idx => $hdr) {
                    if (in_array($idx, $mapping, true)) {
                        continue;
                    }
                    $norm = strtolower(trim(preg_replace('/[^a-zA-Z0-9\/ _-]/', '', (string)$hdr)));
                    if ($norm === $cand || ($cand !== 'id' && $cand !== 'type' && $cand !== 'status' && str_contains($norm, $cand))) {
                        $mapping[$field] = $idx;
                        break 2;
                    }
                }
            }
        }

        return $mapping;
    }

    /**
     * Load student lookup index (by biometric_code, roll_number, and users.id).
     */
    public static function getStudentLookup(PDO $pdo): array
    {
        self::ensureTables($pdo);
        $stmt = $pdo->query("
            SELECT u.id, u.name, u.roll_number, u.class_id, u.section_id,
                   c.name AS class_name, s.name AS section_name,
                   m.biometric_code
            FROM users u
            LEFT JOIN classes c ON c.id = u.class_id
            LEFT JOIN sections s ON s.id = u.section_id
            LEFT JOIN biometric_student_map m ON m.user_id = u.id
            WHERE u.role = 'student' AND u.is_active = 1
            ORDER BY u.name ASC
        ");
        $students = $stmt->fetchAll();

        $byBioCode = [];
        $byRoll    = [];
        $byId      = [];

        foreach ($students as $st) {
            $byId[(string)$st['id']] = $st;
            if (!empty($st['roll_number'])) {
                $byRoll[strtolower(trim((string)$st['roll_number']))] = $st;
            }
            if (!empty($st['biometric_code'])) {
                $byBioCode[strtolower(trim((string)$st['biometric_code']))] = $st;
            }
        }

        return [
            'all'        => $students,
            'by_biocode' => $byBioCode,
            'by_roll'    => $byRoll,
            'by_id'      => $byId,
        ];
    }

    public static function matchStudent(string $rawId, array $lookup): ?array
    {
        $key = strtolower(trim($rawId));
        if ($key === '') {
            return null;
        }
        if (isset($lookup['by_biocode'][$key])) {
            return $lookup['by_biocode'][$key];
        }
        if (isset($lookup['by_roll'][$key])) {
            return $lookup['by_roll'][$key];
        }
        if (ctype_digit($key) && isset($lookup['by_id'][(string)(int)$key])) {
            return $lookup['by_id'][(string)(int)$key];
        }
        return null;
    }

    /**
     * Parse flexible date formats into 'Y-m-d' or null.
     */
    public static function parseDate(string $val): ?string
    {
        $val = trim($val);
        if ($val === '') {
            return null;
        }

        // Excel numeric serial (e.g. 46356 or 46356.375)
        if (is_numeric($val) && (float)$val >= 20000 && (float)$val <= 80000) {
            $days = (int)floor((float)$val);
            if ($days < 60 && $days > 0) $days += 1;
            $unix = ($days - 25569) * 86400;
            return gmdate('Y-m-d', $unix);
        }

        // Strip trailing time if combined string like "30-11-2026 09:00 AM"
        if (preg_match('/^(\d{1,4}[-\/.]\d{1,2}[-\/.]\d{1,4}|\d{1,2}[-\s][A-Za-z]{3}[-\s]\d{2,4})\s+(.+)$/', $val, $m)) {
            $val = trim($m[1]);
        }

        $formats = [
            'd-m-Y', 'd/m/Y', 'Y-m-d', 'Y/m/d',
            'd-m-y', 'd/m/y', 'd-M-Y', 'd M Y', 'j-n-Y', 'j/n/Y',
            'm/d/Y', 'm-d-Y', 'Y.m.d', 'd.m.Y',
        ];
        foreach ($formats as $fmt) {
            $dt = DateTime::createFromFormat('!' . $fmt, $val);
            if ($dt !== false) {
                $errors = DateTime::getLastErrors();
                if (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0) {
                    $yr = (int)$dt->format('Y');
                    if ($yr >= 1990 && $yr <= 2100) {
                        return $dt->format('Y-m-d');
                    }
                }
            }
        }
        return null;
    }

    /**
     * Parse flexible time formats into 'H:i:s' or null.
     */
    public static function parseTime(string $val): ?string
    {
        $val = trim($val);
        if ($val === '') {
            return null;
        }

        // Excel time fraction (e.g. 0.375 -> 09:00:00) or full serial (46356.375)
        if (is_numeric($val)) {
            $num = (float)$val;
            if ($num >= 0 && $num < 1) {
                $secs = (int)round($num * 86400) % 86400;
                return sprintf('%02d:%02d:%02d', intdiv($secs, 3600), intdiv($secs % 3600, 60), $secs % 60);
            }
            if ($num >= 20000 && $num <= 80000) {
                $frac = $num - floor($num);
                if ($frac > 0) {
                    $secs = (int)round($frac * 86400) % 86400;
                    return sprintf('%02d:%02d:%02d', intdiv($secs, 3600), intdiv($secs % 3600, 60), $secs % 60);
                }
            }
        }

        // Extract time portion if combined date+time string
        if (preg_match('/(\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AaPp][Mm])?)/', $val, $m)) {
            $val = preg_replace('/\s+/', ' ', strtoupper(trim($m[1])));
        }

        $formats = ['h:i A', 'h:i:s A', 'g:i A', 'g:i:s A', 'h:iA', 'h:i:sA', 'H:i:s', 'H:i', 'G:i:s', 'G:i'];
        foreach ($formats as $fmt) {
            $dt = DateTime::createFromFormat('!' . $fmt, $val);
            if ($dt !== false) {
                $errors = DateTime::getLastErrors();
                if (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0) {
                    return $dt->format('H:i:s');
                }
            }
        }
        return null;
    }

    /**
     * Normalize explicit IN/OUT cell value to 'IN', 'OUT', or 'AUTO'.
     */
    public static function parseDirection(string $val): string
    {
        $norm = strtolower(trim($val));
        if ($norm === '') {
            return 'AUTO';
        }
        if (in_array($norm, ['in', 'i', 'check-in', 'checkin', 'check in', 'c/in', 'entry', 'enter', '0'], true)) {
            return 'IN';
        }
        if (in_array($norm, ['out', 'o', 'check-out', 'checkout', 'check out', 'c/out', 'exit', 'leave', '1'], true)) {
            return 'OUT';
        }
        if (str_contains($norm, 'in')) return 'IN';
        if (str_contains($norm, 'out')) return 'OUT';
        return 'AUTO';
    }

    /**
     * Format 'H:i:s' to human-readable '09:00 AM' or '—'.
     */
    public static function formatTime12(?string $time): string
    {
        if ($time === null || $time === '') {
            return '—';
        }
        $dt = DateTime::createFromFormat('H:i:s', $time) ?: DateTime::createFromFormat('H:i', $time);
        return $dt ? $dt->format('h:i A') : $time;
    }

    /**
     * Format minutes as '7h 30m'.
     */
    public static function formatDuration(?int $minutes): string
    {
        if ($minutes === null || $minutes < 0) {
            return '—';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return "{$h}h {$m}m";
    }

    /**
     * Validate and consolidate raw spreadsheet rows into an import preview.
     *
     * @param array $rows    2D array of data rows (excluding header)
     * @param array $mapping ['student_id'=>int, 'student_name'=>?int, 'date'=>int, 'time'=>?int, 'in_out'=>?int]
     * @param array $options ['late_cutoff'=>'09:15:00', 'half_day_minutes'=>240]
     */
    public static function buildPreview(PDO $pdo, array $rows, array $mapping, array $options = []): array
    {
        self::ensureTables($pdo);
        $settings = self::getSettings($pdo);
        $lateCutoff = $options['late_cutoff'] ?? $settings['late_cutoff_time'];
        if (strlen($lateCutoff) === 5) {
            $lateCutoff .= ':00';
        }
        $halfDayMin = (int)($options['half_day_minutes'] ?? $settings['half_day_minutes']);

        $lookup = self::getStudentLookup($pdo);

        $idCol   = $mapping['student_id'] ?? null;
        $nameCol = $mapping['student_name'] ?? null;
        $dateCol = $mapping['date'] ?? null;
        $timeCol = $mapping['time'] ?? null;
        $ioCol   = $mapping['in_out'] ?? null;

        if ($idCol === null || $dateCol === null) {
            throw new RuntimeException('Please map both the Student ID and Date columns.');
        }

        $rawScans = [];
        $validationErrors = [];
        $seenScanHashes = [];
        $intraFileDuplicates = 0;
        $explicitIoRowsCount = 0;
        $grouped = [];
        $unknownIdsMap = [];
        $minDate = null;
        $maxDate = null;

        foreach ($rows as $rowIdx => $row) {
            $excelRowNum = $rowIdx + 2;
            $rawId = trim((string)($row[$idCol] ?? ''));
            $rawName = ($nameCol !== null) ? trim((string)($row[$nameCol] ?? '')) : '';
            $rawDateStr = trim((string)($row[$dateCol] ?? ''));
            $rawTimeStr = ($timeCol !== null) ? trim((string)($row[$timeCol] ?? '')) : $rawDateStr;
            $rawIoStr   = ($ioCol !== null) ? trim((string)($row[$ioCol] ?? '')) : '';

            if ($rawId === '' && $rawDateStr === '' && $rawTimeStr === '') {
                continue;
            }

            $rowIssues = [];
            if ($rawId === '') {
                $rowIssues[] = 'Missing Student ID';
            }

            $parsedDate = self::parseDate($rawDateStr);
            if ($parsedDate === null) {
                $rowIssues[] = "Invalid date '{$rawDateStr}'";
            }

            $parsedTime = self::parseTime($rawTimeStr);
            if ($parsedTime === null && $timeCol === null) {
                $parsedTime = self::parseTime($rawDateStr);
            }
            if ($parsedTime === null) {
                $rowIssues[] = "Invalid time '{$rawTimeStr}'";
            }

            $direction = self::parseDirection($rawIoStr);
            if ($direction !== 'AUTO') {
                $explicitIoRowsCount++;
            }

            if (!empty($rowIssues)) {
                $validationErrors[] = [
                    'row_num'    => $excelRowNum,
                    'student_id' => $rawId,
                    'name'       => $rawName,
                    'date'       => $rawDateStr,
                    'time'       => $rawTimeStr,
                    'message'    => implode('; ', $rowIssues),
                ];
                continue;
            }

            $student = self::matchStudent($rawId, $lookup);
            if ($student === null) {
                if (!isset($unknownIdsMap[$rawId])) {
                    $unknownIdsMap[$rawId] = [
                        'raw_id'   => $rawId,
                        'raw_name' => $rawName,
                        'scans'    => 0,
                    ];
                }
                $unknownIdsMap[$rawId]['scans']++;
            }

            $scanHash = hash('sha256', strtolower($rawId) . '|' . $parsedDate . '|' . $parsedTime . '|' . $direction);
            $isDuplicateInFile = isset($seenScanHashes[$scanHash]);
            if ($isDuplicateInFile) {
                $intraFileDuplicates++;
            } else {
                $seenScanHashes[$scanHash] = true;
            }

            $rawScans[] = [
                'row_num'         => $excelRowNum,
                'raw_id'          => $rawId,
                'raw_name'        => $rawName,
                'student_id'      => $student ? (int)$student['id'] : null,
                'scan_date'       => $parsedDate,
                'scan_time'       => $parsedTime,
                'direction'       => $direction,
                'scan_hash'       => $scanHash,
                'is_duplicate'    => $isDuplicateInFile ? 1 : 0,
                'raw_row_json'    => json_encode($row, JSON_UNESCAPED_UNICODE),
            ];

            if ($minDate === null || $parsedDate < $minDate) $minDate = $parsedDate;
            if ($maxDate === null || $parsedDate > $maxDate) $maxDate = $parsedDate;

            if (!$isDuplicateInFile) {
                $groupKey = ($student ? 'U:' . $student['id'] : 'X:' . strtolower($rawId)) . '|' . $parsedDate;
                if (!isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'student_db' => $student,
                        'raw_id'     => $rawId,
                        'raw_name'   => $rawName,
                        'date'       => $parsedDate,
                        'scans'      => [],
                    ];
                }
                $grouped[$groupKey]['scans'][] = [
                    'time'      => $parsedTime,
                    'direction' => $direction,
                    'row_num'   => $excelRowNum,
                ];
            }
        }

        // Load existing DB records in the detected date range to warn about conflicts
        $existingMap = [];
        if ($minDate !== null && $maxDate !== null) {
            $stmtEx = $pdo->prepare("
                SELECT student_id, attendance_date, in_time, out_time, total_minutes, status, scan_count
                FROM biometric_attendance_records
                WHERE attendance_date BETWEEN ? AND ?
            ");
            $stmtEx->execute([$minDate, $maxDate]);
            foreach ($stmtEx->fetchAll() as $ex) {
                $existingMap[$ex['student_id'] . '|' . $ex['attendance_date']] = $ex;
            }
        }

        // Consolidate each student-date group into a daily preview row
        $records = [];
        $conflictCount = 0;
        $validMatchedCount = 0;
        $unknownGroupCount = 0;

        foreach ($grouped as $g) {
            $scans = $g['scans'];
            usort($scans, static fn($a, $b) => strcmp($a['time'], $b['time']));

            $inScans  = array_values(array_filter($scans, static fn($s) => $s['direction'] === 'IN'));
            $outScans = array_values(array_filter($scans, static fn($s) => $s['direction'] === 'OUT'));
            $hasExplicitIo = !empty($inScans) || !empty($outScans);

            $inTime  = null;
            $outTime = null;
            $sourceMode = 'first_last';
            $notes = [];

            if ($hasExplicitIo) {
                $sourceMode = 'explicit_io';
                if (!empty($inScans)) {
                    $inTime = $inScans[0]['time'];
                }
                if (!empty($outScans)) {
                    $outTime = $outScans[count($outScans) - 1]['time'];
                }
                if ($inTime === null && $outTime !== null) {
                    $notes[] = 'Missing IN scan';
                } elseif ($inTime !== null && $outTime === null) {
                    $notes[] = 'Missing OUT scan';
                }
            } else {
                $uniqueTimes = array_values(array_unique(array_column($scans, 'time')));
                sort($uniqueTimes);
                if (count($uniqueTimes) === 1) {
                    $inTime = $uniqueTimes[0];
                    $notes[] = 'Single scan (Missing OUT)';
                } else {
                    $inTime  = $uniqueTimes[0];
                    $outTime = $uniqueTimes[count($uniqueTimes) - 1];
                    if (count($uniqueTimes) > 2) {
                        $notes[] = count($uniqueTimes) . ' scans consolidated';
                    }
                }
            }

            $totalMinutes = null;
            if ($inTime !== null && $outTime !== null) {
                $tIn  = strtotime('1970-01-01 ' . $inTime . ' UTC');
                $tOut = strtotime('1970-01-01 ' . $outTime . ' UTC');
                if ($tOut >= $tIn) {
                    $totalMinutes = (int)round(($tOut - $tIn) / 60);
                } else {
                    $notes[] = 'OUT time earlier than IN time';
                }
            }

            $isLate = 0;
            if ($inTime !== null && strcmp($inTime, $lateCutoff) > 0) {
                $isLate = 1;
            }

            // Status computation
            if ($inTime === null || $outTime === null || $totalMinutes === null) {
                $status = 'Incomplete';
                if ($isLate && $inTime !== null) {
                    $notes[] = 'Late arrival';
                }
            } elseif ($isLate) {
                $status = 'Late';
            } elseif ($halfDayMin > 0 && $totalMinutes < $halfDayMin) {
                $status = 'Half Day';
                $notes[] = 'Below ' . self::formatDuration($halfDayMin);
            } else {
                $status = 'Present';
            }

            $studentDb = $g['student_db'];
            $isMatched = ($studentDb !== null);
            $existing = null;
            if ($isMatched) {
                $validMatchedCount++;
                $exKey = $studentDb['id'] . '|' . $g['date'];
                if (isset($existingMap[$exKey])) {
                    $existing = $existingMap[$exKey];
                    $conflictCount++;
                }
            } else {
                $unknownGroupCount++;
                $notes[] = 'Student ID not found in database';
            }

            $records[] = [
                'matched'         => $isMatched,
                'student_id'      => $studentDb ? (int)$studentDb['id'] : null,
                'external_id'     => $g['raw_id'],
                'roll_number'     => $studentDb['roll_number'] ?? null,
                'student_name'    => $studentDb['name'] ?? ($g['raw_name'] !== '' ? $g['raw_name'] : 'Unknown Student'),
                'raw_name'        => $g['raw_name'],
                'class_name'      => $studentDb['class_name'] ?? null,
                'section_name'    => $studentDb['section_name'] ?? null,
                'attendance_date' => $g['date'],
                'in_time'         => $inTime,
                'out_time'        => $outTime,
                'total_minutes'   => $totalMinutes,
                'scan_count'      => count($scans),
                'is_late'         => $isLate,
                'status'          => $status,
                'source_mode'     => $sourceMode,
                'remarks'         => implode('; ', $notes),
                'existing_record' => $existing,
            ];
        }

        usort($records, static function ($a, $b) {
            $cmp = strcmp($a['attendance_date'], $b['attendance_date']);
            return $cmp !== 0 ? $cmp : strcmp((string)$a['external_id'], (string)$b['external_id']);
        });

        return [
            'records'               => $records,
            'raw_scans'             => $rawScans,
            'validation_errors'     => $validationErrors,
            'unknown_students'      => array_values($unknownIdsMap),
            'all_students'          => $lookup['all'],
            'date_range_start'      => $minDate,
            'date_range_end'        => $maxDate,
            'late_cutoff_time'      => $lateCutoff,
            'explicit_io_detected'  => $explicitIoRowsCount > 0,
            'stats' => [
                'total_raw_rows'        => count($rows),
                'valid_scans'           => count($rawScans) - $intraFileDuplicates,
                'intra_file_duplicates' => $intraFileDuplicates,
                'validation_errors'     => count($validationErrors),
                'consolidated_records'  => count($records),
                'matched_records'       => $validMatchedCount,
                'unknown_records'       => $unknownGroupCount,
                'unknown_unique_ids'    => count($unknownIdsMap),
                'db_conflicts'          => $conflictCount,
            ],
        ];
    }

    /**
     * Save staged biometric import transactionally into DB.
     */
    public static function commitImport(
        PDO $pdo,
        array $preview,
        array $meta,
        int $staffId
    ): array {
        self::ensureTables($pdo);

        $conflictMode     = $meta['conflict_mode'] ?? 'skip'; // 'skip' | 'merge' | 'overwrite'
        $isCompleteExport = !empty($meta['is_complete_export']) ? 1 : 0;
        $notes            = trim((string)($meta['notes'] ?? ''));

        $pdo->beginTransaction();
        try {
            $stmtBatch = $pdo->prepare("
                INSERT INTO biometric_import_batches (
                    file_name, stored_file_name, file_type, file_hash, uploaded_by, upload_date,
                    date_range_start, date_range_end, is_complete_export, column_mapping_json,
                    total_raw_rows, processed_records, inserted_records, updated_records,
                    skipped_duplicates, unknown_students, late_cutoff_time, notes, status
                ) VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, 'confirmed')
            ");
            $stmtBatch->execute([
                $meta['file_name'],
                $meta['stored_file_name'] ?? null,
                $meta['file_type'],
                $meta['file_hash'],
                $staffId,
                $preview['date_range_start'],
                $preview['date_range_end'],
                $isCompleteExport,
                json_encode($meta['mapping'] ?? []),
                (int)$preview['stats']['total_raw_rows'],
                (int)$preview['stats']['matched_records'],
                (int)$preview['stats']['intra_file_duplicates'],
                (int)$preview['stats']['unknown_unique_ids'],
                $preview['late_cutoff_time'],
                $notes !== '' ? $notes : null,
            ]);
            $batchId = (int)$pdo->lastInsertId();

            // 1. Preserve raw scan records
            $stmtScan = $pdo->prepare("
                INSERT INTO biometric_raw_scans (
                    batch_id, student_id, raw_student_identifier, raw_student_name,
                    scan_date, scan_time, scan_direction, scan_hash, raw_row_json, is_duplicate
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtHashExists = $pdo->prepare("SELECT id FROM biometric_raw_scans WHERE scan_hash = ? LIMIT 1");

            foreach ($preview['raw_scans'] as $scan) {
                $isDup = (int)$scan['is_duplicate'];
                if ($isDup === 0) {
                    $stmtHashExists->execute([$scan['scan_hash']]);
                    if ($stmtHashExists->fetch()) {
                        $isDup = 1;
                    }
                }
                $stmtScan->execute([
                    $batchId,
                    $scan['student_id'],
                    $scan['raw_id'],
                    $scan['raw_name'] !== '' ? $scan['raw_name'] : null,
                    $scan['scan_date'],
                    $scan['scan_time'],
                    $scan['direction'],
                    $scan['scan_hash'],
                    $scan['raw_row_json'],
                    $isDup,
                ]);
            }

            // 2. Insert / Merge / Overwrite consolidated attendance records
            $stmtCheck = $pdo->prepare("
                SELECT * FROM biometric_attendance_records
                WHERE student_id = ? AND attendance_date = ?
                LIMIT 1
            ");
            $stmtInsert = $pdo->prepare("
                INSERT INTO biometric_attendance_records (
                    student_id, external_student_id, attendance_date, in_time, out_time,
                    total_minutes, scan_count, is_late, status, source_mode, remarks, batch_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtUpdate = $pdo->prepare("
                UPDATE biometric_attendance_records
                SET external_student_id = ?, in_time = ?, out_time = ?, total_minutes = ?,
                    scan_count = ?, is_late = ?, status = ?, source_mode = ?, remarks = ?, batch_id = ?
                WHERE id = ?
            ");

            $inserted = 0;
            $updated  = 0;
            $skipped  = 0;
            $halfDayMin = (int)(self::getSettings($pdo)['half_day_minutes'] ?? 240);
            $lateCutoff = $preview['late_cutoff_time'];
            $touchedDates = [];

            foreach ($preview['records'] as $rec) {
                if (!$rec['matched'] || !$rec['student_id']) {
                    continue;
                }
                $touchedDates[$rec['attendance_date']] = true;

                $stmtCheck->execute([$rec['student_id'], $rec['attendance_date']]);
                $existing = $stmtCheck->fetch();

                if (!$existing) {
                    $stmtInsert->execute([
                        $rec['student_id'],
                        $rec['external_id'],
                        $rec['attendance_date'],
                        $rec['in_time'],
                        $rec['out_time'],
                        $rec['total_minutes'],
                        $rec['scan_count'],
                        $rec['is_late'],
                        $rec['status'],
                        $rec['source_mode'],
                        $rec['remarks'] !== '' ? $rec['remarks'] : null,
                        $batchId,
                    ]);
                    $inserted++;
                } elseif ($conflictMode === 'overwrite') {
                    $stmtUpdate->execute([
                        $rec['external_id'],
                        $rec['in_time'],
                        $rec['out_time'],
                        $rec['total_minutes'],
                        $rec['scan_count'],
                        $rec['is_late'],
                        $rec['status'],
                        $rec['source_mode'],
                        $rec['remarks'] !== '' ? $rec['remarks'] : null,
                        $batchId,
                        $existing['id'],
                    ]);
                    $updated++;
                } elseif ($conflictMode === 'merge') {
                    // Merge earliest IN and latest OUT across existing DB record and incoming scans
                    $inTimes = array_filter([$existing['in_time'], $rec['in_time']]);
                    $outTimes = array_filter([$existing['out_time'], $rec['out_time']]);
                    $mergedIn = !empty($inTimes) ? min($inTimes) : null;
                    $mergedOut = !empty($outTimes) ? max($outTimes) : null;

                    $mergedMin = null;
                    if ($mergedIn !== null && $mergedOut !== null) {
                        $t1 = strtotime('1970-01-01 ' . $mergedIn . ' UTC');
                        $t2 = strtotime('1970-01-01 ' . $mergedOut . ' UTC');
                        if ($t2 >= $t1) {
                            $mergedMin = (int)round(($t2 - $t1) / 60);
                        }
                    }
                    $mergedLate = ($mergedIn !== null && strcmp($mergedIn, $lateCutoff) > 0) ? 1 : 0;
                    if ($mergedIn === null || $mergedOut === null || $mergedMin === null) {
                        $mergedStatus = 'Incomplete';
                    } elseif ($mergedLate) {
                        $mergedStatus = 'Late';
                    } elseif ($halfDayMin > 0 && $mergedMin < $halfDayMin) {
                        $mergedStatus = 'Half Day';
                    } else {
                        $mergedStatus = 'Present';
                    }
                    $mergedCount = (int)$existing['scan_count'] + (int)$rec['scan_count'];

                    $stmtUpdate->execute([
                        $rec['external_id'],
                        $mergedIn,
                        $mergedOut,
                        $mergedMin,
                        $mergedCount,
                        $mergedLate,
                        $mergedStatus,
                        $rec['source_mode'],
                        'Merged from multiple uploads',
                        $batchId,
                        $existing['id'],
                    ]);
                    $updated++;
                } else {
                    $skipped++;
                }
            }

            // 3. Update date completeness coverage without downgrading already-complete dates
            $stmtCov = $pdo->prepare("
                INSERT INTO biometric_date_coverage (attendance_date, is_complete, last_batch_id, updated_by)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    is_complete = GREATEST(is_complete, VALUES(is_complete)),
                    last_batch_id = VALUES(last_batch_id),
                    updated_by = VALUES(updated_by)
            ");
            foreach (array_keys($touchedDates) as $d) {
                $stmtCov->execute([$d, $isCompleteExport, $batchId, $staffId]);
            }

            // 4. Update batch summary counters
            $stmtUpdBatch = $pdo->prepare("
                UPDATE biometric_import_batches
                SET inserted_records = ?, updated_records = ?, skipped_duplicates = ?
                WHERE id = ?
            ");
            $stmtUpdBatch->execute([
                $inserted,
                $updated,
                $skipped + (int)$preview['stats']['intra_file_duplicates'],
                $batchId,
            ]);

            $pdo->commit();

            log_activity(
                'BIOMETRIC_IMPORT',
                "Imported '{$meta['file_name']}' (Batch #{$batchId}): {$inserted} inserted, {$updated} updated, {$skipped} skipped.",
                $staffId
            );

            return [
                'batch_id' => $batchId,
                'inserted' => $inserted,
                'updated'  => $updated,
                'skipped'  => $skipped,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Get dashboard metrics for a specific date (defaults to today or latest imported date).
     */
    public static function getDashboardSummary(PDO $pdo, string $targetDate): array
    {
        self::ensureTables($pdo);

        $totalStudents = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student' AND is_active = 1")->fetchColumn();

        $stmtCov = $pdo->prepare("SELECT is_complete FROM biometric_date_coverage WHERE attendance_date = ?");
        $stmtCov->execute([$targetDate]);
        $covRow = $stmtCov->fetch();
        $hasUploadForDate = ($covRow !== false);
        $isCompleteForDate = ($covRow !== false && (int)$covRow['is_complete'] === 1);

        $stmtRecs = $pdo->prepare("
            SELECT status, is_late, COUNT(*) AS cnt
            FROM biometric_attendance_records
            WHERE attendance_date = ?
            GROUP BY status, is_late
        ");
        $stmtRecs->execute([$targetDate]);
        $rows = $stmtRecs->fetchAll();

        $onTime = 0;
        $late = 0;
        $incomplete = 0;
        $halfDay = 0;
        $explicitAbsent = 0;
        $recordedTotal = 0;

        foreach ($rows as $r) {
            $cnt = (int)$r['cnt'];
            $recordedTotal += $cnt;
            if ($r['status'] === 'Present') {
                $onTime += $cnt;
            } elseif ($r['status'] === 'Late') {
                $late += $cnt;
            } elseif ($r['status'] === 'Incomplete') {
                $incomplete += $cnt;
                if ((int)$r['is_late'] === 1) {
                    $late += $cnt;
                }
            } elseif ($r['status'] === 'Half Day') {
                $halfDay += $cnt;
            } elseif ($r['status'] === 'Absent') {
                $explicitAbsent += $cnt;
            }
        }

        // Present includes students who punched in (Present + Late + Incomplete + Half Day)
        $presentCount = $onTime + ($recordedTotal - $onTime - $explicitAbsent);

        // Absent is ONLY computed when import completeness is confirmed for that date!
        $absentCount = null;
        if ($isCompleteForDate) {
            $absentCount = max(0, $totalStudents - $presentCount);
        }

        $attendancePct = ($totalStudents > 0 && $recordedTotal > 0)
            ? round(($presentCount / $totalStudents) * 100, 1)
            : 0.0;

        return [
            'date'              => $targetDate,
            'total_students'    => $totalStudents,
            'present_count'     => $presentCount,
            'on_time_count'     => $onTime,
            'late_count'        => $late,
            'incomplete_count'  => $incomplete,
            'half_day_count'    => $halfDay,
            'absent_count'      => $absentCount,
            'attendance_pct'    => $attendancePct,
            'has_upload'        => $hasUploadForDate,
            'is_complete'       => $isCompleteForDate,
            'recorded_total'    => $recordedTotal,
        ];
    }

    /**
     * Render a consistent Bootstrap badge for attendance status.
     */
    public static function statusBadge(string $status): string
    {
        $map = [
            'Present'      => 'success',
            'Late'         => 'warning text-dark',
            'Incomplete'   => 'info text-dark',
            'Half Day'     => 'primary',
            'Absent'       => 'danger',
            'Not Recorded' => 'secondary',
        ];
        $cls = $map[$status] ?? 'secondary';
        return '<span class="badge bg-' . $cls . '">' . h($status) . '</span>';
    }
}
