/**
 * main.js – Shrinath Vidyalay Grievance System
 * Client-side validation, UX helpers, and VIVA CONCEPT demonstrations.
 *
 * VIVA CONCEPT 7 – Validation:
 * All forms also validate on the server side (PHP) – JS is the first line of defense.
 */

/* ── Run after DOM is loaded ────────────────────────────── */
document.addEventListener('DOMContentLoaded', function () {

    // 1. Bootstrap 5 form validation (uses HTML5 constraint API)
    // This adds visual feedback (red/green borders) on submit
    (function () {
        'use strict';
        const forms = document.querySelectorAll('.needs-validation');
        forms.forEach(function (form) {
            form.addEventListener('submit', function (e) {
                if (!form.checkValidity()) {
                    e.preventDefault();
                    e.stopPropagation();
                }
                form.classList.add('was-validated');
            }, false);
        });
    })();

    // 2. Password strength meter
    const pwdInput = document.getElementById('new_password');
    const bar      = document.getElementById('pwd-strength-bar');
    const label    = document.getElementById('pwd-strength-label');

    if (pwdInput && bar) {
        pwdInput.addEventListener('input', function () {
            const score = getPasswordStrength(this.value);
            const colors = ['danger', 'warning', 'info', 'success'];
            const labels = ['Weak', 'Fair', 'Good', 'Strong'];
            const widths = ['25', '50', '75', '100'];

            bar.style.width  = widths[score] + '%';
            bar.className    = 'progress-bar bg-' + colors[score];
            if (label) label.textContent = labels[score];
        });
    }

    // 3. File size check before upload
    const fileInputs = document.querySelectorAll('input[type="file"]');
    fileInputs.forEach(function (inp) {
        inp.addEventListener('change', function () {
            const maxSize = parseInt(this.dataset.maxBytes || '', 10) || (2 * 1024 * 1024);
            if (this.files[0] && this.files[0].size > maxSize) {
                const maxMb = Math.round(maxSize / (1024 * 1024));
                alert(`File is too large. Maximum allowed size is ${maxMb} MB.`);
                this.value = '';
            }
        });
    });

    // 4. Phone number format: allow only digits
    const phoneInputs = document.querySelectorAll('input[data-type="phone"]');
    phoneInputs.forEach(function (inp) {
        inp.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').substring(0, 10);
        });
    });

    // 5. Auto-dismiss alerts after 5 seconds
    document.querySelectorAll('.alert:not(.alert-permanent)').forEach(function (alert) {
        setTimeout(function () {
            const bsAlert = bootstrap.Alert.getOrCreateInstance(alert);
            bsAlert.close();
        }, 5000);
    });

    // 6. Confirm before delete/reject actions
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
        el.addEventListener('click', function (e) {
            if (!confirm(this.getAttribute('data-confirm') || 'Are you sure?')) {
                e.preventDefault();
            }
        });
    });

    // 7. Show/hide anonymous warning
    const anonCheck = document.getElementById('is_anonymous');
    const anonWarn  = document.getElementById('anon-warning');
    if (anonCheck && anonWarn) {
        anonCheck.addEventListener('change', function () {
            anonWarn.classList.toggle('d-none', !this.checked);
        });
    }

    // 8. Character counter for textarea
    document.querySelectorAll('textarea[maxlength]').forEach(function (ta) {
        const counter = document.createElement('small');
        counter.className = 'text-muted';
        ta.parentNode.appendChild(counter);
        const update = () => {
            counter.textContent = ta.value.length + ' / ' + ta.getAttribute('maxlength');
        };
        ta.addEventListener('input', update);
        update();
    });
});

// ─── Helpers ────────────────────────────────────────────────────────────────

/**
 * getPasswordStrength()
 * Returns 0=weak, 1=fair, 2=good, 3=strong
 * VIVA CONCEPT 7 – Validation: password strength
 */
function getPasswordStrength(pwd) {
    let score = 0;
    if (pwd.length >= 8)              score++;
    if (/[A-Z]/.test(pwd))           score++;
    if (/[0-9]/.test(pwd))           score++;
    if (/[^A-Za-z0-9]/.test(pwd))    score++;
    return Math.min(score - 1, 3);   // 0-3
}

/**
 * validatePhone() – Ensure 10-digit mobile number
 * VIVA CONCEPT 7 – Validation: phone format
 */
function validatePhone(value) {
    return /^[6-9]\d{9}$/.test(value); // Indian mobile format
}

/**
 * showLoading() – Show a spinner on a button while form submits
 */
function showLoading(btn) {
    btn.disabled = true;
    btn.dataset.originalText = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Please wait...';
}
