<?php
/**
 * login.php
 * Authentication page for School Grievance and Communication System
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : header.php, footer.php, auth.php reused
 *  3 – Session          : login_user() creates session & calls session_regenerate_id()
 *  4 – Cookie           : Remember Me persistent token cookie
 *  5 – GET vs POST      : GET presents login view, POST processes credentials
 *  6 – Encryption       : password_verify() checked inside login_user()
 *  7 – Form Validation  : HTML5 client-side + JS validation + server-side regex & empty checks + CSRF protection
 *  8 – Auth / Authz     : Role discrimination and safe redirection
 * 10 – Logging          : log_activity() on success / failure
 */

require_once __DIR__ . '/includes/auth.php';

// If already logged in, redirect straight to user dashboard
if (is_logged_in()) {
    $role = $_SESSION['role'] ?? '';
    switch ($role) {
        case 'student':
            redirect(BASE_URL . '/student/dashboard.php');
            break;
        case 'parent':
            redirect(BASE_URL . '/parent/dashboard.php');
            break;
        case 'teacher':
            redirect(BASE_URL . '/teacher/dashboard.php');
            break;
        case 'principal':
        case 'admin':
            redirect(BASE_URL . '/admin/dashboard.php');
            break;
        default:
            redirect(BASE_URL . '/index.php');
    }
}

$errorMessage = '';
$identifierValue = '';

// Handle redirect query string reasons (e.g., timeout, login_required)
if (isset($_GET['reason'])) {
    if ($_GET['reason'] === 'timeout') {
        $errorMessage = 'Your session expired due to inactivity. Please log in again.';
    } elseif ($_GET['reason'] === 'login_required') {
        $errorMessage = 'Please sign in to access that protected page.';
    }
}

// ─── VIVA CONCEPT 5 (GET vs POST) ───────────────────────────────────────────
// Form submission must be handled via POST only. Reject GET for credential changes.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ─── VIVA CONCEPT 7 (CSRF Verification) ─────────────────────────────────
    // verify_csrf() verifies the secret token from session against the form post
    verify_csrf();

    // ─── VIVA CONCEPT 7 (Server-side Sanitization & Validation) ─────────────
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';
    $remember   = !empty($_POST['remember_me']);

    $identifierValue = $identifier; // keep in form input on error

    if ($identifier === '') {
        $errorMessage = 'Please enter your Roll Number, Email Address, or Mobile Number.';
    } elseif ($password === '') {
        $errorMessage = 'Please enter your password.';
    } else {
        // ─── VIVA CONCEPT 3, 4, 6 & 8 (Authentication via login_user) ───────────
        $result = login_user($identifier, $password, $remember);

        if ($result['success']) {
            // Authentication succeeded! Set flash message and route to respective dashboard
            flash('success', 'Welcome back, ' . $_SESSION['name'] . '!');

            switch ($result['role']) {
                case 'student':
                    redirect(BASE_URL . '/student/dashboard.php');
                    break;
                case 'parent':
                    redirect(BASE_URL . '/parent/dashboard.php');
                    break;
                case 'teacher':
                    redirect(BASE_URL . '/teacher/dashboard.php');
                    break;
                case 'principal':
                case 'admin':
                    redirect(BASE_URL . '/admin/dashboard.php');
                    break;
                default:
                    redirect(BASE_URL . '/index.php');
            }
        } else {
            $errorMessage = $result['error'] ?? 'Invalid login credentials.';
        }
    }
}

$pageTitle = 'Login';
$loadDevanagariFont = true;
require_once __DIR__ . '/includes/header.php';
?>

