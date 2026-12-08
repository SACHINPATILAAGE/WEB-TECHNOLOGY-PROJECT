# MAPPING.md — Viva Concept to Code Mapping
## School Grievance and Communication System
### Shrinath Vidyalay, Tarangphal

Use this file during your viva to point to **exact files and functions** for each concept.

---

## Concept 1 — PHP Includes (`require_once`)

> **What:** Code reuse — header, footer, config, and functions files included with `require_once`

| File | Line / Function | What it does |
|------|----------------|-------------|
| `student/dashboard.php` | Top: `require_once '../includes/auth.php'` | Loads session + auth logic |
| `student/dashboard.php` | Bottom: `include '../includes/footer.php'` | Renders common footer |
| `includes/header.php` | `require_once __DIR__.'/../includes/auth.php'` | Header includes auth itself |
| Every page | `include __DIR__ . '/includes/header.php'` | Single header used everywhere |
| Every page | `include __DIR__ . '/includes/footer.php'` | Single footer used everywhere |

**Say in viva:** *"I use `require_once` for config.php, db.php, auth.php, and functions.php so there is no duplicate code. The header and footer are included on every page with `include`."*

---

## Concept 2 — Database CRUD with PDO Prepared Statements

> **What:** All database operations use PDO prepared statements. Never raw user input in SQL.

| Operation | File | Function / Code |
|-----------|------|-----------------|
| **C**reate Grievance | `student/submit_grievance.php` | `$pdo->prepare("INSERT INTO grievances ...")` |
| **R**ead Grievances | `student/my_grievances.php` | `$pdo->prepare("SELECT ... WHERE user_id = ?")` |
| **U**pdate Status | `admin/grievances.php` | `$pdo->prepare("UPDATE grievances SET status=? WHERE id=?")` |
| **D**elete Homework | `teacher/homework.php` | Soft delete: `UPDATE homework SET is_active=0` |
| PDO connection | `config/db.php` | `function db(): PDO` (singleton) |
| User CRUD | `admin/users.php` | Full add/edit/delete/activate for all roles |
| Category CRUD | `admin/categories.php` | Full CRUD for grievance categories |

**Say in viva:** *"I use PDO prepared statements everywhere. The `?` placeholder is bound separately from the SQL, so SQL injection is impossible. The `db()` function in db.php returns a singleton PDO connection."*

---

## Concept 3 — Session Management

> **What:** Session stores user_id, name, role. Regenerated on login. Timeout after 20 min.

| Feature | File | Code |
|---------|------|------|
| session_start() | `includes/auth.php` | Line ~20: `session_start()` with secure cookie params |
| session_regenerate_id | `includes/auth.php` | `login_user()` → `session_regenerate_id(true)` |
| Session timeout (20 min) | `includes/auth.php` | `time() - $_SESSION['last_active'] > SESSION_TIMEOUT` |
| Store user in session | `includes/auth.php` | `$_SESSION['user_id'], ['name'], ['role']` |
| Session destroy | `includes/auth.php` | `logout_user()` → `session_unset(); session_destroy()` |
| Session keepalive | `ping.php` | Sets `$_SESSION['last_active'] = time()` |
| Timeout warning (JS) | `includes/footer.php` | `setTimeout` warns user 60s before timeout |

**Say in viva:** *"After login, I call `session_regenerate_id(true)` to prevent session fixation attacks. Every page load updates `$_SESSION['last_active']`. If inactive for 20 minutes, the session is destroyed and the user is redirected to login."*

---

## Concept 4 — Cookies

> **What:** Two cookies: (1) Remember Me — secure auth token, (2) Theme — light/dark preference.

| Feature | File | Code |
|---------|------|------|
| Remember Me checkbox | `login.php` | `<input type="checkbox" name="remember_me">` |
| Set Remember Me cookie | `includes/auth.php` | `setcookie(REMEMBER_COOKIE, $token, [..., 'httponly'=>true, 'samesite'=>'Strict'])` |
| Store token in DB | `includes/auth.php` | `INSERT INTO remember_tokens (user_id, token, expires_at)` |
| Auto-login from cookie | `includes/auth.php` | Top: reads `$_COOKIE[REMEMBER_COOKIE]`, queries DB |
| Delete cookie on logout | `includes/auth.php` | `setcookie(REMEMBER_COOKIE, '', time()-3600, ...)` |
| Theme cookie (JS) | `includes/footer.php` | `toggleTheme()` sets `document.cookie = 'sgcs_theme=...'` |
| Read theme cookie (PHP) | `includes/header.php` | `$theme = $_COOKIE['sgcs_theme'] ?? 'light'` |

