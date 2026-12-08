<?php
/**
 * parent/children.php
 * View all children linked to the logged-in parent.
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 – Database / PDO: Prepared statements joining parent_student, users, classes, sections, grievances
 *  3 – Session: $_SESSION['user_id'] identifies parent
 *  5 – HTTP Methods: GET request to display linked children list
 *  7 – Output Sanitisation: h() for escaping all dynamic content
 *  8 – Authorization: require_role(['parent']) restricts to parent role
 */

require_once __DIR__ . '/../includes/auth.php';

// VIVA CONCEPT 8 – Authorization: Parent role only
require_role(['parent']);

$pdo = db();
$parentId = (int)$_SESSION['user_id'];

// ── Fetch all children linked to this parent ────────────────────────────────
$stmt = $pdo->prepare(
    "SELECT u.id, u.name, u.roll_number, u.email, u.mobile, u.class_id, u.section_id,
            c.name AS class_name, s.name AS section_name
     FROM parent_student ps
     JOIN users u ON u.id = ps.student_id
     LEFT JOIN classes c ON c.id = u.class_id
     LEFT JOIN sections s ON s.id = u.section_id
     WHERE ps.parent_id = ? AND u.is_active = 1
     ORDER BY u.name ASC"
);
$stmt->execute([$parentId]);
$children = $stmt->fetchAll();

$pageTitle = 'My Children';
include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h2 class="fw-bold mb-1">
            <i class="bi bi-people text-primary me-2"></i>My Children
        </h2>
        <p class="text-muted mb-0">Overview of all children enrolled at Shrinath Vidyalay linked to your parent portal.</p>
    </div>
    <a href="<?= BASE_URL ?>/parent/submit_grievance.php" class="btn btn-primary fw-bold shadow-sm">
        <i class="bi bi-megaphone-fill me-1"></i>Submit New Complaint
    </a>
</div>

<?php if (empty($children)): ?>
    <div class="card shadow-sm border-0 py-5 text-center">
        <div class="card-body">
            <i class="bi bi-person-x text-muted" style="font-size:3.5rem;"></i>
            <h4 class="mt-3">No Children Linked to Your Account</h4>
            <p class="text-muted max-w-md mx-auto">
                No student accounts are currently linked with this parent mobile number/email.
                Please contact the school office or class teacher to link your child's roll number.
            </p>
        </div>
    </div>
<?php else: ?>
    <div class="row g-4">
        <?php foreach ($children as $child): ?>
            <?php
            $cId = (int)$child['id'];

            // Fetch statistics for this child
            $statStmt = $pdo->prepare(
                "SELECT 
                    COUNT(*) AS total,
                    SUM(CASE WHEN status IN ('Submitted', 'Under Review', 'In Progress') THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS resolved
                 FROM grievances WHERE user_id = ?"
            );
            $statStmt->execute([$cId]);
            $stats = $statStmt->fetch();

            // Fetch recent complaints
            $grvStmt = $pdo->prepare(
                "SELECT id, ticket_id, title, priority, status, created_at 
                 FROM grievances 
                 WHERE user_id = ? 
                 ORDER BY created_at DESC 
                 LIMIT 3"
            );
            $grvStmt->execute([$cId]);
            $recentGrievances = $grvStmt->fetchAll();

            // Fetch count of active homework for this child's class
            $hwCountStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM homework 
                 WHERE class_id = ? AND is_active = 1"
            );
            $hwCountStmt->execute([(int)$child['class_id']]);
            $hwCount = (int)$hwCountStmt->fetchColumn();
            ?>
            <div class="col-lg-6">
                <div class="card shadow-sm border-0 h-100">
                    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <div>
                            <h4 class="fw-bold mb-0 text-primary">
                                <i class="bi bi-mortarboard-fill me-2"></i><?= h($child['name']) ?>
                            </h4>
                            <span class="badge bg-secondary mt-1">Roll No: <?= h($child['roll_number'] ?? 'N/A') ?></span>
                        </div>
                        <span class="badge bg-primary fs-6 px-3 py-2">
                            <?= h($child['class_name'] ?? 'Class') ?> - Section <?= h($child['section_name'] ?? '-') ?>
                        </span>
                    </div>

                    <div class="card-body">
                        <!-- Summary metrics -->
                        <div class="row g-2 text-center mb-3">
                            <div class="col-4">
                                <div class="p-2 border rounded bg-light">
                                    <div class="small text-muted">Pending Grievances</div>
                                    <div class="fs-4 fw-bold text-danger"><?= (int)($stats['pending'] ?? 0) ?></div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="p-2 border rounded bg-light">
                                    <div class="small text-muted">Resolved</div>
                                    <div class="fs-4 fw-bold text-success"><?= (int)($stats['resolved'] ?? 0) ?></div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="p-2 border rounded bg-light">
                                    <div class="small text-muted">Available Notes/HW</div>
                                    <div class="fs-4 fw-bold text-primary"><?= $hwCount ?></div>
                                </div>
                            </div>
                        </div>

                        <!-- Recent Complaints -->
                        <h6 class="fw-bold text-danger mb-2">
                            <i class="bi bi-clock-history me-1"></i>Recent Complaints:
                        </h6>
                        <?php if (empty($recentGrievances)): ?>
                            <p class="text-muted small bg-light p-2 rounded mb-3">No complaints recorded for this student.</p>
                        <?php else: ?>
                            <ul class="list-group list-group-flush border rounded mb-3">
                                <?php foreach ($recentGrievances as $grv): ?>
                                    <li class="list-group-item d-flex justify-content-between align-items-center py-2 px-3">
                                        <div class="text-truncate me-2" style="max-width: 250px;">
                                            <span class="badge bg-dark font-monospace me-1"><?= h($grv['ticket_id']) ?></span>
                                            <span class="fw-semibold"><?= h($grv['title']) ?></span>
                                        </div>
                                        <div>
                                            <?= status_badge($grv['status']) ?>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>

                    <!-- Card Footer: Direct Links -->
                    <div class="card-footer bg-light d-flex flex-wrap gap-2 justify-content-between align-items-center">
                        <a href="<?= BASE_URL ?>/parent/submit_grievance.php?student_id=<?= $cId ?>" 
                           class="btn btn-sm btn-outline-danger">
                            <i class="bi bi-megaphone me-1"></i>Submit Complaint
                        </a>
                        <a href="<?= BASE_URL ?>/parent/child_detail.php?student_id=<?= $cId ?>" 
                           class="btn btn-sm btn-primary fw-bold">
                            <i class="bi bi-arrow-right-circle me-1"></i>View Full Profile &amp; Homework
                        </a>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