<!-- ═══ SHRINATH VIDYALAYA OFFICIAL LETTERHEAD ═════════════════════════════ -->
<div class="mb-4">
    <header class="sv-letterhead">
        <div class="lh-row">
            <div class="left">स्थापना : १९९५<br>शालार्थ वेतन प्रणाली<br>D.D.O. Code : 042501000789</div>
            <div class="motto"><b>योगक्षेमं वहाम्यहम्</b><span>||</span> शिस्त, शिक्षण, संस्कार आणि प्रगती हेच आमचे ध्येय <span>||</span></div>
            <div class="right">एस.एस.सी. कोड : २४.०५.०६९<br>एच.एस.सी. कोड : जे २४.०५.०२२<br>UDISE No. 27300510103</div>
        </div>

        <div class="trust">यशोदिप शिक्षण, खादी ग्रामोद्योग व बहुउद्देशिय प्रतिष्ठान, पिलीव ता. माळशिरस जि. सोलापूर</div>

        <div class="main">
            <div class="logo"><img alt="श्रीनाथ विद्यालय" src="data:image/jpeg;base64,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"></div>
            <div class="title">
                <h1>श्रीनाथ विद्यालय व ज्युनि.कॉलेज ऑफ सायन्स</h1>
                <p>वाघमोडे वस्ती, तरंगफळ, ता.माळशिरस जि. सोलापूर ता. पिन कोड - ४१३ १०७</p>
            </div>
        </div>

        <svg class="swoosh" viewBox="0 0 800 46" preserveAspectRatio="none" aria-hidden="true">
            <path d="M0 22 C160 8 300 14 800 12 L800 17 C300 20 160 15 0 30 Z" fill="#c9622a"/>
            <path d="M0 33 C160 19 300 25 800 24 L800 31 C300 32 160 27 0 40 Z" fill="#2b7a3d"/>
        </svg>

        <div class="officers">
            <div class="off"><div class="role">✲ सचिव ✲</div><div class="nm">श्री. आबासाहेब मुकिंदा शेंडगे</div></div>
            <div class="off"><div class="role">✲ प्राचार्य ✲</div><div class="nm">श्री. शेंडगे संतोषकुमार आबासाहेब</div><small><span>Mo. 9421021859</span><span>(M.A.B.Ed.)</span></small></div>
        </div>
    </header>
</div>

