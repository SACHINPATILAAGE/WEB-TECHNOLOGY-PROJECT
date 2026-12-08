<?php
/**
 * homework.php - Homework, Study Notes & Announcements Portal
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 - PHP Includes: header.php, footer.php, auth.php, functions.php
 *  2 - Database / PDO: Prepared statements filtering by student's class and section
 *  3 - Session Management: Student identity verification from session
 *  5 - HTTP GET: Type filter (?type=Homework|Notes|Announcement) handled via GET parameters
 *  7 - Output Sanitisation: h() helper used on all text output for XSS prevention
 *  8 - Role-Based Authorization: require_role(['student'])
 *  9 - File Download: Attachment links routed via download.php
 */

// ── Application and Authentication Bootstrap ──────────────────────────────────
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['student']);

$student   = current_user();
$studentId = (int) $_SESSION['user_id'];
$classId   = $student['class_id'] ?? null;
$sectionId = $student['section_id'] ?? null;
$pdo = db();

// ══════════════════════════════════════════════════════════════════════════════
// VIVA CONCEPT 5: HTTP GET Filter Parameter
// ══════════════════════════════════════════════════════════════════════════════
$typeFilter = trim($_GET['type'] ?? 'All');
$allowedTypes = ['All', 'Homework', 'Notes', 'Announcement'];
if (!in_array($typeFilter, $allowedTypes, true)) {
    $typeFilter = 'All';
}

$subjectFilter = trim($_GET['subject'] ?? '');

// ── Fetch Homework & Notes using PDO Prepared Statements (VIVA CONCEPT 2) ─────
$items = [];
$distinctSubjects = [];

if ($classId) {
    // 1. Fetch distinct subjects for filter dropdown
    $subjStmt = $pdo->prepare(
        "SELECT DISTINCT subject FROM homework 
         WHERE class_id = ? AND (section_id IS NULL OR section_id = ?) AND is_active = 1
         ORDER BY subject ASC"
    );
    $subjStmt->execute([$classId, $sectionId]);
    $distinctSubjects = $subjStmt->fetchAll(PDO::FETCH_COLUMN);

    // 2. Build parameterized query for homework/notes items
    $sql = "SELECT h.*, u.name AS teacher_name,
                   a.filename_stored, a.filename_original, a.file_size, a.mime_type
            FROM homework h
            JOIN users u ON u.id = h.teacher_id
            LEFT JOIN attachments a ON a.homework_id = h.id
            WHERE h.class_id = ? 
              AND (h.section_id IS NULL OR h.section_id = ?)
              AND h.is_active = 1";

    $params = [$classId, $sectionId];

    if ($typeFilter !== 'All') {
        $sql .= " AND h.type = ?";
        $params[] = $typeFilter;
    }

    if (!empty($subjectFilter)) {
        $sql .= " AND h.subject = ?";
        $params[] = $subjectFilter;
    }

    $sql .= " ORDER BY h.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();
}

// ── Also fetch general announcements if 'All' or 'Announcement' selected ─────
$schoolAnnouncements = [];
if ($typeFilter === 'All' || $typeFilter === 'Announcement') {
    $annStmt = $pdo->prepare(
        "SELECT a.*, u.name AS author_name, u.role AS author_role
         FROM announcements a
         JOIN users u ON u.id = a.created_by
         WHERE (a.class_id IS NULL OR a.class_id = ?)
           AND (a.section_id IS NULL OR a.section_id = ?)
           AND a.is_active = 1
         ORDER BY a.created_at DESC"
    );
    $annStmt->execute([$classId, $sectionId]);
    $schoolAnnouncements = $annStmt->fetchAll();
}

// Counts for tab badges
$hwCount = 0;
$notesCount = 0;
$annCount = count($schoolAnnouncements);

if ($classId) {
    $cStmt = $pdo->prepare(
        "SELECT type, COUNT(*) as cnt FROM homework 
         WHERE class_id = ? AND (section_id IS NULL OR section_id = ?) AND is_active = 1
         GROUP BY type"
    );
    $cStmt->execute([$classId, $sectionId]);
    $counts = $cStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $hwCount = $counts['Homework'] ?? 0;
    $notesCount = $counts['Notes'] ?? 0;
    $annCount += ($counts['Announcement'] ?? 0);
}

$pageTitle = 'Homework & Study Materials';
include __DIR__ . '/../includes/header.php';
?>

