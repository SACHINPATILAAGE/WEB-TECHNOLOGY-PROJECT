<?php
/**
 * admin/users.php
 * Complete User Management (CRUD) for Shrinath Vidyalay Grievance & Communication System.
 * Accessible by: admin only
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1  – Modular Includes (header.php, footer.php, auth.php, functions.php)
 *  2  – PDO Prepared Statements (Validation, CRUD, Transactions)
 *  3  – Session Management
 *  5  – HTTP GET & Search Filtering (role, class, text search)
 *  6  – Cryptography / Encryption (password_hash using PASSWORD_BCRYPT)
 *  7  – Input Validation & CSRF Protection (csrf_token & verify_csrf)
 *  8  – Role-Based Access Control (require_role(['admin']))
 *  9  – File Upload Processing (handle_upload for user profile avatar)
 *  10 – Security Audit Logging (log_activity for user creation, update, password reset)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// VIVA CONCEPT 8: RBAC Authorization - Only Admins can manage users
require_role(['admin']);

$pdo = db();
$currentAdminId = $_SESSION['user_id'];

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTION 1: CREATE OR UPDATE USER
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['create_user', 'update_user'], true)) {
    // VIVA CONCEPT 7: CSRF Token Check
    verify_csrf();

    $action       = $_POST['action'];
    $userId       = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $name         = trim($_POST['name'] ?? '');
    $role         = trim($_POST['role'] ?? '');
    $email        = trim($_POST['email'] ?? '') ?: null;
    $mobile       = trim($_POST['mobile'] ?? '') ?: null;
    $rollNumber   = trim($_POST['roll_number'] ?? '') ?: null;
    $classId      = filter_input(INPUT_POST, 'class_id', FILTER_VALIDATE_INT) ?: null;
    $sectionId    = filter_input(INPUT_POST, 'section_id', FILTER_VALIDATE_INT) ?: null;
    $passwordInput= trim($_POST['password'] ?? '');
    $autoGenerate = isset($_POST['auto_generate_password']);
    $studentIds   = $_POST['student_ids'] ?? []; // For parents linked to students

    $errors = [];

    // VIVA CONCEPT 7: Validation
    if (empty($name)) {
        $errors[] = 'Full Name is required.';
    }

    $validRoles = ['student', 'parent', 'teacher', 'principal', 'admin'];
    if (!in_array($role, $validRoles, true)) {
        $errors[] = 'Invalid user role selected.';
    }

    if ($mobile !== null && !preg_match('/^[0-9]{10}$/', $mobile)) {
        $errors[] = 'Mobile number must be exactly 10 digits.';
    }

    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Invalid email address format.';
    }

    // Role-specific constraints
    if ($role === 'student' && empty($rollNumber)) {
        $errors[] = 'Roll number is required for students.';
    }

    // Email Uniqueness Check
    if ($email !== null) {
        $sql = "SELECT id FROM users WHERE email = ?" . ($userId ? " AND id != ?" : "");
        $params = $userId ? [$email, $userId] : [$email];
        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->fetch()) {
            $errors[] = 'Email address is already in use by another account.';
        }
    }

    // Mobile Uniqueness Check
    if ($mobile !== null) {
        $sql = "SELECT id FROM users WHERE mobile = ?" . ($userId ? " AND id != ?" : "");
        $params = $userId ? [$mobile, $userId] : [$mobile];
        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->fetch()) {
            $errors[] = 'Mobile number is already registered to another user.';
        }
    }

    // Roll Number Uniqueness Check
    if ($rollNumber !== null && $role === 'student') {
        $sql = "SELECT id FROM users WHERE roll_number = ?" . ($userId ? " AND id != ?" : "");
        $params = $userId ? [$rollNumber, $userId] : [$rollNumber];
        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->fetch()) {
            $errors[] = 'Roll number is already assigned to another student.';
        }
    }

    // VIVA CONCEPT 9: Profile Photo Upload Handler
    $uploadedPhotoFilename = null;
    if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $uploadResult = handle_upload($_FILES['profile_photo'], 'avatars');
        if ($uploadResult['success']) {
            $uploadedPhotoFilename = $uploadResult['filename'];
        } else {
            $errors[] = 'Profile Photo Error: ' . $uploadResult['error'];
        }
    }

    $plainPasswordForNotification = null;

    if (empty($errors)) {
        if ($action === 'create_user') {
            // Determine password
            if ($autoGenerate || empty($passwordInput)) {
                // Generate secure 10-char password
                $plainPasswordForNotification = 'SV@' . bin2hex(random_bytes(4));
            } else {
                $plainPasswordForNotification = $passwordInput;
            }

            // VIVA CONCEPT 6: password_hash() using Bcrypt
            $passwordHash = password_hash($plainPasswordForNotification, PASSWORD_BCRYPT);

            $stmtInsert = $pdo->prepare("
                INSERT INTO users (name, email, mobile, roll_number, password_hash, role, class_id, section_id, profile_photo, is_active, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
            ");
            $stmtInsert->execute([
                $name, $email, $mobile, $rollNumber, $passwordHash, $role, $classId, $sectionId, $uploadedPhotoFilename
            ]);
            $newUserId = (int)$pdo->lastInsertId();

            // Link parent to students if role is parent
            if ($role === 'parent' && !empty($studentIds) && is_array($studentIds)) {
                $stmtPs = $pdo->prepare("INSERT IGNORE INTO parent_student (parent_id, student_id) VALUES (?, ?)");
                foreach ($studentIds as $sid) {
                    if ((int)$sid > 0) {
                        $stmtPs->execute([$newUserId, (int)$sid]);
                    }
                }
            }

            // VIVA CONCEPT 10: Activity Log
            log_activity('USER_CREATE', "Created new user ID: {$newUserId} ({$name}, role: {$role})");

            flash('success', "User '{$name}' created successfully! Generated Password: {$plainPasswordForNotification}");
            redirect(BASE_URL . '/admin/users.php');

        } else {
            // Update Existing User
            $params = [$name, $email, $mobile, $rollNumber, $role, $classId, $sectionId];
            $photoUpdateSql = "";
            if ($uploadedPhotoFilename !== null) {
                $photoUpdateSql = ", profile_photo = ?";
                $params[] = $uploadedPhotoFilename;
            }
            $params[] = $userId;

            $stmtUpdate = $pdo->prepare("
                UPDATE users 
                SET name = ?, email = ?, mobile = ?, roll_number = ?, role = ?, class_id = ?, section_id = ? {$photoUpdateSql}, updated_at = NOW()
                WHERE id = ?
            ");
            $stmtUpdate->execute($params);

            // Update parent_student linkages if parent
            if ($role === 'parent') {
                $pdo->prepare("DELETE FROM parent_student WHERE parent_id = ?")->execute([$userId]);
                if (!empty($studentIds) && is_array($studentIds)) {
                    $stmtPs = $pdo->prepare("INSERT IGNORE INTO parent_student (parent_id, student_id) VALUES (?, ?)");
                    foreach ($studentIds as $sid) {
                        if ((int)$sid > 0) {
                            $stmtPs->execute([$userId, (int)$sid]);
                        }
                    }
                }
            }

            // VIVA CONCEPT 10: Log
            log_activity('USER_UPDATE', "Updated user ID: {$userId} ({$name})");

            flash('success', "User '{$name}' updated successfully.");
            redirect(BASE_URL . '/admin/users.php');
        }
    } else {
        flash('danger', implode('<br>', $errors));
        redirect(BASE_URL . '/admin/users.php' . ($userId ? "?edit={$userId}" : ""));
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTION 2: TOGGLE USER STATUS (ACTIVATE / DEACTIVATE)
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_status') {
    verify_csrf();

    $targetUserId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    if ($targetUserId === $currentAdminId) {
        flash('danger', 'You cannot deactivate your own administrative account.');
        redirect(BASE_URL . '/admin/users.php');
    }

    $stmt = $pdo->prepare("SELECT id, name, is_active FROM users WHERE id = ?");
    $stmt->execute([$targetUserId]);
    $u = $stmt->fetch();

    if ($u) {
        $newStatus = ((int)$u['is_active'] === 1) ? 0 : 1;
        $upd = $pdo->prepare("UPDATE users SET is_active = ?, updated_at = NOW() WHERE id = ?");
        $upd->execute([$newStatus, $targetUserId]);

        $statusLabel = $newStatus ? 'activated' : 'deactivated';
        log_activity('USER_STATUS_CHANGE', "User ID {$targetUserId} ({$u['name']}) {$statusLabel}");
        flash('success', "User '{$u['name']}' has been {$statusLabel}.");
    }

    redirect(BASE_URL . '/admin/users.php');
}

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTION 3: RESET PASSWORD
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_password') {
    verify_csrf();

    $targetUserId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $manualPass   = trim($_POST['new_password'] ?? '');

    $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = ?");
    $stmt->execute([$targetUserId]);
    $u = $stmt->fetch();

    if (!$u) {
        flash('danger', 'User not found.');
        redirect(BASE_URL . '/admin/users.php');
    }

    $newPlain = !empty($manualPass) ? $manualPass : ('SV@' . bin2hex(random_bytes(4)));
    $newHash  = password_hash($newPlain, PASSWORD_BCRYPT);

    $upd = $pdo->prepare("UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?");
    $upd->execute([$newHash, $targetUserId]);

    log_activity('PASSWORD_RESET', "Admin reset password for user ID {$targetUserId} ({$u['name']})");

    flash('success', "Password for {$u['name']} has been reset to: <strong>" . h($newPlain) . "</strong>. Please provide this temporary credential to the user.");
    redirect(BASE_URL . '/admin/users.php');
}

// ═══════════════════════════════════════════════════════════════════════════
// POST ACTION 4: LINK PARENT TO STUDENT DIRECTLY
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'link_parent_student') {
    verify_csrf();

    $parentId  = filter_input(INPUT_POST, 'parent_id', FILTER_VALIDATE_INT);
    $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);

    if ($parentId && $studentId) {
        $ins = $pdo->prepare("INSERT IGNORE INTO parent_student (parent_id, student_id) VALUES (?, ?)");
        $ins->execute([$parentId, $studentId]);
        log_activity('LINK_PARENT_STUDENT', "Linked parent ID {$parentId} to student ID {$studentId}");
        flash('success', 'Student successfully linked to parent.');
    }
    redirect(BASE_URL . '/admin/users.php?edit=' . $parentId);
}

// ═══════════════════════════════════════════════════════════════════════════
// GET SEARCH & FILTER QUERY
// ═══════════════════════════════════════════════════════════════════════════
$filterRole    = trim($_GET['role'] ?? '');
$filterClassId = filter_input(INPUT_GET, 'class_id', FILTER_VALIDATE_INT) ?: null;
$filterSearch  = trim($_GET['search'] ?? '');
$editUserId    = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);

$where = [];
$params = [];

if ($filterRole !== '') {
    $where[] = "u.role = ?";
    $params[] = $filterRole;
}
if ($filterClassId) {
    $where[] = "u.class_id = ?";
    $params[] = $filterClassId;
}
if ($filterSearch !== '') {
    $where[] = "(u.name LIKE ? OR u.email LIKE ? OR u.mobile LIKE ? OR u.roll_number LIKE ?)";
    $term = "%{$filterSearch}%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

$stmtUsers = $pdo->prepare("
    SELECT u.*, c.name AS class_name, s.name AS section_name
    FROM users u
    LEFT JOIN classes c ON c.id = u.class_id
    LEFT JOIN sections s ON s.id = u.section_id
    {$whereSql}
    ORDER BY u.created_at DESC
");
$stmtUsers->execute($params);
$usersList = $stmtUsers->fetchAll();

// Edit User Data (if edit requested)
$editUser = null;
$linkedStudents = [];
if ($editUserId) {
    $stE = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stE->execute([$editUserId]);
    $editUser = $stE->fetch();

    if ($editUser && $editUser['role'] === 'parent') {
        $stPs = $pdo->prepare("
            SELECT u.id, u.name, u.roll_number, c.name AS class_name, s.name AS section_name
            FROM parent_student ps
            JOIN users u ON u.id = ps.student_id
            LEFT JOIN classes c ON c.id = u.class_id
            LEFT JOIN sections s ON s.id = u.section_id
            WHERE ps.parent_id = ?
        ");
        $stPs->execute([$editUserId]);
        $linkedStudents = $stPs->fetchAll();
    }
}

// Master lists for dropdowns
$classes = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll();
$sections = $pdo->query("SELECT id, name FROM sections ORDER BY name ASC")->fetchAll();
$allStudents = $pdo->query("
    SELECT u.id, u.name, u.roll_number, c.name AS class_name
    FROM users u
    LEFT JOIN classes c ON c.id = u.class_id
    WHERE u.role = 'student' AND u.is_active = 1
    ORDER BY u.name ASC
")->fetchAll();

$pageTitle = 'User Management';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center mb-4">
    <div class="col-md-7">
        <h3 class="fw-bold mb-0">
            <i class="bi bi-people-fill text-primary me-2"></i>User Management
        </h3>
        <p class="text-muted small mb-0">Create, edit, activate/deactivate accounts and configure role access.</p>
    </div>
    <div class="col-md-5 text-md-end mt-2 mt-md-0">
        <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#userFormCollapse" aria-expanded="<?= $editUser ? 'true' : 'false' ?>">
            <i class="bi bi-person-plus-fill me-1"></i> <?= $editUser ? 'Edit User Form' : 'Add New User' ?>
        </button>
    </div>
</div>

<!-- ═══ ADD / EDIT USER COLLAPSIBLE FORM ═══════════════════════════════════ -->
<div class="collapse <?= $editUser ? 'show' : '' ?> mb-4" id="userFormCollapse">
    <div class="card shadow-sm border-0 border-top border-4 border-primary">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h5 class="fw-bold mb-0">
                <?= $editUser ? '<i class="bi bi-pencil-square text-warning me-2"></i>Edit User: ' . h($editUser['name']) : '<i class="bi bi-person-plus text-primary me-2"></i>Create New User' ?>
            </h5>
            <?php if ($editUser): ?>
                <a href="<?= BASE_URL ?>/admin/users.php" class="btn btn-sm btn-outline-secondary">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <!-- VIVA CONCEPT 7: POST Form with CSRF and VIVA CONCEPT 9: File Upload -->
            <form method="POST" action="<?= BASE_URL ?>/admin/users.php" enctype="multipart/form-data">
                <?= csrf_token() ?>
                <input type="hidden" name="action" value="<?= $editUser ? 'update_user' : 'create_user' ?>">
                <?php if ($editUser): ?>
                    <input type="hidden" name="user_id" value="<?= (int)$editUser['id'] ?>">
                <?php endif; ?>

                <div class="row g-3">
                    <!-- Full Name -->
                    <div class="col-md-4">
                        <label class="form-label fw-semibold small">Full Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" placeholder="e.g. Rahul Patil" value="<?= h($editUser['name'] ?? '') ?>" required>
                    </div>

                    <!-- Role -->
                    <div class="col-md-3">
                        <label class="form-label fw-semibold small">Role <span class="text-danger">*</span></label>
                        <select name="role" id="userRoleSelect" class="form-select" required>
                            <option value="">-- Select Role --</option>
                            <?php foreach (['student', 'parent', 'teacher', 'principal', 'admin'] as $r): ?>
                                <option value="<?= $r ?>" <?= ($editUser['role'] ?? '') === $r ? 'selected' : '' ?>>
                                    <?= ucfirst($r) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Email -->
                    <div class="col-md-5">
                        <label class="form-label fw-semibold small">Email Address</label>
                        <input type="email" name="email" class="form-control" placeholder="user@shrinathvidyalay.edu.in" value="<?= h($editUser['email'] ?? '') ?>">
                    </div>

                    <!-- Mobile -->
                    <div class="col-md-3">
                        <label class="form-label fw-semibold small">Mobile (10 Digits)</label>
                        <input type="text" name="mobile" class="form-control" maxlength="10" placeholder="9876543210" value="<?= h($editUser['mobile'] ?? '') ?>">
                    </div>

                    <!-- Roll Number (Students) -->
                    <div class="col-md-3" id="rollNumberGroup">
                        <label class="form-label fw-semibold small">Roll Number</label>
                        <input type="text" name="roll_number" class="form-control" placeholder="e.g. 10A24" value="<?= h($editUser['roll_number'] ?? '') ?>">
                    </div>

                    <!-- Class -->
                    <div class="col-md-3" id="classGroup">
                        <label class="form-label fw-semibold small">Class</label>
                        <select name="class_id" class="form-select">
                            <option value="">-- None --</option>
                            <?php foreach ($classes as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= ((int)($editUser['class_id'] ?? 0) === (int)$c['id']) ? 'selected' : '' ?>>
                                    <?= h($c['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Section -->
                    <div class="col-md-3" id="sectionGroup">
                        <label class="form-label fw-semibold small">Section</label>
                        <select name="section_id" class="form-select">
                            <option value="">-- None --</option>
                            <?php foreach ($sections as $s): ?>
                                <option value="<?= (int)$s['id'] ?>" <?= ((int)($editUser['section_id'] ?? 0) === (int)$s['id']) ? 'selected' : '' ?>>
                                    <?= h($s['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Password Section (Only for New Users) -->
                    <?php if (!$editUser): ?>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Password (Set or Auto-generate)</label>
                            <input type="password" name="password" class="form-control" placeholder="Leave empty for auto-generated password">
                            <div class="form-check mt-1">
                                <input class="form-check-input" type="checkbox" name="auto_generate_password" id="chkAutoPass" value="1" checked>
                                <label class="form-check-label small text-muted" for="chkAutoPass">
                                    Auto-generate strong password (shown after creation)
                                </label>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Profile Photo (VIVA CONCEPT 9) -->
                    <div class="col-md-6">
                        <label class="form-label fw-semibold small">Profile Photo (Max 2MB, JPG/PNG)</label>
                        <input type="file" name="profile_photo" class="form-control" accept="image/jpeg,image/png">
                        <?php if (!empty($editUser['profile_photo'])): ?>
                            <small class="text-muted d-block mt-1">
                                Current photo: <code><?= h($editUser['profile_photo']) ?></code>
                            </small>
                        <?php endif; ?>
                    </div>

                    <!-- Parent Link Student Section -->
                    <div class="col-12" id="parentStudentGroup" style="display: none;">
                        <div class="p-3 bg-light rounded-3">
                            <label class="form-label fw-semibold small d-block">Link Student(s) to this Parent:</label>
                            <select name="student_ids[]" class="form-select" multiple size="4">
                                <?php foreach ($allStudents as $stu): ?>
                                    <option value="<?= (int)$stu['id'] ?>">
                                        <?= h($stu['name']) ?> (Roll: <?= h($stu['roll_number'] ?? 'N/A') ?>, <?= h($stu['class_name'] ?? '') ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">Hold Ctrl (Windows) / Cmd (Mac) to select multiple students.</small>
                        </div>
                    </div>
                </div>

                <div class="mt-4 text-end">
                    <button type="submit" class="btn btn-primary px-4 fw-bold">
                        <i class="bi bi-save me-1"></i> <?= $editUser ? 'Save User Updates' : 'Create User Account' ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══ SEARCH & FILTER BAR ════════════════════════════════════════════════ -->
<div class="card mb-4 shadow-sm border-0">
    <div class="card-body bg-light rounded-3">
        <form method="GET" action="<?= BASE_URL ?>/admin/users.php" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label small fw-semibold text-muted">Search Name, Email, Mobile or Roll No</label>
                <input type="text" name="search" class="form-control" placeholder="Search..." value="<?= h($filterSearch) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold text-muted">Role Filter</label>
                <select name="role" class="form-select">
                    <option value="">All Roles</option>
                    <?php foreach (['student', 'parent', 'teacher', 'principal', 'admin'] as $r): ?>
                        <option value="<?= $r ?>" <?= $filterRole === $r ? 'selected' : '' ?>><?= ucfirst($r) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold text-muted">Class</label>
                <select name="class_id" class="form-select">
                    <option value="">All Classes</option>
                    <?php foreach ($classes as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $filterClassId === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-primary w-100"><i class="bi bi-funnel-fill"></i> Filter</button>
                <a href="<?= BASE_URL ?>/admin/users.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i></a>
            </div>
        </form>
    </div>
</div>

<!-- ═══ USERS DATA TABLE ═══════════════════════════════════════════════════ -->
<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>User</th>
                        <th>Role</th>
                        <th>Contact</th>
                        <th>Class / Roll</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($usersList)): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted py-5">
                                <i class="bi bi-people fs-1 d-block mb-2"></i>
                                No users found matching query.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($usersList as $u): ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <?php if (!empty($u['profile_photo'])): ?>
                                            <img src="<?= BASE_URL ?>/uploads/avatars/<?= h($u['profile_photo']) ?>" class="rounded-circle me-2" style="width: 36px; height: 36px; object-fit: cover;" alt="Avatar">
                                        <?php else: ?>
                                            <div class="rounded-circle bg-secondary text-white d-flex align-items-center justify-content-center me-2" style="width: 36px; height: 36px; font-size: 14px;">
                                                <?= strtoupper(substr($u['name'], 0, 1)) ?>
                                            </div>
                                        <?php endif; ?>
                                        <div>
                                            <span class="fw-bold d-block"><?= h($u['name']) ?></span>
                                            <small class="text-muted">ID: #<?= (int)$u['id'] ?></small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php 
                                    $roleBadge = [
                                        'student'   => 'primary',
                                        'parent'    => 'success',
                                        'teacher'   => 'warning',
                                        'principal' => 'info',
                                        'admin'     => 'danger'
                                    ][$u['role']] ?? 'secondary';
                                    ?>
                                    <span class="badge bg-<?= $roleBadge ?>"><?= h(ucfirst($u['role'])) ?></span>
                                </td>
                                <td>
                                    <small class="d-block"><?= h($u['email'] ?? '—') ?></small>
                                    <small class="text-muted"><?= h($u['mobile'] ?? '—') ?></small>
                                </td>
                                <td>
                                    <?php if ($u['role'] === 'student'): ?>
                                        <span class="fw-semibold"><?= h($u['class_name'] ?? 'Class') ?> <?= h($u['section_name'] ?? '') ?></span>
                                        <small class="text-muted d-block">Roll: <?= h($u['roll_number'] ?? '—') ?></small>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ((int)$u['is_active'] === 1): ?>
                                        <span class="badge bg-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td><small class="text-muted"><?= date('d M Y', strtotime($u['created_at'])) ?></small></td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm">
                                        <!-- Edit Button -->
                                        <a href="<?= BASE_URL ?>/admin/users.php?edit=<?= (int)$u['id'] ?>" class="btn btn-outline-primary" title="Edit User">
                                            <i class="bi bi-pencil"></i>
                                        </a>

                                        <!-- Reset Password Button / Modal Trigger -->
                                        <button type="button" class="btn btn-outline-warning" data-bs-toggle="modal" data-bs-target="#resetModal<?= (int)$u['id'] ?>" title="Reset Password">
                                            <i class="bi bi-key"></i>
                                        </button>

                                        <!-- Activate/Deactivate Toggle -->
                                        <?php if ((int)$u['id'] !== $currentAdminId): ?>
                                            <form method="POST" action="<?= BASE_URL ?>/admin/users.php" class="d-inline" onsubmit="return confirm('Change active status for <?= h(addslashes($u['name'])) ?>?');">
                                                <?= csrf_token() ?>
                                                <input type="hidden" name="action" value="toggle_status">
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="btn btn-outline-<?= (int)$u['is_active'] === 1 ? 'danger' : 'success' ?>" title="<?= (int)$u['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>">
                                                    <i class="bi bi-power"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Reset Password Modal -->
                                    <div class="modal fade text-start" id="resetModal<?= (int)$u['id'] ?>" tabindex="-1">
                                        <div class="modal-dialog modal-dialog-centered">
                                            <div class="modal-content">
                                                <form method="POST" action="<?= BASE_URL ?>/admin/users.php">
                                                    <?= csrf_token() ?>
                                                    <input type="hidden" name="action" value="reset_password">
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title fw-bold">Reset Password: <?= h($u['name']) ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <p class="small text-muted">
                                                            Enter a new password or leave blank to automatically generate a secure random password.
                                                        </p>
                                                        <div class="mb-3">
                                                            <label class="form-label small fw-semibold">New Password (Optional)</label>
                                                            <input type="password" name="new_password" class="form-control" placeholder="Leave blank for auto-generate">
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                        <button type="submit" class="btn btn-warning fw-bold">Reset Password</button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
// Dynamic Role Fields Toggle
const roleSelect = document.getElementById('userRoleSelect');
const rollGroup = document.getElementById('rollNumberGroup');
const parentGroup = document.getElementById('parentStudentGroup');

function toggleRoleFields() {
    if (!roleSelect) return;
    const role = roleSelect.value;
    if (parentGroup) {
        parentGroup.style.display = (role === 'parent') ? 'block' : 'none';
    }
}
roleSelect?.addEventListener('change', toggleRoleFields);
toggleRoleFields();
</script>

<?php
require_once __DIR__ . '/../includes/footer.php';
