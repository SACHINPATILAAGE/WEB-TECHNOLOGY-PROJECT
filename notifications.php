<?php
/**
 * notifications.php
 * In-App Notification Center with Pagination & Mark All As Read
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : auth.php, header.php, footer.php
 *  2 – Database (PDO)   : Prepared queries for SELECT, UPDATE, COUNT
 *  3 – Session          : $_SESSION['user_id']
 *  5 – GET vs POST      : POST for marking read (with CSRF), GET for pagination
 *  7 – Form Validation  : CSRF protection, pagination bounds checking
 *  8 – Authorization    : require_login()
 * 10 – Audit Logging    : log_activity()
 */

require_once __DIR__ . '/includes/auth.php';

// ─── VIVA CONCEPT 8 (Authorization Check) ───────────────────────────────────
require_login();

$pdo    = db();
$userId = (int) $_SESSION['user_id'];

// ─── POST: Handle "Mark All as Read" or "Mark Single as Read" ──────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // VIVA CONCEPT 7 – CSRF Verification
    verify_csrf();

    $action = $_POST['action'] ?? '';

    if ($action === 'mark_all_read') {
        $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
        $stmt->execute([$userId]);

        log_activity('NOTIFICATIONS_READ_ALL', 'Marked all notifications as read');
        flash('success', 'All notifications have been marked as read.');
        redirect(BASE_URL . '/notifications.php');
    } elseif ($action === 'mark_single_read') {
        $notifId = (int) ($_POST['notification_id'] ?? 0);
        if ($notifId > 0) {
            $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
            $stmt->execute([$notifId, $userId]);
        }
        redirect(BASE_URL . '/notifications.php');
    }
}

// ─── GET: Pagination Setup (20 per page) ────────────────────────────────────
$perPage = 20;
$page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
if ($page < 1) {
    $page = 1;
}

// Count total notifications for pagination
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ?");
$countStmt->execute([$userId]);
$totalCount = (int) $countStmt->fetchColumn();

$totalPages = max(1, (int) ceil($totalCount / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// Fetch paginated notification records
$stmt = $pdo->prepare(
    "SELECT id, title, message, link, is_read, created_at
     FROM notifications
     WHERE user_id = ?
     ORDER BY created_at DESC
     LIMIT ? OFFSET ?"
);
// Bind integers explicitly for LIMIT / OFFSET
$stmt->bindValue(1, $userId, PDO::PARAM_INT);
$stmt->bindValue(2, $perPage, PDO::PARAM_INT);
$stmt->bindValue(3, $offset, PDO::PARAM_INT);
$stmt->execute();
$notifications = $stmt->fetchAll();

// Count unread notifications
$unreadCountNow = get_unread_count();

$pageTitle = 'Notifications';
require_once __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center my-3">
    <div class="col-lg-10 col-xl-9">

        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-header bg-white py-3 border-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h4 class="card-title fw-bold mb-0 text-primary">
                        <i class="bi bi-bell-fill me-2"></i> Notifications
                    </h4>
                    <small class="text-muted">
                        Total <?= $totalCount ?> alert<?= $totalCount === 1 ? '' : 's' ?> | <?= $unreadCountNow ?> unread
                    </small>
                </div>

                <?php if ($unreadCountNow > 0): ?>
                    <form action="<?= BASE_URL ?>/notifications.php" method="POST" class="mb-0">
                        <?= csrf_token() ?>
                        <input type="hidden" name="action" value="mark_all_read">
                        <button type="submit" class="btn btn-sm btn-outline-primary fw-semibold">
                            <i class="bi bi-check2-all me-1"></i> Mark All as Read
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="card-body p-0">
                <?php if (!empty($notifications)): ?>
                    <div class="list-group list-group-flush rounded-bottom-4">
                        <?php foreach ($notifications as $n): ?>
                            <div class="list-group-item p-3 <?= $n['is_read'] ? 'bg-white' : 'bg-primary-subtle bg-opacity-10' ?> border-start border-4 <?= $n['is_read'] ? 'border-light' : 'border-primary' ?>">
                                <div class="d-flex w-100 justify-content-between align-items-start">
                                    <div class="me-3">
                                        <div class="d-flex align-items-center gap-2 mb-1">
                                            <h6 class="mb-0 fw-bold <?= $n['is_read'] ? 'text-dark' : 'text-primary' ?>">
                                                <?= h($n['title']) ?>
                                            </h6>
                                            <?php if (!$n['is_read']): ?>
                                                <span class="badge bg-danger rounded-pill" style="font-size: 0.65rem;">NEW</span>
                                            <?php endif; ?>
                                        </div>
                                        <p class="mb-1 text-secondary small">
                                            <?= nl2br(h($n['message'])) ?>
                                        </p>
                                    </div>
                                    <small class="text-nowrap text-muted ms-2">
                                        <i class="bi bi-clock me-1"></i><?= time_ago($n['created_at']) ?>
                                    </small>
                                </div>

                                <div class="mt-2 d-flex gap-2 align-items-center">
                                    <?php if (!empty($n['link'])): ?>
                                        <a href="<?= h($n['link']) ?>" class="btn btn-sm btn-primary py-0 px-2" style="font-size: 0.8rem;">
                                            View Details <i class="bi bi-arrow-right"></i>
                                        </a>
                                    <?php endif; ?>

                                    <?php if (!$n['is_read']): ?>
                                        <form action="<?= BASE_URL ?>/notifications.php" method="POST" class="d-inline mb-0">
                                            <?= csrf_token() ?>
                                            <input type="hidden" name="action" value="mark_single_read">
                                            <input type="hidden" name="notification_id" value="<?= $n['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-link text-muted py-0 px-1 text-decoration-none" style="font-size: 0.8rem;">
                                                <i class="bi bi-check2"></i> Mark as read
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-bell-slash display-4 mb-3 d-block text-secondary"></i>
                        <h6 class="fw-semibold">No notifications right now</h6>
                        <p class="small mb-0">You're completely up to date!</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ═══ PAGINATION CONTROLS ═══════════════════════════════════════ -->
            <?php if ($totalPages > 1): ?>
                <div class="card-footer bg-light py-3 border-top d-flex justify-content-between align-items-center">
                    <small class="text-muted">
                        Showing page <?= $page ?> of <?= $totalPages ?> (Total: <?= $totalCount ?>)
                    </small>
                    <nav aria-label="Notifications navigation">
                        <ul class="pagination pagination-sm mb-0">
                            <!-- Previous -->
                            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= BASE_URL ?>/notifications.php?page=<?= $page - 1 ?>">
                                    &laquo; Previous
                                </a>
                            </li>

                            <!-- Page Numbers -->
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                    <a class="page-link" href="<?= BASE_URL ?>/notifications.php?page=<?= $i ?>">
                                        <?= $i ?>
                                    </a>
                                </li>
                            <?php endfor; ?>

                            <!-- Next -->
                            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= BASE_URL ?>/notifications.php?page=<?= $page + 1 ?>">
                                    Next &raquo;
                                </a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>

        </div>

    </div>
</div>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
