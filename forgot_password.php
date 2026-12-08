<?php
/**
 * forgot_password.php
 * 3-Step Password Reset Flow with Simulated OTP
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : auth.php, header.php, footer.php
 *  3 – Session          : stores current step and generated OTP securely in $_SESSION
 *  5 – GET vs POST      : multi-step POST forms with CSRF protection
 *  6 – Encryption       : password_hash() for saving new password
 *  7 – Validation       : regex for strong password (uppercase, lowercase, number, min 8 chars)
 * 10 – Logging          : log_activity() on password reset
 */

require_once __DIR__ . '/includes/auth.php';

// If user is already logged in, redirect to change_password.php
if (is_logged_in()) {
    redirect(BASE_URL . '/change_password.php');
}

// Reset password state initialization
if (!isset($_SESSION['reset_step'])) {
    $_SESSION['reset_step'] = 1;
}

// Allow user to cancel or restart flow
if (isset($_GET['action']) && $_GET['action'] === 'restart') {
    unset($_SESSION['reset_step'], $_SESSION['reset_user_id'], $_SESSION['reset_otp'], $_SESSION['reset_identifier'], $_SESSION['reset_otp_time']);
    redirect(BASE_URL . '/forgot_password.php');
}

$error = '';
$info  = '';
$step  = $_SESSION['reset_step'];

// ─── FORM PROCESSING (POST) ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // VIVA CONCEPT 7 – CSRF Verification
    verify_csrf();

    $submittedStep = (int) ($_POST['step'] ?? 1);

    // ── STEP 1: Request OTP by Email or Mobile or Roll Number ──────────────
    if ($submittedStep === 1) {
        $identifier = trim($_POST['identifier'] ?? '');

        if ($identifier === '') {
            $error = 'Please enter your registered Email, Mobile, or Roll Number.';
        } else {
            $pdo = db();
            $stmt = $pdo->prepare(
                "SELECT id, name, email, mobile, roll_number, is_active
                 FROM users
                 WHERE (email = ? OR mobile = ? OR roll_number = ?) AND is_active = 1
                 LIMIT 1"
            );
            $stmt->execute([$identifier, $identifier, $identifier]);
            $user = $stmt->fetch();

            if (!$user) {
                $error = 'No active account found with the given details.';
            } else {
                // Generate a random 6-digit numeric OTP
                $otp = (string) random_int(100000, 999999);

                // Store in session
                $_SESSION['reset_step']       = 2;
                $_SESSION['reset_user_id']    = $user['id'];
                $_SESSION['reset_identifier'] = $identifier;
                $_SESSION['reset_otp']        = $otp;
                $_SESSION['reset_otp_time']    = time();

                log_activity('OTP_GENERATED', 'Password reset OTP generated for: ' . $identifier, $user['id']);

                flash('info', 'A 6-digit verification OTP has been generated for your demo verification.');
                redirect(BASE_URL . '/forgot_password.php');
            }
        }
    }

    // ── STEP 2: Verify 6-digit OTP ─────────────────────────────────────────
    elseif ($submittedStep === 2) {
        $enteredOtp = trim($_POST['otp'] ?? '');
        $storedOtp  = $_SESSION['reset_otp'] ?? '';
        $otpTime    = $_SESSION['reset_otp_time'] ?? 0;

        // Check 10-minute expiry
        if ((time() - $otpTime) > 600) {
            $error = 'OTP has expired. Please restart the reset process.';
            $_SESSION['reset_step'] = 1;
        } elseif ($enteredOtp === '' || $enteredOtp !== $storedOtp) {
            $error = 'Invalid OTP entered. Please check the 6-digit code and try again.';
        } else {
            // OTP validated! Advance to Step 3
            $_SESSION['reset_step'] = 3;
            flash('success', 'OTP verified successfully! Please enter your new password.');
            redirect(BASE_URL . '/forgot_password.php');
        }
    }

    // ── STEP 3: Enter New Password & Update Database ───────────────────────
    elseif ($submittedStep === 3) {
        $newPassword     = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $userId          = $_SESSION['reset_user_id'] ?? null;

        if (!$userId) {
            $error = 'Session expired. Please restart the password reset process.';
            $_SESSION['reset_step'] = 1;
        } elseif ($newPassword === '' || $confirmPassword === '') {
            $error = 'Please fill in both password fields.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'New password and confirmation password do not match.';
        } else {
            // ── VIVA CONCEPT 7 (Strong Password Validation) ────────────────
            // Min 8 characters, at least 1 uppercase letter, 1 lowercase letter, 1 digit
            $lengthCheck    = strlen($newPassword) >= 8;
            $uppercaseCheck = preg_match('/[A-Z]/', $newPassword);
            $lowercaseCheck = preg_match('/[a-z]/', $newPassword);
            $numberCheck    = preg_match('/[0-9]/', $newPassword);

            if (!$lengthCheck || !$uppercaseCheck || !$lowercaseCheck || !$numberCheck) {
                $error = 'Password must be at least 8 characters long and contain at least one uppercase letter (A-Z), one lowercase letter (a-z), and one number (0-9).';
            } else {
                // ── VIVA CONCEPT 6 (Password Hashing with bcrypt) ──────────
                $hashed = password_hash($newPassword, PASSWORD_DEFAULT);

                $pdo = db();
                $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
                $stmt->execute([$hashed, $userId]);

                // Clear any remember tokens so older browser sessions are terminated
                $clearTokens = $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?");
                $clearTokens->execute([$userId]);

                log_activity('PASSWORD_RESET', 'User reset password successfully via OTP', $userId);

                // Clean up session reset variables
                unset(
                    $_SESSION['reset_step'],
                    $_SESSION['reset_user_id'],
                    $_SESSION['reset_otp'],
                    $_SESSION['reset_identifier'],
                    $_SESSION['reset_otp_time']
                );

                flash('success', 'Your password has been reset successfully! You can now log in with your new password.');
                redirect(BASE_URL . '/login.php');
            }
        }
    }
}

