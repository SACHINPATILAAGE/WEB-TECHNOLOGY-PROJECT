<?php
/**
 * my_grievances.php - List & Filter Student Grievances
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 - PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 - Database / PDO: Dynamic parameterized queries with prepared statements
 *  3 - Session Management: Student identity verification from session
 *  5 - HTTP GET: Filters and search implemented via GET request parameters
 *  7 - Output Sanitisation: h() helper used on all rendered values for XSS protection
 *  8 - Role-Based Authorization: require_role(['student'])
 */

// ── Application and Authentication Bootstrap ──────────────────────────────────
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['student']);

$studentId = (int) $_SESSION['user_id'];
$pdo = db();

// ══════════════════════════════════════════════════════════════════════════════
// VIVA CONCEPT 5: HTTP GET Filters for Data Searching & Filtering
// ══════════════════════════════════════════════════════════════════════════════
$filterStatus   = trim($_GET['status'] ?? '');
$filterPriority = trim($_GET['priority'] ?? '');
$filterDateFrom = trim($_GET['date_from'] ?? '');
$filterDateTo   = trim($_GET['date_to'] ?? '');
$searchKeyword  = trim($_GET['q'] ?? '');

// ── Build Dynamic Prepared Statement with PDO (VIVA CONCEPT 2) ────────────────
$sql = "SELECT g.*, c.name AS category_name,
               (SELECT COUNT(*) FROM attachments a WHERE a.grievance_id = g.id) AS attachment_count
        FROM grievances g
        JOIN categories c ON c.id = g.category_id
        WHERE g.user_id = ?";

$params = [$studentId];

// Status Filter (handles special case 'pending' as group of active statuses)
if (!empty($filterStatus)) {
    if (strtolower($filterStatus) === 'pending') {
        $sql .= " AND g.status IN ('Submitted', 'Under Review', 'In Progress')";
    } else {
        $sql .= " AND g.status = ?";
        $params[] = $filterStatus;
    }
}

// Priority Filter
if (!empty($filterPriority)) {
    $sql .= " AND g.priority = ?";
    $params[] = $filterPriority;
}

// Date Range Filter
if (!empty($filterDateFrom)) {
    $sql .= " AND DATE(g.created_at) >= ?";
    $params[] = $filterDateFrom;
}
if (!empty($filterDateTo)) {
    $sql .= " AND DATE(g.created_at) <= ?";
    $params[] = $filterDateTo;
}

// Search Query (by ticket ID or title)
if (!empty($searchKeyword)) {
    $sql .= " AND (g.ticket_id LIKE ? OR g.title LIKE ?)";
    $params[] = '%' . $searchKeyword . '%';
    $params[] = '%' . $searchKeyword . '%';
}

$sql .= " ORDER BY g.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$grievances = $stmt->fetchAll();

// Total count for badge display
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM grievances WHERE user_id = ?");
$countStmt->execute([$studentId]);
$totalUserGrievances = (int) $countStmt->fetchColumn();

$pageTitle = 'My Grievances';
include __DIR__ . '/../includes/header.php';
?>

<!-- ═══ BREADCRUMB & HEADER ══════════════════════════════════════════════════ -->
<div class="row mb-3">
    <div class="col-12">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/student/dashboard.php">Dashboard</a></li>
                <li class="breadcrumb-item active" aria-current="page">My Complaints</li>
            </ol>
        </nav>
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
            <div>
                <h3 class="fw-bold mb-1 text-primary">
                    <i class="bi bi-list-check me-2"></i> My Complaints History
                </h3>
                <p class="text-muted mb-0">
                    Track the real-time progress and resolution of all grievances submitted by you.
                </p>
            </div>
            <a href="<?= BASE_URL ?>/student/submit_grievance.php" class="btn btn-primary btn-lg fw-bold shadow-sm">
                <i class="bi bi-plus-circle me-1"></i> Submit New Complaint
            </a>
        </div>
    </div>
</div>

