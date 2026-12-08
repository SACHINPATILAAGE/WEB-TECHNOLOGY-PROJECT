<?php
/**
 * track.php - Grievance Details, Tracking Timeline & Feedback Portal
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 - PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 - Database / PDO: Multi-table joins and prepared statements
 *  3 - Session Management: Student identity verification from session
 *  5 - HTTP GET vs POST: GET displays complaint & timeline; POST handles feedback and reopening
 *  6 - Decryption: decrypt_field() decrypts AES-256-CBC ciphertexts for authorized student
 *  7 - Validation & CSRF: Input validation, rating bounds (1-5), and CSRF token protection
 *  8 - Role Authorization: require_role(['student']) + ownership verification
 *  9 - Secure File Download: Serves attachment links through download.php
 *  10 - Activity Logging: log_activity() for reopen requests and feedback submissions
 */

// ── Application and Authentication Bootstrap ──────────────────────────────────
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['student']);

$studentId = (int) $_SESSION['user_id'];
$pdo = db();

// ── VIVA CONCEPT 5: Read and Validate GET Parameter ──────────────────────────
$grievanceId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$grievanceId) {
    flash('danger', 'Invalid or missing grievance ID.');
    redirect(BASE_URL . '/student/my_grievances.php');
}

// ── Fetch Grievance Details with PDO Prepared Statement (VIVA CONCEPT 2) ──────
$stmt = $pdo->prepare(
    "SELECT g.*, 
            c.name AS category_name, 
            c.description AS category_description,
            u.name AS student_name,
            u.roll_number,
            cls.name AS class_name,
            sec.name AS section_name,
            assignee.name AS assignee_name,
            assignee.role AS assignee_role
     FROM grievances g
     JOIN categories c ON c.id = g.category_id
     JOIN users u ON u.id = g.user_id
     LEFT JOIN classes cls ON cls.id = g.class_id
     LEFT JOIN sections sec ON sec.id = g.section_id
     LEFT JOIN users assignee ON assignee.id = g.assigned_to
     WHERE g.id = ? AND g.user_id = ?
     LIMIT 1"
);
$stmt->execute([$grievanceId, $studentId]);
$grievance = $stmt->fetch();

// Ownership Verification
if (!$grievance) {
    flash('danger', 'Grievance not found or you do not have permission to access it.');
    redirect(BASE_URL . '/student/my_grievances.php');
}