<div class="row justify-content-center my-3">
    <div class="col-md-8 col-lg-6 col-xl-5">

        <!-- Login Card -->
        <div class="card shadow border-0 rounded-4">
            <div class="card-header bg-primary text-white text-center py-4 rounded-top-4 border-0">
                <div class="mb-2">
                    <i class="bi bi-mortarboard-fill display-5"></i>
                </div>
                <h4 class="mb-0 fw-bold">Sign In to Your Account</h4>
                <small class="text-white-50">Shrinath Vidyalay, Tarangphal</small>
            </div>

            <div class="card-body p-4 p-md-5">

                <!-- Error notification alert -->
                <?php if ($errorMessage !== ''): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= h($errorMessage) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- VIVA CONCEPT 5 (GET/POST Form) -->
                <!-- VIVA CONCEPT 7 (Client-side HTML5 & JS validation) -->
                <form action="<?= BASE_URL ?>/login.php" method="POST" id="loginForm" class="needs-validation" novalidate>
                    <!-- VIVA CONCEPT 7 (CSRF Token) -->
                    <?= csrf_token() ?>

                    <!-- Identifier input -->
                    <div class="mb-3">
                        <label for="identifier" class="form-label fw-semibold">
                            <i class="bi bi-person-badge me-1 text-primary"></i> Identifier
                        </label>
                        <input type="text"
                               class="form-control form-control-lg"
                               id="identifier"
                               name="identifier"
                               value="<?= h($identifierValue) ?>"
                               placeholder="Roll Number / Email / Mobile"
                               required
                               autocomplete="username">
                        <!-- Role-based helper text -->
                        <div class="form-text text-muted">
                            <i class="bi bi-info-circle me-1"></i> Students use <strong>Roll Number</strong>, Parents use <strong>Mobile/Email</strong>, Staff use <strong>Email</strong>.
                        </div>
                        <div class="invalid-feedback">
                            Please provide your Roll Number, Email, or Mobile.
                        </div>
                    </div>

                    <!-- Password input -->
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <label for="password" class="form-label fw-semibold mb-0">
                                <i class="bi bi-key me-1 text-primary"></i> Password
                            </label>
                            <a href="<?= BASE_URL ?>/forgot_password.php" class="text-decoration-none small text-primary fw-medium">
                                Forgot Password?
                            </a>
                        </div>
                        <div class="input-group mt-2">
                            <input type="password"
                                   class="form-control form-control-lg"
                                   id="password"
                                   name="password"
                                   placeholder="Enter your password"
                                   required
                                   autocomplete="current-password">
                            <button class="btn btn-outline-secondary" type="button" id="togglePasswordBtn" title="Show / Hide Password">
                                <i class="bi bi-eye" id="toggleEyeIcon"></i>
                            </button>
                            <div class="invalid-feedback">
                                Please enter your password.
                            </div>
                        </div>
                    </div>

                    <!-- VIVA CONCEPT 4 (Cookie: Remember Me) -->
                    <div class="form-check mb-4">
                        <input class="form-check-input" type="checkbox" name="remember_me" value="1" id="rememberMe">
                        <label class="form-check-label text-muted" for="rememberMe">
                            Remember me on this browser (30 days)
                        </label>
                    </div>

                    <!-- Submit Button -->
                    <div class="d-grid mb-3">
                        <button type="submit" class="btn btn-primary btn-lg fw-bold py-3 shadow-sm" id="submitBtn">
                            <i class="bi bi-box-arrow-in-right me-2"></i> Log In
                        </button>
                    </div>
                </form>

            </div>

            <!-- Card footer with hint link -->
            <div class="card-footer bg-light p-3 text-center rounded-bottom-4 border-0">
                <a href="<?= BASE_URL ?>/index.php" class="text-decoration-none text-muted small">
                    <i class="bi bi-house me-1"></i> Back to School Homepage
                </a>
            </div>
        </div>

        <!-- ═══ VIVA DEMO CREDENTIALS ACCORDION HINT BLOCK ═════════════════════ -->
        <div class="card mt-4 border border-info-subtle shadow-sm rounded-3">
            <div class="card-header bg-info-subtle text-info-emphasis fw-bold py-2">
                <i class="bi bi-lightbulb-fill me-1"></i> Viva Examiner Demo Credentials (All Passwords: <code>Demo@1234</code>)
            </div>
            <div class="card-body p-3 small">
                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Role</th>
                                <th>Identifier (Roll/Email/Mobile)</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><span class="badge bg-secondary">Student</span></td>
                                <td><code>2024-7A-001</code></td>
                                <td>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2"
                                            onclick="fillDemo('2024-7A-001', 'Demo@1234')">Fill</button>
                                </td>
                            </tr>
                            <tr>
                                <td><span class="badge bg-warning text-dark">Parent</span></td>
                                <td><code>9876543210</code> / <code>suresh.desai@gmail.com</code></td>
                                <td>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2"
                                            onclick="fillDemo('9876543210', 'Demo@1234')">Fill</button>
                                </td>
                            </tr>
                            <tr>
                                <td><span class="badge bg-success">Teacher</span></td>
                                <td><code>priya.patil@shrinathvidyalay.edu</code></td>
                                <td>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2"
                                            onclick="fillDemo('priya.patil@shrinathvidyalay.edu', 'Demo@1234')">Fill</button>
                                </td>
                            </tr>
                            <tr>
                                <td><span class="badge bg-info text-dark">Principal</span></td>
                                <td><code>principal@shrinathvidyalay.edu</code></td>
                                <td>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2"
                                            onclick="fillDemo('principal@shrinathvidyalay.edu', 'Demo@1234')">Fill</button>
                                </td>
                            </tr>
                            <tr>
                                <td><span class="badge bg-dark">Admin</span></td>
                                <td><code>admin@shrinathvidyalay.edu</code></td>
                                <td>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2"
                                            onclick="fillDemo('admin@shrinathvidyalay.edu', 'Demo@1234')">Fill</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>

<!-- ═══ VIVA CONCEPT 7 (Client-side JavaScript Validation & Demo helper) ════ -->
<script>
// Toggle Password Visibility
document.getElementById('togglePasswordBtn').addEventListener('click', function () {
    const passwordInput = document.getElementById('password');
    const eyeIcon = document.getElementById('toggleEyeIcon');
    if (passwordInput.type === 'password') {
        passwordInput.type = 'text';
        eyeIcon.classList.remove('bi-eye');
        eyeIcon.classList.add('bi-eye-slash');
    } else {
        passwordInput.type = 'password';
        eyeIcon.classList.remove('bi-eye-slash');
        eyeIcon.classList.add('bi-eye');
    }
});

// Quick fill function for Viva examination
function fillDemo(identifier, password) {
    document.getElementById('identifier').value = identifier;
    document.getElementById('password').value = password;
    document.getElementById('loginForm').classList.remove('was-validated');
}

// Bootstrap 5 client-side form validation
(function () {
    'use strict';
    const form = document.getElementById('loginForm');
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
