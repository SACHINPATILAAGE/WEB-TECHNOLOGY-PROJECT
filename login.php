<?php
/**
 * login.php
 * Split-Screen Authentication Front Page
 * Shrinath Vidyalay & Jr. College of Science, Tarangphal, Tal. Malshiras, Dist. Solapur
 *
 * VIVA CONCEPTS IMPLEMENTED:
 *  1 – PHP Includes     : auth.php & functions.php reused
 *  3 – Session          : login_user() creates session & calls session_regenerate_id()
 *  4 – Cookie           : Remember Me persistent token cookie (30 days)
 *  5 – GET vs POST      : GET presents login view, POST processes credentials
 *  6 – Encryption       : password_verify() checked inside login_user()
 *  7 – Form Validation  : HTML5 client-side + JS validation + server-side checks + CSRF protection
 *  8 – Auth / Authz     : Role discrimination and safe redirection
 * 10 – Logging          : log_activity() on success / failure
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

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

$errorMessage    = '';
$identifierValue = '';
$flashMessage    = flash(); // Retrieve one-time session flash message (e.g., from logout.php)

// Handle redirect query string reasons (e.g., timeout, login_required)
if (isset($_GET['reason'])) {
    if ($_GET['reason'] === 'timeout') {
        $errorMessage = 'Your session expired due to inactivity. Please log in again.';
    } elseif ($_GET['reason'] === 'login_required') {
        $errorMessage = 'Please sign in to access that protected page.';
    }
}

// ─── VIVA CONCEPT 5 (GET vs POST) ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ─── VIVA CONCEPT 7 (CSRF Verification) ─────────────────────────────────
    verify_csrf();

    // ─── VIVA CONCEPT 7 (Server-side Sanitization & Validation) ─────────────
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';
    $remember   = !empty($_POST['remember']) || !empty($_POST['remember_me']);

    $identifierValue = $identifier;

    if ($identifier === '') {
        $errorMessage = 'Please enter your Roll Number, Email Address, or Mobile Number.';
    } elseif ($password === '') {
        $errorMessage = 'Please enter your password.';
    } else {
        // ─── VIVA CONCEPT 3, 4, 6 & 8 (Authentication via login_user) ───────
        $result = login_user($identifier, $password, $remember);

        if ($result['success']) {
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

// ─── Resolve School Logo from assets/ (with authentic crest fallback) ──────
$logoSrc = '';
$logoCandidates = [
    'assets/images/logo.png',
    'assets/images/school_logo.png',
    'assets/images/school_logo.jpg',
    'assets/images/school-logo.png',
    'assets/images/logo.jpg',
    'assets/images/logo.webp',
    'assets/logo.png',
];
foreach ($logoCandidates as $candidate) {
    if (is_file(__DIR__ . '/' . $candidate)) {
        $logoSrc = BASE_URL . '/' . $candidate;
        break;
    }
}
if ($logoSrc === '') {
    // Fallback to the official school crest graphic if no standalone file exists in assets/
    $logoSrc = 'data:image/jpeg;base64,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';
}

$campusBgSrc = is_file(__DIR__ . '/assets/images/campus_students.jpg')
    ? BASE_URL . '/assets/images/campus_students.jpg'
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login – <?= h(APP_NAME) ?></title>

    <!-- Bootstrap 5 CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

    <!-- Fonts: Clean Sans + Devanagari -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Devanagari:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --royal-950: #111d4a;
            --royal-900: #172b73;
            --royal-800: #1e3a9a;
            --royal-700: #1d4ed8;
            --royal-600: #2563eb;
            --royal-500: #3b82f6;
            --surface-right: #f3f6fb;
            --card-white: #ffffff;
            --text-dark: #0f172a;
            --text-slate: #475569;
            --text-muted: #64748b;
            --border-soft: #e2e8f0;
        }

        * {
            box-sizing: border-box;
        }

        html, body {
            margin: 0;
            padding: 0;
            min-height: 100vh;
            font-family: 'Inter', 'Noto Sans Devanagari', system-ui, -apple-system, sans-serif;
            color: var(--text-dark);
            background-color: var(--surface-right);
        }

        /* ══ 50/50 SPLIT-SCREEN SHELL ══════════════════════════════════════ */
        .split-shell {
            min-height: 100vh;
            display: grid;
            grid-template-columns: 1fr 1fr;
            width: 100%;
        }

        /* ── LEFT SHOWCASE PANEL ─────────────────────────────────────────── */
        .left-showcase {
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            padding: 2.5rem 2.25rem 2.25rem;
            background:
                radial-gradient(circle at 22% 18%, rgba(96, 165, 250, 0.32) 0%, transparent 48%),
                radial-gradient(circle at 82% 22%, rgba(99, 102, 241, 0.28) 0%, transparent 45%),
                linear-gradient(165deg, #2748c7 0%, #1d3a9e 42%, #132568 100%);
            color: #ffffff;
            overflow: hidden;
            text-align: center;
        }

        /* Soft Geometric Glass Arcs (matching reference) */
        .glass-arc {
            position: absolute;
            border-radius: 50%;
            pointer-events: none;
            z-index: 1;
        }
        .glass-arc.arc-left {
            width: 390px;
            height: 390px;
            top: -120px;
            left: -135px;
            background: radial-gradient(circle, rgba(255, 255, 255, 0.14) 0%, rgba(255, 255, 255, 0.03) 65%, transparent 72%);
            border: 1px solid rgba(255, 255, 255, 0.14);
        }
        .glass-arc.arc-right {
            width: 440px;
            height: 440px;
            top: -90px;
            right: -195px;
            background: radial-gradient(circle, rgba(147, 197, 253, 0.14) 0%, rgba(255, 255, 255, 0.02) 68%, transparent 74%);
            border: 1px solid rgba(255, 255, 255, 0.16);
        }

        /* Interactive Subtle Starfield inside Left Royal Panel */
        #leftParticleCanvas {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            z-index: 1;
            pointer-events: none;
            opacity: 0.72;
        }

        /* Blended Bottom Campus Photo */
        .campus-backdrop {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            height: 55%;
            z-index: 2;
            overflow: hidden;
            pointer-events: none;
            -webkit-mask-image: linear-gradient(to bottom, transparent 0%, rgba(0, 0, 0, 0.72) 26%, #000000 46%);
            mask-image: linear-gradient(to bottom, transparent 0%, rgba(0, 0, 0, 0.72) 26%, #000000 46%);
        }

        .campus-backdrop img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center 45%;
            display: block;
            filter: saturate(1.06) contrast(1.03);
        }

        .campus-backdrop::after {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(to top, rgba(15, 23, 42, 0.35) 0%, transparent 45%);
        }

        /* Left Top Hero Content */
        .showcase-top {
            position: relative;
            z-index: 5;
            display: flex;
            flex-direction: column;
            align-items: center;
            margin-top: 1.25rem;
            max-width: 520px;
        }

        /* Circular Crest Logo with Glowing Halo */
        .crest-ring {
            width: 146px;
            height: 146px;
            border-radius: 50%;
            padding: 7px;
            background: rgba(255, 255, 255, 0.14);
            border: 1.5px solid rgba(255, 255, 255, 0.42);
            box-shadow:
                0 0 0 8px rgba(255, 255, 255, 0.06),
                0 18px 42px rgba(10, 22, 66, 0.52);
            margin-bottom: 1.5rem;
            backdrop-filter: blur(8px);
        }

        .crest-inner {
            width: 100%;
            height: 100%;
            border-radius: 50%;
            background: #ffffff;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 2px solid #f59e0b;
        }

        .crest-inner img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .showcase-title {
            font-size: clamp(1.45rem, 2.35vw, 2.05rem);
            font-weight: 800;
            letter-spacing: 0.02em;
            line-height: 1.22;
            text-transform: uppercase;
            margin: 0 0 0.55rem;
            text-shadow: 0 2px 14px rgba(10, 22, 66, 0.4);
        }

        .showcase-location {
            font-size: 0.94rem;
            font-weight: 500;
            color: rgba(241, 245, 249, 0.92);
            margin: 0 0 1.05rem;
        }

        .portal-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.46rem 1.2rem;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.16);
            border: 1px solid rgba(255, 255, 255, 0.34);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            font-size: 0.88rem;
            font-weight: 600;
            color: #ffffff;
            box-shadow: 0 8px 20px rgba(15, 23, 42, 0.22);
        }

        /* Left Bottom Frosted Glass Card */
        .showcase-glass-footer {
            position: relative;
            z-index: 5;
            width: min(470px, 100%);
            padding: 1.15rem 1.35rem;
            border-radius: 16px;
            background: rgba(30, 41, 59, 0.46);
            border: 1px solid rgba(255, 255, 255, 0.26);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            box-shadow: 0 16px 36px rgba(2, 6, 23, 0.36);
            margin-top: 8.5rem;
        }

        .showcase-glass-footer h3 {
            font-size: 1.05rem;
            font-weight: 700;
            margin: 0 0 0.72rem;
            color: #ffffff;
        }

        .trust-pills-row {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 0.45rem;
            margin-bottom: 0.72rem;
        }

        .trust-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.32rem 0.72rem;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.14);
            border: 1px solid rgba(255, 255, 255, 0.24);
            font-size: 0.76rem;
            font-weight: 500;
            color: #f8fafc;
        }

        .trust-estd {
            font-size: 0.76rem;
            color: rgba(241, 245, 249, 0.88);
            font-weight: 500;
        }

        /* ── RIGHT LOGIN PANEL ───────────────────────────────────────────── */
        .right-panel {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 100vh;
            background:
                radial-gradient(circle at 85% 15%, rgba(219, 234, 254, 0.55) 0%, transparent 42%),
                radial-gradient(circle at 12% 88%, rgba(224, 231, 255, 0.5) 0%, transparent 40%),
                #f6f8fc;
        }

        /* Top Utility Header Bar */
        .right-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: 1.15rem 2rem;
            border-bottom: 1px solid rgba(226, 232, 240, 0.85);
            background: rgba(255, 255, 255, 0.65);
            backdrop-filter: blur(8px);
        }

        .system-wordmark {
            font-weight: 700;
            font-size: 1.02rem;
            color: #1e293b;
            letter-spacing: -0.01em;
        }

        .topbar-controls {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            flex-wrap: wrap;
        }

        .icon-help-btn {
            width: 30px;
            height: 30px;
            border-radius: 50%;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.85rem;
            cursor: pointer;
            transition: all 0.18s ease;
        }
        .icon-help-btn:hover {
            border-color: var(--royal-600);
            color: var(--royal-600);
            background: #eff6ff;
        }

        /* English / Marathi Segmented Toggle */
        .lang-segmented {
            display: inline-flex;
            align-items: center;
            padding: 3px;
            border-radius: 999px;
            background: #e2e8f0;
            border: 1px solid #cbd5e1;
        }

        .lang-seg-btn {
            border: 0;
            background: transparent;
            color: #475569;
            font-size: 0.78rem;
            font-weight: 600;
            padding: 0.28rem 0.72rem;
            border-radius: 999px;
            cursor: pointer;
            transition: all 0.18s ease;
        }
        .lang-seg-btn.active {
            background: #ffffff;
            color: #0f172a;
            box-shadow: 0 1px 4px rgba(15, 23, 42, 0.12);
        }

        .support-btn {
            border: 0;
            background: transparent;
            color: #334155;
            font-size: 0.84rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.35rem 0.55rem;
            border-radius: 8px;
            cursor: pointer;
            transition: background 0.18s ease, color 0.18s ease;
        }
        .support-btn:hover {
            background: #e2e8f0;
            color: var(--royal-700);
        }

        /* Center Card Container */
        .right-center-wrap {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.75rem 1.5rem;
        }

        .login-card-surface {
            width: 100%;
            max-width: 470px;
            background: #ffffff;
            border-radius: 22px;
            border: 1px solid rgba(226, 232, 240, 0.9);
            box-shadow:
                0 22px 55px rgba(15, 23, 42, 0.08),
                0 4px 14px rgba(15, 23, 42, 0.04);
            padding: 2rem 2rem 1.55rem;
            transition: transform 0.18s ease-out;
        }

        .card-title-main {
            font-size: 1.52rem;
            font-weight: 800;
            color: #0f172a;
            margin: 0 0 0.25rem;
            letter-spacing: -0.02em;
            text-align: center;
        }

        .card-subtitle-main {
            font-size: 0.87rem;
            color: #64748b;
            margin: 0 0 1.35rem;
            text-align: center;
        }

        /* Segmented Role Pills */
        .role-segment-bar {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 4px;
            background: #f1f5f9;
            border: 1px solid #e2e8f0;
            border-radius: 999px;
            padding: 4px;
            margin-bottom: 1.25rem;
        }

        .role-tab-btn {
            border: 0;
            background: transparent;
            color: #475569;
            font-size: 0.82rem;
            font-weight: 600;
            padding: 0.5rem 0.55rem;
            border-radius: 999px;
            cursor: pointer;
            transition: all 0.22s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.35rem;
            white-space: nowrap;
        }

        .role-tab-btn:hover {
            color: #0f172a;
        }

        .role-tab-btn.active {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: #ffffff;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.35);
        }

        /* Clean Light Form Inputs */
        .field-label {
            font-size: 0.83rem;
            font-weight: 600;
            color: #1e293b;
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            margin-bottom: 0.4rem;
        }

        .clean-input {
            width: 100%;
            border-radius: 10px !important;
            border: 1.5px solid #cbd5e1 !important;
            background: #ffffff !important;
            color: #0f172a !important;
            padding: 0.68rem 0.95rem !important;
            font-size: 0.92rem !important;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .clean-input::placeholder {
            color: #94a3b8 !important;
        }

        .clean-input:focus {
            border-color: #2563eb !important;
            box-shadow: 0 0 0 3.5px rgba(37, 99, 235, 0.14) !important;
            outline: none;
        }

        .clean-input.demo-flash {
            border-color: #2563eb !important;
            box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.24) !important;
        }

        .password-wrap {
            position: relative;
        }

        .eye-btn {
            position: absolute;
            right: 0.55rem;
            top: 50%;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            color: #64748b;
            width: 34px;
            height: 34px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: color 0.18s ease, background 0.18s ease;
        }
        .eye-btn:hover {
            color: #1d4ed8;
            background: #eff6ff;
        }

        .role-hint-line {
            font-size: 0.74rem;
            color: #64748b;
            margin-top: 0.45rem;
            margin-bottom: 0.85rem;
        }

        .forgot-link {
            font-size: 0.8rem;
            font-weight: 600;
            color: #2563eb;
            text-decoration: none;
        }
        .forgot-link:hover {
            text-decoration: underline;
            color: #1d4ed8;
        }

        .login-primary-btn {
            width: 100%;
            border: 0;
            border-radius: 10px;
            padding: 0.78rem 1.2rem;
            font-weight: 700;
            font-size: 0.96rem;
            color: #ffffff;
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            box-shadow: 0 10px 22px rgba(37, 99, 235, 0.28);
            cursor: pointer;
            transition: transform 0.18s ease, box-shadow 0.18s ease, filter 0.18s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
        }
        .login-primary-btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 14px 28px rgba(37, 99, 235, 0.36);
            filter: brightness(1.04);
        }
        .login-primary-btn:active {
            transform: translateY(0);
        }

        .back-home-wrap {
            text-align: center;
            margin-top: 0.9rem;
        }
        .back-home-link {
            font-size: 0.82rem;
            font-weight: 500;
            color: #475569;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
        }
        .back-home-link:hover {
            color: #1d4ed8;
            text-decoration: underline;
        }

        /* ── Quick Access: Demo Credentials Box ──────────────────────────── */
        .quick-demo-box {
            margin-top: 1.25rem;
            border-radius: 14px;
            background: #f2f6fd;
            border: 1px solid #dbeafe;
            overflow: hidden;
        }

        .quick-demo-header {
            padding: 0.72rem 0.9rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            cursor: pointer;
            user-select: none;
        }

        .quick-demo-title {
            font-size: 0.8rem;
            font-weight: 700;
            color: #1e293b;
            display: flex;
            align-items: center;
            gap: 0.45rem;
        }

        .quick-demo-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 0.32rem;
            margin-top: 0.45rem;
        }

        .mini-fill-pill {
            border: 1px solid #bfdbfe;
            background: #ffffff;
            color: #1e40af;
            font-size: 0.71rem;
            font-weight: 600;
            padding: 0.16rem 0.52rem;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.16s ease;
        }
        .mini-fill-pill:hover {
            background: #2563eb;
            border-color: #2563eb;
            color: #ffffff;
        }
        .mini-fill-pill.autofill-tag {
            background: #dbeafe;
            border-color: #93c5fd;
            color: #1d4ed8;
        }

        .demo-chevron {
            color: #64748b;
            transition: transform 0.25s ease;
            flex-shrink: 0;
        }
        .quick-demo-header[aria-expanded="true"] .demo-chevron {
            transform: rotate(180deg);
        }

        .demo-expanded-list {
            padding: 0 0.9rem 0.85rem;
            border-top: 1px solid #dbeafe;
            background: rgba(255, 255, 255, 0.7);
        }

        .demo-account-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 0.45rem;
            padding-top: 0.7rem;
        }

        .demo-account-btn {
            text-align: left;
            padding: 0.45rem 0.6rem;
            border-radius: 9px;
            border: 1px solid #dbeafe;
            background: #ffffff;
            cursor: pointer;
            transition: all 0.16s ease;
            display: flex;
            flex-direction: column;
            gap: 0.1rem;
        }
        .demo-account-btn:hover {
            border-color: #2563eb;
            background: #eff6ff;
            transform: translateY(-1px);
        }

        .demo-account-role {
            font-size: 0.73rem;
            font-weight: 700;
            color: #0f172a;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .demo-account-id {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 0.67rem;
            color: #2563eb;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Right Footer */
        .right-footer {
            text-align: center;
            padding: 0.95rem 1.5rem;
            font-size: 0.78rem;
            color: #64748b;
        }

        /* Clean Flash / Error Alerts */
        .portal-alert {
            border-radius: 12px;
            padding: 0.72rem 0.95rem;
            font-size: 0.85rem;
            margin-bottom: 1rem;
            display: flex;
            align-items: flex-start;
            gap: 0.55rem;
            border: 1px solid transparent;
        }
        .portal-alert-danger {
            background: #fef2f2;
            border-color: #fecaca;
            color: #991b1b;
        }
        .portal-alert-info {
            background: #eff6ff;
            border-color: #bfdbfe;
            color: #1e40af;
        }
        .portal-alert-success {
            background: #f0fdf4;
            border-color: #bbf7d0;
            color: #166534;
        }
        .portal-alert-warning {
            background: #fefce8;
            border-color: #fef08a;
            color: #854d0e;
        }

        /* ── Responsive Breakpoints ──────────────────────────────────────── */
        @media (max-width: 991.98px) {
            .split-shell {
                grid-template-columns: 1fr;
            }
            .left-showcase {
                min-height: 520px;
                padding: 2rem 1.25rem 1.75rem;
            }
            .showcase-glass-footer {
                margin-top: 6rem;
            }
            .right-panel {
                min-height: auto;
            }
            .right-topbar {
                padding: 0.95rem 1.25rem;
            }
        }

        @media (max-width: 575.98px) {
            .login-card-surface {
                padding: 1.5rem 1.2rem 1.25rem;
                border-radius: 18px;
            }
            .demo-account-grid {
                grid-template-columns: 1fr;
            }
            .role-tab-btn {
                font-size: 0.76rem;
                padding: 0.45rem 0.3rem;
            }
            .crest-ring {
                width: 118px;
                height: 118px;
            }
        }
    </style>
</head>
<body>

    <div class="split-shell">

        <!-- ══════════════════════════════════════════════════════════════════
             LEFT PANEL: Royal Blue Crest, Campus Scene & Portal Highlights
             ══════════════════════════════════════════════════════════════════ -->
        <aside class="left-showcase">
            <div class="glass-arc arc-left" aria-hidden="true"></div>
            <div class="glass-arc arc-right" aria-hidden="true"></div>
            <canvas id="leftParticleCanvas" aria-hidden="true"></canvas>

            <?php if ($campusBgSrc !== ''): ?>
                <div class="campus-backdrop" aria-hidden="true">
                    <img src="<?= h($campusBgSrc) ?>" alt="Shrinath Vidyalay Campus Students">
                </div>
            <?php endif; ?>

            <div class="showcase-top">
                <div class="crest-ring">
                    <div class="crest-inner">
                        <img src="<?= h($logoSrc) ?>" alt="Shrinath Vidyalay &amp; Jr. College of Science Crest">
                    </div>
                </div>

                <h1 class="showcase-title" data-i18n="heroSchoolName">
                    SHRINATH VIDYALAY &amp;<br>JR. COLLEGE OF SCIENCE
                </h1>
                <p class="showcase-location" data-i18n="heroLocation">
                    Tarangphal, Tal. Malshiras, Dist. Solapur
                </p>

                <div class="portal-pill" data-i18n="portalPill">
                    Grievance &amp; Communication Portal
                </div>
            </div>

            <div class="showcase-glass-footer">
                <h3 data-i18n="welcomePortal">Welcome back to your portal</h3>
                <div class="trust-pills-row">
                    <span class="trust-chip">
                        <i class="bi bi-check2"></i>
                        <span data-i18n="chipSwift">Swift Resolution</span>
                    </span>
                    <span class="trust-chip">
                        <i class="bi bi-check2"></i>
                        <span data-i18n="chipTransparent">Transparent Process</span>
                    </span>
                    <span class="trust-chip">
                        <i class="bi bi-check2"></i>
                        <span data-i18n="chipSupport">24/7 Support</span>
                    </span>
                </div>
                <div class="trust-estd" data-i18n="estdLine">
                    Estd. 1995 &bull; Tarangphal, Solapur
                </div>
            </div>
        </aside>

        <!-- ══════════════════════════════════════════════════════════════════
             RIGHT PANEL: Top Utility Bar + Centered Clean Login Card
             ══════════════════════════════════════════════════════════════════ -->
        <section class="right-panel">

            <!-- Top Header Bar -->
            <header class="right-topbar">
                <div class="system-wordmark" data-i18n="topBrand">
                    Shrinath Vidyalay Grievance System
                </div>

                <div class="topbar-controls">
                    <button type="button"
                            class="icon-help-btn"
                            data-bs-toggle="modal"
                            data-bs-target="#loginHelpModal"
                            title="Login Help"
                            aria-label="Login Help">
                        <i class="bi bi-question-lg"></i>
                    </button>

                    <div class="lang-segmented" role="group" aria-label="Language Switcher">
                        <button type="button" class="lang-seg-btn active" data-lang="en">English</button>
                        <button type="button" class="lang-seg-btn" data-lang="mr">मराठी</button>
                    </div>

                    <button type="button"
                            class="support-btn"
                            data-bs-toggle="modal"
                            data-bs-target="#supportModal">
                        <i class="bi bi-telephone"></i>
                        <span data-i18n="supportBtn">Support</span>
                    </button>
                </div>
            </header>

            <!-- Main Centered Card -->
            <main class="right-center-wrap">
                <div class="login-card-surface" id="loginCard">

                    <h2 class="card-title-main" data-i18n="cardTitle">Sign In to Your Account</h2>
                    <p class="card-subtitle-main" data-i18n="cardSub">Access your Grievance &amp; Communication Portal</p>

                    <!-- PHP Flash Message Banner -->
                    <?php if (!empty($flashMessage) && is_array($flashMessage)): ?>
                        <?php
                            $fType = $flashMessage['type'] ?? 'info';
                            $alertClass = match ($fType) {
                                'danger'  => 'portal-alert-danger',
                                'success' => 'portal-alert-success',
                                'warning' => 'portal-alert-warning',
                                default   => 'portal-alert-info',
                            };
                            $alertIcon = match ($fType) {
                                'danger'  => 'bi-exclamation-triangle-fill',
                                'success' => 'bi-check-circle-fill',
                                'warning' => 'bi-exclamation-circle-fill',
                                default   => 'bi-info-circle-fill',
                            };
                        ?>
                        <div class="portal-alert <?= $alertClass ?> alert-dismissible fade show" role="alert">
                            <i class="bi <?= $alertIcon ?> mt-1"></i>
                            <div class="flex-grow-1"><?= h($flashMessage['message'] ?? '') ?></div>
                            <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    <?php endif; ?>

                    <!-- PHP Error Message Banner -->
                    <?php if ($errorMessage !== ''): ?>
                        <div class="portal-alert portal-alert-danger alert-dismissible fade show" role="alert">
                            <i class="bi bi-exclamation-triangle-fill mt-1"></i>
                            <div class="flex-grow-1"><?= h($errorMessage) ?></div>
                            <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    <?php endif; ?>

                    <!-- Smart Role Selection Pills -->
                    <div class="role-segment-bar" role="tablist" aria-label="Select Role">
                        <button type="button" class="role-tab-btn active" data-role="student" role="tab" aria-selected="true">
                            <i class="bi bi-mortarboard"></i>
                            <span data-i18n="roleStudent">Student</span>
                        </button>
                        <button type="button" class="role-tab-btn" data-role="parent" role="tab" aria-selected="false">
                            <i class="bi bi-people"></i>
                            <span data-i18n="roleParent">Parent</span>
                        </button>
                        <button type="button" class="role-tab-btn" data-role="staff" role="tab" aria-selected="false">
                            <i class="bi bi-person-badge"></i>
                            <span data-i18n="roleStaff">Staff &amp; Admin</span>
                        </button>
                    </div>

                    <!-- ═══ LOGIN FORM (100% Backend Compatible) ══════════════ -->
                    <form method="POST" action="login.php" id="loginForm" class="needs-validation" novalidate>
                        <?= csrf_token() ?>

                        <!-- Identifier Field -->
                        <div class="mb-3">
                            <label for="identifier" class="field-label">
                                <i class="bi bi-person text-secondary"></i>
                                <span id="identifierLabelText" data-i18n="lblIdentifier">Identifier</span>
                            </label>
                            <input type="text"
                                   class="form-control clean-input"
                                   id="identifier"
                                   name="identifier"
                                   value="<?= h($identifierValue) ?>"
                                   placeholder="Roll Number (e.g. 2024-7A-001)"
                                   required
                                   autocomplete="username">
                            <div class="invalid-feedback" data-i18n="invalidIdentifier">
                                Please enter your Roll Number, Mobile Number, or Email.
                            </div>
                        </div>

                        <!-- Password Field -->
                        <div class="mb-1">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label for="password" class="field-label mb-0">
                                    <i class="bi bi-lock text-secondary"></i>
                                    <span data-i18n="lblPassword">Password</span>
                                </label>
                                <a href="forgot_password.php" class="forgot-link" data-i18n="forgotLink">
                                    Forgot Password?
                                </a>
                            </div>
                            <div class="password-wrap">
                                <input type="password"
                                       class="form-control clean-input pe-5"
                                       id="password"
                                       name="password"
                                       placeholder="Enter your password"
                                       required
                                       autocomplete="current-password">
                                <button type="button"
                                        class="eye-btn"
                                        id="togglePasswordBtn"
                                        title="Show / Hide Password"
                                        aria-label="Show or hide password">
                                    <i class="bi bi-eye" id="toggleEyeIcon"></i>
                                </button>
                                <div class="invalid-feedback" data-i18n="invalidPassword">
                                    Please enter your password.
                                </div>
                            </div>
                        </div>

                        <!-- Role Helper Text -->
                        <div class="role-hint-line" id="roleHintLine" data-i18n="roleSummary">
                            Students: Use Roll No. &bull; Parents: Use Mobile/Email &bull; Staff: Use Email
                        </div>

                        <!-- Remember Me Checkbox -->
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="remember" value="1" id="rememberMe">
                            <label class="form-check-label small text-dark" for="rememberMe" data-i18n="rememberLabel">
                                Remember me on this device (30 days)
                            </label>
                        </div>

                        <!-- Submit Button -->
                        <button type="submit" class="login-primary-btn" id="submitBtn">
                            <i class="bi bi-arrow-right"></i>
                            <span data-i18n="loginBtn">Log In</span>
                        </button>
                    </form>

                    <!-- Back to Homepage -->
                    <div class="back-home-wrap">
                        <a href="index.php" class="back-home-link">
                            <i class="bi bi-arrow-left"></i>
                            <span data-i18n="backHome">Back to School Homepage</span>
                        </a>
                    </div>

                    <!-- ═══ 1-CLICK VIVA DEMO CREDENTIALS BOX ═════════════════ -->
                    <div class="quick-demo-box">
                        <div class="quick-demo-header"
                             role="button"
                             tabindex="0"
                             data-bs-toggle="collapse"
                             data-bs-target="#vivaDemoCollapse"
                             aria-expanded="false"
                             aria-controls="vivaDemoCollapse">
                            <div>
                                <div class="quick-demo-title">
                                    <i class="bi bi-key-fill text-warning"></i>
                                    <span data-i18n="demoBoxTitle">Quick Access: Demo Credentials for Testing</span>
                                </div>
                                <div class="quick-demo-pills">
                                    <button type="button" class="mini-fill-pill" onclick="event.stopPropagation(); fillDemo('2024-7A-001', 'Demo@1234', 'student')">Student</button>
                                    <button type="button" class="mini-fill-pill" onclick="event.stopPropagation(); fillDemo('9876543210', 'Demo@1234', 'parent')">Parent</button>
                                    <button type="button" class="mini-fill-pill" onclick="event.stopPropagation(); fillDemo('priya.patil@shrinathvidyalay.edu', 'Demo@1234', 'staff')">Teacher</button>
                                    <button type="button" class="mini-fill-pill" onclick="event.stopPropagation(); fillDemo('admin@shrinathvidyalay.edu', 'Demo@1234', 'staff')">Admin</button>
                                    <span class="mini-fill-pill autofill-tag" data-i18n="allAccountsTag">All 6 &darr;</span>
                                </div>
                            </div>
                            <i class="bi bi-chevron-down demo-chevron"></i>
                        </div>

                        <div class="collapse" id="vivaDemoCollapse">
                            <div class="demo-expanded-list">
                                <div class="small text-muted pt-2" style="font-size:0.72rem;" data-i18n="demoPassNote">
                                    Click any account to auto-fill (Password: <code>Demo@1234</code>)
                                </div>
                                <div class="demo-account-grid">
                                    <button type="button" class="demo-account-btn" onclick="fillDemo('2024-7A-001', 'Demo@1234', 'student')">
                                        <span class="demo-account-role">
                                            <span>Student (Cl. 7A)</span>
                                            <span class="badge text-bg-primary">Fill</span>
                                        </span>
                                        <span class="demo-account-id">2024-7A-001</span>
                                    </button>

                                    <button type="button" class="demo-account-btn" onclick="fillDemo('2024-11A-001', 'Demo@1234', 'student')">
                                        <span class="demo-account-role">
                                            <span>Student (Cl. 11A)</span>
                                            <span class="badge text-bg-primary">Fill</span>
                                        </span>
                                        <span class="demo-account-id">2024-11A-001</span>
                                    </button>

                                    <button type="button" class="demo-account-btn" onclick="fillDemo('9876543210', 'Demo@1234', 'parent')">
                                        <span class="demo-account-role">
                                            <span>Parent</span>
                                            <span class="badge text-bg-warning">Fill</span>
                                        </span>
                                        <span class="demo-account-id">9876543210</span>
                                    </button>

                                    <button type="button" class="demo-account-btn" onclick="fillDemo('priya.patil@shrinathvidyalay.edu', 'Demo@1234', 'staff')">
                                        <span class="demo-account-role">
                                            <span>Teacher</span>
                                            <span class="badge text-bg-success">Fill</span>
                                        </span>
                                        <span class="demo-account-id">priya.patil@shrinathvidyalay.edu</span>
                                    </button>

                                    <button type="button" class="demo-account-btn" onclick="fillDemo('principal@shrinathvidyalay.edu', 'Demo@1234', 'staff')">
                                        <span class="demo-account-role">
                                            <span>Principal</span>
                                            <span class="badge text-bg-info">Fill</span>
                                        </span>
                                        <span class="demo-account-id">principal@shrinathvidyalay.edu</span>
                                    </button>

                                    <button type="button" class="demo-account-btn" onclick="fillDemo('admin@shrinathvidyalay.edu', 'Demo@1234', 'staff')">
                                        <span class="demo-account-role">
                                            <span>Admin</span>
                                            <span class="badge text-bg-dark">Fill</span>
                                        </span>
                                        <span class="demo-account-id">admin@shrinathvidyalay.edu</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </main>

            <!-- Right Bottom Copyright Footer -->
            <footer class="right-footer">
                &copy; <?= date('Y') ?> Shrinath Vidyalay, Tarangphal &mdash; Grievance &amp; Communication System v<?= h(APP_VERSION) ?>
            </footer>
        </section>
    </div>

    <!-- ═══ HELP MODAL ═══════════════════════════════════════════════════════ -->
    <div class="modal fade" id="loginHelpModal" tabindex="-1" aria-labelledby="loginHelpModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 border-0 shadow">
                <div class="modal-header border-bottom-0">
                    <h5 class="modal-title fw-bold" id="loginHelpModalLabel">
                        <i class="bi bi-info-circle text-primary me-2"></i>How to Sign In
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body pt-0 small text-secondary">
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item px-0"><strong>Students:</strong> Enter your assigned Roll Number (e.g., <code>2024-7A-001</code>).</li>
                        <li class="list-group-item px-0"><strong>Parents:</strong> Enter your registered 10-digit Mobile Number or Email.</li>
                        <li class="list-group-item px-0"><strong>Teachers, Principal &amp; Admin:</strong> Enter your official <code>@shrinathvidyalay.edu</code> Email.</li>
                    </ul>
                    <div class="mt-2">Forgot your password? Use <a href="forgot_password.php">Forgot Password?</a> to reset it securely.</div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══ SUPPORT MODAL ════════════════════════════════════════════════════ -->
    <div class="modal fade" id="supportModal" tabindex="-1" aria-labelledby="supportModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 border-0 shadow">
                <div class="modal-header border-bottom-0">
                    <h5 class="modal-title fw-bold" id="supportModalLabel">
                        <i class="bi bi-headset text-primary me-2"></i>School Helpdesk &amp; Support
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body pt-0 small text-secondary">
                    <p class="mb-2"><strong>Shrinath Vidyalay &amp; Jr. College of Science</strong><br>
                    Waghmode Vasti, Tarangphal, Tal. Malshiras, Dist. Solapur - 413107</p>
                    <p class="mb-1"><i class="bi bi-person-check text-primary me-1"></i> Principal Office: <strong>9421021859</strong></p>
                    <p class="mb-0"><i class="bi bi-building text-primary me-1"></i> UDISE: 27300510103 &bull; SSC: 24.05.069 &bull; HSC: J 24.05.022</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap 5 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <script>
    (function () {
        'use strict';

        // ════════════════════════════════════════════════════════════════════
        // 1. SUBTLE COSMIC PARTICLES ON LEFT ROYAL BLUE PANEL
        // ════════════════════════════════════════════════════════════════════
        const canvas = document.getElementById('leftParticleCanvas');
        const leftPanel = document.querySelector('.left-showcase');
        const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (canvas && leftPanel && !prefersReducedMotion) {
            const ctx = canvas.getContext('2d');
            let w = 0, h = 0, dots = [];
            const pointer = { x: -9999, y: -9999, active: false };

            function resize() {
                const rect = leftPanel.getBoundingClientRect();
                w = rect.width;
                h = rect.height;
                canvas.width = w;
                canvas.height = h;
                const count = Math.min(Math.floor((w * h) / 14000), 55);
                dots = Array.from({ length: count }, () => {
                    const bx = Math.random() * w;
                    const by = Math.random() * (h * 0.68);
                    return {
                        x: bx, y: by, bx, by,
                        vx: (Math.random() - 0.5) * 0.22,
                        vy: (Math.random() - 0.5) * 0.22,
                        r: Math.random() * 1.6 + 0.6,
                        a: Math.random() * 0.45 + 0.2
                    };
                });
            }

            leftPanel.addEventListener('pointermove', (e) => {
                const rect = leftPanel.getBoundingClientRect();
                pointer.x = e.clientX - rect.left;
                pointer.y = e.clientY - rect.top;
                pointer.active = true;
            });
            leftPanel.addEventListener('pointerleave', () => { pointer.active = false; });
            window.addEventListener('resize', resize);
            resize();

            function loop() {
                ctx.clearRect(0, 0, w, h);
                for (const d of dots) {
                    d.bx += d.vx;
                    d.by += d.vy;
                    if (d.bx < 0) d.bx = w;
                    if (d.bx > w) d.bx = 0;
                    if (d.by < 0) d.by = h * 0.68;
                    if (d.by > h * 0.68) d.by = 0;

                    if (pointer.active) {
                        const dx = d.x - pointer.x;
                        const dy = d.y - pointer.y;
                        const dist = Math.hypot(dx, dy);
                        if (dist > 0 && dist < 110) {
                            const f = ((110 - dist) / 110) * 3.2;
                            d.x += (dx / dist) * f;
                            d.y += (dy / dist) * f;
                        }
                    }
                    d.x += (d.bx - d.x) * 0.06;
                    d.y += (d.by - d.y) * 0.06;

                    ctx.beginPath();
                    ctx.arc(d.x, d.y, d.r, 0, Math.PI * 2);
                    ctx.fillStyle = `rgba(255, 255, 255, ${d.a})`;
                    ctx.fill();
                }
                requestAnimationFrame(loop);
            }
            requestAnimationFrame(loop);
        }

        // ════════════════════════════════════════════════════════════════════
        // 2. BILINGUAL UI TOGGLE (ENGLISH / मराठी) & SMART ROLE PILLS
        // ════════════════════════════════════════════════════════════════════
        const i18n = {
            en: {
                heroSchoolName: 'SHRINATH VIDYALAY &\nJR. COLLEGE OF SCIENCE',
                heroLocation: 'Tarangphal, Tal. Malshiras, Dist. Solapur',
                portalPill: 'Grievance & Communication Portal',
                welcomePortal: 'Welcome back to your portal',
                chipSwift: 'Swift Resolution',
                chipTransparent: 'Transparent Process',
                chipSupport: '24/7 Support',
                estdLine: 'Estd. 1995 • Tarangphal, Solapur',
                topBrand: 'Shrinath Vidyalay Grievance System',
                supportBtn: 'Support',
                cardTitle: 'Sign In to Your Account',
                cardSub: 'Access your Grievance & Communication Portal',
                roleStudent: 'Student',
                roleParent: 'Parent',
                roleStaff: 'Staff & Admin',
                lblIdentifier: 'Identifier',
                lblPassword: 'Password',
                forgotLink: 'Forgot Password?',
                passwordPlaceholder: 'Enter your password',
                roleSummary: 'Students: Use Roll No. • Parents: Use Mobile/Email • Staff: Use Email',
                rememberLabel: 'Remember me on this device (30 days)',
                loginBtn: 'Log In',
                backHome: 'Back to School Homepage',
                demoBoxTitle: 'Quick Access: Demo Credentials for Testing',
                allAccountsTag: 'All 6 ↓',
                invalidIdentifier: 'Please enter your Roll Number, Mobile Number, or Email.',
                invalidPassword: 'Please enter your password.',
                roles: {
                    student: {
                        placeholder: 'Roll Number (e.g. 2024-7A-001)'
                    },
                    parent: {
                        placeholder: 'Mobile Number / Email (e.g. 9876543210)'
                    },
                    staff: {
                        placeholder: 'Official School Email (e.g. priya.patil@shrinathvidyalay.edu)'
                    }
                }
            },
            mr: {
                heroSchoolName: 'श्रीनाथ विद्यालय व\nज्युनि. कॉलेज ऑफ सायन्स',
                heroLocation: 'तरंगफळ, ता. माळशिरस, जि. सोलापूर',
                portalPill: 'तक्रार निवारण व संवाद पोर्टल',
                welcomePortal: 'तुमच्या पोर्टलवर पुन्हा स्वागत आहे',
                chipSwift: 'त्वरित निवारण',
                chipTransparent: 'पारदर्शक प्रक्रिया',
                chipSupport: '२४/७ मदत सेवा',
                estdLine: 'स्थापना १९९५ • तरंगफळ, सोलापूर',
                topBrand: 'श्रीनाथ विद्यालय तक्रार प्रणाली',
                supportBtn: 'मदत',
                cardTitle: 'तुमच्या खात्यात लॉग इन करा',
                cardSub: 'तक्रार निवारण व संवाद पोर्टलमध्ये प्रवेश करा',
                roleStudent: 'विद्यार्थी',
                roleParent: 'पालक',
                roleStaff: 'शिक्षक व प्रशासन',
                lblIdentifier: 'ओळख क्रमांक / ईमेल',
                lblPassword: 'पासवर्ड',
                forgotLink: 'पासवर्ड विसरलात?',
                passwordPlaceholder: 'तुमचा पासवर्ड टाका',
                roleSummary: 'विद्यार्थी: रोल नंबर • पालक: मोबाईल/ईमेल • कर्मचारी: शाळेचा ईमेल',
                rememberLabel: 'या डिव्हाइसवर लक्षात ठेवा (३० दिवस)',
                loginBtn: 'लॉग इन करा',
                backHome: 'शाळेच्या मुख्यपृष्ठावर जा',
                demoBoxTitle: 'त्वरित प्रवेश: चाचणीसाठी डेमो लॉगिन',
                allAccountsTag: 'सर्व ६ ↓',
                invalidIdentifier: 'कृपया तुमचा रोल नंबर, मोबाईल किंवा ईमेल प्रविष्ट करा.',
                invalidPassword: 'कृपया तुमचा पासवर्ड प्रविष्ट करा.',
                roles: {
                    student: {
                        placeholder: 'रोल नंबर (उदा. 2024-7A-001)'
                    },
                    parent: {
                        placeholder: 'मोबाईल नंबर / ईमेल (उदा. 9876543210)'
                    },
                    staff: {
                        placeholder: 'शाळेचा ईमेल (उदा. priya.patil@shrinathvidyalay.edu)'
                    }
                }
            }
        };

        let currentLang = localStorage.getItem('sv_login_lang') === 'mr' ? 'mr' : 'en';
        let currentRole = 'student';

        const identifierInput = document.getElementById('identifier');
        const passwordInput   = document.getElementById('password');

        function applyLanguage(lang) {
            currentLang = lang;
            localStorage.setItem('sv_login_lang', lang);
            document.documentElement.lang = lang === 'mr' ? 'mr' : 'en';

            const dict = i18n[lang];
            document.querySelectorAll('.lang-seg-btn').forEach((btn) => {
                btn.classList.toggle('active', btn.dataset.lang === lang);
            });

            document.querySelectorAll('[data-i18n]').forEach((el) => {
                const key = el.getAttribute('data-i18n');
                if (dict[key]) {
                    if (key === 'heroSchoolName') {
                        el.innerHTML = dict[key].replace('\n', '<br>');
                    } else {
                        el.textContent = dict[key];
                    }
                }
            });

            passwordInput.placeholder = dict.passwordPlaceholder;
            applyRole(currentRole);
        }

        function applyRole(role) {
            currentRole = role;
            const roleData = i18n[currentLang].roles[role] || i18n[currentLang].roles.student;
            identifierInput.placeholder = roleData.placeholder;

            document.querySelectorAll('.role-tab-btn').forEach((btn) => {
                const isActive = btn.dataset.role === role;
                btn.classList.toggle('active', isActive);
                btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
            });
        }

        document.querySelectorAll('.lang-seg-btn').forEach((btn) => {
            btn.addEventListener('click', () => applyLanguage(btn.dataset.lang));
        });

        document.querySelectorAll('.role-tab-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                applyRole(btn.dataset.role);
                identifierInput.focus();
            });
        });

        // Auto-detect role if identifier was preserved after failed POST
        (function detectInitialRole() {
            const val = (identifierInput.value || '').trim();
            if (val.includes('@shrinathvidyalay.edu')) {
                currentRole = 'staff';
            } else if (/^\d{10}$/.test(val) || val.includes('@')) {
                currentRole = 'parent';
            } else {
                currentRole = 'student';
            }
            applyLanguage(currentLang);
        })();

        // ════════════════════════════════════════════════════════════════════
        // 3. PASSWORD EYE TOGGLE, DEMO AUTO-FILL & BOOTSTRAP VALIDATION
        // ════════════════════════════════════════════════════════════════════
        document.getElementById('togglePasswordBtn').addEventListener('click', function () {
            const eyeIcon = document.getElementById('toggleEyeIcon');
            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                eyeIcon.classList.replace('bi-eye', 'bi-eye-slash');
            } else {
                passwordInput.type = 'password';
                eyeIcon.classList.replace('bi-eye-slash', 'bi-eye');
            }
        });

        window.fillDemo = function (identifier, password, roleHint) {
            if (roleHint) {
                applyRole(roleHint);
            }
            identifierInput.value = identifier;
            passwordInput.value = password;
            document.getElementById('loginForm').classList.remove('was-validated');

            [identifierInput, passwordInput].forEach((el) => {
                el.classList.remove('demo-flash');
                void el.offsetWidth;
                el.classList.add('demo-flash');
                setTimeout(() => el.classList.remove('demo-flash'), 650);
            });
        };

        const loginForm = document.getElementById('loginForm');
        loginForm.addEventListener('submit', function (event) {
            if (!loginForm.checkValidity()) {
                event.preventDefault();
                event.stopPropagation();
            }
            loginForm.classList.add('was-validated');
        }, false);
    })();
    </script>
</body>
</html>