// ══════════════════════════════════════════════════════════════════════════════
// VIVA CONCEPT 5: POST Request Handling (Feedback & Reopen actions)
// ══════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // VIVA CONCEPT 7: Verify CSRF token
    verify_csrf();

    $action = trim($_POST['action'] ?? '');

    // Action 1: Reopen Rejected Grievance
    if ($action === 'reopen') {
        if ($grievance['status'] === 'Rejected') {
            $reopenReason = trim($_POST['reopen_reason'] ?? 'Reopened by student for reconsideration.');
            if (empty($reopenReason)) {
                $reopenReason = 'Student requested reopening of the rejected grievance.';
            }

            try {
                $pdo->beginTransaction();

                // Update grievance status back to 'Submitted'
                $reopenStmt = $pdo->prepare(
                    "UPDATE grievances 
                     SET status = 'Submitted', updated_at = NOW() 
                     WHERE id = ? AND user_id = ?"
                );
                $reopenStmt->execute([$grievanceId, $studentId]);

                // Append status change to grievance_updates timeline
                $historyStmt = $pdo->prepare(
                    "INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
                     VALUES (?, ?, 'Submitted', ?, NOW())"
                );
                $historyStmt->execute([
                    $grievanceId, 
                    $studentId, 
                    'Reopened by student: ' . $reopenReason
                ]);

                // Notify Assigned Staff or Principal
                if (!empty($grievance['assigned_to'])) {
                    send_notification(
                        (int) $grievance['assigned_to'],
                        'Grievance Reopened: ' . $grievance['ticket_id'],
                        'The student has reopened the rejected grievance for reconsideration.',
                        BASE_URL . '/student/track.php?id=' . $grievanceId
                    );
                }

                // VIVA CONCEPT 10: Activity Logging
                log_activity('REOPEN_GRIEVANCE', 'Student reopened rejected ticket ' . $grievance['ticket_id'], $studentId);

                $pdo->commit();
                flash('success', 'Grievance ' . $grievance['ticket_id'] . ' has been reopened and sent for review.');
            } catch (Exception $e) {
                $pdo->rollBack();
                error_log('Reopen grievance error: ' . $e->getMessage());
                flash('danger', 'Unable to reopen grievance. Please try again.');
            }
        } else {
            flash('warning', 'Only rejected grievances can be reopened.');
        }
        redirect(BASE_URL . '/student/track.php?id=' . $grievanceId);
    }

    // Action 2: Submit Resolution Feedback (Rating 1-5 & Comments)
    if ($action === 'submit_feedback') {
        if (in_array($grievance['status'], ['Resolved', 'Closed'], true)) {
            $rating   = filter_input(INPUT_POST, 'rating', FILTER_VALIDATE_INT);
            $comments = trim($_POST['comments'] ?? '');

            if ($rating < 1 || $rating > 5) {
                flash('danger', 'Please provide a valid rating between 1 and 5 stars.');
            } else {
                // Check if feedback already exists
                $chkFeedback = $pdo->prepare("SELECT id FROM feedback WHERE grievance_id = ?");
                $chkFeedback->execute([$grievanceId]);
                $existingFeedbackId = $chkFeedback->fetchColumn();

                if ($existingFeedbackId) {
                    flash('warning', 'Feedback has already been submitted for this grievance.');
                } else {
                    $insertFeedback = $pdo->prepare(
                        "INSERT INTO feedback (grievance_id, user_id, rating, comments, created_at)
                         VALUES (?, ?, ?, ?, NOW())"
                    );
                    $insertFeedback->execute([$grievanceId, $studentId, $rating, $comments]);

                    // Add a note to grievance updates
                    $logUpdate = $pdo->prepare(
                        "INSERT INTO grievance_updates (grievance_id, updated_by, status, remarks, created_at)
                         VALUES (?, ?, ?, ?, NOW())"
                    );
                    $logUpdate->execute([
                        $grievanceId,
                        $studentId,
                        $grievance['status'],
                        'Student submitted resolution feedback (' . $rating . '/5 stars).'
                    ]);

                    // VIVA CONCEPT 10: Audit Log
                    log_activity('SUBMIT_FEEDBACK', 'Rated ' . $rating . '/5 stars for ' . $grievance['ticket_id'], $studentId);

                    flash('success', 'Thank you! Your feedback has been recorded.');
                }
            }
        } else {
            flash('warning', 'Feedback can only be submitted once the grievance is Resolved or Closed.');
        }
        redirect(BASE_URL . '/student/track.php?id=' . $grievanceId);
    }
}

// ── VIVA CONCEPT 6: Decryption Logic ──────────────────────────────────────────
// If the grievance description was encrypted with AES-256-CBC, decrypt it for display
$displayDescription = $grievance['description'];
if ((int) $grievance['description_encrypted'] === 1) {
    $displayDescription = decrypt_field($grievance['description']);
}

// ── Fetch Grievance Updates Timeline (Ordered newest first) ───────────────────
$updatesStmt = $pdo->prepare(
    "SELECT gu.*, u.name AS updater_name, u.role AS updater_role
     FROM grievance_updates gu
     LEFT JOIN users u ON u.id = gu.updated_by
     WHERE gu.grievance_id = ?
     ORDER BY gu.created_at DESC"
);
$updatesStmt->execute([$grievanceId]);
$updatesTimeline = $updatesStmt->fetchAll();

// ── Fetch Attachments linked to this grievance ────────────────────────────────
$attachStmt = $pdo->prepare(
    "SELECT * FROM attachments 
     WHERE grievance_id = ? 
     ORDER BY id ASC"
);
$attachStmt->execute([$grievanceId]);
$attachments = $attachStmt->fetchAll();

