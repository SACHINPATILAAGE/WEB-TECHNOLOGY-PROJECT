<?php
/**
 * profile.php
 * Authenticated User Profile Management Screen
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : auth.php, header.php, footer.php
 *  2 – Database (PDO)   : SELECT user info, UPDATE user details, SELECT activity_logs
 *  3 – Session          : $_SESSION['user_id']
 *  5 – GET vs POST      : POST handles profile updates and photo uploads
 *  7 – Form Validation  : Email & mobile validation, XSS prevention with h()
 *  8 – Authorization    : require_login()
 *  9 – File Upload      : Profile picture validation (MIME, size, random name)
 * 10 – Audit Logging    : log_activity() on profile and photo changes
 */

require_once __DIR__ . '/includes/auth.php';

// ─── VIVA CONCEPT 8 (Authorization Check) ───────────────────────────────────
require_login();

$pdo = db();
$userId = $_SESSION['user_id'];
$error = '';
$success = '';

// ─── FORM PROCESSING (POST) ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ─── VIVA CONCEPT 7 (CSRF Protection) ───────────────────────────────────
    verify_csrf();

    $action = $_POST['action'] ?? 'update_profile';

    // ── Update Profile Details ──────────────────────────────────────────────
    if ($action === 'update_profile') {
        $name   = trim($_POST['name'] ?? '');
        $email  = trim($_POST['email'] ?? '');
        $mobile = trim($_POST['mobile'] ?? '');

        // Validation
        if ($name === '') {
            $error = 'Full Name cannot be empty.';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } elseif ($mobile !== '' && !preg_match('/^[0-9]{10}$/', $mobile)) {
            $error = 'Mobile number must be a 10-digit number.';
        } else {
            // Check for email uniqueness among other users
            if ($email !== '') {
                $chkEmail = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
                $chkEmail->execute([$email, $userId]);
                if ($chkEmail->fetch()) {
                    $error = 'This email address is already associated with another account.';
                }
            }

            // Check for mobile uniqueness among other users
            if ($error === '' && $mobile !== '') {
                $chkMobile = $pdo->prepare("SELECT id FROM users WHERE mobile = ? AND id != ?");
                $chkMobile->execute([$mobile, $userId]);
                if ($chkMobile->fetch()) {
                    $error = 'This mobile number is already associated with another account.';
                }
            }

            if ($error === '') {
                // Update in database using PDO prepared statements
                $upd = $pdo->prepare(
                    "UPDATE users 
                     SET name = ?, email = ?, mobile = ?, updated_at = NOW() 
                     WHERE id = ?"
                );
                $upd->execute([
                    $name,
                    $email !== '' ? $email : null,
                    $mobile !== '' ? $mobile : null,
                    $userId
                ]);

                // Update session name for header display
                $_SESSION['name'] = $name;

                // ─── VIVA CONCEPT 10 (Activity Logging) ─────────────────────
                log_activity('PROFILE_UPDATE', 'Updated personal profile details');

                flash('success', 'Profile details updated successfully.');
                redirect(BASE_URL . '/profile.php');
            }
        }
    }

    // ── VIVA CONCEPT 9: Upload Profile Photo ─────────────────────────────────
    elseif ($action === 'upload_photo') {
        if (!isset($_FILES['photo']) || $_FILES['photo']['error'] === UPLOAD_ERR_NO_FILE) {
            $error = 'Please select an image file to upload.';
        } else {
            $file = $_FILES['photo'];

            // 1. PHP error check
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $error = 'Upload failed with error code: ' . $file['error'];
            }
            // 2. MIME type check using finfo
            else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime  = $finfo->file($file['tmp_name']);
                $allowedImageMimes = ['image/jpeg', 'image/png', 'image/webp'];

                if (!in_array($mime, $allowedImageMimes, true)) {
                    $error = 'Only JPG, PNG, and WebP images are allowed for profile photos.';
                }
                // 3. Size check (max 2MB)
                elseif ($file['size'] > MAX_FILE_SIZE) {
                    $error = 'Profile photo cannot exceed 2 MB in size.';
                } else {
                    // Determine safe extension
                    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    $ext = $extMap[$mime] ?? 'jpg';

                    // Prepare destination directory
                    $uploadDir = UPLOAD_DIR . 'profiles/';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }

                    // Random cryptographic filename
                    $newFileName = 'avatar_' . bin2hex(random_bytes(16)) . '.' . $ext;
                    $destPath    = $uploadDir . $newFileName;

                    if (move_uploaded_file($file['tmp_name'], $destPath)) {
                        // Store relative or clean stored filename in database
                        $storedDbValue = 'profiles/' . $newFileName;

                        $updPhoto = $pdo->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
                        $updPhoto->execute([$storedDbValue, $userId]);

                        log_activity('PHOTO_UPLOAD', 'Uploaded new profile photo');

                        flash('success', 'Profile photo updated successfully.');
                        redirect(BASE_URL . '/profile.php');
                    } else {
                        $error = 'Could not save the uploaded photo to storage.';
                    }
                }
            }
        }
    }
}