// Current active step for rendering
$step = $_SESSION['reset_step'] ?? 1;

$pageTitle = 'Forgot Password';
require_once __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center my-3">
    <div class="col-md-8 col-lg-6 col-xl-5">

        <!-- Forgot Password Card -->
        <div class="card shadow border-0 rounded-4">
            <div class="card-header bg-primary text-white text-center py-4 rounded-top-4 border-0">
                <div class="mb-2">
                    <i class="bi bi-shield-lock-fill display-5"></i>
                </div>
                <h4 class="mb-0 fw-bold">Password Recovery</h4>
                <small class="text-white-50">3-Step Secure Verification Flow</small>
            </div>

            <!-- Step Progress Indicator -->
            <div class="card-body bg-light border-bottom py-3">
                <div class="d-flex justify-content-around text-center small">
                    <div class="<?= $step >= 1 ? 'text-primary fw-bold' : 'text-muted' ?>">
                        <span class="badge <?= $step >= 1 ? 'bg-primary' : 'bg-secondary' ?> rounded-circle me-1">1</span>
                        Verify Account
                    </div>
                    <div class="<?= $step >= 2 ? 'text-primary fw-bold' : 'text-muted' ?>">
                        <span class="badge <?= $step >= 2 ? 'bg-primary' : 'bg-secondary' ?> rounded-circle me-1">2</span>
                        Enter OTP
                    </div>
                    <div class="<?= $step >= 3 ? 'text-primary fw-bold' : 'text-muted' ?>">
                        <span class="badge <?= $step >= 3 ? 'bg-primary' : 'bg-secondary' ?> rounded-circle me-1">3</span>
                        New Password
                    </div>
                </div>
            </div>

            <div class="card-body p-4 p-md-5">

                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= h($error) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <!-- ═══════════════════════════════════════════════════════════
                     STEP 1: Enter Identifier
                     ═══════════════════════════════════════════════════════════ -->
                <?php if ($step === 1): ?>
                    <p class="text-muted small mb-4">
                        Please enter your registered Email, Mobile Number, or Roll Number. We will simulate sending a 6-digit OTP code.
                    </p>

                    <form action="<?= BASE_URL ?>/forgot_password.php" method="POST" class="needs-validation" novalidate>
                        <?= csrf_token() ?>
                        <input type="hidden" name="step" value="1">

                        <div class="mb-3">
                            <label for="identifier" class="form-label fw-semibold">
                                <i class="bi bi-person-badge text-primary me-1"></i> Registered Identifier
                            </label>
                            <input type="text"
                                   class="form-control form-control-lg"
                                   id="identifier"
                                   name="identifier"
                                   placeholder="e.g. 2024-7A-001 or mobile/email"
                                   required>
                            <div class="form-text text-muted">
                                Demo: Try <code>2024-7A-001</code>, <code>9876543210</code>, or <code>priya.patil@shrinathvidyalay.edu</code>
                            </div>
                            <div class="invalid-feedback">
                                Please enter your account identifier.
                            </div>
                        </div>

                        <div class="d-grid mb-3">
                            <button type="submit" class="btn btn-primary btn-lg fw-bold py-3 shadow-sm">
                                Generate OTP <i class="bi bi-arrow-right ms-1"></i>
                            </button>
                        </div>
                    </form>

                <!-- ═══════════════════════════════════════════════════════════
                     STEP 2: Enter OTP
                     ═══════════════════════════════════════════════════════════ -->
                <?php elseif ($step === 2): ?>

                    <!-- Simulated Email / SMS Notification Banner for Demo / Viva -->
                    <div class="alert alert-warning border border-warning-subtle shadow-sm mb-4">
                        <div class="d-flex align-items-center">
                            <i class="bi bi-envelope-paper-fill fs-3 text-warning-emphasis me-3"></i>
                            <div>
                                <h6 class="mb-0 fw-bold">Demo Email / SMS Simulation</h6>
                                <p class="mb-0 small text-muted">
                                    In a live deployment, this OTP is sent via SMTP or SMS gateway. For your Viva evaluation, your generated OTP is:
                                </p>
                                <span class="badge bg-dark fs-5 mt-2 px-3 py-1 font-monospace tracking-wider">
                                    <?= h($_SESSION['reset_otp'] ?? '------') ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <form action="<?= BASE_URL ?>/forgot_password.php" method="POST" class="needs-validation" novalidate>
                        <?= csrf_token() ?>
                        <input type="hidden" name="step" value="2">

                        <div class="mb-3">
                            <label for="otp" class="form-label fw-semibold">
                                <i class="bi bi-shield-check text-primary me-1"></i> Enter 6-Digit OTP
                            </label>
                            <input type="text"
                                   class="form-control form-control-lg text-center font-monospace fs-4"
                                   id="otp"
                                   name="otp"
                                   maxlength="6"
                                   pattern="\d{6}"
                                   placeholder="123456"
                                   required
                                   autocomplete="one-time-code">
                            <div class="invalid-feedback">
                                Please enter exactly 6 numeric digits.
                            </div>
                        </div>

                        <div class="d-grid gap-2 mb-3">
                            <button type="submit" class="btn btn-primary btn-lg fw-bold py-3 shadow-sm">
                                Verify OTP &amp; Proceed <i class="bi bi-check-lg ms-1"></i>
                            </button>
                            <a href="<?= BASE_URL ?>/forgot_password.php?action=restart" class="btn btn-link text-muted btn-sm">
                                Didn't receive it? Restart Verification
                            </a>
                        </div>
                    </form>

                <!-- ═══════════════════════════════════════════════════════════
                     STEP 3: Set New Password
                     ═══════════════════════════════════════════════════════════ -->
                <?php elseif ($step === 3): ?>

                    <p class="text-muted small mb-3">
                        Choose a strong new password that you haven't used recently.
                    </p>

                    <form action="<?= BASE_URL ?>/forgot_password.php" method="POST" id="newPasswordForm" class="needs-validation" novalidate>
                        <?= csrf_token() ?>
                        <input type="hidden" name="step" value="3">

                        <!-- New Password -->
                        <div class="mb-3">
                            <label for="new_password" class="form-label fw-semibold">
                                <i class="bi bi-key text-primary me-1"></i> New Password
                            </label>
                            <input type="password"
                                   class="form-control form-control-lg"
                                   id="new_password"
                                   name="new_password"
                                   required
                                   autocomplete="new-password">
                            <div class="form-text small text-muted">
                                Minimum 8 characters. Must contain: Uppercase (A-Z), Lowercase (a-z), and Number (0-9).
                            </div>
                        </div>

                        <!-- Confirm Password -->
                        <div class="mb-4">
                            <label for="confirm_password" class="form-label fw-semibold">
                                <i class="bi bi-lock text-primary me-1"></i> Confirm New Password
                            </label>
                            <input type="password"
                                   class="form-control form-control-lg"
                                   id="confirm_password"
                                   name="confirm_password"
                                   required
                                   autocomplete="new-password">
                        </div>

                        <div class="d-grid mb-3">
                            <button type="submit" class="btn btn-success btn-lg fw-bold py-3 shadow-sm">
                                <i class="bi bi-shield-lock-fill me-1"></i> Save New Password
                            </button>
                        </div>
                    </form>

                <?php endif; ?>

            </div>

            <div class="card-footer bg-light p-3 text-center rounded-bottom-4 border-0">
                <a href="<?= BASE_URL ?>/login.php" class="text-decoration-none text-muted small">
                    <i class="bi bi-arrow-left me-1"></i> Return to Login
                </a>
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