// ── Fetch Existing Feedback if submitted ──────────────────────────────────────
$feedbackStmt = $pdo->prepare("SELECT * FROM feedback WHERE grievance_id = ? LIMIT 1");
$feedbackStmt->execute([$grievanceId]);
$existingFeedback = $feedbackStmt->fetch();

$pageTitle = 'Track Grievance ' . $grievance['ticket_id'];
include __DIR__ . '/../includes/header.php';
?>

<!-- ═══ BREADCRUMB & HEADER ══════════════════════════════════════════════════ -->
<div class="row mb-3">
    <div class="col-12">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/student/dashboard.php">Dashboard</a></li>
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/student/my_grievances.php">My Complaints</a></li>
                <li class="breadcrumb-item active" aria-current="page"><?= h($grievance['ticket_id']) ?></li>
            </ol>
        </nav>
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <h3 class="fw-bold mb-0 text-dark font-monospace">
                        <?= h($grievance['ticket_id']) ?>
                    </h3>
                    <?= status_badge($grievance['status']) ?>
                    <?= priority_badge($grievance['priority']) ?>
                    <?php if ($grievance['escalated']): ?>
                        <span class="badge bg-danger">Escalated to Principal</span>
                    <?php endif; ?>
                    <?php if ($grievance['is_anonymous']): ?>
                        <span class="badge bg-dark-subtle text-dark border">
                            <i class="bi bi-incognito"></i> Anonymous
                        </span>
                    <?php endif; ?>
                </div>
                <h5 class="text-secondary mb-0"><?= h($grievance['title']) ?></h5>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= BASE_URL ?>/student/my_grievances.php" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to List
                </a>
                <button type="button" class="btn btn-light border" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Print Ticket
                </button>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-5">

    <!-- ═══ LEFT COLUMN: COMPLAINT DETAILS & ATTACHMENTS ═════════════════════ -->
    <div class="col-12 col-lg-7">

        <!-- Main Details Card -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="fw-bold mb-0 text-primary">
                    <i class="bi bi-file-earmark-text-fill me-2"></i> Complaint Information
                </h5>
            </div>
            <div class="card-body p-4 pt-0">

                <div class="row g-3 mb-4">
                    <div class="col-6 col-sm-4">
                        <small class="text-muted d-block">Category</small>
                        <span class="fw-bold text-dark"><?= h($grievance['category_name']) ?></span>
                    </div>
                    <div class="col-6 col-sm-4">
                        <small class="text-muted d-block">Incident Date</small>
                        <span class="fw-bold text-dark">
                            <?= !empty($grievance['incident_date']) ? date('d M Y', strtotime($grievance['incident_date'])) : 'Not provided' ?>
                        </span>
                    </div>
                    <div class="col-6 col-sm-4">
                        <small class="text-muted d-block">Assigned To</small>
                        <span class="fw-bold text-dark">
                            <?= h($grievance['assignee_name'] ?? 'Pending Assignment') ?>
                            <?php if (!empty($grievance['assignee_role'])): ?>
                                <small class="text-muted">(<?= h(ucfirst($grievance['assignee_role'])) ?>)</small>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="col-6 col-sm-4">
                        <small class="text-muted d-block">Submitted On</small>
                        <span class="fw-bold text-dark"><?= date('d M Y, h:i A', strtotime($grievance['created_at'])) ?></span>
                    </div>
                    <div class="col-6 col-sm-4">
                        <small class="text-muted d-block">Last Updated</small>
                        <span class="fw-bold text-dark"><?= date('d M Y, h:i A', strtotime($grievance['updated_at'])) ?></span>
                    </div>
                    <div class="col-6 col-sm-4">
                        <small class="text-muted d-block">Security Status</small>
                        <?php if ($grievance['description_encrypted']): ?>
                            <span class="badge bg-success-subtle text-success border">
                                <i class="bi bi-lock-fill"></i> AES-256 Encrypted
                            </span>
                        <?php else: ?>
                            <span class="badge bg-light text-muted border">Standard</span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Description Box -->
                <div class="mb-4">
                    <h6 class="fw-bold text-dark mb-2">Description / Statement:</h6>
                    <div class="p-3 bg-light rounded border text-break" style="white-space: pre-wrap; font-size: 1.05rem;">
