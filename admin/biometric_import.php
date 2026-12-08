<?php
/**
 * admin/biometric_import.php
 * Biometric Excel/CSV Upload, Column Mapping, Validation, Preview, Import & History.
 * Accessible by: admin, principal, teacher
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/BiometricService.php';
require_once __DIR__ . '/../includes/BiometricSpreadsheet.php';

require_role(['admin', 'principal', 'teacher']);

$pdo = db();
BiometricService::ensureTables($pdo);

$staffId = (int)$_SESSION['user_id'];
$isAdminOrPrincipal = in_array($_SESSION['role'], ['admin', 'principal'], true);
$settings = BiometricService::getSettings($pdo);

$uploadBaseDir = UPLOAD_DIR . 'biometric/';
if (!is_dir($uploadBaseDir)) {
    mkdir($uploadBaseDir, 0755, true);
}

$errorMessages = [];
$viewBatchId   = filter_input(INPUT_GET, 'view_batch', FILTER_VALIDATE_INT) ?: null;

// Helper to load current staged upload metadata from disk
$stageMeta = $_SESSION['biometric_stage'] ?? null;
$stageData = null;
if ($stageMeta && !empty($stageMeta['stage_file']) && is_file($stageMeta['stage_file'])) {
    $decoded = json_decode((string)file_get_contents($stageMeta['stage_file']), true);
    if (is_array($decoded)) {
        $stageData = $decoded;
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTIONS
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    // ── 1. UPLOAD & PARSE FILE ─────────────────────────────────────────────
    if ($action === 'upload_file') {
        if (empty($_FILES['attendance_file']) || $_FILES['attendance_file']['error'] === UPLOAD_ERR_NO_FILE) {
            $errorMessages[] = 'Please choose or drag-and-drop an Excel (.xlsx, .xls) or CSV (.csv) file.';
        } else {
            $file = $_FILES['attendance_file'];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errorMessages[] = 'File upload failed with PHP error code: ' . $file['error'];
            } elseif ($file['size'] > BiometricService::MAX_IMPORT_BYTES) {
                $errorMessages[] = 'File exceeds maximum allowed size (10 MB).';
            } else {
                $origName = basename($file['name']);
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (!in_array($ext, BiometricService::ALLOWED_EXTENSIONS, true)) {
                    $errorMessages[] = 'Unsupported file extension ".' . h($ext) . '". Allowed: .xlsx, .xls, .csv';
                } else {
                    try {
                        $fileHash = hash_file('sha256', $file['tmp_name']);
                        $storedName = date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                        $storedPath = $uploadBaseDir . $storedName;

                        if (!move_uploaded_file($file['tmp_name'], $storedPath)) {
                            throw new RuntimeException('Unable to save uploaded file to server storage.');
                        }

                        $parsed = BiometricSpreadsheet::readFile($storedPath, $origName);
                        $mapping = BiometricService::autoDetectColumns($parsed['headers']);

                        // Save parsed grid to stage JSON file so remapping never needs re-upload
                        $stageJsonFile = $uploadBaseDir . 'stage_' . bin2hex(random_bytes(10)) . '.json';
                        file_put_contents($stageJsonFile, json_encode([
                            'headers' => $parsed['headers'],
                            'rows'    => $parsed['rows'],
                        ], JSON_UNESCAPED_UNICODE));

                        // Clean up old stage file if any
                        if (!empty($stageMeta['stage_file']) && is_file($stageMeta['stage_file'])) {
                            @unlink($stageMeta['stage_file']);
                        }

                        $stageMeta = [
                            'file_name'        => $origName,
                            'stored_file_name' => $storedName,
                            'file_type'        => $parsed['format'],
                            'file_size'        => (int)$file['size'],
                            'file_hash'        => $fileHash,
                            'upload_date'      => date('Y-m-d H:i:s'),
                            'stage_file'       => $stageJsonFile,
                            'mapping'          => $mapping,
                            'late_cutoff'      => substr($settings['late_cutoff_time'], 0, 5),
                        ];
                        $_SESSION['biometric_stage'] = $stageMeta;
                        $stageData = ['headers' => $parsed['headers'], 'rows' => $parsed['rows']];

                        log_activity('BIOMETRIC_UPLOAD', "Uploaded attendance file '{$origName}' ({$parsed['format']}) for preview");
                    } catch (Throwable $e) {
                        $errorMessages[] = $e->getMessage();
                    }
                }
            }
        }
    }

    // ── 2. REMAP COLUMNS & REFRESH PREVIEW ─────────────────────────────────
    elseif ($action === 'remap_columns') {
        if (!$stageMeta || !$stageData) {
            $errorMessages[] = 'Your staged upload session expired. Please upload the file again.';
        } else {
            $mapInput = [
                'student_id'   => ($_POST['col_student_id'] ?? '') !== '' ? (int)$_POST['col_student_id'] : null,
                'student_name' => ($_POST['col_student_name'] ?? '') !== '' ? (int)$_POST['col_student_name'] : null,
                'date'         => ($_POST['col_date'] ?? '') !== '' ? (int)$_POST['col_date'] : null,
                'time'         => ($_POST['col_time'] ?? '') !== '' ? (int)$_POST['col_time'] : null,
                'in_out'       => ($_POST['col_in_out'] ?? '') !== '' ? (int)$_POST['col_in_out'] : null,
            ];
            $lateCutoff = trim($_POST['late_cutoff'] ?? substr($settings['late_cutoff_time'], 0, 5));
            if (!preg_match('/^\d{2}:\d{2}$/', $lateCutoff)) {
                $lateCutoff = substr($settings['late_cutoff_time'], 0, 5);
            }
            $stageMeta['mapping']     = $mapInput;
            $stageMeta['late_cutoff'] = $lateCutoff;
            $_SESSION['biometric_stage'] = $stageMeta;
            flash('info', 'Column mapping and preview updated.');
            redirect(BASE_URL . '/admin/biometric_import.php');
        }
    }

    // ── 3. LINK UNKNOWN BIOMETRIC ID TO EXISTING STUDENT INLINE ────────────
    elseif ($action === 'link_unknown_student') {
        $rawCode   = trim($_POST['raw_code'] ?? '');
        $studentId = filter_input(INPUT_POST, 'student_user_id', FILTER_VALIDATE_INT);

        if ($rawCode === '' || !$studentId) {
            flash('danger', 'Please select a valid student to map.');
        } else {
            // Verify user is an active student
            $stChk = $pdo->prepare("SELECT id, name FROM users WHERE id = ? AND role = 'student' AND is_active = 1");
            $stChk->execute([$studentId]);
            $stu = $stChk->fetch();
            if (!$stu) {
                flash('danger', 'Selected user is not an active student.');
            } else {
                $stmtMap = $pdo->prepare("
                    INSERT INTO biometric_student_map (user_id, biometric_code)
                    VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE biometric_code = VALUES(biometric_code)
                ");
                try {
                    $stmtMap->execute([$studentId, $rawCode]);
                    log_activity('BIOMETRIC_ID_MAP', "Mapped biometric code '{$rawCode}' to student {$stu['name']} (ID {$studentId})");
                    flash('success', "Mapped Biometric ID '{$rawCode}' to {$stu['name']}. Preview refreshed!");
                } catch (PDOException $e) {
                    flash('danger', "Biometric code '{$rawCode}' is already assigned to another student.");
                }
            }
        }
        redirect(BASE_URL . '/admin/biometric_import.php');
    }

    // ── 4. CANCEL / CLEAR STAGED PREVIEW ───────────────────────────────────
    elseif ($action === 'clear_stage') {
        if (!empty($stageMeta['stage_file']) && is_file($stageMeta['stage_file'])) {
            @unlink($stageMeta['stage_file']);
        }
        unset($_SESSION['biometric_stage']);
        flash('info', 'Pending attendance preview cleared.');
        redirect(BASE_URL . '/admin/biometric_import.php');
    }

    // ── 5. CONFIRM & SAVE IMPORT TO DATABASE ───────────────────────────────
    elseif ($action === 'confirm_import') {
        if (!$stageMeta || !$stageData) {
            $errorMessages[] = 'No staged file found to import. Please upload a file first.';
        } else {
            $conflictMode     = $_POST['conflict_mode'] ?? 'skip';
            $confirmOverwrite = !empty($_POST['confirm_overwrite']);
            $isCompleteExport = !empty($_POST['is_complete_export']);
            $importNotes      = trim($_POST['import_notes'] ?? '');

            if (!in_array($conflictMode, ['skip', 'merge', 'overwrite'], true)) {
                $conflictMode = 'skip';
            }

            try {
                $preview = BiometricService::buildPreview(
                    $pdo,
                    $stageData['rows'],
                    $stageMeta['mapping'],
                    ['late_cutoff' => $stageMeta['late_cutoff'] . ':00']
                );

                if ($preview['stats']['db_conflicts'] > 0 && $conflictMode === 'overwrite' && !$confirmOverwrite) {
                    $errorMessages[] = 'Please check the confirmation box before overwriting previously imported attendance records.';
                } elseif ($preview['stats']['matched_records'] === 0 && empty($preview['raw_scans'])) {
                    $errorMessages[] = 'No valid attendance scans found to import.';
                } else {
                    $result = BiometricService::commitImport(
                        $pdo,
                        $preview,
                        [
                            'file_name'          => $stageMeta['file_name'],
                            'stored_file_name'   => $stageMeta['stored_file_name'],
                            'file_type'          => $stageMeta['file_type'],
                            'file_hash'          => $stageMeta['file_hash'],
                            'mapping'            => $stageMeta['mapping'],
                            'conflict_mode'      => $conflictMode,
                            'is_complete_export' => $isCompleteExport,
                            'notes'              => $importNotes,
                        ],
                        $staffId
                    );

                    if (!empty($stageMeta['stage_file']) && is_file($stageMeta['stage_file'])) {
                        @unlink($stageMeta['stage_file']);
                    }
                    unset($_SESSION['biometric_stage']);

                    flash(
                        'success',
                        "Attendance import confirmed (Batch #{$result['batch_id']})! "
                        . "{$result['inserted']} inserted, {$result['updated']} updated, {$result['skipped']} skipped."
                    );
                    redirect(BASE_URL . '/admin/biometric_import.php#history');
                }
            } catch (Throwable $e) {
                $errorMessages[] = 'Import failed: ' . $e->getMessage();
            }
        }
    }

    // ── 6. ROLLBACK BATCH (ADMIN / PRINCIPAL ONLY) ─────────────────────────
    elseif ($action === 'rollback_batch') {
        if (!$isAdminOrPrincipal) {
            flash('danger', 'Only Admin or Principal can roll back an import batch.');
            redirect(BASE_URL . '/admin/biometric_import.php#history');
        }
        $batchId = filter_input(INPUT_POST, 'batch_id', FILTER_VALIDATE_INT);
        if ($batchId) {
            $pdo->beginTransaction();
            try {
                // Delete attendance records created by this batch
                $delRec = $pdo->prepare("DELETE FROM biometric_attendance_records WHERE batch_id = ?");
                $delRec->execute([$batchId]);
                $deletedCount = $delRec->rowCount();

                // Delete coverage records tied solely to this batch if no other confirmed records remain for that date
                $stmtCovDates = $pdo->prepare("SELECT attendance_date FROM biometric_date_coverage WHERE last_batch_id = ?");
                $stmtCovDates->execute([$batchId]);
                foreach ($stmtCovDates->fetchAll() as $cd) {
                    $chk = $pdo->prepare("SELECT COUNT(*) FROM biometric_attendance_records WHERE attendance_date = ?");
                    $chk->execute([$cd['attendance_date']]);
                    if ((int)$chk->fetchColumn() === 0) {
                        $pdo->prepare("DELETE FROM biometric_date_coverage WHERE attendance_date = ?")->execute([$cd['attendance_date']]);
                    }
                }

                $pdo->prepare("UPDATE biometric_import_batches SET status = 'rolled_back' WHERE id = ?")->execute([$batchId]);
                $pdo->commit();
                log_activity('BIOMETRIC_ROLLBACK', "Rolled back biometric import batch #{$batchId} ({$deletedCount} records removed)");
                flash('warning', "Batch #{$batchId} rolled back ({$deletedCount} attendance records removed; raw audit log preserved).");
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                flash('danger', 'Rollback failed: ' . $e->getMessage());
            }
        }
        redirect(BASE_URL . '/admin/biometric_import.php#history');
    }
}

// Build preview if a file is currently staged
$preview = null;
$previousSameFile = null;
if ($stageMeta && $stageData) {
    $stmtDupFile = $pdo->prepare("
        SELECT b.id, b.file_name, b.upload_date, u.name AS staff_name
        FROM biometric_import_batches b
        JOIN users u ON u.id = b.uploaded_by
        WHERE b.file_hash = ? AND b.status = 'confirmed'
        ORDER BY b.upload_date DESC
        LIMIT 1
    ");
    $stmtDupFile->execute([$stageMeta['file_hash']]);
    $previousSameFile = $stmtDupFile->fetch() ?: null;

    if ($stageMeta['mapping']['student_id'] !== null && $stageMeta['mapping']['date'] !== null) {
        try {
            $preview = BiometricService::buildPreview(
                $pdo,
                $stageData['rows'],
                $stageMeta['mapping'],
                ['late_cutoff' => ($stageMeta['late_cutoff'] ?? '09:15') . ':00']
            );
        } catch (Throwable $e) {
            $errorMessages[] = $e->getMessage();
        }
    }
}

// Fetch Import History
$importHistory = $pdo->query("
    SELECT b.*, u.name AS staff_name, u.role AS staff_role
    FROM biometric_import_batches b
    JOIN users u ON u.id = b.uploaded_by
    ORDER BY b.upload_date DESC
    LIMIT 30
")->fetchAll();

// Optional Raw Scans Modal/Inspection for a selected batch
$inspectedBatch = null;
$inspectedScans = [];
if ($viewBatchId) {
    $stB = $pdo->prepare("SELECT b.*, u.name AS staff_name FROM biometric_import_batches b JOIN users u ON u.id = b.uploaded_by WHERE b.id = ?");
    $stB->execute([$viewBatchId]);
    $inspectedBatch = $stB->fetch() ?: null;
    if ($inspectedBatch) {
        $stS = $pdo->prepare("
            SELECT rs.*, u.name AS matched_name, u.roll_number
            FROM biometric_raw_scans rs
            LEFT JOIN users u ON u.id = rs.student_id
            WHERE rs.batch_id = ?
            ORDER BY rs.scan_date ASC, rs.scan_time ASC
            LIMIT 250
        ");
        $stS->execute([$viewBatchId]);
        $inspectedScans = $stS->fetchAll();
    }
}

$pageTitle = 'Import Biometric Attendance';
$bioActive = 'import';
require_once __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/biometric_nav.php';
?>

<?php foreach ($errorMessages as $err): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-octagon-fill me-2"></i><?= h($err) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endforeach; ?>

<!-- ═══ STEP 1: DRAG & DROP UPLOAD CARD ════════════════════════════════════ -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-transparent py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h5 class="fw-bold mb-0">
            <i class="bi bi-cloud-upload text-primary me-2"></i>Step 1: Upload Biometric Attendance File
        </h5>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= BASE_URL ?>/admin/biometric_template.php" class="btn btn-sm btn-outline-success">
                <i class="bi bi-download me-1"></i> Sample Excel (.xlsx)
            </a>
            <a href="<?= BASE_URL ?>/admin/biometric_template.php?variant=with_io" class="btn btn-sm btn-outline-primary">
                <i class="bi bi-download me-1"></i> Sample with IN/OUT (.xlsx)
            </a>
            <a href="<?= BASE_URL ?>/admin/biometric_template.php?format=csv" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-filetype-csv me-1"></i> Sample CSV
            </a>
        </div>
    </div>
    <div class="card-body">
        <form action="<?= BASE_URL ?>/admin/biometric_import.php" method="POST" enctype="multipart/form-data" id="bioUploadForm">
            <?= csrf_token() ?>
            <input type="hidden" name="action" value="upload_file">

            <div class="upload-area p-4 mb-3 border-2 rounded-4" id="bioDropZone">
                <input type="file" name="attendance_file" id="bioFileInput" accept=".xlsx,.xls,.csv" data-max-bytes="10485760" class="d-none" required>
                <div class="py-2">
                    <i class="bi bi-file-earmark-spreadsheet display-4 text-primary d-block mb-2"></i>
                    <h5 class="fw-bold mb-1">Drag &amp; drop your Excel or CSV attendance export here</h5>
                    <p class="text-muted mb-3">
                        Supports <strong>.xlsx</strong>, <strong>.xls</strong>, and <strong>.csv</strong> files exported from biometric machines (max 10 MB).
                    </p>
                    <button type="button" class="btn btn-outline-primary px-4" id="browseFileBtn">
                        <i class="bi bi-folder2-open me-1"></i> Choose File
                    </button>
                    <div id="selectedFileMeta" class="mt-3 d-none">
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-2 fs-6">
                            <i class="bi bi-file-check me-1"></i>
                            <span id="selectedFileName"></span>
                            (<span id="selectedFileSize"></span>)
                        </span>
                        <div class="small text-muted mt-1" id="selectedFileDate"></div>
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                <small class="text-muted">
                    <i class="bi bi-info-circle me-1"></i>
                    First scan of the day = <strong>IN Time</strong>, Last scan = <strong>OUT Time</strong> (unless an explicit <strong>IN/OUT</strong> column is present).
                </small>
                <button type="submit" class="btn btn-primary px-4 fw-semibold" id="uploadSubmitBtn">
                    <i class="bi bi-cpu me-1"></i> Read &amp; Preview File
                </button>
            </div>
        </form>
    </div>
</div>

<?php if ($stageMeta && $stageData): ?>
<!-- ═══ UPLOADED FILE INFO & COLUMN MAPPING ════════════════════════════════ -->
<div class="card shadow-sm mb-4 border-primary border-opacity-25">
    <div class="card-header bg-primary-subtle text-primary-emphasis py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h5 class="fw-bold mb-0">
                <i class="bi bi-sliders me-2"></i>Step 2: Uploaded File &amp; Column Mapping
            </h5>
            <div class="small mt-1">
                <strong>File:</strong> <?= h($stageMeta['file_name']) ?> &bull;
                <strong>Upload Date:</strong> <?= h(date('d M Y, h:i A', strtotime($stageMeta['upload_date']))) ?> &bull;
                <strong>Format:</strong> <?= h(strtoupper($stageMeta['file_type'])) ?> &bull;
                <strong>Rows:</strong> <?= count($stageData['rows']) ?>
            </div>
        </div>
        <form method="POST" class="d-inline">
            <?= csrf_token() ?>
            <input type="hidden" name="action" value="clear_stage">
            <button type="submit" class="btn btn-sm btn-outline-danger">
                <i class="bi bi-x-circle me-1"></i> Discard Preview
            </button>
        </form>
    </div>
    <div class="card-body">
        <?php if ($previousSameFile): ?>
            <div class="alert alert-warning d-flex align-items-center mb-3" role="alert">
                <i class="bi bi-exclamation-triangle-fill fs-4 me-3"></i>
                <div>
                    <strong>Duplicate File Warning:</strong> This exact file content was previously imported in
                    <strong>Batch #<?= (int)$previousSameFile['id'] ?></strong>
                    (<?= h($previousSameFile['file_name']) ?> on <?= h(date('d M Y, h:i A', strtotime($previousSameFile['upload_date']))) ?> by <?= h($previousSameFile['staff_name']) ?>).
                    Duplicate protection is active below.
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" class="row g-3 align-items-end">
            <?= csrf_token() ?>
            <input type="hidden" name="action" value="remap_columns">

            <?php
            $headers = $stageData['headers'];
            $m = $stageMeta['mapping'];
            $renderColSelect = static function (string $name, ?int $selected, bool $required = false) use ($headers) {
                echo '<select name="' . h($name) . '" class="form-select"' . ($required ? ' required' : '') . '>';
                echo '<option value="">' . ($required ? '-- Select Column --' : '-- Not Present / Auto --') . '</option>';
                foreach ($headers as $idx => $hdr) {
                    $sel = ($selected !== null && $selected === $idx) ? ' selected' : '';
                    echo '<option value="' . (int)$idx . '"' . $sel . '>' . h($hdr) . ' (Col ' . ($idx + 1) . ')</option>';
                }
                echo '</select>';
            };
            ?>

            <div class="col-md-2 col-sm-6">
                <label class="form-label fw-semibold small">Student ID <span class="text-danger">*</span></label>
                <?php $renderColSelect('col_student_id', $m['student_id'], true); ?>
            </div>
            <div class="col-md-2 col-sm-6">
                <label class="form-label fw-semibold small">Student Name</label>
                <?php $renderColSelect('col_student_name', $m['student_name']); ?>
            </div>
            <div class="col-md-2 col-sm-6">
                <label class="form-label fw-semibold small">Date (or DateTime) <span class="text-danger">*</span></label>
                <?php $renderColSelect('col_date', $m['date'], true); ?>
            </div>
            <div class="col-md-2 col-sm-6">
                <label class="form-label fw-semibold small">Time</label>
                <?php $renderColSelect('col_time', $m['time']); ?>
            </div>
            <div class="col-md-2 col-sm-6">
                <label class="form-label fw-semibold small">IN / OUT Column</label>
                <?php $renderColSelect('col_in_out', $m['in_out']); ?>
            </div>
            <div class="col-md-2 col-sm-6">
                <label class="form-label fw-semibold small">Late Cutoff</label>
                <input type="time" name="late_cutoff" class="form-control" value="<?= h($stageMeta['late_cutoff'] ?? '09:15') ?>">
            </div>

            <div class="col-12 d-flex justify-content-between align-items-center">
                <small class="text-muted">
                    Detected columns: <?= implode(', ', array_map(static fn($x) => '<code>' . h($x) . '</code>', $headers)) ?>
                </small>
                <button type="submit" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-arrow-repeat me-1"></i> Apply Mapping &amp; Refresh Preview
                </button>
            </div>
        </form>
    </div>
</div>

<?php if ($preview): ?>
<!-- ═══ VALIDATION SUMMARY KPI STRIP ═══════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3 col-xl-2">
        <div class="card p-3 h-100 border-start border-4 border-primary">
            <small class="text-muted fw-semibold">RAW SCANS</small>
            <div class="fs-4 fw-bold"><?= (int)$preview['stats']['total_raw_rows'] ?></div>
            <small class="text-muted"><?= (int)$preview['stats']['valid_scans'] ?> unique valid</small>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="card p-3 h-100 border-start border-4 border-success">
            <small class="text-muted fw-semibold">MATCHED DAYS</small>
            <div class="fs-4 fw-bold text-success"><?= (int)$preview['stats']['matched_records'] ?></div>
            <small class="text-muted">Ready to import</small>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="card p-3 h-100 border-start border-4 border-warning">
            <small class="text-muted fw-semibold">DUPLICATE SCANS</small>
            <div class="fs-4 fw-bold text-warning"><?= (int)$preview['stats']['intra_file_duplicates'] ?></div>
            <small class="text-muted">Auto-deduplicated</small>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="card p-3 h-100 border-start border-4 border-danger">
            <small class="text-muted fw-semibold">UNKNOWN IDs</small>
            <div class="fs-4 fw-bold text-danger"><?= (int)$preview['stats']['unknown_unique_ids'] ?></div>
            <small class="text-muted"><?= (int)$preview['stats']['unknown_records'] ?> day record(s)</small>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="card p-3 h-100 border-start border-4 border-info">
            <small class="text-muted fw-semibold">DB CONFLICTS</small>
            <div class="fs-4 fw-bold text-info"><?= (int)$preview['stats']['db_conflicts'] ?></div>
            <small class="text-muted">Already in database</small>
        </div>
    </div>
    <div class="col-6 col-md-3 col-xl-2">
        <div class="card p-3 h-100 border-start border-4 border-secondary">
            <small class="text-muted fw-semibold">FORMAT ERRORS</small>
            <div class="fs-4 fw-bold text-secondary"><?= (int)$preview['stats']['validation_errors'] ?></div>
            <small class="text-muted">Invalid date/time rows</small>
        </div>
    </div>
</div>

<!-- ═══ UNKNOWN STUDENT IDs INLINE MAPPER ══════════════════════════════════ -->
<?php if (!empty($preview['unknown_students'])): ?>
<div class="card shadow-sm mb-4 border-warning">
    <div class="card-header bg-warning-subtle text-warning-emphasis py-3">
        <h6 class="fw-bold mb-0">
            <i class="bi bi-person-exclamation me-2"></i>
            Unknown Student IDs Detected (<?= count($preview['unknown_students']) ?>) &mdash; Map to Existing Students or Skip
        </h6>
    </div>
    <div class="card-body">
        <p class="small text-muted mb-3">
            These IDs from the biometric machine did not match any student's Roll Number, User ID, or saved Biometric Code. You can link them now or leave them unmapped (unmapped IDs will NOT be inserted as attendance records).
        </p>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Biometric ID in File</th>
                        <th>Name in File</th>
                        <th>Scans</th>
                        <th>Link to Existing Student</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($preview['unknown_students'] as $unk): ?>
                        <tr>
                            <td><code><?= h($unk['raw_id']) ?></code></td>
                            <td><?= h($unk['raw_name'] ?: '—') ?></td>
                            <td><span class="badge bg-secondary"><?= (int)$unk['scans'] ?></span></td>
                            <td>
                                <form method="POST" class="d-flex gap-2 align-items-center">
                                    <?= csrf_token() ?>
                                    <input type="hidden" name="action" value="link_unknown_student">
                                    <input type="hidden" name="raw_code" value="<?= h($unk['raw_id']) ?>">
                                    <select name="student_user_id" class="form-select form-select-sm" style="max-width: 320px;" required>
                                        <option value="">-- Select Registered Student --</option>
                                        <?php foreach ($preview['all_students'] as $st): ?>
                                            <option value="<?= (int)$st['id'] ?>">
                                                <?= h($st['name']) ?> (<?= h($st['roll_number'] ?: 'ID:' . $st['id']) ?> - <?= h($st['class_name'] ?? '') ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap">
                                        <i class="bi bi-link-45deg"></i> Map &amp; Refresh
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ═══ VALIDATION ERRORS TABLE ════════════════════════════════════════════ -->
<?php if (!empty($preview['validation_errors'])): ?>
<div class="card shadow-sm mb-4 border-danger">
    <div class="card-header bg-danger-subtle text-danger-emphasis py-2 d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="bi bi-bug me-2"></i>Rows Skipped Due to Invalid Date/Time or Missing ID (<?= count($preview['validation_errors']) ?>)</span>
        <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="collapse" data-bs-target="#valErrorBox">Toggle Details</button>
    </div>
    <div class="collapse show" id="valErrorBox">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Row #</th>
                        <th>Student ID</th>
                        <th>Date Cell</th>
                        <th>Time Cell</th>
                        <th>Reason</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($preview['validation_errors'], 0, 50) as $ve): ?>
                        <tr>
                            <td><?= (int)$ve['row_num'] ?></td>
                            <td><?= h($ve['student_id']) ?></td>
                            <td><?= h($ve['date']) ?></td>
                            <td><?= h($ve['time']) ?></td>
                            <td class="text-danger"><?= h($ve['message']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ═══ STEP 3: ATTENDANCE PREVIEW TABLE ═══════════════════════════════════ -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-transparent py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h5 class="fw-bold mb-0">
                <i class="bi bi-table text-primary me-2"></i>Step 3: Attendance Preview (Before Saving)
            </h5>
            <small class="text-muted">
                Mode: <strong><?= $preview['explicit_io_detected'] ? 'Explicit IN/OUT Column Used' : 'First Scan = IN, Last Scan = OUT' ?></strong>
                <?php if ($preview['date_range_start']): ?>
                    &bull; Date Range: <strong><?= h(date('d-m-Y', strtotime($preview['date_range_start']))) ?></strong>
                    <?php if ($preview['date_range_end'] !== $preview['date_range_start']): ?>
                        to <strong><?= h(date('d-m-Y', strtotime($preview['date_range_end']))) ?></strong>
                    <?php endif; ?>
                <?php endif; ?>
            </small>
        </div>
        <span class="badge bg-primary fs-6"><?= count($preview['records']) ?> Consolidated Student-Day Rows</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive" style="max-height: 480px; overflow-y: auto;">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light sticky-top">
                    <tr>
                        <th>Student ID</th>
                        <th>Student Name</th>
                        <th>Date</th>
                        <th>IN Time</th>
                        <th>OUT Time</th>
                        <th>Total Hours</th>
                        <th>Status</th>
                        <th>Scans &amp; Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($preview['records'])): ?>
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">No consolidated attendance records produced. Check column mapping above.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($preview['records'] as $rec): ?>
                            <tr class="<?= !$rec['matched'] ? 'table-danger' : ($rec['existing_record'] ? 'table-warning' : '') ?>">
                                <td>
                                    <code><?= h($rec['external_id']) ?></code>
                                    <?php if ($rec['matched'] && $rec['roll_number'] && $rec['roll_number'] !== $rec['external_id']): ?>
                                        <small class="text-muted d-block">Roll: <?= h($rec['roll_number']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="fw-semibold"><?= h($rec['student_name']) ?></span>
                                    <?php if ($rec['matched']): ?>
                                        <small class="text-muted d-block">
                                            <?= h($rec['class_name'] ?? '') ?> <?= h($rec['section_name'] ?? '') ?>
                                        </small>
                                    <?php else: ?>
                                        <span class="badge bg-danger ms-1">Unregistered</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= h(date('d-m-Y', strtotime($rec['attendance_date']))) ?></td>
                                <td><?= h(BiometricService::formatTime12($rec['in_time'])) ?></td>
                                <td><?= h(BiometricService::formatTime12($rec['out_time'])) ?></td>
                                <td><?= h(BiometricService::formatDuration($rec['total_minutes'])) ?></td>
                                <td><?= BiometricService::statusBadge($rec['status']) ?></td>
                                <td class="small">
                                    <span class="badge bg-light text-dark border"><?= (int)$rec['scan_count'] ?> scan(s)</span>
                                    <?php if ($rec['remarks']): ?>
                                        <div class="text-muted"><?= h($rec['remarks']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($rec['existing_record']): ?>
                                        <div class="text-warning-emphasis fw-semibold mt-1">
                                            <i class="bi bi-exclamation-circle"></i>
                                            Exists in DB: <?= h(BiometricService::formatTime12($rec['existing_record']['in_time'])) ?>
                                            - <?= h(BiometricService::formatTime12($rec['existing_record']['out_time'])) ?>
                                            (<?= h($rec['existing_record']['status']) ?>)
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ═══ STEP 4: CONFIRMATION & OVERWRITE SAFETY PANEL ══════════════════ -->
    <div class="card-footer bg-body-tertiary p-4">
        <form method="POST" id="confirmImportForm">
            <?= csrf_token() ?>
            <input type="hidden" name="action" value="confirm_import">

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">
                        <i class="bi bi-shield-lock text-primary me-1"></i> Duplicate / Existing Attendance Policy
                    </label>
                    <select name="conflict_mode" id="conflictModeSelect" class="form-select">
                        <option value="skip">Skip existing records (Safe: do not overwrite DB)</option>
                        <option value="merge">Merge scans (Keep earliest IN &amp; latest OUT across uploads)</option>
                        <option value="overwrite">Overwrite existing records with this file</option>
                    </select>
                    <div id="overwriteConfirmWrap" class="form-check mt-2 <?= $preview['stats']['db_conflicts'] > 0 ? '' : 'd-none' ?>">
                        <input class="form-check-input" type="checkbox" name="confirm_overwrite" value="1" id="confirmOverwriteChk">
                        <label class="form-check-label text-danger fw-semibold small" for="confirmOverwriteChk">
                            I confirm overwriting <?= (int)$preview['stats']['db_conflicts'] ?> existing attendance record(s).
                        </label>
                    </div>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-semibold">
                        <i class="bi bi-check2-square text-success me-1"></i> Import Completeness (Absent Calculation Rule)
                    </label>
                    <div class="form-check border rounded-3 p-3 bg-body">
                        <input class="form-check-input ms-0 me-2" type="checkbox" name="is_complete_export" value="1" id="isCompleteChk">
                        <label class="form-check-label fw-semibold" for="isCompleteChk">
                            Mark uploaded date(s) as Complete School Export
                        </label>
                        <div class="small text-muted mt-1">
                            Leave <strong>unchecked</strong> for partial, class-only, or mid-day uploads so missing students are NOT marked Absent.
                        </div>
                    </div>
                </div>

                <div class="col-md-8">
                    <label class="form-label fw-semibold small">Optional Import Remarks / Machine Name</label>
                    <input type="text" name="import_notes" class="form-control" placeholder="e.g., Main Gate Biometric Device - Morning & Evening Export">
                </div>

                <div class="col-md-4 d-flex align-items-end justify-content-md-end">
                    <button type="submit" class="btn btn-success btn-lg w-100 fw-bold" id="confirmImportBtn"
                        <?= ($preview['stats']['matched_records'] === 0 && empty($preview['raw_scans'])) ? 'disabled' : '' ?>>
                        <i class="bi bi-check-circle-fill me-2"></i>Confirm &amp; Save Attendance
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<!-- ═══ IMPORT HISTORY TABLE ═══════════════════════════════════════════════ -->
<div class="card shadow-sm mb-4" id="history">
    <div class="card-header bg-transparent py-3">
        <h5 class="fw-bold mb-0">
            <i class="bi bi-journal-check text-primary me-2"></i>Import History &amp; Audit Log
        </h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Batch</th>
                        <th>File Name</th>
                        <th>Upload Date</th>
                        <th>Imported By</th>
                        <th>Date Range</th>
                        <th>Results</th>
                        <th>Scope</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($importHistory)): ?>
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">No biometric attendance imports recorded yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($importHistory as $b): ?>
                            <tr class="<?= $b['status'] === 'rolled_back' ? 'opacity-50' : '' ?>">
                                <td><strong>#<?= (int)$b['id'] ?></strong></td>
                                <td>
                                    <div class="fw-semibold"><?= h($b['file_name']) ?></div>
                                    <small class="text-muted text-uppercase"><?= h($b['file_type']) ?></small>
                                    <?php if (!empty($b['notes'])): ?>
                                        <small class="text-muted d-block"><?= h($b['notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= h(date('d M Y, h:i A', strtotime($b['upload_date']))) ?></td>
                                <td>
                                    <?= h($b['staff_name']) ?>
                                    <span class="badge bg-light text-dark border"><?= h(ucfirst($b['staff_role'])) ?></span>
                                </td>
                                <td class="small">
                                    <?php if ($b['date_range_start']): ?>
                                        <?= h(date('d-m-Y', strtotime($b['date_range_start']))) ?>
                                        <?php if ($b['date_range_end'] && $b['date_range_end'] !== $b['date_range_start']): ?>
                                            &rarr; <?= h(date('d-m-Y', strtotime($b['date_range_end']))) ?>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td class="small">
                                    <span class="badge bg-success">+<?= (int)$b['inserted_records'] ?> new</span>
                                    <?php if ((int)$b['updated_records'] > 0): ?>
                                        <span class="badge bg-info text-dark"><?= (int)$b['updated_records'] ?> upd</span>
                                    <?php endif; ?>
                                    <?php if ((int)$b['skipped_duplicates'] > 0): ?>
                                        <span class="badge bg-warning text-dark"><?= (int)$b['skipped_duplicates'] ?> dup/skip</span>
                                    <?php endif; ?>
                                    <?php if ((int)$b['unknown_students'] > 0): ?>
                                        <span class="badge bg-danger"><?= (int)$b['unknown_students'] ?> unk</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($b['status'] === 'rolled_back'): ?>
                                        <span class="badge bg-dark">Rolled Back</span>
                                    <?php elseif ((int)$b['is_complete_export'] === 1): ?>
                                        <span class="badge bg-success">Complete</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Partial</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <a href="<?= BASE_URL ?>/admin/biometric_import.php?view_batch=<?= (int)$b['id'] ?>#raw-scans" class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye"></i> Raw Scans
                                    </a>
                                    <?php if ($isAdminOrPrincipal && $b['status'] === 'confirmed'): ?>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Roll back Batch #<?= (int)$b['id'] ?> and remove attendance records created by it?');">
                                            <?= csrf_token() ?>
                                            <input type="hidden" name="action" value="rollback_batch">
                                            <input type="hidden" name="batch_id" value="<?= (int)$b['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Rollback Batch">
                                                <i class="bi bi-arrow-counterclockwise"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($inspectedBatch): ?>
<!-- ═══ PRESERVED RAW FINGERPRINT SCANS INSPECTOR ══════════════════════════ -->
<div class="card shadow-sm mb-4 border-info" id="raw-scans">
    <div class="card-header bg-info-subtle text-info-emphasis py-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0">
            <i class="bi bi-fingerprint me-2"></i>
            Preserved Raw Scans for Batch #<?= (int)$inspectedBatch['id'] ?> (<?= h($inspectedBatch['file_name']) ?>)
        </h6>
        <a href="<?= BASE_URL ?>/admin/biometric_import.php#history" class="btn btn-sm btn-outline-dark">Close</a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
            <table class="table table-sm table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Raw ID</th>
                        <th>Matched Student</th>
                        <th>Scan Date</th>
                        <th>Scan Time</th>
                        <th>Direction</th>
                        <th>Duplicate?</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($inspectedScans)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-3">No raw scans stored for this batch.</td></tr>
                    <?php else: ?>
                        <?php foreach ($inspectedScans as $rs): ?>
                            <tr>
                                <td><code><?= h($rs['raw_student_identifier']) ?></code></td>
                                <td>
                                    <?= $rs['matched_name'] ? h($rs['matched_name']) . ' <small class="text-muted">(' . h($rs['roll_number'] ?? '') . ')</small>' : '<span class="text-danger">Unmatched (' . h($rs['raw_student_name'] ?: '—') . ')</span>' ?>
                                </td>
                                <td><?= h(date('d-m-Y', strtotime($rs['scan_date']))) ?></td>
                                <td><?= h(BiometricService::formatTime12($rs['scan_time'])) ?></td>
                                <td><span class="badge bg-light text-dark border"><?= h($rs['scan_direction']) ?></span></td>
                                <td><?= (int)$rs['is_duplicate'] === 1 ? '<span class="badge bg-warning text-dark">Duplicate</span>' : '<span class="badge bg-success">Unique</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const dropZone = document.getElementById('bioDropZone');
    const fileInput = document.getElementById('bioFileInput');
    const browseBtn = document.getElementById('browseFileBtn');
    const metaBox = document.getElementById('selectedFileMeta');
    const nameEl = document.getElementById('selectedFileName');
    const sizeEl = document.getElementById('selectedFileSize');
    const dateEl = document.getElementById('selectedFileDate');
    const uploadForm = document.getElementById('bioUploadForm');
    const uploadBtn = document.getElementById('uploadSubmitBtn');

    function showSelectedFile(file) {
        if (!file) return;
        nameEl.textContent = file.name;
        const kb = (file.size / 1024).toFixed(1);
        sizeEl.textContent = kb > 1024 ? (file.size / (1024 * 1024)).toFixed(2) + ' MB' : kb + ' KB';
        dateEl.textContent = 'Selected on: ' + new Date().toLocaleString();
        metaBox.classList.remove('d-none');
    }

    if (browseBtn && fileInput) {
        browseBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            fileInput.click();
        });
    }

    if (dropZone && fileInput) {
        dropZone.addEventListener('click', () => fileInput.click());
        dropZone.addEventListener('dragover', (e) => {
            e.preventDefault();
            dropZone.classList.add('border-primary', 'bg-primary-subtle');
        });
        dropZone.addEventListener('dragleave', () => {
            dropZone.classList.remove('border-primary', 'bg-primary-subtle');
        });
        dropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            dropZone.classList.remove('border-primary', 'bg-primary-subtle');
            if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                fileInput.files = e.dataTransfer.files;
                showSelectedFile(e.dataTransfer.files[0]);
            }
        });
        fileInput.addEventListener('change', () => {
            if (fileInput.files && fileInput.files[0]) {
                showSelectedFile(fileInput.files[0]);
            }
        });
    }

    if (uploadForm && uploadBtn) {
        uploadForm.addEventListener('submit', function () {
            if (fileInput.files && fileInput.files.length > 0) {
                showLoading(uploadBtn);
            }
        });
    }

    const conflictSelect = document.getElementById('conflictModeSelect');
    const overwriteWrap = document.getElementById('overwriteConfirmWrap');
    const overwriteChk = document.getElementById('confirmOverwriteChk');
    const confirmForm = document.getElementById('confirmImportForm');
    const confirmBtn = document.getElementById('confirmImportBtn');

    if (conflictSelect && overwriteWrap) {
        const toggleOverwrite = () => {
            const isOverwrite = conflictSelect.value === 'overwrite';
            overwriteWrap.classList.toggle('d-none', !isOverwrite);
            if (overwriteChk) overwriteChk.required = isOverwrite && <?= ($preview && $preview['stats']['db_conflicts'] > 0) ? 'true' : 'false' ?>;
        };
        conflictSelect.addEventListener('change', toggleOverwrite);
        toggleOverwrite();
    }

    if (confirmForm && confirmBtn) {
        confirmForm.addEventListener('submit', function () {
            showLoading(confirmBtn);
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
