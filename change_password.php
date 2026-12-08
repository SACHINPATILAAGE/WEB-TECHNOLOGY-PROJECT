<?php
/**
 * change_password.php
 * Authenticated Password Update Screen
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : auth.php, header.php, footer.php
 *  2 – Database (PDO)   : Prepared queries for password hash update
 *  3 – Session          : $_SESSION['user_id'] identifies logged-in user
 *  5 – GET vs POST      : POST handles password updates securely
 *  6 – Encryption       : password_verify() to test old password, password_hash() for new
 *  7 – Validation       : Password complexity regex + CSRF token
 *  8 – Authorization    : require_login() protects access
 * 10 – Logging          : log_activity() on password change
 */

require_once __DIR__ . '/includes/auth.php';

// ─── VIVA CONCEPT 8 (Authorization Check) ───────────────────────────────────
require_login();

$error = '';
$user = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ─── VIVA CONCEPT 7 (CSRF Protection) ───────────────────────────────────
    verify_csrf();

    $oldPassword     = $_POST['old_password'] ?? '';
    $newPassword     = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    // ─── VIVA CONCEPT 7 (Server-side Form Validation) ───────────────────────
    if ($oldPassword === '' || $newPassword === '' || $confirmPassword === '') {
        $error = 'Please fill out all fields.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'New password and confirmation password do not match.';
    } elseif ($oldPassword === $newPassword) {
        $error = 'Your new password cannot be the same as your old password.';
    } else {
        // Fetch current password hash from database
        $pdo = db();
        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $currentHash = $stmt->fetchColumn();

        // ─── VIVA CONCEPT 6 (password_verify) ───────────────────────────────
        if (!$currentHash || !password_verify($oldPassword, $currentHash)) {
            $error = 'The current (old) password you entered is incorrect.';
            log_activity('PASSWORD_CHANGE_FAIL', 'Incorrect old password entered');
        } else {
            // Validate password complexity
            $lengthCheck    = strlen($newPassword) >= 8;
            $uppercaseCheck = preg_match('/[A-Z]/', $newPassword);
            $lowercaseCheck = preg_match('/[a-z]/', $newPassword);
            $numberCheck    = preg_match('/[0-9]/', $newPassword);

            if (!$lengthCheck || !$uppercaseCheck || !$lowercaseCheck || !$numberCheck) {
                $error = 'New password must be at least 8 characters long and contain at least one uppercase letter (A-Z), one lowercase letter (a-z), and one number (0-9).';
            } else {
                // ─── VIVA CONCEPT 6 (password_hash with bcrypt) ─────────────
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

                $updateStmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
                $updateStmt->execute([$newHash, $_SESSION['user_id']]);

                // Clear any stored remember tokens for security
                $delTokens = $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?");
                $delTokens->execute([$_SESSION['user_id']]);

                // ─── VIVA CONCEPT 10 (Audit Log) ────────────────────────────
                log_activity('PASSWORD_CHANGED', 'User updated password successfully');

                flash('success', 'Your password has been successfully updated.');
                redirect(BASE_URL . '/profile.php');
            }
        }
    }
}

$pageTitle = 'Change Password';
require_once __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center my-4">
    <div class="col-md-8 col-lg-6 col-xl-5">

        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-header bg-primary text-white py-3 rounded-top-4 border-0">
                <div class="d-flex align-items-center">
                    <i class="bi bi-key-fill fs-4 me-2"></i>
                    <div>
                        <h5 class="mb-0 fw-bold">Change Password</h5>
                        <small class="text-white-50">Update credentials for <?= h($user['name'] ?? 'Account') ?></small>
                    </div>
                </div>
            </div>

            <div class="card-body p-4">

                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= h($error) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <form action="<?= BASE_URL ?>/change_password.php" method="POST" class="needs-validation" novalidate>
                    <?= csrf_token() ?>

                    <!-- Current Password -->
                    <div class="mb-3">
                        <label for="old_password" class="form-label fw-semibold">
                            Current Password
                        </label>
                        <input type="password"
                               class="form-control form-control-lg"
                               id="old_password"
                               name="old_password"
                               required
                               autocomplete="current-password">
                        <div class="invalid-feedback">
                            Please enter your current password.
                        </div>
                    </div>

                    <hr class="my-4">

                    <!-- New Password -->
                    <div class="mb-3">
                        <label for="new_password" class="form-label fw-semibold">
                            New Password
                        </label>
                        <input type="password"
                               class="form-control form-control-lg"
                               id="new_password"
                               name="new_password"
                               required
                               autocomplete="new-password">
                        <div class="form-text text-muted small">
                            Must be at least 8 characters, containing uppercase, lowercase, and numbers.
                        </div>
                    </div>

                    <!-- Confirm New Password -->
                    <div class="mb-4">
                        <label for="confirm_password" class="form-label fw-semibold">
                            Confirm New Password
                        </label>
                        <input type="password"
                               class="form-control form-control-lg"
                               id="confirm_password"
                               name="confirm_password"
                               required
                               autocomplete="new-password">
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary btn-lg fw-bold py-3 shadow-sm">
                            <i class="bi bi-check2-circle me-1"></i> Update Password
                        </button>
                        <a href="<?= BASE_URL ?>/profile.php" class="btn btn-outline-secondary py-2">
                            Cancel
                        </a>
                    </div>
                </form>
            </div>
        </div>

    </div>
</div>

<script>
(function () {
    'use strict';
    const form = document.querySelector('.needs-validation');
    form.addEventListener('submit', function (event) {
        if (!form.checkValidity()) {
            event.preventDefault();
            event.stopPropagation();
        }
        form.classList.add('was-validated');
    }, false);
})();
</script>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
