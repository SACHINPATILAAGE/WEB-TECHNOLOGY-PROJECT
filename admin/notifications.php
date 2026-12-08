<?php
/**
 * admin/notifications.php
 * Broadcast & Direct In-App Notification Center.
 * Accessible by: admin, principal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Includes (header.php, footer.php, auth.php, functions.php)
 *  2  – Database Operations & PDO Prepared Statements (Batch notification dispatch)
 *  3  – Session Management & State
 *  7  – Form Validation & CSRF Protection (csrf_token(), verify_csrf())
 *  8  – Role-Based Access Control (require_role(['admin', 'principal']))
 *  10 – Security Audit Logging (log_activity() on push broadcast)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['admin', 'principal']);

$pdo = db();
$adminUserId = $_SESSION['user_id'];

// ═══════════════════════════════════════════════════════════════════════════
// POST: BROADCAST OR TARGETED NOTIFICATION DISPATCH
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_notification') {
    // VIVA CONCEPT 7: CSRF Verification
    verify_csrf();

    $targetType   = trim($_POST['target_type'] ?? '');
    $targetRole   = trim($_POST['target_role'] ?? '');
    $specificUser = filter_input(INPUT_POST, 'specific_user_id', FILTER_VALIDATE_INT) ?: null;
    $targetClass  = filter_input(INPUT_POST, 'target_class_id', FILTER_VALIDATE_INT) ?: null;
    $title        = trim($_POST['title'] ?? '');
    $message      = trim($_POST['message'] ?? '');
    $link         = trim($_POST['link'] ?? '');

    $errors = [];
    if (empty($title)) {
        $errors[] = 'Notification title is required.';
    }
    if (empty($message)) {
        $errors[] = 'Notification message body is required.';
    }

    if (empty($errors)) {
        $recipients = [];

        // 1. Target by Specific User
        if ($targetType === 'specific_user' && $specificUser) {
            $recipients[] = $specificUser;
        }
        // 2. Target by Role
        elseif ($targetType === 'role' && !empty($targetRole)) {
            $st = $pdo->prepare("SELECT id FROM users WHERE role = ? AND is_active = 1");
            $st->execute([$targetRole]);
            $recipients = $st->fetchAll(PDO::FETCH_COLUMN);
        }
        // 3. Target by Class (Students of standard)
        elseif ($targetType === 'class' && $targetClass) {
            $st = $pdo->prepare("SELECT id FROM users WHERE class_id = ? AND role = 'student' AND is_active = 1");
            $st->execute([$targetClass]);
            $recipients = $st->fetchAll(PDO::FETCH_COLUMN);
        }
        // 4. Target All Users
        elseif ($targetType === 'all') {
            $st = $pdo->query("SELECT id FROM users WHERE is_active = 1");
            $recipients = $st->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $errors[] = 'Please specify a valid recipient criteria.';
        }

        if (empty($recipients)) {
            flash('warning', 'No active users matched your recipient criteria.');
            redirect(BASE_URL . '/admin/notifications.php');
        }

        // VIVA CONCEPT 2: Batch Insert via Prepared Statement
        $stmtInsert = $pdo->prepare("
            INSERT INTO notifications (user_id, title, message, link, is_read, created_at)
            VALUES (?, ?, ?, ?, 0, NOW())
        ");

        $sentCount = 0;
        foreach ($recipients as $uid) {
            $stmtInsert->execute([$uid, $title, $message, $link ?: null]);
            $sentCount++;
        }

        // VIVA CONCEPT 10: Activity Logging
        log_activity(
            'BROADCAST_NOTIFICATION',
            "Dispatched notification '{$title}' to {$sentCount} recipient(s) (Target: {$targetType})"
        );

        flash('success', "Notification successfully delivered to {$sentCount} recipient(s).");
        redirect(BASE_URL . '/admin/notifications.php');
    } else {
        flash('danger', implode('<br>', $errors));
        redirect(BASE_URL . '/admin/notifications.php');
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// RECENT SENT NOTIFICATIONS HISTORY
// ═══════════════════════════════════════════════════════════════════════════
$stmtSent = $pdo->prepare("
    SELECT n.*, u.name AS recipient_name, u.role AS recipient_role, c.name AS class_name
    FROM notifications n
    JOIN users u ON u.id = n.user_id
    LEFT JOIN classes c ON c.id = u.class_id
    ORDER BY n.created_at DESC
    LIMIT 100
");
$stmtSent->execute();
$recentNotifications = $stmtSent->fetchAll();

// Dropdown data
$users = $pdo->query("SELECT id, name, role FROM users WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
$classes = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll();

$pageTitle = 'Broadcast Notifications';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center mb-4">
    <div class="col-md-8">
        <h3 class="fw-bold mb-0">
            <i class="bi bi-send-fill text-primary me-2"></i>Notifications & Broadcast Center
        </h3>
        <p class="text-muted small mb-0">
            Dispatch in-app push alerts to students, parents, teachers, or the entire school body.
        </p>
    </div>
</div>

<div class="row g-4">
    <!-- ═══ SEND NOTIFICATION FORM ═══════════════════════════════════════ -->
    <div class="col-lg-5">
        <div class="card shadow-sm border-0 border-top border-4 border-primary">
            <div class="card-header bg-white py-3">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-megaphone-fill text-primary me-2"></i>Compose Announcement
                </h5>
            </div>
            <div class="card-body">
                <form method="POST" action="<?= BASE_URL ?>/admin/notifications.php">
                    <?= csrf_token() ?>
                    <input type="hidden" name="action" value="send_notification">

                    <!-- Target Selection -->
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Recipient Target Group</label>
                        <select name="target_type" id="targetTypeSelect" class="form-select" required>
                            <option value="role">By User Role (e.g. All Students)</option>
                            <option value="class">By Standard / Class (e.g. Class 10 Students)</option>
                            <option value="specific_user">Single Specific User</option>
                            <option value="all">Broadcast to Everyone (All Users)</option>
                        </select>
                    </div>

                    <!-- Role Selector -->
                    <div class="mb-3" id="roleSelectorGroup">
                        <label class="form-label fw-semibold small">Select Role</label>
                        <select name="target_role" class="form-select">
                            <option value="student">All Students</option>
                            <option value="parent">All Parents</option>
                            <option value="teacher">All Teachers</option>
                            <option value="principal">Principals</option>
                        </select>
                    </div>

                    <!-- Class Selector -->
                    <div class="mb-3" id="classSelectorGroup" style="display: none;">
                        <label class="form-label fw-semibold small">Select Class</label>
                        <select name="target_class_id" class="form-select">
                            <?php foreach ($classes as $c): ?>
                                <option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Specific User Selector -->
                    <div class="mb-3" id="userSelectorGroup" style="display: none;">
                        <label class="form-label fw-semibold small">Select Specific User</label>
                        <select name="specific_user_id" class="form-select">
                            <?php foreach ($users as $u): ?>
                                <option value="<?= (int)$u['id'] ?>">
                                    <?= h($u['name']) ?> (<?= h(ucfirst($u['role'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Title -->
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Notification Title <span class="text-danger">*</span></label>
                        <input type="text" name="title" class="form-control" placeholder="e.g. Annual Sports Meet Scheduled" required>
                    </div>

                    <!-- Message Body -->
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Notification Message <span class="text-danger">*</span></label>
                        <textarea name="message" class="form-control" rows="4" placeholder="Type your notification message here..." required></textarea>
                    </div>

                    <!-- Optional Action Link -->
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Destination Link (Optional)</label>
                        <input type="text" name="link" class="form-control" placeholder="e.g. <?= BASE_URL ?>/student/homework.php">
                        <small class="text-muted">User will be directed here upon clicking the notification bell item.</small>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 py-2 fw-bold">
                        <i class="bi bi-send-fill me-1"></i> Send Notification
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- ═══ RECENT NOTIFICATIONS LOG ═════════════════════════════════════ -->
    <div class="col-lg-7">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-clock-history text-secondary me-2"></i>Delivered Notifications (Latest 100)
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height: 600px; overflow-y: auto;">
                    <table class="table table-hover align-middle mb-0" style="font-size: 0.92rem;">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Recipient</th>
                                <th>Notification</th>
                                <th class="text-center">Status</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentNotifications)): ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted py-5">
                                        <i class="bi bi-bell-slash fs-1 d-block mb-2"></i>
                                        No notifications logged in system.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentNotifications as $n): ?>
                                    <tr>
                                        <td>
                                            <span class="fw-semibold d-block"><?= h($n['recipient_name']) ?></span>
                                            <span class="badge bg-light text-dark border"><?= h(ucfirst($n['recipient_role'])) ?></span>
                                            <?php if (!empty($n['class_name'])): ?>
                                                <small class="text-muted"><?= h($n['class_name']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <strong class="text-dark d-block"><?= h($n['title']) ?></strong>
                                            <small class="text-muted d-block text-truncate" style="max-width: 250px;">
                                                <?= h($n['message']) ?>
                                            </small>
                                        </td>
                                        <td class="text-center">
                                            <?php if ((int)$n['is_read'] === 1): ?>
                                                <span class="badge bg-success"><i class="bi bi-check2-all"></i> Read</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary"><i class="bi bi-check2"></i> Unread</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <small class="text-muted"><?= date('d M, h:i A', strtotime($n['created_at'])) ?></small>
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
</div>

<script>
// Toggle recipient input fields based on target selection
const targetSelect = document.getElementById('targetTypeSelect');
const roleGroup = document.getElementById('roleSelectorGroup');
const classGroup = document.getElementById('classSelectorGroup');
const userGroup = document.getElementById('userSelectorGroup');

targetSelect?.addEventListener('change', function() {
    const val = this.value;
    roleGroup.style.display  = (val === 'role') ? 'block' : 'none';
    classGroup.style.display = (val === 'class') ? 'block' : 'none';
    userGroup.style.display  = (val === 'specific_user') ? 'block' : 'none';
});
</script>

<?php
require_once __DIR__ . '/../includes/footer.php';