**Say in viva:** *"The Remember Me cookie stores a random 64-char token. The token is also saved in the `remember_tokens` DB table. On next visit, the token is looked up and if valid, the user is auto-logged in. The cookie is HttpOnly (JavaScript can't read it) and SameSite=Strict (CSRF protection)."*

---

## Concept 5 — GET and POST Methods

> **What:** GET for read/filter pages. POST for all forms that change data. Wrong method is rejected.

| Operation | Method | File | Code |
|-----------|--------|------|------|
| Login form | POST | `login.php` | `if ($_SERVER['REQUEST_METHOD'] === 'POST')` |
| Filter grievances | GET | `student/my_grievances.php` | `?status=pending&priority=High` |
| Search users | GET | `admin/users.php` | `?role=teacher&search=Priya` |
| Submit grievance | POST | `student/submit_grievance.php` | Form `method="POST"` |
| Update homework | POST | `teacher/homework.php` | Form `method="POST"` |
| Delete user | POST | `admin/users.php` | Form `method="POST" action="users.php?delete=1"` |
| Download file | GET | `download.php` | `?file=abc123.pdf&type=attachment` |
| Activity log filter | GET | `admin/activity_log.php` | `?action=LOGIN&date_from=2026-01-01` |

**Say in viva:** *"GET is used for reading data — it's bookmarkable and safe to repeat. POST is used for anything that changes the database — creates, updates, deletes. I explicitly check `$_SERVER['REQUEST_METHOD']` before processing any POST action."*

---

## Concept 6 — Encryption

> **What:** (a) AES-256-CBC for sensitive complaint text. (b) bcrypt for passwords.

| Feature | File | Function |
|---------|------|----------|
| AES key defined | `config/config.php` | `define('ENCRYPT_KEY', '...')` |
| Encrypt complaint | `includes/functions.php` | `encrypt_field(string $plaintext): string` |
| Decrypt complaint | `includes/functions.php` | `decrypt_field(string $data): string` |
| When encrypted | `student/submit_grievance.php` | If `is_anonymous` OR category is Bullying |
| Where decrypted | `student/track.php`, `admin/grievances.php` | `decrypt_field($grievance['description'])` |
| Password hashing | `includes/auth.php` | `password_hash($newPwd, PASSWORD_BCRYPT)` |
| Password verify | `includes/auth.php` | `password_verify($plaintext, $hash)` |
| Change password | `change_password.php` | verify old, hash new |
| Reset password | `forgot_password.php` | `password_hash($newPwd, PASSWORD_BCRYPT)` |

**Say in viva:** *"I use two types of encryption. For passwords, I use PHP's `password_hash()` with bcrypt — it automatically salts and stretches the hash. For complaint text, I use `openssl_encrypt()` with AES-256-CBC. A random 16-byte IV is generated for every encryption and stored with the ciphertext."*

---

## Concept 7 — Validation

> **What:** Client-side (HTML5 + JavaScript) AND server-side (PHP). Sanitize all output with `h()`.

| Validation | File | Code |
|-----------|------|------|
| HTML5 required/pattern | All forms | `required`, `pattern="..."`, `minlength`, `maxlength` |
| Bootstrap validation class | All forms | `class="needs-validation"` + JS in main.js |
| Password strength meter | `main.js` | `getPasswordStrength()` + strength bar |
| Phone format (JS) | `main.js` | `validatePhone()`, strips non-digits |
| File size check (JS) | `main.js` | `file.size > 2*1024*1024` alert |
| CSRF token | `includes/functions.php` | `csrf_token()` + `verify_csrf()` |
| XSS prevention | `includes/functions.php` | `h()` = `htmlspecialchars()` — used everywhere |
| Server email check | `profile.php` | `filter_var($email, FILTER_VALIDATE_EMAIL)` |
| Server phone check | `profile.php` | `preg_match('/^[6-9]\d{9}$/', $mobile)` |
| Password strength (PHP) | `change_password.php` | regex for uppercase + number + length |
| Allowed file types | `includes/functions.php` | `handle_upload()` checks MIME + extension |

**Say in viva:** *"I have two layers of validation. The first layer is client-side — HTML5 attributes and JavaScript in main.js. The second layer is server-side PHP — every POST handler re-validates all inputs. `h()` is my shorthand for `htmlspecialchars()` which prevents XSS attacks. CSRF tokens prevent cross-site request forgery."*

---

## Concept 8 — Authentication and Authorization

> **What:** Login by roll number (students), mobile/email (parents), email (staff). `require_role()` on every page.