// Fetch fresh user data
$stmt = $pdo->prepare(
    "SELECT u.*, c.name AS class_name, s.name AS section_name
     FROM users u
     LEFT JOIN classes c ON c.id = u.class_id
     LEFT JOIN sections s ON s.id = u.section_id
     WHERE u.id = ?"
);
$stmt->execute([$userId]);
$user = $stmt->fetch();

// ─── Fetch Recent Activity Logs for this User ──────────────────────────────
// VIVA CONCEPT 10 (Activity Log Display)
$logStmt = $pdo->prepare(
    "SELECT action, details, ip_address, created_at
     FROM activity_logs
     WHERE user_id = ?
     ORDER BY created_at DESC
     LIMIT 8"
);
$logStmt->execute([$userId]);
$recentActivities = $logStmt->fetchAll();

$pageTitle = 'My Profile';
require_once __DIR__ . '/includes/header.php';
?>

<div class="row g-4 my-2">
    <!-- Left Column: Profile Card & Photo -->
    <div class="col-lg-4">
        <div class="card shadow-sm border-0 rounded-4 text-center p-4">
            <div class="mb-3 position-relative d-inline-block mx-auto">
                <?php if (!empty($user['profile_photo'])): ?>
                    <img src="<?= BASE_URL ?>/uploads/<?= h($user['profile_photo']) ?>"
                         alt="Profile Photo"
                         class="rounded-circle img-thumbnail shadow-sm object-fit-cover"
                         style="width: 140px; height: 140px;">
                <?php else: ?>
                    <div class="bg-primary-subtle text-primary rounded-circle d-flex align-items-center justify-content-center mx-auto shadow-sm"
                         style="width: 140px; height: 140px; font-size: 3.5rem;">
                        <i class="bi bi-person-fill"></i>
                    </div>
                <?php endif; ?>
            </div>

            <h4 class="fw-bold mb-1"><?= h($user['name']) ?></h4>
            <div class="mb-2">
                <span class="badge bg-primary px-3 py-2 text-uppercase fs-7">
                    <?= h($user['role']) ?>
                </span>
            </div>

            <?php if (!empty($user['roll_number'])): ?>
                <p class="text-muted small mb-1">
                    <strong>Roll Number:</strong> <?= h($user['roll_number']) ?>
                </p>
            <?php endif; ?>

            <?php if (!empty($user['class_name'])): ?>
                <p class="text-muted small mb-1">
                    <strong>Class:</strong> <?= h($user['class_name']) ?> - <?= h($user['section_name'] ?? 'A') ?>
                </p>
            <?php endif; ?>

            <p class="text-muted small">
                <strong>Member Since:</strong> <?= date('d M Y', strtotime($user['created_at'])) ?>
            </p>

            <hr class="my-3">

            <!-- VIVA CONCEPT 9 (File Upload Form for Profile Picture) -->
            <form action="<?= BASE_URL ?>/profile.php" method="POST" enctype="multipart/form-data" class="text-start">
                <?= csrf_token() ?>
                <input type="hidden" name="action" value="upload_photo">

                <label for="photo" class="form-label fw-semibold small">
                    <i class="bi bi-camera me-1"></i> Change Profile Photo
                </label>
                <div class="input-group mb-2">
                    <input type="file"
                           class="form-control form-control-sm"
                           id="photo"
                           name="photo"
                           accept="image/png, image/jpeg, image/webp"
                           required>
                    <button class="btn btn-outline-primary btn-sm" type="submit">
                        Upload
                    </button>
                </div>
                <div class="form-text text-muted small">
                    Max size: 2 MB (JPG, PNG, WebP)
                </div>
            </form>

            <div class="mt-3">
                <a href="<?= BASE_URL ?>/change_password.php" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="bi bi-key me-1"></i> Change Password
                </a>
            </div>
        </div>
    </div>

    <!-- Right Column: Edit Profile Details & Activity Log -->
    <div class="col-lg-8">
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <?= h($error) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Edit Profile Card -->
        <div class="card shadow-sm border-0 rounded-4 mb-4">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="card-title fw-bold mb-0 text-primary">
                    <i class="bi bi-person-gear me-1"></i> Personal Information
                </h5>
            </div>
            <div class="card-body p-4 pt-1">
                <form action="<?= BASE_URL ?>/profile.php" method="POST" class="needs-validation" novalidate>
                    <?= csrf_token() ?>
                    <input type="hidden" name="action" value="update_profile">

                    <div class="row g-3">
                        <!-- Full Name -->
                        <div class="col-md-12">
                            <label for="name" class="form-label fw-semibold">Full Name</label>
                            <input type="text"
                                   class="form-control"
                                   id="name"
                                   name="name"
                                   value="<?= h($user['name']) ?>"
                                   required>
                            <div class="invalid-feedback">
                                Please provide your name.
                            </div>
                        </div>

                        <!-- Email Address -->
                        <div class="col-md-6">
                            <label for="email" class="form-label fw-semibold">Email Address</label>
                            <input type="email"
                                   class="form-control"
                                   id="email"
                                   name="email"
                                   value="<?= h($user['email'] ?? '') ?>"
                                   placeholder="name@example.com">
                            <div class="invalid-feedback">
                                Please enter a valid email.
                            </div>
                        </div>

                        <!-- Mobile Number -->
                        <div class="col-md-6">
                            <label for="mobile" class="form-label fw-semibold">Mobile Number</label>
                            <input type="text"
                                   class="form-control"
                                   id="mobile"
                                   name="mobile"
                                   value="<?= h($user['mobile'] ?? '') ?>"
                                   maxlength="10"
                                   pattern="[0-9]{10}"
                                   placeholder="10-digit mobile number">
                            <div class="invalid-feedback">
                                Please enter a 10-digit phone number.
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 text-end">
                        <button type="submit" class="btn btn-primary px-4 fw-semibold shadow-sm">
                            <i class="bi bi-save me-1"></i> Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- VIVA CONCEPT 10: Recent Activity Log Card -->
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                <h5 class="card-title fw-bold mb-0 text-secondary">
                    <i class="bi bi-clock-history me-1"></i> Recent Activity Log
                </h5>
                <span class="badge bg-secondary-subtle text-secondary small">VIVA Concept 10: Audit Log</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light small">
                            <tr>
                                <th class="ps-4">Action</th>
                                <th>Details</th>
                                <th>IP Address</th>
                                <th>Time</th>
                            </tr>
                        </thead>
                        <tbody class="small">
                            <?php if (!empty($recentActivities)): ?>
                                <?php foreach ($recentActivities as $act): ?>
                                    <tr>
                                        <td class="ps-4">
                                            <span class="badge bg-light text-dark border">
                                                <?= h($act['action']) ?>
                                            </span>
                                        </td>
                                        <td class="text-secondary"><?= h($act['details'] ?: '-') ?></td>
                                        <td><code><?= h($act['ip_address'] ?: '-') ?></code></td>
                                        <td class="text-nowrap text-muted"><?= time_ago($act['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted py-4">
                                        No recent activity records found.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>

<script>
(function () {
    'use strict';
    const forms = document.querySelectorAll('.needs-validation');
    Array.from(forms).forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!form.checkValidity()) {
                event.preventDefault();
                event.stopPropagation();
            }
            form.classList.add('was-validated');
        }, false);
    });
})();
</script>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
