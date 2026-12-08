<?php
/**
 * admin/categories.php
 * Grievance Categories Taxonomy Management.
 * Accessible by: admin, principal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Architecture & Reusable Layouts (header.php, footer.php)
 *  2  – Database / PDO Prepared Statements (CRUD on categories taxonomy)
 *  3  – Session Management & Role Enforcement
 *  7  – Form Validation & CSRF Protection (csrf_token(), verify_csrf())
 *  8  – Role-Based Access Control (require_role(['admin', 'principal']))
 *  10 – Security Audit Logging (log_activity() on taxonomy changes)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization
require_role(['admin', 'principal']);

$pdo = db();
$isAdmin = ($_SESSION['role'] === 'admin');

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTIONS: CREATE, UPDATE, DELETE CATEGORIES
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // VIVA CONCEPT 7: CSRF Token Verification
    verify_csrf();

    $action = $_POST['action'] ?? '';

    if ($action === 'save_category') {
        if (!$isAdmin) {
            flash('danger', 'Only Administrators have permission to modify categories.');
            redirect(BASE_URL . '/admin/categories.php');
        }

        $categoryId          = filter_input(INPUT_POST, 'category_id', FILTER_VALIDATE_INT);
        $name                = trim($_POST['name'] ?? '');
        $description         = trim($_POST['description'] ?? '');
        $defaultAssigneeRole = trim($_POST['default_assignee_role'] ?? 'teacher');

        if (empty($name)) {
            flash('danger', 'Category name is required.');
            redirect(BASE_URL . '/admin/categories.php');
        }

        if (!in_array($defaultAssigneeRole, ['teacher', 'principal'], true)) {
            $defaultAssigneeRole = 'teacher';
        }

        // Check name uniqueness
        $chk = $pdo->prepare("SELECT id FROM categories WHERE name = ?" . ($categoryId ? " AND id != ?" : ""));
        $params = $categoryId ? [$name, $categoryId] : [$name];
        $chk->execute($params);
        if ($chk->fetch()) {
            flash('danger', "A grievance category named '{$name}' already exists.");
            redirect(BASE_URL . '/admin/categories.php');
        }

        if ($categoryId) {
            $stmt = $pdo->prepare("
                UPDATE categories 
                SET name = ?, description = ?, default_assignee_role = ? 
                WHERE id = ?
            ");
            $stmt->execute([$name, $description, $defaultAssigneeRole, $categoryId]);
            log_activity('CATEGORY_UPDATE', "Updated category ID {$categoryId} ('{$name}')");
            flash('success', "Category '{$name}' updated successfully.");
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO categories (name, description, default_assignee_role, created_at) 
                VALUES (?, ?, ?, NOW())
            ");
            $stmt->execute([$name, $description, $defaultAssigneeRole]);
            $newId = (int)$pdo->lastInsertId();
            log_activity('CATEGORY_CREATE', "Created category ID {$newId} ('{$name}')");
            flash('success', "Category '{$name}' created successfully.");
        }
        redirect(BASE_URL . '/admin/categories.php');
    }

    if ($action === 'delete_category') {
        if (!$isAdmin) {
            flash('danger', 'Only Administrators have permission to delete categories.');
            redirect(BASE_URL . '/admin/categories.php');
        }

        $categoryId = filter_input(INPUT_POST, 'category_id', FILTER_VALIDATE_INT);
        if ($categoryId) {
            // Check if any existing complaints reference this category
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM grievances WHERE category_id = ?");
            $cnt->execute([$categoryId]);
            $grvCount = (int)$cnt->fetchColumn();

            if ($grvCount > 0) {
                flash('danger', "Cannot delete category: {$grvCount} grievance(s) are categorized under it.");
            } else {
                $del = $pdo->prepare("DELETE FROM categories WHERE id = ?");
                $del->execute([$categoryId]);
                log_activity('CATEGORY_DELETE', "Deleted category ID {$categoryId}");
                flash('success', 'Category deleted successfully.');
            }
        }
        redirect(BASE_URL . '/admin/categories.php');
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// FETCH CATEGORIES WITH USAGE METRICS
// ═══════════════════════════════════════════════════════════════════════════
$categories = $pdo->query("
    SELECT c.*, 
           COUNT(g.id) AS total_grievances,
           SUM(CASE WHEN g.status NOT IN ('Resolved', 'Closed', 'Rejected') THEN 1 ELSE 0 END) AS pending_grievances
    FROM categories c
    LEFT JOIN grievances g ON g.category_id = c.id
    GROUP BY c.id
    ORDER BY c.name ASC
")->fetchAll();

$pageTitle = 'Grievance Categories';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center mb-4">
    <div class="col-md-8">
        <h3 class="fw-bold mb-0">
            <i class="bi bi-tags-fill text-primary me-2"></i>Grievance Classification Categories
        </h3>
        <p class="text-muted small mb-0">Define grievance taxonomy and automated SLA routing roles (Teacher vs Principal).</p>
    </div>
    <div class="col-md-4 text-md-end mt-2 mt-md-0">
        <?php if ($isAdmin): ?>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
                <i class="bi bi-plus-lg me-1"></i> Add Category
            </button>
        <?php endif; ?>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Category Name</th>
                        <th>Description / Scope</th>
                        <th>Default Assignee Role</th>
                        <th class="text-center">Total Filed</th>
                        <th class="text-center">Active / Pending</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($categories)): ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-5">
                                <i class="bi bi-tags fs-1 d-block mb-2"></i>
                                No grievance categories defined yet.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($categories as $cat): ?>
                            <tr>
                                <td class="fw-bold">
                                    <i class="bi bi-tag-fill text-primary me-1"></i>
                                    <?= h($cat['name']) ?>
                                </td>
                                <td>
                                    <small class="text-muted"><?= h($cat['description'] ?: 'No description provided') ?></small>
                                </td>
                                <td>
                                    <?php if ($cat['default_assignee_role'] === 'principal'): ?>
                                        <span class="badge bg-danger"><i class="bi bi-shield-check"></i> Principal</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark"><i class="bi bi-briefcase"></i> Teacher</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-secondary"><?= (int)$cat['total_grievances'] ?></span>
                                </td>
                                <td class="text-center">
                                    <?php $pending = (int)$cat['pending_grievances']; ?>
                                    <span class="badge bg-<?= $pending > 0 ? 'warning text-dark' : 'success' ?>">
                                        <?= $pending ?>
                                    </span>
                                </td>
                                <td class="text-end">
                                    <?php if ($isAdmin): ?>
                                        <button class="btn btn-sm btn-outline-primary me-1" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#editCategoryModal<?= (int)$cat['id'] ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form method="POST" action="<?= BASE_URL ?>/admin/categories.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete category <?= h(addslashes($cat['name'])) ?>?');">
                                            <?= csrf_token() ?>
                                            <input type="hidden" name="action" value="delete_category">
                                            <input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" <?= ((int)$cat['total_grievances'] > 0) ? 'disabled title="Cannot delete: grievances exist in this category"' : '' ?>>
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>

                                        <!-- Edit Category Modal -->
                                        <div class="modal fade text-start" id="editCategoryModal<?= (int)$cat['id'] ?>" tabindex="-1">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content">
                                                    <form method="POST" action="<?= BASE_URL ?>/admin/categories.php">
                                                        <?= csrf_token() ?>
                                                        <input type="hidden" name="action" value="save_category">
                                                        <input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
                                                        <div class="modal-header">
                                                            <h5 class="modal-title fw-bold">Edit Category</h5>
                                                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                        </div>
                                                        <div class="modal-body">
                                                            <div class="mb-3">
                                                                <label class="form-label small fw-semibold">Category Name</label>
                                                                <input type="text" name="name" class="form-control" value="<?= h($cat['name']) ?>" required>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label small fw-semibold">Description</label>
                                                                <textarea name="description" class="form-control" rows="3"><?= h($cat['description'] ?? '') ?></textarea>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label small fw-semibold">Default Routing Assignee Role</label>
                                                                <select name="default_assignee_role" class="form-select" required>
                                                                    <option value="teacher" <?= $cat['default_assignee_role'] === 'teacher' ? 'selected' : '' ?>>Teacher (Class/Subject)</option>
                                                                    <option value="principal" <?= $cat['default_assignee_role'] === 'principal' ? 'selected' : '' ?>>Principal (Immediate Escalation)</option>
                                                                </select>
                                                            </div>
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

<!-- Modal: Add Category -->
<div class="modal fade" id="addCategoryModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="<?= BASE_URL ?>/admin/categories.php">
                <?= csrf_token() ?>
                <input type="hidden" name="action" value="save_category">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Add Grievance Category</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Category Name (e.g. Infrastructure, Bullying, Academics)</label>
                        <input type="text" name="name" class="form-control" placeholder="e.g. Academic Concerns" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Description / Scope of Issues</label>
                        <textarea name="description" class="form-control" rows="3" placeholder="Briefly specify what complaints belong to this category..."></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Default Assignee Role</label>
                        <select name="default_assignee_role" class="form-select" required>
                            <option value="teacher">Teacher (Class/Subject Teacher)</option>
                            <option value="principal">Principal (High Severity / Direct Review)</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Category</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