| Feature | File | Function |
|---------|------|---------|
| Login handler | `includes/auth.php` | `login_user($identifier, $password, $remember)` |
| Query by roll/email/mobile | `includes/auth.php` | `WHERE (roll_number=? OR email=? OR mobile=?)` |
| Role-based redirect | `login.php` | `$dashboards[$result['role']]` |
| Protect any page | All pages | `require_role(['teacher','admin'])` |
| 403 page | `includes/auth.php` | `require_role()` → HTTP 403 + error page |
| Check logged in | `includes/auth.php` | `is_logged_in()` |
| Get current user | `includes/auth.php` | `current_user()` (cached) |

**Say in viva:** *"I call `require_role(['teacher'])` at the top of every teacher page. This calls `require_login()` first (redirects if not logged in), then checks `$_SESSION['role']`. If the role doesn't match, I return HTTP 403. Students can only see their own data — I always filter SQL by `user_id = $_SESSION['user_id']`."*

---

## Concept 9 — File/Image Upload and Download

> **What:** Validate type + size, rename to random name, store in /uploads. Download via download.php only.

| Feature | File | Function/Code |
|---------|------|---------------|
| Upload handler | `includes/functions.php` | `handle_upload(array $file, string $subdir): array` |
| MIME type check | `includes/functions.php` | `finfo::file()` — NOT trusting `$_FILES['type']` |
| Extension whitelist | `config/config.php` | `define('ALLOWED_TYPES', ['jpg','png','pdf','docx'])` |
| Size limit | `config/config.php` | `define('MAX_FILE_SIZE', 2*1024*1024)` |
| Random filename | `includes/functions.php` | `bin2hex(random_bytes(16)) . '.' . $ext` |
| Store in uploads/ | `includes/functions.php` | `move_uploaded_file($tmp, $dest)` |
| Block direct access | `uploads/.htaccess` | `Deny from all` |
| Download controller | `download.php` | Checks auth + logs + sends via `readfile()` |
| DB record | All upload handlers | `INSERT INTO attachments (filename_stored, ...)` |
| Profile photo | `profile.php` | `handle_upload($_FILES['profile_photo'], 'profiles')` |

**Say in viva:** *"Uploaded files are stored with random hex names so users can't guess URLs. The uploads folder is protected by .htaccess. All downloads go through download.php which first checks whether the logged-in user has permission to see that file. The download is logged in activity_logs."*

---

## Concept 10 — Activity Log

> **What:** Every important action is recorded in `activity_logs` table with user, action, details, IP, timestamp.

| Feature | File | Code |
|---------|------|------|
| Log function | `includes/functions.php` | `log_activity(string $action, string $details, ?int $userId)` |
| Login logged | `includes/auth.php` | `log_activity('LOGIN', 'Successful login')` |
| Logout logged | `includes/auth.php` | `log_activity('LOGOUT', 'User logged out')` |
| Failed login | `includes/auth.php` | `log_activity('LOGIN_FAIL', ...)` |
| Grievance submit | `student/submit_grievance.php` | `log_activity('SUBMIT_GRIEVANCE', ...)` |
| Status update | `admin/grievances.php` | `log_activity('UPDATE_GRIEVANCE_STATUS', ...)` |
| File download | `download.php` | `log_activity('DOWNLOAD', ...)` |
| Auto-escalation | `includes/functions.php` | `log_activity('ESCALATE', ...)` |
| View logs (Admin) | `admin/activity_log.php` | Filter by user/action/date, paginated, CSV export |

**Say in viva:** *"Every significant action calls `log_activity()`. It records the user ID, action code, details, and the visitor's IP address. The admin can view and filter the full log at admin/activity_log.php. This is an audit trail — useful for investigating incidents."*

---

## Quick Reference — Business Rules in Code

| Rule | File | Implementation |
|------|------|---------------|
| Classes 5-10: no phones | `teacher/enter_complaint.php` | Teacher enters complaint on behalf |
| Classes 11-12: can use phones | Both student pages work normally | No restriction applied |
| Parent notification (5-10) | `student/submit_grievance.php` | After insert, `send_notification()` to parent |
| Auto-escalation after 7 days | `includes/functions.php` | `check_escalations()` → `admin/dashboard.php` |
| Anonymous complaints encrypted | `student/submit_grievance.php` | `encrypt_field($description)` |
| Ticket ID format | `includes/functions.php` | `generate_ticket_id()` → GRV-2026-0001 |
| Status flow | `admin/grievances.php` | ENUM enforced in DB + PHP validation |
| Feedback on resolved | `student/track.php` | Show form only when status = Resolved/Closed |
| Reopen rejected | `student/track.php` | "Reopen" button → status = Submitted |