<!-- ═══ VIVA CONCEPT 5: GET FILTER FORM ═══════════════════════════════════════ -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body p-3 p-md-4">
        <form action="<?= BASE_URL ?>/student/my_grievances.php" method="GET" class="row g-3 align-items-end">

            <!-- Search Keyword -->
            <div class="col-12 col-md-3">
                <label for="q" class="form-label small fw-bold text-muted">Search Ticket / Title</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" id="q" name="q" 
                           placeholder="GRV-2026... or keywords" value="<?= h($searchKeyword) ?>">
                </div>
            </div>

            <!-- Status Filter -->
            <div class="col-6 col-md-2">
                <label for="status" class="form-label small fw-bold text-muted">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <option value="pending" <?= (strtolower($filterStatus) === 'pending') ? 'selected' : '' ?>>
                        Pending (All Active)
                    </option>
                    <option value="Submitted" <?= ($filterStatus === 'Submitted') ? 'selected' : '' ?>>Submitted</option>
                    <option value="Under Review" <?= ($filterStatus === 'Under Review') ? 'selected' : '' ?>>Under Review</option>
                    <option value="In Progress" <?= ($filterStatus === 'In Progress') ? 'selected' : '' ?>>In Progress</option>
                    <option value="Resolved" <?= ($filterStatus === 'Resolved') ? 'selected' : '' ?>>Resolved</option>
                    <option value="Closed" <?= ($filterStatus === 'Closed') ? 'selected' : '' ?>>Closed</option>
                    <option value="Rejected" <?= ($filterStatus === 'Rejected') ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>

            <!-- Priority Filter -->
            <div class="col-6 col-md-2">
                <label for="priority" class="form-label small fw-bold text-muted">Priority</label>
                <select class="form-select" id="priority" name="priority">
                    <option value="">All Priorities</option>
                    <option value="Low" <?= ($filterPriority === 'Low') ? 'selected' : '' ?>>Low</option>
                    <option value="Medium" <?= ($filterPriority === 'Medium') ? 'selected' : '' ?>>Medium</option>
                    <option value="High" <?= ($filterPriority === 'High') ? 'selected' : '' ?>>High</option>
                    <option value="Critical" <?= ($filterPriority === 'Critical') ? 'selected' : '' ?>>Critical</option>
                </select>
            </div>

            <!-- Date From -->
            <div class="col-6 col-md-2">
                <label for="date_from" class="form-label small fw-bold text-muted">From Date</label>
                <input type="date" class="form-control" id="date_from" name="date_from" value="<?= h($filterDateFrom) ?>">
            </div>

            <!-- Date To -->
            <div class="col-6 col-md-2">
                <label for="date_to" class="form-label small fw-bold text-muted">To Date</label>
                <input type="date" class="form-control" id="date_to" name="date_to" value="<?= h($filterDateTo) ?>">
            </div>

            <!-- Action Buttons -->
            <div class="col-12 col-md-1 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100" title="Apply Filter">
                    <i class="bi bi-funnel-fill"></i> Filter
                </button>
            </div>

        </form>

        <?php if (!empty($filterStatus) || !empty($filterPriority) || !empty($filterDateFrom) || !empty($filterDateTo) || !empty($searchKeyword)): ?>
            <div class="mt-3 pt-2 border-top d-flex align-items-center justify-content-between">
                <small class="text-muted">
                    <i class="bi bi-info-circle me-1"></i> Showing filtered results.
                </small>
                <a href="<?= BASE_URL ?>/student/my_grievances.php" class="btn btn-sm btn-link text-danger text-decoration-none p-0">
                    <i class="bi bi-x-circle me-1"></i> Clear Filters
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ GRIEVANCES LIST / TABLE ══════════════════════════════════════════════ -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white py-3 d-flex align-items-center justify-content-between">
        <h5 class="fw-bold mb-0">
            Complaints (<?= count($grievances) ?> of <?= $totalUserGrievances ?>)
        </h5>
    </div>
    <div class="card-body p-0">

        <?php if (empty($grievances)): ?>
            <!-- Empty State Display -->
            <div class="text-center py-5 px-3">
                <div class="mb-3 text-secondary opacity-50">
                    <i class="bi bi-inbox fs-1" style="font-size: 4rem !important;"></i>
                </div>
                <h4 class="fw-bold text-dark">No complaints found</h4>
                <p class="text-muted mb-4">
                    <?= (!empty($filterStatus) || !empty($filterPriority) || !empty($searchKeyword)) 
                        ? 'No complaints match your selected filters. Try clearing the filters.' 
                        : 'You have not submitted any complaints yet.' ?>
                </p>
                <a href="<?= BASE_URL ?>/student/submit_grievance.php" class="btn btn-primary fw-bold px-4 py-2">
                    <i class="bi bi-plus-circle me-2"></i> Submit Complaint
                </a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th scope="col" class="ps-4">Ticket ID</th>
                            <th scope="col">Category</th>
                            <th scope="col">Title</th>
                            <th scope="col">Priority</th>
                            <th scope="col">Status</th>
                            <th scope="col">Submitted Date</th>
                            <th scope="col" class="text-end pe-4">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($grievances as $grv): ?>
                            <tr>
                                <!-- Ticket ID -->
                                <td class="ps-4">
                                    <span class="fw-bold text-primary font-monospace">
                                        <?= h($grv['ticket_id']) ?>
                                    </span>
                                    <?php if ($grv['is_anonymous']): ?>
                                        <span class="badge bg-dark-subtle text-dark border ms-1" title="Submitted Anonymously">
                                            <i class="bi bi-incognito"></i>
                                        </span>
                                    <?php endif; ?>
                                    <?php if ($grv['attachment_count'] > 0): ?>
                                        <span class="badge bg-secondary-subtle text-secondary border ms-1" title="Has file attachment">
                                            <i class="bi bi-paperclip"></i>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <!-- Category -->
                                <td>
                                    <span class="badge bg-light text-dark border">
                                        <?= h($grv['category_name']) ?>
                                    </span>
                                </td>

                                <!-- Title -->
                                <td>
                                    <div class="fw-bold text-dark text-truncate" style="max-width: 320px;">
                                        <?= h($grv['title']) ?>
                                    </div>
                                    <small class="text-muted">
                                        Incident: <?= !empty($grv['incident_date']) ? date('d M Y', strtotime($grv['incident_date'])) : 'Not specified' ?>
                                    </small>
                                </td>

                                <!-- Priority Badge -->
                                <td>
                                    <?= priority_badge($grv['priority']) ?>
                                </td>

                                <!-- Status Badge -->
                                <td>
                                    <?= status_badge($grv['status']) ?>
                                    <?php if ($grv['escalated']): ?>
                                        <span class="badge bg-danger ms-1" title="Escalated to Principal">Escalated</span>
                                    <?php endif; ?>
                                </td>

                                <!-- Submission Date -->
                                <td class="text-muted">
                                    <div><?= date('d M Y', strtotime($grv['created_at'])) ?></div>
                                    <small class="text-secondary"><?= date('h:i A', strtotime($grv['created_at'])) ?></small>
                                </td>

                                <!-- View & Track Button -->
                                <td class="text-end pe-4">
                                    <a href="<?= BASE_URL ?>/student/track.php?id=<?= (int) $grv['id'] ?>" 
                                       class="btn btn-sm btn-outline-primary fw-bold px-3">
                                        <i class="bi bi-eye-fill me-1"></i> View / Track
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

<?php
include __DIR__ . '/../includes/footer.php';
?>