<?= h($displayDescription) ?>
                    </div>
                </div>

                <!-- Attachments Section (VIVA CONCEPT 9) -->
                <div>
                    <h6 class="fw-bold text-dark mb-2">
                        <i class="bi bi-paperclip me-1"></i> Attached Proof / Documents
                    </h6>
                    <?php if (empty($attachments)): ?>
                        <p class="text-muted small fst-italic mb-0">No file attachment was uploaded with this complaint.</p>
                    <?php else: ?>
                        <div class="list-group">
                            <?php foreach ($attachments as $att): ?>
                                <div class="list-group-item d-flex align-items-center justify-content-between p-3 bg-light">
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="bg-primary text-white p-2 rounded">
                                            <i class="bi bi-file-earmark-arrow-down fs-4"></i>
                                        </div>
                                        <div>
                                            <div class="fw-bold text-dark text-break">
                                                <?= h($att['filename_original']) ?>
                                            </div>
                                            <small class="text-muted">
                                                Size: <?= round($att['file_size'] / 1024, 1) ?> KB &bull; Type: <?= h($att['mime_type']) ?>
                                            </small>
                                        </div>
                                    </div>
                                    <!-- Secure download via download.php (VIVA CONCEPT 9) -->
                                    <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($att['filename_stored']) ?>&type=attachment" 
                                       class="btn btn-sm btn-outline-primary fw-bold px-3">
                                        <i class="bi bi-download me-1"></i> Download
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
        </div>

        <!-- ═══ REOPEN ACTION CARD (If Rejected) ══════════════════════════════ -->
        <?php if ($grievance['status'] === 'Rejected'): ?>
            <div class="card border-danger shadow-sm mb-4">
                <div class="card-header bg-danger text-white py-3">
                    <h5 class="fw-bold mb-0">
                        <i class="bi bi-arrow-counterclockwise me-2"></i> Grievance Rejected – Reopen for Review
                    </h5>
                </div>
                <div class="card-body p-4">
                    <div class="alert alert-warning mb-3">
                        <i class="bi bi-info-circle-fill me-1"></i> 
                        If you believe this complaint was rejected by mistake or you have additional clarification, you can reopen it for reconsideration.
                    </div>
                    <form action="<?= BASE_URL ?>/student/track.php?id=<?= $grievanceId ?>" method="POST">
                        <?= csrf_token() ?>
                        <input type="hidden" name="action" value="reopen">
                        
                        <div class="mb-3">
                            <label for="reopen_reason" class="form-label fw-bold">Reason for Reopening:</label>
                            <textarea class="form-control" id="reopen_reason" name="reopen_reason" rows="3" 
                                      placeholder="Explain why this issue requires re-examination..." required></textarea>
                        </div>
                        
                        <button type="submit" class="btn btn-danger btn-lg fw-bold shadow-sm"
                                onclick="return confirm('Are you sure you want to reopen this grievance?');">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Reopen Grievance
                        </button>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <!-- ═══ FEEDBACK FORM / DISPLAY (If Resolved or Closed) ═══════════════ -->
        <?php if (in_array($grievance['status'], ['Resolved', 'Closed'], true)): ?>
            <div class="card border-success shadow-sm mb-4">
                <div class="card-header bg-success text-white py-3">
                    <h5 class="fw-bold mb-0">
                        <i class="bi bi-star-fill me-2"></i> Resolution Feedback
                    </h5>
                </div>
                <div class="card-body p-4">

                    <?php if ($existingFeedback): ?>
                        <!-- Feedback Already Submitted -->
                        <div class="text-center py-2">
                            <h6 class="text-muted fw-bold mb-2">You rated this resolution:</h6>
                            <div class="text-warning fs-3 mb-2">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <i class="bi bi-star<?= ($i <= $existingFeedback['rating']) ? '-fill' : '' ?>"></i>
                                <?php endfor; ?>
                                <span class="text-dark fs-5 fw-bold ms-2">(<?= (int) $existingFeedback['rating'] ?>/5)</span>
                            </div>
                            <?php if (!empty($existingFeedback['comments'])): ?>
                                <p class="text-muted fst-italic mb-2">
                                    &ldquo;<?= h($existingFeedback['comments']) ?>&rdquo;
                                </p>
                            <?php endif; ?>
                            <small class="text-secondary">
                                Submitted on <?= date('d M Y, h:i A', strtotime($existingFeedback['created_at'])) ?>
                            </small>
                        </div>
                    <?php else: ?>
                        <!-- Feedback Form -->
                        <p class="text-muted mb-3">
                            This issue has been resolved! Please let us know if you are satisfied with how your complaint was handled.
                        </p>
                        <form action="<?= BASE_URL ?>/student/track.php?id=<?= $grievanceId ?>" method="POST">
                            <?= csrf_token() ?>
                            <input type="hidden" name="action" value="submit_feedback">

                            <!-- Rating 1-5 selection -->
                            <div class="mb-3">
                                <label class="form-label fw-bold d-block">Your Rating (1 to 5 Stars):</label>
                                <div class="btn-group w-100" role="group" aria-label="Rating selector">
                                    <?php for ($r = 1; $r <= 5; $r++): ?>
                                        <input type="radio" class="btn-check" name="rating" id="rating<?= $r ?>" value="<?= $r ?>" <?= ($r === 5) ? 'checked' : '' ?>>
                                        <label class="btn btn-outline-warning text-dark fw-bold py-2" for="rating<?= $r ?>">
                                            <?= $r ?> <i class="bi bi-star-fill text-warning"></i>
                                        </label>
                                    <?php endfor; ?>
                                </div>
                            </div>

                            <!-- Comments textarea -->
                            <div class="mb-3">
                                <label for="comments" class="form-label fw-bold">Feedback Comments (Optional):</label>
                                <textarea class="form-control" id="comments" name="comments" rows="3" 
                                          placeholder="Share your thoughts on the resolution..."></textarea>
                            </div>

                            <button type="submit" class="btn btn-success btn-lg fw-bold shadow-sm px-4">
                                <i class="bi bi-send-check me-1"></i> Submit Feedback
                            </button>
                        </form>
                    <?php endif; ?>

                </div>
            </div>
        <?php endif; ?>

    </div>

    <!-- ═══ RIGHT COLUMN: AUDIT TRAIL / TIMELINE (Newest First) ═══════════════ -->
    <div class="col-12 col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white py-3 border-0 d-flex align-items-center justify-content-between">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-clock-history text-primary me-2"></i> Resolution Timeline
                </h5>
                <span class="badge bg-light text-muted border"><?= count($updatesTimeline) ?> updates</span>
            </div>
            <div class="card-body p-4 pt-2">

                <?php if (empty($updatesTimeline)): ?>
                    <p class="text-muted text-center py-4">No progress updates recorded yet.</p>
                <?php else: ?>
                    <div class="timeline mt-2">
                        <?php foreach ($updatesTimeline as $index => $upd): ?>
                            <div class="timeline-item">
                                <div class="d-flex align-items-center justify-content-between mb-1">
                                    <div>
                                        <?= status_badge($upd['status']) ?>
                                    </div>
                                    <small class="text-muted">
                                        <?= date('d M Y, h:i A', strtotime($upd['created_at'])) ?>
                                    </small>
                                </div>
                                <div class="p-3 bg-light rounded border mt-2">
                                    <div class="small fw-bold text-dark mb-1">
                                        <i class="bi bi-person-circle me-1 text-secondary"></i>
                                        <?= h($upd['updater_name'] ?? 'System') ?>
                                        <?php if (!empty($upd['updater_role'])): ?>
                                            <span class="badge bg-secondary-subtle text-secondary" style="font-size: 0.75rem;">
                                                <?= h(ucfirst($upd['updater_role'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <p class="mb-0 text-dark small" style="white-space: pre-wrap;"><?= h($upd['remarks'] ?? 'Status updated.') ?></p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </div>

</div>

<?php
include __DIR__ . '/../includes/footer.php';
?>
