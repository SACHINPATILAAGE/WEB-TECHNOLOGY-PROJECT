<?php
/**
 * includes/biometric_nav.php
 * Shared header tabs for the Biometric Attendance Management module.
 */
$bioActive = $bioActive ?? 'dashboard';
?>
<div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4 pb-3 border-bottom">
    <div>
        <h2 class="fw-bold mb-1">
            <i class="bi bi-fingerprint text-primary me-2"></i>Biometric Attendance Management
        </h2>
        <p class="text-muted mb-0">
            Import biometric fingerprint logs, review consolidated IN/OUT timings, and monitor school-wide attendance.
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?= BASE_URL ?>/admin/biometric_import.php" class="btn btn-primary">
            <i class="bi bi-cloud-arrow-up me-1"></i> Upload Attendance File
        </a>
        <a href="<?= BASE_URL ?>/admin/biometric_template.php" class="btn btn-outline-success">
            <i class="bi bi-file-earmark-excel me-1"></i> Sample Template
        </a>
    </div>
</div>

<ul class="nav nav-pills flex-wrap gap-2 mb-4 bg-body-tertiary p-2 rounded-4 border">
    <li class="nav-item">
        <a class="nav-link <?= $bioActive === 'dashboard' ? 'active' : '' ?>" href="<?= BASE_URL ?>/admin/biometric_attendance.php">
            <i class="bi bi-speedometer2 me-1"></i> Dashboard
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $bioActive === 'import' ? 'active' : '' ?>" href="<?= BASE_URL ?>/admin/biometric_import.php">
            <i class="bi bi-file-earmark-arrow-up me-1"></i> Import &amp; History
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $bioActive === 'reports' ? 'active' : '' ?>" href="<?= BASE_URL ?>/admin/biometric_reports.php">
            <i class="bi bi-bar-chart-line me-1"></i> Attendance Reports
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $bioActive === 'students' ? 'active' : '' ?>" href="<?= BASE_URL ?>/admin/biometric_students.php">
            <i class="bi bi-person-vcard me-1"></i> ID Mapping &amp; Settings
        </a>
    </li>
</ul>
