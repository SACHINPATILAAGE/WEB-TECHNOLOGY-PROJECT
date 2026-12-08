<?php
/**
 * includes/sidebar_menu.php
 * Shared sidebar menu items rendered inside desktop sidebar & mobile offcanvas.
 */
$currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
$currentDir    = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$role          = $_SESSION['role'] ?? '';

$isActive = static function (string $file, ?string $dir = null) use ($currentScript, $currentDir): string {
    if ($currentScript !== $file) {
        return '';
    }
    if ($dir !== null && $currentDir !== $dir) {
        return '';
    }
    return 'active';
};
$isBioSection = str_starts_with($currentScript, 'biometric_');
?>
<ul class="nav flex-column gap-1 sidebar-nav">
    <?php if ($role === 'student'): ?>
        <li class="sidebar-heading">Student Portal</li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('dashboard.php', 'student') ?>" href="<?= BASE_URL ?>/student/dashboard.php">
                <i class="bi bi-house-door"></i> Dashboard
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('submit_grievance.php', 'student') ?>" href="<?= BASE_URL ?>/student/submit_grievance.php">
                <i class="bi bi-megaphone"></i> Submit Complaint
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('my_grievances.php', 'student') ?>" href="<?= BASE_URL ?>/student/my_grievances.php">
                <i class="bi bi-list-check"></i> My Complaints
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('homework.php', 'student') ?>" href="<?= BASE_URL ?>/student/homework.php">
                <i class="bi bi-book"></i> Homework &amp; Notes
            </a>
        </li>

    <?php elseif ($role === 'parent'): ?>
        <li class="sidebar-heading">Parent Portal</li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('dashboard.php', 'parent') ?>" href="<?= BASE_URL ?>/parent/dashboard.php">
                <i class="bi bi-house-door"></i> Dashboard
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('submit_grievance.php', 'parent') ?>" href="<?= BASE_URL ?>/parent/submit_grievance.php">
                <i class="bi bi-megaphone"></i> Submit Complaint
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('children.php', 'parent') ?>" href="<?= BASE_URL ?>/parent/children.php">
                <i class="bi bi-people"></i> My Children
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('grievances.php', 'parent') ?>" href="<?= BASE_URL ?>/parent/grievances.php">
                <i class="bi bi-list-check"></i> Child Complaints
            </a>
        </li>

    <?php elseif ($role === 'teacher'): ?>
        <li class="sidebar-heading">Teacher Workspace</li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('dashboard.php', 'teacher') ?>" href="<?= BASE_URL ?>/teacher/dashboard.php">
                <i class="bi bi-house-door"></i> Dashboard
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('grievances.php', 'teacher') ?>" href="<?= BASE_URL ?>/teacher/grievances.php">
                <i class="bi bi-inbox"></i> Grievances
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('enter_complaint.php', 'teacher') ?>" href="<?= BASE_URL ?>/teacher/enter_complaint.php">
                <i class="bi bi-pencil-square"></i> Enter Complaint
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('homework.php', 'teacher') ?>" href="<?= BASE_URL ?>/teacher/homework.php">
                <i class="bi bi-journal-plus"></i> Homework / Notes
            </a>
        </li>

        <li class="sidebar-heading mt-2">Attendance</li>
        <li class="nav-item">
            <a class="nav-link <?= $isBioSection ? 'active' : '' ?>" href="<?= BASE_URL ?>/admin/biometric_attendance.php">
                <i class="bi bi-fingerprint"></i> Biometric Attendance
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link sidebar-sublink <?= $isActive('biometric_import.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/biometric_import.php">
                <i class="bi bi-cloud-arrow-up"></i> Upload &amp; Import
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link sidebar-sublink <?= $isActive('biometric_reports.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/biometric_reports.php">
                <i class="bi bi-bar-chart-line"></i> Reports &amp; Export
            </a>
        </li>

    <?php elseif (in_array($role, ['principal', 'admin'], true)): ?>
        <li class="sidebar-heading">Administration</li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('dashboard.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/dashboard.php">
                <i class="bi bi-speedometer2"></i> Dashboard
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('grievances.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/grievances.php">
                <i class="bi bi-clipboard2-check"></i> Grievances
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('reports.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/reports.php">
                <i class="bi bi-pie-chart"></i> Grievance Reports
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('notifications.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/notifications.php">
                <i class="bi bi-send"></i> Broadcast
            </a>
        </li>

        <li class="sidebar-heading mt-2">Attendance Module</li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('biometric_attendance.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/biometric_attendance.php">
                <i class="bi bi-fingerprint"></i> Biometric Attendance
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link sidebar-sublink <?= $isActive('biometric_import.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/biometric_import.php">
                <i class="bi bi-cloud-arrow-up"></i> Upload &amp; Import
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link sidebar-sublink <?= $isActive('biometric_reports.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/biometric_reports.php">
                <i class="bi bi-bar-chart-line"></i> Attendance Reports
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link sidebar-sublink <?= $isActive('biometric_students.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/biometric_students.php">
                <i class="bi bi-person-vcard"></i> ID Mapping &amp; Rules
            </a>
        </li>

        <li class="sidebar-heading mt-2">System Management</li>
        <?php if ($role === 'admin'): ?>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('users.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/users.php">
                <i class="bi bi-people"></i> Users
            </a>
        </li>
        <?php endif; ?>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('classes.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/classes.php">
                <i class="bi bi-buildings"></i> Classes &amp; Divs
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('categories.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/categories.php">
                <i class="bi bi-tags"></i> Categories
            </a>
        </li>
        <?php if ($role === 'admin'): ?>
        <li class="nav-item">
            <a class="nav-link <?= $isActive('activity_log.php', 'admin') ?>" href="<?= BASE_URL ?>/admin/activity_log.php">
                <i class="bi bi-journal-text"></i> Activity Logs
            </a>
        </li>
        <?php endif; ?>
    <?php endif; ?>

    <li class="sidebar-heading mt-2">Account</li>
    <li class="nav-item">
        <a class="nav-link <?= $isActive('notifications.php') && $currentDir !== 'admin' ? 'active' : '' ?>" href="<?= BASE_URL ?>/notifications.php">
            <i class="bi bi-bell"></i> Notifications
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $isActive('profile.php') ?>" href="<?= BASE_URL ?>/profile.php">
            <i class="bi bi-person-gear"></i> Profile
        </a>
    </li>
</ul>
