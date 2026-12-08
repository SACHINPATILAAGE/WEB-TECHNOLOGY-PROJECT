<?php
/**
 * admin/classes.php
 * Academic Hierarchy Master Management (Classes & Sections/Divisions).
 * Accessible by: admin, principal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Architecture & Reusable Layouts (header.php, footer.php)
 *  2  – Database Operations & PDO Prepared Statements (CRUD on classes & sections)
 *  3  – Session Management & State
 *  7  – Form Validation & CSRF Protection (csrf_token(), verify_csrf())
 *  8  – Role-Based Access Control (require_role(['admin', 'principal']))
 *  10 – Security Audit Logging (log_activity() on class/section mutations)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['admin', 'principal']);

$pdo = db();
$isAdmin = ($_SESSION['role'] === 'admin');

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTION DISPATCHER
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // VIVA CONCEPT 7: CSRF Verification
    verify_csrf();

    $action = $_POST['action'] ?? '';

    // ── 1. ADD / EDIT CLASS ────────────────────────────────────────────────
    if ($action === 'save_class') {
        if (!$isAdmin) {
            flash('danger', 'Only Administrators can alter academic class records.');
            redirect(BASE_URL . '/admin/classes.php');
        }

        $classId   = filter_input(INPUT_POST, 'class_id', FILTER_VALIDATE_INT);
        $className = trim($_POST['name'] ?? '');

        if (empty($className)) {
            flash('danger', 'Class name cannot be empty.');
            redirect(BASE_URL . '/admin/classes.php');
        }

        // Check uniqueness
        $chk = $pdo->prepare("SELECT id FROM classes WHERE name = ?" . ($classId ? " AND id != ?" : ""));
        $params = $classId ? [$className, $classId] : [$className];
        $chk->execute($params);
        if ($chk->fetch()) {
            flash('danger', "A class named '{$className}' already exists.");
            redirect(BASE_URL . '/admin/classes.php');
        }

        if ($classId) {
            $stmt = $pdo->prepare("UPDATE classes SET name = ? WHERE id = ?");
            $stmt->execute([$className, $classId]);
            log_activity('CLASS_UPDATE', "Renamed class ID {$classId} to '{$className}'");
            flash('success', "Class updated to '{$className}' successfully.");
        } else {
            $stmt = $pdo->prepare("INSERT INTO classes (name) VALUES (?)");
            $stmt->execute([$className]);
            $newId = (int)$pdo->lastInsertId();
            log_activity('CLASS_CREATE', "Created class ID {$newId} ('{$className}')");
            flash('success', "Class '{$className}' added successfully.");
        }
        redirect(BASE_URL . '/admin/classes.php');
    }

    // ── 2. DELETE CLASS ────────────────────────────────────────────────────
    if ($action === 'delete_class') {
        if (!$isAdmin) {
            flash('danger', 'Only Administrators can delete classes.');
            redirect(BASE_URL . '/admin/classes.php');
        }

        $classId = filter_input(INPUT_POST, 'class_id', FILTER_VALIDATE_INT);
        if ($classId) {
            // Check student or grievance references
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE class_id = ?");
            $cnt->execute([$classId]);
            $userCount = (int)$cnt->fetchColumn();

            if ($userCount > 0) {
                flash('danger', "Cannot delete class: {$userCount} user(s) are currently enrolled in it.");
            } else {
                $del = $pdo->prepare("DELETE FROM classes WHERE id = ?");
                $del->execute([$classId]);
                log_activity('CLASS_DELETE', "Deleted class ID {$classId}");
                flash('success', 'Class deleted successfully.');
            }
        }
        redirect(BASE_URL . '/admin/classes.php');
    }

    // ── 3. ADD / EDIT SECTION ──────────────────────────────────────────────
    if ($action === 'save_section') {
        if (!$isAdmin) {
            flash('danger', 'Only Administrators can alter classroom divisions.');
            redirect(BASE_URL . '/admin/classes.php');
        }

        $sectionId   = filter_input(INPUT_POST, 'section_id', FILTER_VALIDATE_INT);
        $sectionName = trim($_POST['name'] ?? '');

        if (empty($sectionName)) {
            flash('danger', 'Section / Division name cannot be empty.');
            redirect(BASE_URL . '/admin/classes.php');
        }

        // Check uniqueness
        $chk = $pdo->prepare("SELECT id FROM sections WHERE name = ?" . ($sectionId ? " AND id != ?" : ""));
        $params = $sectionId ? [$sectionName, $sectionId] : [$sectionName];
        $chk->execute($params);
        if ($chk->fetch()) {
            flash('danger', "A section named '{$sectionName}' already exists.");
            redirect(BASE_URL . '/admin/classes.php');
        }

        if ($sectionId) {
            $stmt = $pdo->prepare("UPDATE sections SET name = ? WHERE id = ?");
            $stmt->execute([$sectionName, $sectionId]);
            log_activity('SECTION_UPDATE', "Renamed section ID {$sectionId} to '{$sectionName}'");
            flash('success', "Section updated to '{$sectionName}' successfully.");
        } else {
            $stmt = $pdo->prepare("INSERT INTO sections (name) VALUES (?)");
            $stmt->execute([$sectionName]);
            $newId = (int)$pdo->lastInsertId();
            log_activity('SECTION_CREATE', "Created section ID {$newId} ('{$sectionName}')");
            flash('success', "Section '{$sectionName}' added successfully.");
        }
        redirect(BASE_URL . '/admin/classes.php');
    }

    // ── 4. DELETE SECTION ──────────────────────────────────────────────────
    if ($action === 'delete_section') {
        if (!$isAdmin) {
            flash('danger', 'Only Administrators can delete sections.');
            redirect(BASE_URL . '/admin/classes.php');
        }

        $sectionId = filter_input(INPUT_POST, 'section_id', FILTER_VALIDATE_INT);
        if ($sectionId) {
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE section_id = ?");
            $cnt->execute([$sectionId]);
            $userCount = (int)$cnt->fetchColumn();

            if ($userCount > 0) {
                flash('danger', "Cannot delete section: {$userCount} user(s) are assigned to it.");
            } else {
                $del = $pdo->prepare("DELETE FROM sections WHERE id = ?");
                $del->execute([$sectionId]);
                log_activity('SECTION_DELETE', "Deleted section ID {$sectionId}");
                flash('success', 'Section deleted successfully.');
            }
        }
        redirect(BASE_URL . '/admin/classes.php');
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// FETCH DATA WITH STUDENT COUNTS
// ═══════════════════════════════════════════════════════════════════════════
$classes = $pdo->query("
    SELECT c.*, 
           COUNT(u.id) AS student_count,
           (SELECT COUNT(*) FROM grievances g WHERE g.class_id = c.id) AS grievance_count
    FROM classes c
    LEFT JOIN users u ON u.class_id = c.id AND u.role = 'student'
    GROUP BY c.id
    ORDER BY c.name ASC
")->fetchAll();

$sections = $pdo->query("
    SELECT s.*, 
           COUNT(u.id) AS student_count
    FROM sections s
    LEFT JOIN users u ON u.section_id = s.id AND u.role = 'student'
    GROUP BY s.id
    ORDER BY s.name ASC
")->fetchAll();

$pageTitle = 'Manage Classes & Sections';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center mb-4">
    <div class="col-md-8">
        <h3 class="fw-bold mb-0">
            <i class="bi bi-buildings text-primary me-2"></i>Academic Structure & Divisions
        </h3>
        <p class="text-muted small mb-0">Configure standard grades (Classes 5 to 12) and classroom sections (A, B, C).</p>
    </div>
</div>

<div class="row g-4">
    <!-- ═══ CLASSES MANAGEMENT ════════════════════════════════════════════ -->
    <div class="col-lg-7">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-mortarboard me-2 text-primary"></i>Classes / Standards
                </h5>
                <?php if ($isAdmin): ?>
                    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addClassModal">
                        <i class="bi bi-plus-lg me-1"></i> Add Class
                    </button>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Class Name</th>
                                <th class="text-center">Enrolled Students</th>
                                <th class="text-center">Total Complaints</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($classes)): ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted py-4">No classes defined yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($classes as $c): ?>
                                    <tr>
                                        <td class="fw-bold"><?= h($c['name']) ?></td>
                                        <td class="text-center">
                                            <span class="badge bg-primary rounded-pill"><?= (int)$c['student_count'] ?></span>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-secondary rounded-pill"><?= (int)$c['grievance_count'] ?></span>
                                        </td>
                                        <td class="text-end">
                                            <?php if ($isAdmin): ?>
                                                <button class="btn btn-sm btn-outline-primary me-1" 
                                                        data-bs-toggle="modal" 
                                                        data-bs-target="#editClassModal<?= (int)$c['id'] ?>">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                                <form method="POST" action="<?= BASE_URL ?>/admin/classes.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete <?= h(addslashes($c['name'])) ?>?');">
                                                    <?= csrf_token() ?>
                                                    <input type="hidden" name="action" value="delete_class">
                                                    <input type="hidden" name="class_id" value="<?= (int)$c['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" <?= ((int)$c['student_count'] > 0) ? 'disabled title="Cannot delete: students enrolled"' : '' ?>>
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>

                                                <!-- Edit Class Modal -->
                                                <div class="modal fade text-start" id="editClassModal<?= (int)$c['id'] ?>" tabindex="-1">
                                                    <div class="modal-dialog modal-dialog-centered">
                                                        <div class="modal-content">
                                                            <form method="POST" action="<?= BASE_URL ?>/admin/classes.php">
                                                                <?= csrf_token() ?>
                                                                <input type="hidden" name="action" value="save_class">
                                                                <input type="hidden" name="class_id" value="<?= (int)$c['id'] ?>">
                                                                <div class="modal-header">
                                                                    <h5 class="modal-title fw-bold">Edit Class</h5>
                                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                                </div>
                                                                <div class="modal-body">
                                                                    <label class="form-label small fw-semibold">Class Name</label>
                                                                    <input type="text" name="name" class="form-control" value="<?= h($c['name']) ?>" required>
                                                                </div>
                                                                <div class="modal-footer">
                                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                                    <button type="submit" class="btn btn-primary">Save Changes</button>
                                                                </div>
                                                            </form>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted small">Read-only</span>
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
    </div>

    <!-- ═══ SECTIONS MANAGEMENT ══════════════════════════════════════════ -->
    <div class="col-lg-5">
        <div class="card shadow-sm border-0 h-100">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-grid-3x3-gap me-2 text-primary"></i>Sections / Divisions
                </h5>
                <?php if ($isAdmin): ?>
                    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addSectionModal">
                        <i class="bi bi-plus-lg me-1"></i> Add Division
                    </button>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Division Name</th>
                                <th class="text-center">Students</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($sections)): ?>
                                <tr>
                                    <td colspan="3" class="text-center text-muted py-4">No sections defined yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($sections as $s): ?>
                                    <tr>
                                        <td class="fw-bold">Division <?= h($s['name']) ?></td>
                                        <td class="text-center">
                                            <span class="badge bg-primary rounded-pill"><?= (int)$s['student_count'] ?></span>
                                        </td>
                                        <td class="text-end">
                                            <?php if ($isAdmin): ?>
                                                <button class="btn btn-sm btn-outline-primary me-1" 
                                                        data-bs-toggle="modal" 
                                                        data-bs-target="#editSectionModal<?= (int)$s['id'] ?>">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                                <form method="POST" action="<?= BASE_URL ?>/admin/classes.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete section <?= h(addslashes($s['name'])) ?>?');">
                                                    <?= csrf_token() ?>
                                                    <input type="hidden" name="action" value="delete_section">
                                                    <input type="hidden" name="section_id" value="<?= (int)$s['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" <?= ((int)$s['student_count'] > 0) ? 'disabled title="Cannot delete: students assigned"' : '' ?>>
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>

                                                <!-- Edit Section Modal -->
                                                <div class="modal fade text-start" id="editSectionModal<?= (int)$s['id'] ?>" tabindex="-1">
                                                    <div class="modal-dialog modal-dialog-centered">
                                                        <div class="modal-content">
                                                            <form method="POST" action="<?= BASE_URL ?>/admin/classes.php">
                                                                <?= csrf_token() ?>
                                                                <input type="hidden" name="action" value="save_section">
                                                                <input type="hidden" name="section_id" value="<?= (int)$s['id'] ?>">
                                                                <div class="modal-header">
                                                                    <h5 class="modal-title fw-bold">Edit Division</h5>
                                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                                </div>
                                                                <div class="modal-body">
                                                                    <label class="form-label small fw-semibold">Division Identifier (e.g. A, B, C)</label>
                                                                    <input type="text" name="name" class="form-control" maxlength="10" value="<?= h($s['name']) ?>" required>
                                                                </div>
                                                                <div class="modal-footer">
                                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                                    <button type="submit" class="btn btn-primary">Save Changes</button>
                                                                </div>
                                                            </form>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted small">Read-only</span>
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
    </div>
</div>

<!-- Modal: Add Class -->
<div class="modal fade" id="addClassModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="<?= BASE_URL ?>/admin/classes.php">
                <?= csrf_token() ?>
                <input type="hidden" name="action" value="save_class">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Add Academic Class</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label small fw-semibold">Class / Standard Name (e.g. Class 10)</label>
                    <input type="text" name="name" class="form-control" placeholder="Class 5" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Class</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: Add Section -->
<div class="modal fade" id="addSectionModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="<?= BASE_URL ?>/admin/classes.php">
                <?= csrf_token() ?>
                <input type="hidden" name="action" value="save_section">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Add Division / Section</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label small fw-semibold">Division Identifier (e.g. A, B, C, D)</label>
                    <input type="text" name="name" class="form-control" maxlength="10" placeholder="A" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Division</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
