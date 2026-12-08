<?php
/**
 * teacher/grievances.php
 * View and manage grievances assigned to the logged-in teacher.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Prepared statements for all SELECT, INSERT, UPDATE queries
 *  3 – Session: $_SESSION['user_id'] identifies the reviewing teacher
 *  5 – HTTP Methods: GET for listing, filtering & viewing detail; POST for status update
 *  6 – Encryption: AES-256 decryption via decrypt_field() for sensitive complaint text
 *  7 – Validation & CSRF: verify_csrf(), csrf_token(), input validation, h() sanitization
 *  8 – Authorization: require_role(['teacher']) and ownership check (assigned_to verification)
 * 10 – Logging: log_activity() records teacher's grievance remarks and status transitions
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Access restricted to teacher role
require_role(['teacher']);

$pdo = db();
$teacherId = (int)$_SESSION['user_id'];

// ═══════════════════════════════════════════════════════════════════════════
// POST REQUEST: Handle Teacher Remark / Status Update
// VIVA CONCEPT 5 & 7 – POST method for modifying state + CSRF verification
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf(); // VIVA CONCEPT 7 – CSRF check

    $action = $_POST['action'] ?? '';

    if ($action === 'add_update') {
        $grievanceId = (int)($_POST['grievance_id'] ?? 0);
        $newStatus   = trim($_POST['status'] ?? '');
        $remarks     = trim($_POST['remarks'] ?? '');

        // Allowed statuses teacher can transition to
        $allowedStatuses = ['Under Review', 'In Progress', 'Resolved', 'Closed', 'Rejected'];

        // 1. Validation: Verify grievance belongs to this teacher
        $checkStmt = $pdo->prepare(
            "SELECT id, ticket_id, user_id, status FROM grievances 
             WHERE id = ? AND assigned_to = ?"
        );
        $checkStmt->execute([$grievanceId, $teacherId]);
        $targetGrievance = $checkStmt->fetch();

        if (!$targetGrievance) {
            flash('danger', 'Grievance not found or you are not authorized to update it.');
            redirect(BASE_URL . '/teacher/grievances.php');
        }

        if (!in_array($newStatus, $allowedStatuses, true)) {
            flash('danger', 'Please select a valid status.');
            redirect(BASE_URL . '/teacher/grievances.php?id=' . $grievanceId);
        }

        if (empty($remarks)) {
            flash('danger', 'Please provide detailed remarks or actions taken.');
            redirect(BASE_URL . '/teacher/grievances.php?id=' . $grievanceId);
        }

        try {
            // VIVA CONCEPT 2 – Database Transaction: ensure update and logs are atomic
            $pdo->beginTransaction();

            // 1. Update status and timestamp in grievances table
            $updStmt = $pdo->prepare(
                "UPDATE grievances 
                 SET status = ?, updated_at = NOW() 
                 WHERE id = ?"
            );
            $updStmt->execute([$newStatus, $grievanceId]);

            // 2. Insert record in grievance_updates timeline
            $insStmt = $pdo->prepare(
                "INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
                 VALUES (?, ?, ?, ?, NOW())"
            );
            $insStmt->execute([$grievanceId, $teacherId, $newStatus, $remarks]);

            // 3. Send notification to student
            $studentId = (int)$targetGrievance['user_id'];
            $ticketId  = $targetGrievance['ticket_id'];
            $notifTitle = "Grievance Status Update: " . $ticketId;
            $notifMsg   = "Teacher marked grievance as '{$newStatus}': {$remarks}";
            $notifLink  = BASE_URL . '/student/my_grievances.php?id=' . $grievanceId;

            send_notification($studentId, $notifTitle, $notifMsg, $notifLink);

            // 4. Send notification to parent(s) if linked
            $parentStmt = $pdo->prepare(
                "SELECT parent_id FROM parent_student WHERE student_id = ?"
            );
            $parentStmt->execute([$studentId]);
            $parents = $parentStmt->fetchAll();

            foreach ($parents as $p) {
                $parentId = (int)$p['parent_id'];
                $parentLink = BASE_URL . '/parent/child_detail.php?student_id=' . $studentId;
                send_notification(
                    $parentId, 
                    "Child Grievance Update: {$ticketId}", 
                    "Teacher updated {$ticketId} to '{$newStatus}': {$remarks}", 
                    $parentLink
                );
            }

            // 5. VIVA CONCEPT 10 – Log activity
            log_activity(
                'GRIEVANCE_UPDATE', 
                "Updated {$ticketId} status to '{$newStatus}'. Remarks: {$remarks}", 
                $teacherId
            );

            $pdo->commit();
            flash('success', "Grievance {$ticketId} updated successfully to '{$newStatus}'. Notifications sent to student and parent.");
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log('Grievance update failed: ' . $e->getMessage());
            flash('danger', 'Database error updating grievance. Please try again.');
        }

        redirect(BASE_URL . '/teacher/grievances.php?id=' . $grievanceId);
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// GET REQUEST: Check if viewing Single Grievance Detail or Listing
// ═══════════════════════════════════════════════════════════════════════════
$viewId = isset($_GET['id']) ? (int)$_GET['id'] : null;

if ($viewId) {
    // ── DETAIL VIEW ────────────────────────────────────────────────────────
    // Fetch grievance details with student, submitter, class, and section
    $stmt = $pdo->prepare(
        "SELECT g.*, cat.name AS category_name,
                st.name AS student_name, st.roll_number, st.mobile AS student_mobile,
                c.name AS class_name, sec.name AS section_name,
                sub.name AS submitter_name, sub.role AS submitter_role
         FROM grievances g
         JOIN users st ON st.id = g.user_id
         LEFT JOIN categories cat ON cat.id = g.category_id
         LEFT JOIN classes c ON c.id = st.class_id
         LEFT JOIN sections sec ON sec.id = st.section_id
         LEFT JOIN users sub ON sub.id = g.submitted_by
         WHERE g.id = ? AND g.assigned_to = ?"
    );
    $stmt->execute([$viewId, $teacherId]);
    $grievance = $stmt->fetch();

    if (!$grievance) {
        flash('danger', 'Grievance not found or not assigned to you.');
        redirect(BASE_URL . '/teacher/grievances.php');
    }

    // VIVA CONCEPT 6 – Decrypt description (AES-256-CBC)
    $decryptedDescription = decrypt_field($grievance['description'] ?? '');

    // Fetch timeline of grievance_updates
    $timelineStmt = $pdo->prepare(
        "SELECT gu.*, u.name AS updater_name, u.role AS updater_role
         FROM grievance_updates gu
         LEFT JOIN users u ON u.id = gu.updated_by
         WHERE gu.grievance_id = ?
         ORDER BY gu.created_at ASC"
    );
    $timelineStmt->execute([$viewId]);
    $timeline = $timelineStmt->fetchAll();

    $attachmentStmt = $pdo->prepare(
        "SELECT * FROM attachments WHERE grievance_id = ? ORDER BY created_at ASC"
    );
    $attachmentStmt->execute([$viewId]);
    $grievanceAttachments = $attachmentStmt->fetchAll();

    // Fetch parent details linked to this student for teacher's reference
    $pStmt = $pdo->prepare(
        "SELECT u.name, u.mobile, u.email 
         FROM parent_student ps
         JOIN users u ON u.id = ps.parent_id
         WHERE ps.student_id = ?"
    );
    $pStmt->execute([$grievance['user_id']]);
    $linkedParents = $pStmt->fetchAll();

    $pageTitle = 'Grievance ' . $grievance['ticket_id'];
    include __DIR__ . '/../includes/header.php';
    ?>

    <div class="mb-3">
        <a href="<?= BASE_URL ?>/teacher/grievances.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to Assigned Grievances
        </a>
    </div>

    <div class="row g-4">
        <!-- Main Grievance Details -->
        <div class="col-lg-8">
            <div class="card mb-4 shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <div>
                        <span class="badge bg-dark font-monospace fs-6"><?= h($grievance['ticket_id']) ?></span>
                        <?= priority_badge($grievance['priority']) ?>
                        <?= status_badge($grievance['status']) ?>
                        <?php if (!empty($grievance['escalated'])): ?>
                            <span class="badge bg-danger"><i class="bi bi-arrow-up-circle me-1"></i>Escalated</span>
                        <?php endif; ?>
                    </div>
                    <small class="text-muted">
                        Filed: <?= h(date('d M Y, h:i A', strtotime($grievance['created_at']))) ?>
                    </small>
                </div>
                <div class="card-body">
                    <h3 class="fw-bold mb-3"><?= h($grievance['title']) ?></h3>

                    <div class="row mb-3 g-2 text-muted small border-bottom pb-3">
                        <div class="col-sm-4">
                            <strong>Category:</strong> <span class="text-body"><?= h($grievance['category_name'] ?? 'General') ?></span>
                        </div>
                        <div class="col-sm-4">
                            <strong>Incident Date:</strong> 
                            <span class="text-body">
                                <?= !empty($grievance['incident_date']) ? h(date('d M Y', strtotime($grievance['incident_date']))) : 'Not specified' ?>
                            </span>
                        </div>
                        <div class="col-sm-4">
                            <strong>Submitted By:</strong> 
                            <span class="text-body">
                                <?= h($grievance['submitter_name'] ?? 'Self') ?> 
                                <span class="badge bg-light text-dark border"><?= h(ucfirst($grievance['submitter_role'] ?? 'student')) ?></span>
                            </span>
                        </div>
                    </div>

                    <!-- VIVA CONCEPT 6 – Encryption Display -->
                    <h6 class="fw-bold text-secondary mb-2">
                        <i class="bi bi-shield-lock me-1"></i>Complaint Description (Encrypted via AES-256 in DB)
                    </h6>
                    <div class="p-3 bg-light rounded-3 mb-4 border">
                        <p class="mb-0" style="white-space: pre-wrap;"><?= h($decryptedDescription) ?></p>
                    </div>

                    <!-- Attachment if present (VIVA CONCEPT 9) -->
                    <?php if (!empty($grievanceAttachments)): ?>
                        <div class="p-3 border rounded mb-4 bg-light">
                            <h6 class="fw-bold mb-2"><i class="bi bi-paperclip me-1"></i>Submitted Attachment:</h6>
                            <?php foreach ($grievanceAttachments as $attachment): ?>
                                <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($attachment['filename_stored']) ?>&amp;type=attachment"
                                   class="btn btn-outline-primary btn-sm me-2">
                                    <i class="bi bi-file-earmark-arrow-down me-1"></i><?= h($attachment['filename_original']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- ── TIMELINE OF UPDATES ── -->
                    <h5 class="fw-bold mb-3 mt-4 text-primary">
                        <i class="bi bi-clock-history me-1"></i>Resolution Timeline &amp; Remarks
                    </h5>
                    <?php if (empty($timeline)): ?>
                        <div class="alert alert-info small">No updates recorded yet. Add your initial review below.</div>
                    <?php else: ?>
                        <div class="timeline ps-4 mb-4">
                            <?php foreach ($timeline as $t): ?>
                                <div class="timeline-item mb-3">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <div>
                                            <strong><?= h($t['updater_name'] ?? 'System') ?></strong>
                                            <span class="badge bg-secondary ms-1"><?= h(ucfirst($t['updater_role'] ?? 'admin')) ?></span>
                                            <?= status_badge($t['status']) ?>
                                        </div>
                                        <small class="text-muted"><?= h(date('d M Y, h:i A', strtotime($t['created_at']))) ?></small>
                                    </div>
                                    <div class="card p-2 bg-light border-0">
                                        <small class="text-dark" style="white-space: pre-wrap;"><?= h($t['remarks']) ?></small>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ═══ ACTION FORM: UPDATE STATUS & ADD REMARKS ═════════════════ -->
            <div class="card shadow-sm border-primary">
                <div class="card-header bg-primary text-white py-3">
                    <h5 class="card-title mb-0 fw-bold">
                        <i class="bi bi-reply-fill me-2"></i>Update Status &amp; Add Teacher Remark
                    </h5>
                </div>
                <div class="card-body">
                    <!-- VIVA CONCEPT 5 & 7: POST form with CSRF Token -->
                    <form method="POST" action="<?= BASE_URL ?>/teacher/grievances.php">
                        <?= csrf_token() ?>
                        <input type="hidden" name="action" value="add_update">
                        <input type="hidden" name="grievance_id" value="<?= (int)$grievance['id'] ?>">

                        <div class="mb-3">
                            <label for="status" class="form-label fw-bold">New Status <span class="text-danger">*</span></label>
                            <select name="status" id="status" class="form-select form-select-lg" required>
                                <option value="Under Review" <?= $grievance['status'] === 'Under Review' ? 'selected' : '' ?>>
                                    Under Review (Investigating the issue)
                                </option>
                                <option value="In Progress" <?= $grievance['status'] === 'In Progress' ? 'selected' : '' ?>>
                                    In Progress (Action initiated / Meeting with student)
                                </option>
                                <option value="Resolved" <?= $grievance['status'] === 'Resolved' ? 'selected' : '' ?>>
                                    Resolved (Action completed satisfactorily)
                                </option>
                                <option value="Closed" <?= $grievance['status'] === 'Closed' ? 'selected' : '' ?>>
                                    Closed (Finished and documented)
                                </option>
                                <option value="Rejected" <?= $grievance['status'] === 'Rejected' ? 'selected' : '' ?>>
                                    Rejected (Invalid or out of scope)
                                </option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="remarks" class="form-label fw-bold">
                                Detailed Remarks / Action Taken <span class="text-danger">*</span>
                            </label>
                            <textarea name="remarks" id="remarks" rows="4" class="form-control" 
                                      placeholder="Explain the steps taken to investigate or resolve this complaint. This will be visible to the student and parent." required></textarea>
                            <div class="form-text">
                                Both the student and linked parents will receive a real-time notification with these remarks.
                            </div>
                        </div>

                        <div class="d-flex justify-content-end gap-2">
                            <a href="<?= BASE_URL ?>/teacher/grievances.php" class="btn btn-outline-secondary">Cancel</a>
                            <button type="submit" class="btn btn-primary btn-lg fw-bold px-4">
                                <i class="bi bi-send-check me-1"></i>Submit Update &amp; Notify
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Student & Parent Information Sidebar -->
        <div class="col-lg-4">
            <!-- Student Card -->
            <div class="card mb-4 shadow-sm border-0">
                <div class="card-header bg-light fw-bold">
                    <i class="bi bi-person-badge me-2"></i>Student Information
                </div>
                <div class="card-body">
                    <h5 class="fw-bold mb-1 text-primary"><?= h($grievance['student_name']) ?></h5>
                    <p class="text-muted small mb-3">Roll No: <strong><?= h($grievance['roll_number'] ?? 'N/A') ?></strong></p>
                    
                    <ul class="list-unstyled small mb-0">
                        <li class="mb-2">
                            <strong>Class &amp; Section:</strong><br>
                            <?= h($grievance['class_name'] ?? 'N/A') ?> - Section <?= h($grievance['section_name'] ?? '-') ?>
                        </li>
                        <li class="mb-2">
                            <strong>Contact:</strong><br>
                            <?= h($grievance['student_mobile'] ?? 'Not provided') ?>
                        </li>
                    </ul>
                </div>
            </div>

            <!-- Linked Parents Card -->
            <div class="card shadow-sm border-0">
                <div class="card-header bg-light fw-bold">
                    <i class="bi bi-people-fill me-2"></i>Linked Parents / Guardians
                </div>
                <div class="card-body">
                    <?php if (empty($linkedParents)): ?>
                        <p class="text-muted small mb-0">No parent account is linked to this student yet.</p>
                    <?php else: ?>
                        <?php foreach ($linkedParents as $parent): ?>
                            <div class="border-bottom pb-2 mb-2">
                                <strong class="d-block"><?= h($parent['name']) ?></strong>
                                <small class="text-muted"><i class="bi bi-telephone me-1"></i><?= h($parent['mobile'] ?? 'N/A') ?></small><br>
                                <small class="text-muted"><i class="bi bi-envelope me-1"></i><?= h($parent['email'] ?? 'N/A') ?></small>
                            </div>
                        <?php endforeach; ?>
                        <small class="text-info d-block mt-2">
                            <i class="bi bi-info-circle me-1"></i>Parents automatically receive updates when you submit remarks.
                        </small>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════
// GRIEVANCES LIST VIEW (With Filter by Status - VIVA CONCEPT 5: GET Params)
// ═══════════════════════════════════════════════════════════════════════════
$statusFilter = trim($_GET['status'] ?? '');
$search       = trim($_GET['search'] ?? '');
$priorityFilter = trim($_GET['priority'] ?? '');

// Build dynamic WHERE clause using PDO parameters
$sql = "SELECT g.id, g.ticket_id, g.title, cat.name AS category_name,
               g.priority, g.status, g.escalated, g.created_at,
               u.name AS student_name, u.roll_number, c.name AS class_name, s.name AS section_name
        FROM grievances g
        JOIN users u ON u.id = g.user_id
        LEFT JOIN categories cat ON cat.id = g.category_id
        LEFT JOIN classes c ON c.id = u.class_id
        LEFT JOIN sections s ON s.id = u.section_id
        WHERE g.assigned_to = ?";

$params = [$teacherId];

// Status Filter
if (!empty($statusFilter)) {
    if ($statusFilter === 'Pending') {
        $sql .= " AND g.status IN ('Submitted', 'Under Review', 'In Progress')";
    } else {
        $sql .= " AND g.status = ?";
        $params[] = $statusFilter;
    }
}

// Priority Filter
if (!empty($priorityFilter)) {
    $sql .= " AND g.priority = ?";
    $params[] = $priorityFilter;
}

// Search Filter (Search by ticket ID, student name, or title)
if (!empty($search)) {
    $sql .= " AND (g.ticket_id LIKE ? OR g.title LIKE ? OR u.name LIKE ? OR u.roll_number LIKE ?)";
    $term = '%' . $search . '%';
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$sql .= " ORDER BY CASE g.priority 
            WHEN 'Critical' THEN 1 
            WHEN 'High' THEN 2 
            WHEN 'Medium' THEN 3 
            ELSE 4 
          END, g.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$grievances = $stmt->fetchAll();

$pageTitle = 'Assigned Grievances';
include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h2 class="fw-bold mb-1">
            <i class="bi bi-inbox text-primary me-2"></i>Assigned Grievances
        </h2>
        <p class="text-muted mb-0">Complaints assigned to you by administration for investigation and resolution.</p>
    </div>
    <a href="<?= BASE_URL ?>/teacher/enter_complaint.php" class="btn btn-warning fw-bold">
        <i class="bi bi-pencil-square me-1"></i>Enter Student Complaint (Paper)
    </a>
</div>

<!-- ═══ FILTER & SEARCH BAR (VIVA CONCEPT 5 – GET Form) ═════════════════════ -->
<div class="card mb-4 shadow-sm border-0">
    <div class="card-body p-3">
        <form method="GET" action="<?= BASE_URL ?>/teacher/grievances.php" class="row g-2 align-items-center">
            <div class="col-md-4">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" name="search" class="form-control" 
                           placeholder="Search Ticket, Student, Title..." 
                           value="<?= h($search) ?>">
                </div>
            </div>
            <div class="col-md-3">
                <select name="status" class="form-select" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <option value="Pending" <?= $statusFilter === 'Pending' ? 'selected' : '' ?>>All Pending (Needs Action)</option>
                    <option value="Submitted" <?= $statusFilter === 'Submitted' ? 'selected' : '' ?>>Submitted</option>
                    <option value="Under Review" <?= $statusFilter === 'Under Review' ? 'selected' : '' ?>>Under Review</option>
                    <option value="In Progress" <?= $statusFilter === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                    <option value="Resolved" <?= $statusFilter === 'Resolved' ? 'selected' : '' ?>>Resolved</option>
                    <option value="Closed" <?= $statusFilter === 'Closed' ? 'selected' : '' ?>>Closed</option>
                    <option value="Rejected" <?= $statusFilter === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>
            <div class="col-md-3">
                <select name="priority" class="form-select" onchange="this.form.submit()">
                    <option value="">All Priorities</option>
                    <option value="Critical" <?= $priorityFilter === 'Critical' ? 'selected' : '' ?>>Critical</option>
                    <option value="High" <?= $priorityFilter === 'High' ? 'selected' : '' ?>>High</option>
                    <option value="Medium" <?= $priorityFilter === 'Medium' ? 'selected' : '' ?>>Medium</option>
                    <option value="Low" <?= $priorityFilter === 'Low' ? 'selected' : '' ?>>Low</option>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100">Filter</button>
                <?php if ($statusFilter || $search || $priorityFilter): ?>
                    <a href="<?= BASE_URL ?>/teacher/grievances.php" class="btn btn-outline-secondary" title="Reset">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- ═══ GRIEVANCES LIST TABLE ═══════════════════════════════════════════════ -->
<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <?php if (empty($grievances)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-inbox text-secondary" style="font-size:3.5rem;"></i>
                <h5 class="mt-3">No grievances found matching your criteria</h5>
                <p class="text-muted">Change your filter or search terms above.</p>
                <a href="<?= BASE_URL ?>/teacher/grievances.php" class="btn btn-outline-primary btn-sm">Clear Filters</a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Ticket ID</th>
                            <th>Student</th>
                            <th>Title &amp; Category</th>
                            <th>Priority</th>
                            <th>Status</th>
                            <th>Date Filed</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($grievances as $g): ?>
                            <tr>
                                <td>
                                    <span class="badge bg-dark font-monospace"><?= h($g['ticket_id']) ?></span>
                                    <?php if (!empty($g['escalated'])): ?>
                                        <div class="mt-1"><span class="badge bg-danger small">Escalated</span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong class="d-block"><?= h($g['student_name']) ?></strong>
                                    <small class="text-muted">
                                        Roll: <?= h($g['roll_number'] ?? 'N/A') ?> 
                                        (<?= h($g['class_name'] ?? '') ?>-<?= h($g['section_name'] ?? '') ?>)
                                    </small>
                                </td>
                                <td>
                                    <div class="fw-semibold text-truncate" style="max-width: 250px;">
                                        <?= h($g['title']) ?>
                                    </div>
                                    <small class="text-muted"><?= h($g['category_name'] ?? 'General') ?></small>
                                </td>
                                <td>
                                    <?= priority_badge($g['priority']) ?>
                                </td>
                                <td>
                                    <?= status_badge($g['status']) ?>
                                </td>
                                <td>
                                    <small class="text-muted"><?= h(date('d M Y', strtotime($g['created_at']))) ?></small>
                                    <div class="small text-secondary"><?= h(time_ago($g['created_at'])) ?></div>
                                </td>
                                <td class="text-end">
                                    <a href="<?= BASE_URL ?>/teacher/grievances.php?id=<?= (int)$g['id'] ?>" 
                                       class="btn btn-sm btn-primary">
                                        <i class="bi bi-eye-fill me-1"></i>View &amp; Update
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