<!-- ═══ BREADCRUMB & HEADER ══════════════════════════════════════════════════ -->
<div class="row mb-3">
    <div class="col-12">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/student/dashboard.php">Dashboard</a></li>
                <li class="breadcrumb-item active" aria-current="page">Homework &amp; Study Notes</li>
            </ol>
        </nav>
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
            <div>
                <h3 class="fw-bold mb-1 text-primary">
                    <i class="bi bi-journal-bookmark-fill me-2"></i> Homework &amp; Study Notes
                </h3>
                <p class="text-muted mb-0">
                    Access your daily subject assignments, chapter notes, and classroom circulars for
                    <strong><?= h($student['class_name'] ?? 'Class') ?> - Division <?= h($student['section_name'] ?? 'A') ?></strong>.
                </p>
            </div>
            <a href="<?= BASE_URL ?>/student/dashboard.php" class="btn btn-outline-secondary">
                <i class="bi bi-house-door me-1"></i> Dashboard
            </a>
        </div>
    </div>
</div>

<!-- ═══ VIVA CONCEPT 5: TYPE TABS (GET NAVIGATION) ════════════════════════════ -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body p-3">
        <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">

            <!-- Filter Navigation Tabs -->
            <ul class="nav nav-pills flex-row gap-2">
                <li class="nav-item">
                    <a class="nav-link fw-bold px-3 py-2 <?= ($typeFilter === 'All') ? 'active bg-primary' : 'bg-light text-dark' ?>" 
                       href="<?= BASE_URL ?>/student/homework.php?type=All">
                        <i class="bi bi-grid-fill me-1"></i> All
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-bold px-3 py-2 <?= ($typeFilter === 'Homework') ? 'active bg-primary' : 'bg-light text-dark' ?>" 
                       href="<?= BASE_URL ?>/student/homework.php?type=Homework">
                        <i class="bi bi-pencil-square me-1"></i> Homework
                        <span class="badge bg-white text-primary ms-1"><?= $hwCount ?></span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-bold px-3 py-2 <?= ($typeFilter === 'Notes') ? 'active bg-primary' : 'bg-light text-dark' ?>" 
                       href="<?= BASE_URL ?>/student/homework.php?type=Notes">
                        <i class="bi bi-file-earmark-text-fill me-1"></i> Study Notes
                        <span class="badge bg-white text-primary ms-1"><?= $notesCount ?></span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-bold px-3 py-2 <?= ($typeFilter === 'Announcement') ? 'active bg-primary' : 'bg-light text-dark' ?>" 
                       href="<?= BASE_URL ?>/student/homework.php?type=Announcement">
                        <i class="bi bi-megaphone-fill me-1"></i> Announcements
                        <span class="badge bg-white text-primary ms-1"><?= $annCount ?></span>
                    </a>
                </li>
            </ul>

            <!-- Subject Dropdown Filter (GET) -->
            <?php if (!empty($distinctSubjects)): ?>
                <form action="<?= BASE_URL ?>/student/homework.php" method="GET" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="type" value="<?= h($typeFilter) ?>">
                    <select name="subject" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">All Subjects</option>
                        <?php foreach ($distinctSubjects as $subj): ?>
                            <option value="<?= h($subj) ?>" <?= ($subjectFilter === $subj) ? 'selected' : '' ?>>
                                <?= h($subj) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!empty($subjectFilter)): ?>
                        <a href="<?= BASE_URL ?>/student/homework.php?type=<?= urlencode($typeFilter) ?>" 
                           class="btn btn-sm btn-outline-danger" title="Clear subject filter">
                            <i class="bi bi-x-lg"></i>
                        </a>
                    <?php endif; ?>
                </form>
            <?php endif; ?>

        </div>
    </div>
</div>

<!-- ═══ CONTENT DISPLAY SECTION ══════════════════════════════════════════════ -->
<?php if (empty($items) && empty($schoolAnnouncements)): ?>
    <div class="card border-0 shadow-sm py-5 text-center">
        <div class="card-body">
            <i class="bi bi-folder-x fs-1 text-secondary opacity-50 mb-3 d-block"></i>
            <h4 class="fw-bold text-dark">No Materials Found</h4>
            <p class="text-muted mb-0">
                There are no active homework, notes, or circulars matching your selection right now.
            </p>
        </div>
    </div>
<?php endif; ?>

