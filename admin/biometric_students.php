<?php
/**
 * admin/biometric_students.php
 * Manage Student Biometric Machine ID Mappings, Date Completeness Flags, and Attendance Cutoffs.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/BiometricService.php';

require_role(['admin', 'principal', 'teacher']);

$pdo = db();
BiometricService::ensureTables($pdo);

$isAdminOrPrincipal = in_array($_SESSION['role'], ['admin', 'principal'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_student_code') {
        $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
        $bioCode = trim($_POST['biometric_code'] ?? '');

        if (!$userId) {
            flash('danger', 'Invalid student selected.');
        } elseif ($bioCode === '') {
            $pdo->prepare("DELETE FROM biometric_student_map WHERE user_id = ?")->execute([$userId]);
            log_activity('BIOMETRIC_ID_CLEAR', "Cleared biometric code for student user ID {$userId}");
            flash('info', 'Biometric machine ID cleared for student.');
        } else {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO biometric_student_map (user_id, biometric_code)
                    VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE biometric_code = VALUES(biometric_code)
                ");
                $stmt->execute([$userId, $bioCode]);
                log_activity('BIOMETRIC_ID_MAP', "Assigned biometric code '{$bioCode}' to student user ID {$userId}");
                flash('success', "Saved Biometric ID '{$bioCode}' successfully.");
            } catch (PDOException $e) {
                flash('danger', "Biometric ID '{$bioCode}' is already assigned to another student.");
            }
        }
        redirect(BASE_URL . '/admin/biometric_students.php');
    }

    if ($action === 'save_settings') {
        if (!$isAdminOrPrincipal) {
            flash('danger', 'Only Admin or Principal can update school attendance settings.');
            redirect(BASE_URL . '/admin/biometric_students.php');
        }
        $startTime  = trim($_POST['school_start_time'] ?? '09:00');
        $lateCutoff = trim($_POST['late_cutoff_time'] ?? '09:15');
        $halfDayMin = max(0, (int)($_POST['half_day_minutes'] ?? 240));

        if (preg_match('/^\d{2}:\d{2}$/', $startTime))  $startTime  .= ':00';
        if (preg_match('/^\d{2}:\d{2}$/', $lateCutoff)) $lateCutoff .= ':00';

        $stmtSet = $pdo->prepare("
            INSERT INTO biometric_settings (setting_key, setting_value)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmtSet->execute(['school_start_time', $startTime]);
        $stmtSet->execute(['late_cutoff_time', $lateCutoff]);
        $stmtSet->execute(['half_day_minutes', (string)$halfDayMin]);

        log_activity('BIOMETRIC_SETTINGS', "Updated timings: start={$startTime}, late_cutoff={$lateCutoff}, half_day_min={$halfDayMin}");
        flash('success', 'Biometric attendance settings updated.');
        redirect(BASE_URL . '/admin/biometric_students.php');
    }

    if ($action === 'toggle_coverage') {
        if (!$isAdminOrPrincipal) {
            flash('danger', 'Only Admin or Principal can change date completeness.');
            redirect(BASE_URL . '/admin/biometric_students.php');
        }
        $covDate = trim($_POST['coverage_date'] ?? '');
        $newVal  = (int)($_POST['is_complete'] ?? 0) === 1 ? 1 : 0;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $covDate)) {
            $pdo->prepare("UPDATE biometric_date_coverage SET is_complete = ?, updated_by = ? WHERE attendance_date = ?")
                ->execute([$newVal, (int)$_SESSION['user_id'], $covDate]);
            log_activity('BIOMETRIC_COVERAGE', "Marked {$covDate} completeness as " . ($newVal ? 'Complete' : 'Partial'));
            flash('success', "Date {$covDate} updated.");
        }
        redirect(BASE_URL . '/admin/biometric_students.php');
    }
}

$settings = BiometricService::getSettings($pdo);
$students = $pdo->query("
    SELECT u.id, u.name, u.roll_number, c.name AS class_name, s.name AS section_name, m.biometric_code
    FROM users u
    LEFT JOIN classes c ON c.id = u.class_id
    LEFT JOIN sections s ON s.id = u.section_id
    LEFT JOIN biometric_student_map m ON m.user_id = u.id
    WHERE u.role = 'student' AND u.is_active = 1
    ORDER BY c.id ASC, s.id ASC, u.name ASC
")->fetchAll();

$coverageDates = $pdo->query("
    SELECT dc.*, u.name AS updated_by_name,
           (SELECT COUNT(*) FROM biometric_attendance_records r WHERE r.attendance_date = dc.attendance_date) AS record_count
    FROM biometric_date_coverage dc
    LEFT JOIN users u ON u.id = dc.updated_by
    ORDER BY dc.attendance_date DESC
    LIMIT 20
")->fetchAll();

$pageTitle = 'Biometric ID Mapping & Settings';
$bioActive = 'students';
require_once __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/biometric_nav.php';
?>

<div class="row g-4">
    <!-- Left Column: Student Biometric Code Mapping -->
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-transparent py-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-person-vcard text-primary me-2"></i>Student Biometric Machine IDs
                </h5>
                <small class="text-muted">
                    Imports automatically match by <strong>Biometric ID</strong>, <strong>Roll Number</strong>, or <strong>User ID</strong>. Assign a numeric machine ID (e.g., <code>101</code>) below if your biometric device does not use Roll Numbers.
                </small>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>User ID</th>
                                <th>Student</th>
                                <th>Roll Number</th>
                                <th>Biometric Machine ID</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($students)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">No active students found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($students as $st): ?>
                                    <tr>
                                        <td><span class="badge bg-light text-dark border">#<?= (int)$st['id'] ?></span></td>
                                        <td>
                                            <div class="fw-semibold"><?= h($st['name']) ?></div>
                                            <small class="text-muted"><?= h($st['class_name'] ?? '—') ?> <?= h($st['section_name'] ?? '') ?></small>
                                        </td>
                                        <td><code><?= h($st['roll_number'] ?: '—') ?></code></td>
                                        <td>
                                            <form method="POST" class="d-flex gap-2">
                                                <?= csrf_token() ?>
                                                <input type="hidden" name="action" value="save_student_code">
                                                <input type="hidden" name="user_id" value="<?= (int)$st['id'] ?>">
                                                <input type="text" name="biometric_code" class="form-control form-control-sm"
                                                       style="max-width: 140px;"
                                                       value="<?= h($st['biometric_code'] ?? '') ?>"
                                                       placeholder="e.g. 101">
                                                <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Right Column: Attendance Rules & Date Completeness -->
    <div class="col-lg-5">
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-transparent py-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-gear text-primary me-2"></i>Attendance Timing Rules
                </h5>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrf_token() ?>
                    <input type="hidden" name="action" value="save_settings">

                    <div class="mb-3">
                        <label class="form-label fw-semibold">School Start Time</label>
                        <input type="time" name="school_start_time" class="form-control"
                               value="<?= h(substr($settings['school_start_time'], 0, 5)) ?>"
                               <?= !$isAdminOrPrincipal ? 'disabled' : '' ?>>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Late Arrival Cutoff Time</label>
                        <input type="time" name="late_cutoff_time" class="form-control"
                               value="<?= h(substr($settings['late_cutoff_time'], 0, 5)) ?>"
                               <?= !$isAdminOrPrincipal ? 'disabled' : '' ?>>
                        <div class="form-text">Scans strictly after this time are flagged as Late Arrivals.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Half-Day Minimum Minutes (0 to disable)</label>
                        <input type="number" name="half_day_minutes" class="form-control" min="0" max="720"
                               value="<?= (int)$settings['half_day_minutes'] ?>"
                               <?= !$isAdminOrPrincipal ? 'disabled' : '' ?>>
                    </div>

                    <?php if ($isAdminOrPrincipal): ?>
                        <button type="submit" class="btn btn-primary w-100">
                            <i class="bi bi-save me-1"></i> Save Attendance Rules
                        </button>
                    <?php else: ?>
                        <div class="alert alert-secondary small mb-0">Only Admin or Principal can edit timing settings.</div>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-header bg-transparent py-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-calendar-check text-success me-2"></i>Uploaded Date Completeness
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th>Records</th>
                                <th>Scope</th>
                                <?php if ($isAdminOrPrincipal): ?><th class="text-end">Toggle</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($coverageDates)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-3">No dates uploaded yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($coverageDates as $cd): ?>
                                    <tr>
                                        <td><?= h(date('d-m-Y', strtotime($cd['attendance_date']))) ?></td>
                                        <td><span class="badge bg-light text-dark border"><?= (int)$cd['record_count'] ?></span></td>
                                        <td>
                                            <?= (int)$cd['is_complete'] === 1
                                                ? '<span class="badge bg-success">Complete</span>'
                                                : '<span class="badge bg-warning text-dark">Partial</span>' ?>
                                        </td>
                                        <?php if ($isAdminOrPrincipal): ?>
                                            <td class="text-end">
                                                <form method="POST" class="d-inline">
                                                    <?= csrf_token() ?>
                                                    <input type="hidden" name="action" value="toggle_coverage">
                                                    <input type="hidden" name="coverage_date" value="<?= h($cd['attendance_date']) ?>">
                                                    <input type="hidden" name="is_complete" value="<?= (int)$cd['is_complete'] === 1 ? 0 : 1 ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2">
                                                        <?= (int)$cd['is_complete'] === 1 ? 'Mark Partial' : 'Mark Complete' ?>
                                                    </button>
                                                </form>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
