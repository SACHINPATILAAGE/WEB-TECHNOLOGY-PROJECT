<?php
/**
 * header.php
 * Global HTML header included on every page via require_once.
 *
 * VIVA CONCEPT 1 – PHP Includes:
 * This file is included with require_once so code is written once and reused
 * across all pages (DRY principle – Don't Repeat Yourself).
 */

// auth.php starts the session and checks timeouts
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// ── Read theme cookie ──────────────────────────────────────────────────────
// VIVA CONCEPT 4 – Cookie: remember user's theme preference
$theme = $_COOKIE['sgcs_theme'] ?? 'light';
$darkMode = ($theme === 'dark');
$bodyClass = $darkMode ? 'bg-dark text-light' : '';

$unreadCount = is_logged_in() ? get_unread_count() : 0;
$pageTitle   = $pageTitle ?? APP_NAME;
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="<?= h($theme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($pageTitle) ?> – <?= h(APP_NAME) ?></title>

    <!-- Bootstrap 5 CSS CDN -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"
          rel="stylesheet">
    <!-- Custom CSS -->
    <link href="<?= BASE_URL ?>/assets/css/style.css" rel="stylesheet">
    <?php if (!empty($loadDevanagariFont)): ?>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans+Devanagari:wght@400;500;700;800&display=swap">
    <?php endif; ?>
</head>
<body class="<?= $bodyClass ?>">

<!-- ═══ TOP NAVIGATION BAR ════════════════════════════════════════════════ -->
<nav class="navbar navbar-expand-lg navbar-dark bg-primary shadow-sm">
    <div class="container-fluid">

        <div class="d-flex align-items-center gap-2">
            <?php if (is_logged_in()): ?>
                <button class="btn btn-outline-light btn-sm d-lg-none" type="button"
                        data-bs-toggle="offcanvas" data-bs-target="#mobileSidebar" aria-label="Open menu">
                    <i class="bi bi-layout-sidebar-inset fs-5"></i>
                </button>
            <?php endif; ?>

            <!-- Brand -->
            <a class="navbar-brand fw-bold" href="<?= BASE_URL ?>/index.php">
                <i class="bi bi-mortarboard-fill me-2"></i>
                <?= h(APP_NAME) ?>
            </a>
        </div>

        <!-- Hamburger for mobile -->
        <button class="navbar-toggler" type="button"
                data-bs-toggle="collapse" data-bs-target="#mainNav">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-2">

                <?php if (is_logged_in()): ?>
                    <?php $role = $_SESSION['role']; ?>

                    <!-- Role-specific navigation links -->
                    <?php if ($role === 'student'): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/student/dashboard.php">
                                <i class="bi bi-house-door"></i> Dashboard
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/student/submit_grievance.php">
                                <i class="bi bi-megaphone"></i> Submit Complaint
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/student/my_grievances.php">
                                <i class="bi bi-list-check"></i> My Complaints
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/student/homework.php">
                                <i class="bi bi-book"></i> Homework
                            </a>
                        </li>

                    <?php elseif ($role === 'parent'): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/parent/dashboard.php">
                                <i class="bi bi-house-door"></i> Dashboard
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/parent/submit_grievance.php">
                                <i class="bi bi-megaphone"></i> Submit Complaint
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/parent/children.php">
                                <i class="bi bi-people"></i> My Children
                            </a>
                        </li>

                    <?php elseif ($role === 'teacher'): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/teacher/dashboard.php">
                                <i class="bi bi-house-door"></i> Dashboard
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/teacher/grievances.php">
                                <i class="bi bi-inbox"></i> Grievances
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/teacher/homework.php">
                                <i class="bi bi-journal-plus"></i> Homework/Notes
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/admin/biometric_attendance.php">
                                <i class="bi bi-fingerprint"></i> Biometric Attendance
                            </a>
                        </li>

                    <?php elseif (in_array($role, ['principal','admin'])): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/admin/dashboard.php">
                                <i class="bi bi-speedometer2"></i> Dashboard
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/admin/grievances.php">
                                <i class="bi bi-clipboard2-check"></i> Grievances
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/admin/biometric_attendance.php">
                                <i class="bi bi-fingerprint"></i> Biometric Attendance
                            </a>
                        </li>
                        <?php if ($role === 'admin'): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/admin/users.php">
                                <i class="bi bi-people"></i> Users
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?= BASE_URL ?>/admin/activity_log.php">
                                <i class="bi bi-journal-text"></i> Logs
                            </a>
                        </li>
                        <?php endif; ?>
                    <?php endif; ?>

                    <!-- Notification Bell -->
                    <li class="nav-item">
                        <a class="nav-link position-relative" href="<?= BASE_URL ?>/notifications.php">
                            <i class="bi bi-bell fs-5"></i>
                            <?php if ($unreadCount > 0): ?>
                                <span class="position-absolute top-0 start-100 translate-middle
                                             badge rounded-pill bg-danger">
                                    <?= $unreadCount > 9 ? '9+' : $unreadCount ?>
                                </span>
                            <?php endif; ?>
                        </a>
                    </li>

                    <!-- User dropdown -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown">
                            <i class="bi bi-person-circle"></i>
                            <?= h($_SESSION['name']) ?>
                            <span class="badge bg-warning text-dark ms-1">
                                <?= h(ucfirst($_SESSION['role'])) ?>
                            </span>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li>
                                <a class="dropdown-item" href="<?= BASE_URL ?>/profile.php">
                                    <i class="bi bi-person-gear"></i> Profile
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item" href="<?= BASE_URL ?>/change_password.php">
                                    <i class="bi bi-key"></i> Change Password
                                </a>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <!-- Theme Toggle -->
                            <li>
                                <a class="dropdown-item" href="#" onclick="toggleTheme(); return false;">
                                    <i class="bi bi-circle-half"></i> Toggle Theme
                                </a>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <a class="dropdown-item text-danger"
                                   href="<?= BASE_URL ?>/logout.php">
                                    <i class="bi bi-box-arrow-right"></i> Logout
                                </a>
                            </li>
                        </ul>
                    </li>

                <?php else: ?>
                    <!-- Guest links -->
                    <li class="nav-item">
                        <a class="nav-link" href="<?= BASE_URL ?>/login.php">
                            <i class="bi bi-box-arrow-in-right"></i> Login
                        </a>
                    </li>
                <?php endif; ?>

            </ul>
        </div><!-- /.collapse -->
    </div>
</nav>
<!-- ═══ END NAVBAR ═══════════════════════════════════════════════════════════ -->

<?php if (is_logged_in()): ?>
<!-- Mobile Offcanvas Sidebar -->
<div class="offcanvas offcanvas-start d-lg-none" tabindex="-1" id="mobileSidebar" aria-labelledby="mobileSidebarLabel">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title fw-bold" id="mobileSidebarLabel">
            <i class="bi bi-mortarboard-fill text-primary me-2"></i>Menu
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>
    <div class="offcanvas-body">
        <?php include __DIR__ . '/sidebar_menu.php'; ?>
    </div>
</div>

<!-- Desktop App Shell (Sidebar + Main Content) -->
<div class="app-shell d-flex flex-grow-1">
    <aside class="app-sidebar d-none d-lg-block">
        <?php include __DIR__ . '/sidebar_menu.php'; ?>
    </aside>
    <main class="app-main flex-grow-1 py-4">
        <div class="container-fluid px-4">
            <?= show_flash() ?>
<?php else: ?>
<main class="app-main flex-grow-1 py-4">
    <div class="container-fluid px-4">
        <?= show_flash() ?>
<?php endif; ?>