<!-- 1. School-Wide / Class Announcements -->
<?php if (!empty($schoolAnnouncements)): ?>
    <div class="mb-4">
        <h5 class="fw-bold text-dark mb-3">
            <i class="bi bi-megaphone-fill text-warning me-2"></i> Official School Notices
        </h5>
        <div class="row g-3">
            <?php foreach ($schoolAnnouncements as $ann): ?>
                <div class="col-12">
                    <div class="card border-0 shadow-sm border-start border-4 border-warning">
                        <div class="card-body p-4">
                            <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-start gap-2 mb-2">
                                <div>
                                    <span class="badge bg-warning text-dark mb-1">Notice</span>
                                    <h5 class="fw-bold text-dark mb-0"><?= h($ann['title']) ?></h5>
                                </div>
                                <small class="text-muted text-nowrap">
                                    <i class="bi bi-clock me-1"></i> <?= date('d M Y', strtotime($ann['created_at'])) ?>
                                </small>
                            </div>
                            <p class="text-dark mb-3" style="white-space: pre-wrap; font-size: 1.05rem;"><?= h($ann['content']) ?></p>
                            <small class="text-secondary">
                                <i class="bi bi-person-badge me-1"></i> Posted by: <strong><?= h($ann['author_name']) ?></strong> (<?= h(ucfirst($ann['author_role'])) ?>)
                            </small>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<!-- 2. Homework & Notes Cards -->
<?php if (!empty($items)): ?>
    <div class="row g-4 mb-5">
        <?php foreach ($items as $item): ?>
            <?php
                // Check if homework is overdue
                $isOverdue = (!empty($item['due_date']) && strtotime($item['due_date']) < strtotime(date('Y-m-d')) && $item['type'] === 'Homework');

                $borderClass = match($item['type']) {
                    'Homework' => $isOverdue ? 'border-danger border-2' : 'border-primary',
                    'Notes'    => 'border-success',
                    default    => 'border-info'
                };

                $typeBadgeColor = match($item['type']) {
                    'Homework' => $isOverdue ? 'danger' : 'primary',
                    'Notes'    => 'success',
                    default    => 'info'
                };
            ?>
            <div class="col-12 col-lg-6">
                <div class="card h-100 border-0 shadow-sm <?= $isOverdue ? 'bg-danger-subtle bg-opacity-10' : '' ?>"
                     style="border-left: 6px solid <?= $isOverdue ? '#dc3545' : ($item['type'] === 'Notes' ? '#198754' : '#0d6efd') ?> !important;">
                    
                    <div class="card-body p-4 d-flex flex-column justify-content-between">
                        <div>
                            <!-- Header row: Type badge, subject, overdue badge -->
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="badge bg-<?= $typeBadgeColor ?> px-3 py-1">
                                        <?= h($item['type']) ?>
                                    </span>
                                    <span class="badge bg-light text-dark border">
                                        <i class="bi bi-book me-1"></i> <?= h($item['subject']) ?>
                                    </span>
                                    <?php if ($isOverdue): ?>
                                        <span class="badge bg-danger text-white fw-bold">
                                            <i class="bi bi-exclamation-triangle-fill me-1"></i> OVERDUE
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <small class="text-muted text-nowrap">
                                    <?= date('d M Y', strtotime($item['created_at'])) ?>
                                </small>
                            </div>

                            <!-- Title -->
                            <h5 class="fw-bold text-dark mt-2 mb-2">
                                <?= h($item['title']) ?>
                            </h5>

                            <!-- Description -->
                            <?php if (!empty($item['description'])): ?>
                                <p class="text-muted mb-3" style="white-space: pre-wrap; font-size: 0.98rem;">
                                    <?= h($item['description']) ?>
                                </p>
                            <?php endif; ?>
                        </div>

                        <!-- Footer: Due date, teacher info, and attachment download link -->
                        <div class="pt-3 border-top mt-3">
                            <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                                <div>
                                    <small class="text-muted d-block">
                                        <i class="bi bi-person me-1"></i> Teacher: <strong><?= h($item['teacher_name']) ?></strong>
                                    </small>
                                    <?php if (!empty($item['due_date'])): ?>
                                        <small class="d-block <?= $isOverdue ? 'text-danger fw-bold' : 'text-muted' ?>">
                                            <i class="bi bi-calendar-event me-1"></i> Due Date: 
                                            <strong><?= date('l, d M Y', strtotime($item['due_date'])) ?></strong>
                                        </small>
                                    <?php endif; ?>
                                </div>

                                <!-- VIVA CONCEPT 9: Secure Attachment Download Button -->
                                <?php if (!empty($item['filename_stored'])): ?>
                                    <div>
                                        <a href="<?= BASE_URL ?>/download.php?file=<?= urlencode($item['filename_stored']) ?>&type=homework" 
                                           class="btn btn-sm btn-outline-success fw-bold px-3 shadow-sm text-nowrap">
                                            <i class="bi bi-download me-1"></i> Download File
                                            <small class="opacity-75">(<?= round($item['file_size'] / 1024, 1) ?> KB)</small>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php
include __DIR__ . '/../includes/footer.php';
?>
