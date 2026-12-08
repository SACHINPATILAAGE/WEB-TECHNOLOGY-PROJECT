<?php
/**
 * index.php
 * Landing Page for School Grievance and Communication System
 * Shrinath Vidyalay, Tarangphal
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : header.php, footer.php, auth.php reused
 *  3 – Session          : is_logged_in() checks active session
 *  8 – Auth / Authz     : Role-based redirection to dashboards
 *  7 – Bootstrap UI     : Responsive UI, big student-friendly cards and buttons
 */

require_once __DIR__ . '/includes/auth.php';

// ─── VIVA CONCEPT 8 (Authorization / Redirection) ──────────────────────────
// If already authenticated, redirect immediately to the role-based dashboard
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
            redirect(BASE_URL . '/login.php');
    }
}

$pageTitle = 'Welcome';
require_once __DIR__ . '/includes/header.php';
?>

<!-- ═══ HERO BANNER SECTION ════════════════════════════════════════════════ -->
<div class="row justify-content-center my-4">
    <div class="col-lg-10 col-xl-9">
        <div class="p-5 text-center bg-body-tertiary rounded-4 shadow-sm border">
            <div class="mb-3">
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-2 fs-6 rounded-pill">
                    <i class="bi bi-mortarboard-fill me-1"></i> Shrinath Shikshan Sanstha
                </span>
            </div>
            <h1 class="display-5 fw-bold text-primary mb-2">Shrinath Vidyalay, Tarangphal</h1>
            <p class="lead text-muted mb-4">
                School Grievance Redressal &amp; Digital Academic Communication Portal.<br>
                Empowering students, parents, and educators with safe, confidential, and timely support.
            </p>
            <div class="d-grid gap-3 d-sm-flex justify-content-sm-center">
                <a href="<?= BASE_URL ?>/login.php" class="btn btn-primary btn-lg px-5 py-3 fw-semibold shadow-sm">
                    <i class="bi bi-box-arrow-in-right me-2"></i> Log In to Portal
                </a>
                <a href="#info-cards" class="btn btn-outline-secondary btn-lg px-4 py-3">
                    <i class="bi bi-info-circle me-1"></i> Explore Features
                </a>
            </div>
            
            <!-- Quick Trust Badges -->
            <div class="row pt-4 mt-4 border-top text-muted small g-3">
                <div class="col-md-4">
                    <i class="bi bi-shield-check text-success fs-5 me-1"></i> 100% Confidential &amp; Safe
                </div>
                <div class="col-md-4">
                    <i class="bi bi-clock-history text-info fs-5 me-1"></i> Guaranteed 7-Day Resolution
                </div>
                <div class="col-md-4">
                    <i class="bi bi-phone text-warning fs-5 me-1"></i> Mobile Friendly Interface
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══ 3 INFO CARDS SECTION ════════════════════════════════════════════════ -->
<div id="info-cards" class="row g-4 my-3 justify-content-center">
    <!-- Card 1: Grievance Redressal -->
    <div class="col-md-6 col-lg-4">
        <div class="card h-100 shadow-sm border-0 border-top border-4 border-primary hover-shadow">
            <div class="card-body p-4 d-flex flex-column">
                <div class="d-flex align-items-center mb-3">
                    <div class="bg-primary text-white rounded-3 p-3 me-3">
                        <i class="bi bi-megaphone-fill fs-3"></i>
                    </div>
                    <div>
                        <h4 class="card-title h5 mb-1 text-primary">Grievance System</h4>
                        <small class="text-muted">Student &amp; Parent Voice</small>
                    </div>
                </div>
                <p class="card-text text-secondary flex-grow-1">
                    Voice your concerns safely. Submit academic, infrastructure, or safety grievances with complete confidentiality or anonymity. Track ticket status in real-time until resolution.
                </p>
                <ul class="list-unstyled small text-muted mb-4">
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Anonymous complaint option</li>
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Automatic escalation in 7 days</li>
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Unique Ticket Tracking ID</li>
                </ul>
                <a href="<?= BASE_URL ?>/login.php" class="btn btn-outline-primary w-100 mt-auto py-2">
                    <i class="bi bi-pencil-square me-1"></i> Submit / Track Grievance
                </a>
            </div>
        </div>
    </div>

    <!-- Card 2: Study at Home -->
    <div class="col-md-6 col-lg-4">
        <div class="card h-100 shadow-sm border-0 border-top border-4 border-success hover-shadow">
            <div class="card-body p-4 d-flex flex-column">
                <div class="d-flex align-items-center mb-3">
                    <div class="bg-success text-white rounded-3 p-3 me-3">
                        <i class="bi bi-book-half fs-3"></i>
                    </div>
                    <div>
                        <h4 class="card-title h5 mb-1 text-success">Study at Home</h4>
                        <small class="text-muted">Homework &amp; Digital Notes</small>
                    </div>
                </div>
                <p class="card-text text-secondary flex-grow-1">
                    Never miss a lesson! Access daily class homework, study materials, question banks, and teacher notices directly from your computer or mobile smartphone.
                </p>
                <ul class="list-unstyled small text-muted mb-4">
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Download verified PDF notes</li>
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Class 5th to 12th curriculum</li>
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Submission deadlines &amp; reminders</li>
                </ul>
                <a href="<?= BASE_URL ?>/login.php" class="btn btn-outline-success w-100 mt-auto py-2">
                    <i class="bi bi-journal-text me-1"></i> View Homework &amp; Notes
                </a>
            </div>
        </div>
    </div>

    <!-- Card 3: Parent Portal -->
    <div class="col-md-6 col-lg-4">
        <div class="card h-100 shadow-sm border-0 border-top border-4 border-warning hover-shadow">
            <div class="card-body p-4 d-flex flex-column">
                <div class="d-flex align-items-center mb-3">
                    <div class="bg-warning text-dark rounded-3 p-3 me-3">
                        <i class="bi bi-people-fill fs-3"></i>
                    </div>
                    <div>
                        <h4 class="card-title h5 mb-1 text-warning-emphasis">Parent Portal</h4>
                        <small class="text-muted">Continuous Communication</small>
                    </div>
                </div>
                <p class="card-text text-secondary flex-grow-1">
                    Parents can directly communicate with teachers, view their ward's academic homework status, and raise feedback or transport/facility concerns.
                </p>
                <ul class="list-unstyled small text-muted mb-4">
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Linked ward monitoring</li>
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Mobile number single login</li>
                    <li><i class="bi bi-check-circle-fill text-success me-1"></i> Instant SMS/Portal alerts</li>
                </ul>
                <a href="<?= BASE_URL ?>/login.php" class="btn btn-outline-warning text-dark w-100 mt-auto py-2">
                    <i class="bi bi-person-badge me-1"></i> Parent Login
                </a>
            </div>
        </div>
    </div>
</div>

<!-- ═══ INVITATION & MOTIVATION CALLOUT ═════════════════════════════════════ -->
<div class="row justify-content-center my-4">
    <div class="col-lg-10 col-xl-9">
        <div class="card bg-primary text-white border-0 shadow-sm rounded-4">
            <div class="card-body p-4 text-center">
                <h4 class="fw-bold mb-2">Need Help or Facing Difficulties in School?</h4>
                <p class="mb-3 text-white-50">
                    Students can submit grievances directly without fear. Principal and teachers monitor every issue regularly.
                </p>
                <a href="<?= BASE_URL ?>/login.php" class="btn btn-light text-primary fw-bold px-4 py-2">
                    <i class="bi bi-arrow-right-circle me-1"></i> Access Your Account Now
                </a>
            </div>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/includes/footer.php';
?>
