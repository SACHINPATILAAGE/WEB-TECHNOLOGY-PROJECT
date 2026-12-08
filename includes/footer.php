<?php
/**
 * footer.php
 * Global HTML footer – included on every page.
 * VIVA CONCEPT 1 – PHP Includes: closes the layout opened by header.php
 */
?>
</div><!-- /.container-fluid -->
</main><!-- /.app-main -->
<?php if (is_logged_in()): ?>
</div><!-- /.app-shell -->
<?php endif; ?>

<!-- ═══ FOOTER ═══════════════════════════════════════════════════════════════ -->
<footer class="bg-primary text-white text-center py-3 mt-auto">
    <small>
        &copy; <?= date('Y') ?>
        <strong>Shrinath Vidyalay, Tarangphal</strong> –
        Grievance &amp; Communication System v<?= APP_VERSION ?>
    </small>
</footer>
<!-- ═══════════════════════════════════════════════════════════════════════════ -->

<!-- Bootstrap 5 JS Bundle (includes Popper) -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<!-- Custom JS -->
<script src="<?= BASE_URL ?>/assets/js/main.js"></script>

<script>
/**
 * toggleTheme() – Switch between light and dark mode.
 * VIVA CONCEPT 4 – Cookie: saves preference in a cookie (sgcs_theme)
 */
function toggleTheme() {
    const html    = document.documentElement;
    const current = html.getAttribute('data-bs-theme');
    const newTheme = (current === 'dark') ? 'light' : 'dark';
    const cookiePath = <?= json_encode(COOKIE_PATH, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    html.setAttribute('data-bs-theme', newTheme);
    // Store in cookie for 365 days
    const expires = new Date(Date.now() + 365 * 86400 * 1000).toUTCString();
    document.cookie = `sgcs_theme=${newTheme}; path=${cookiePath}; expires=${expires}; SameSite=Strict`;
}

// ── Session timeout warning (client-side) ────────────────────────────────────
// VIVA CONCEPT 3 – Session: warn user 60 s before server-side timeout
(function () {
    const warningAt = <?= (SESSION_TIMEOUT - 60) * 1000 ?>; // 19 min in ms
    setTimeout(function () {
        if (confirm('Your session will expire in 1 minute due to inactivity. Click OK to stay logged in.')) {
            // Ping server to refresh session
            fetch('<?= BASE_URL ?>/ping.php').catch(() => {});
        }
    }, warningAt);
})();
</script>
</body>
</html>
