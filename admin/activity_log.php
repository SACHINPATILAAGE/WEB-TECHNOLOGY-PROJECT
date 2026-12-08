<?php
/**
 * admin/activity_log.php
 * Security Audit Logging & Non-Repudiation Viewer.
 * Accessible by: admin, principal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Includes (header.php, footer.php, auth.php, functions.php)
 *  2  – Database / PDO Prepared Statements (Parameterized log queries, dynamic filters)
 *  5  – HTTP GET Query Parameters & Pagination (user_id, action, date_from, date_to, page)
 *  7  – Output Sanitization via h()
 *  8  – Role-Based Access Control (require_role(['admin', 'principal']))
 *  10 – Security Audit Logging & CSV Export for Compliance
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['admin', 'principal']);

$pdo = db();

// ═══════════════════════════════════════════════════════════════════════════
// VIVA CONCEPT 5: HTTP GET FILTER PARAMETERS
// ═══════════════════════════════════════════════════════════════════════════
$filterUserId   = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT) ?: null;
$filterAction   = trim($_GET['action_name'] ?? '');
$filterDateFrom = trim($_GET['date_from'] ?? '');
$filterDateTo   = trim($_GET['date_to'] ?? '');
$isExportCsv    = isset($_GET['export']) && $_GET['export'] === 'csv';

// Construct dynamic WHERE clauses safely using parameterized PDO
$where = [];
$params = [];

if ($filterUserId) {
    $where[] = "l.user_id = ?";
    $params[] = $filterUserId;
}
if ($filterAction !== '') {
    $where[] = "l.action = ?";
    $params[] = $filterAction;
}
if ($filterDateFrom !== '') {
    $where[] = "DATE(l.created_at) >= ?";
    $params[] = $filterDateFrom;
}
if ($filterDateTo !== '') {
    $where[] = "DATE(l.created_at) <= ?";
    $params[] = $filterDateTo;
}

$whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

// ═══════════════════════════════════════════════════════════════════════════
// CSV EXPORT HANDLER (VIVA CONCEPT 10 & 7)
// ═══════════════════════════════════════════════════════════════════════════
if ($isExportCsv) {
    $exportQuery = "
        SELECT l.id, l.created_at, u.name AS user_name, u.role AS user_role,
               l.action, l.details, l.ip_address
        FROM activity_logs l
        LEFT JOIN users u ON u.id = l.user_id
        {$whereSql}
        ORDER BY l.created_at DESC
    ";
    $stmtExp = $pdo->prepare($exportQuery);
    $stmtExp->execute($params);
    $exportRows = $stmtExp->fetchAll();

    // Stream CSV download
    $filename = 'activity_log_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    // Header row
    fputcsv($output, ['Log ID', 'Timestamp', 'User Name', 'Role', 'Action', 'Details', 'IP Address']);

    foreach ($exportRows as $r) {
        fputcsv($output, [
            $r['id'],
            $r['created_at'],
            $r['user_name'] ?? 'System / Anonymous',
            $r['user_role'] ?? 'N/A',
            $r['action'],
            $r['details'] ?? '',
            $r['ip_address'] ?? ''
        ]);
    }
    fclose($output);
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════
// PAGINATION SETUP (50 Records Per Page)
// ═══════════════════════════════════════════════════════════════════════════
$perPage = 50;
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);

// Count total matching logs
$stmtCount = $pdo->prepare("SELECT COUNT(*) FROM activity_logs l {$whereSql}");
$stmtCount->execute($params);
$totalLogs = (int)$stmtCount->fetchColumn();

$totalPages = max(1, ceil($totalLogs / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

// Fetch paginated log records
$stmtLogs = $pdo->prepare("
    SELECT l.*, u.name AS user_name, u.role AS user_role
    FROM activity_logs l
    LEFT JOIN users u ON u.id = l.user_id
    {$whereSql}
    ORDER BY l.created_at DESC
    LIMIT {$perPage} OFFSET {$offset}
");
$stmtLogs->execute($params);
$logs = $stmtLogs->fetchAll();

// Distinct actions for dropdown filter
$actionsList = $pdo->query("SELECT DISTINCT action FROM activity_logs ORDER BY action ASC")->fetchAll(PDO::FETCH_COLUMN);

// User list for dropdown filter
$usersList = $pdo->query("SELECT id, name, role FROM users ORDER BY name ASC")->fetchAll();

$pageTitle = 'Activity & Audit Logs';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center mb-4">
    <div class="col-md-7">
        <h3 class="fw-bold mb-0">
            <i class="bi bi-journal-code text-primary me-2"></i>Security & Activity Audit Trail
        </h3>
        <p class="text-muted small mb-0">
            Immutable system logs ensuring compliance, non-repudiation, and auditability.
        </p>
    </div>
    <div class="col-md-5 text-md-end mt-3 mt-md-0">
        <?php
        // Build export URL retaining current filter params
        $exportQueryParams = $_GET;
        $exportQueryParams['export'] = 'csv';
        $exportUrl = BASE_URL . '/admin/activity_log.php?' . http_build_query($exportQueryParams);
        ?>
        <a href="<?= $exportUrl ?>" class="btn btn-success">
            <i class="bi bi-file-earmark-spreadsheet me-1"></i> Export Log (CSV)
        </a>
    </div>
</div>

<!-- ═══ VIVA CONCEPT 5: FILTER BAR ═════════════════════════════════════════ -->
<div class="card mb-4 shadow-sm border-0">
    <div class="card-body bg-light rounded-3">
        <form method="GET" action="<?= BASE_URL ?>/admin/activity_log.php" class="row g-2 align-items-end">
            <!-- User Filter -->
            <div class="col-md-3">
                <label class="form-label small fw-semibold text-muted">User</label>
                <select name="user_id" class="form-select">
                    <option value="">All Users</option>
                    <?php foreach ($usersList as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= $filterUserId === (int)$u['id'] ? 'selected' : '' ?>>
                            <?= h($u['name']) ?> (<?= h(ucfirst($u['role'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Action Filter -->
            <div class="col-md-3">
                <label class="form-label small fw-semibold text-muted">Action Type</label>
                <select name="action_name" class="form-select">
                    <option value="">All Actions</option>
                    <?php foreach ($actionsList as $act): ?>
                        <option value="<?= h($act) ?>" <?= $filterAction === $act ? 'selected' : '' ?>><?= h($act) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Date From -->
            <div class="col-md-2">
                <label class="form-label small fw-semibold text-muted">From Date</label>
                <input type="date" name="date_from" class="form-control" value="<?= h($filterDateFrom) ?>">
            </div>

            <!-- Date To -->
            <div class="col-md-2">
                <label class="form-label small fw-semibold text-muted">To Date</label>
                <input type="date" name="date_to" class="form-control" value="<?= h($filterDateTo) ?>">
            </div>

            <!-- Action Buttons -->
            <div class="col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-primary w-100"><i class="bi bi-funnel-fill"></i> Filter</button>
                <a href="<?= BASE_URL ?>/admin/activity_log.php" class="btn btn-outline-secondary" title="Reset"><i class="bi bi-arrow-counterclockwise"></i></a>
            </div>
        </form>
    </div>
</div>

<!-- ═══ LOGS TABLE ═════════════════════════════════════════════════════════ -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0 text-muted">
            Displaying Page <?= $page ?> of <?= $totalPages ?> (Total: <?= number_format($totalLogs) ?> entries)
        </h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" style="font-size: 0.92rem;">
                <thead class="table-light">
                    <tr>
                        <th width="180">Timestamp</th>
                        <th width="200">User</th>
                        <th width="160">Action</th>
                        <th>Details</th>
                        <th width="150">IP Address</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted py-5">
                                <i class="bi bi-journal-x fs-1 d-block mb-2"></i>
                                No activity logs recorded matching criteria.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $l): ?>
                            <tr>
                                <td class="text-muted small">
                                    <i class="bi bi-clock me-1"></i>
                                    <?= date('d M Y, h:i:s A', strtotime($l['created_at'])) ?>
                                </td>
                                <td>
                                    <?php if (!empty($l['user_name'])): ?>
                                        <span class="fw-semibold text-dark"><?= h($l['user_name']) ?></span>
                                        <small class="text-muted d-block"><?= h(ucfirst($l['user_role'] ?? '')) ?></small>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">System / Guest</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php 
                                    $actionColor = 'secondary';
                                    if (str_contains($l['action'], 'LOGIN')) $actionColor = 'info text-dark';
                                    elseif (str_contains($l['action'], 'CREATE') || str_contains($l['action'], 'SUBMIT')) $actionColor = 'success';
                                    elseif (str_contains($l['action'], 'UPDATE') || str_contains($l['action'], 'RESET')) $actionColor = 'warning text-dark';
                                    elseif (str_contains($l['action'], 'DELETE') || str_contains($l['action'], 'FAIL')) $actionColor = 'danger';
                                    elseif (str_contains($l['action'], 'ESCALAT')) $actionColor = 'danger';
                                    ?>
                                    <span class="badge bg-<?= $actionColor ?> font-monospace">
                                        <?= h($l['action']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="text-wrap"><?= h($l['details'] ?? '—') ?></span>
                                </td>
                                <td>
                                    <code class="text-muted"><?= h($l['ip_address'] ?? 'unknown') ?></code>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ═══ PAGINATION CONTROLS ════════════════════════════════════════════════ -->
<?php if ($totalPages > 1): ?>
    <nav aria-label="Logs Pagination">
        <ul class="pagination justify-content-center">
            <!-- Previous Button -->
            <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                <?php 
                $prevParams = $_GET;
                $prevParams['page'] = $page - 1;
                ?>
                <a class="page-link" href="<?= BASE_URL ?>/admin/activity_log.php?<?= http_build_query($prevParams) ?>">Previous</a>
            </li>

            <!-- Page Number Windows -->
            <?php
            $startPage = max(1, $page - 2);
            $endPage   = min($totalPages, $page + 2);
            for ($p = $startPage; $p <= $endPage; $p++):
                $pParams = $_GET;
                $pParams['page'] = $p;
            ?>
                <li class="page-item <?= ($p === $page) ? 'active' : '' ?>">
                    <a class="page-link" href="<?= BASE_URL ?>/admin/activity_log.php?<?= http_build_query($pParams) ?>"><?= $p ?></a>
                </li>
            <?php endfor; ?>

            <!-- Next Button -->
            <li class="page-item <?= ($page >= $totalPages) ? 'disabled' : '' ?>">
                <?php 
                $nextParams = $_GET;
                $nextParams['page'] = $page + 1;
                ?>
                <a class="page-link" href="<?= BASE_URL ?>/admin/activity_log.php?<?= http_build_query($nextParams) ?>">Next</a>
            </li>
        </ul>
    </nav>
<?php endif; ?>

<?php
require_once __DIR__ . '/../includes/footer.php';
