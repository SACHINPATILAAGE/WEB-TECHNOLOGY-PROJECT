# School Grievance and Communication System
## Shrinath Vidyalay, Tarangphal — Classes 5 to 12

---

## 🚀 Quick Setup on XAMPP

### Prerequisites
- XAMPP (PHP 8.x, MySQL 5.7+ / MariaDB 10.4+, Apache)
- Any modern browser

---

### Step 1 — Copy Project Files
```
Place the `school_grievance` folder inside:
  C:\xampp\htdocs\school_grievance\
```

### Step 2 — Start XAMPP
1. Open XAMPP Control Panel
2. Click **Start** next to **Apache**
3. Click **Start** next to **MySQL**

### Step 3 — Create the Database
1. Open your browser → `http://localhost/phpmyadmin`
2. Click **New** (left panel) — OR skip this step if you run Step 4 (the SQL does it)

### Step 4 — Run SQL Scripts
1. In phpMyAdmin, click the **Import** tab at the top
2. Click **Choose File** → select `school_grievance\sql\schema.sql`
3. Click **Go** → wait for success ✅
4. Now click **Import** again
5. Choose `school_grievance\sql\seed.sql` → click **Go** ✅

> **Alternative:** Use MySQL CLI:
> ```bash
> mysql -u root -p < C:\xampp\htdocs\school_grievance\sql\schema.sql
> mysql -u root -p < C:\xampp\htdocs\school_grievance\sql\seed.sql
> ```

### Step 5 — Configure Database (if needed)
Open `school_grievance\config\config.php` and verify:
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'school_grievance');
define('DB_USER', 'root');
define('DB_PASS', '');  // Default XAMPP has no password
```

### Step 6 — Set Uploads Folder Permissions
The `uploads/` folder must be writable by Apache.
On Windows/XAMPP this is usually automatic.

### Step 7 — Open in Browser
```
http://localhost/school_grievance/
```

---

## 🔐 Demo Login Credentials

> **Password for ALL accounts: `Demo@1234`**

| Role | Login With | Identifier |
|------|-----------|------------|
| **Admin** | Email | `admin@shrinathvidyalay.edu` |
| **Principal** | Email | `principal@shrinathvidyalay.edu` |
| **Teacher** (Smt. Priya Patil — Cl. 7A) | Email | `priya.patil@shrinathvidyalay.edu` |
| **Student** (Rahul Desai — Cl. 7A) | Roll Number | `2024-7A-001` |
| **Student** (Priya Kulkarni — Cl. 11A) | Roll Number | `2024-11A-001` |
| **Parent** (Suresh Desai) | Mobile | `9876543210` |

> **Note:** The login hint box on `login.php` also shows these credentials.

---

## 📁 Project Folder Structure

```
school_grievance/
├── config/
│   ├── config.php          # App constants, DB credentials, encryption key
│   └── db.php              # PDO singleton connection
├── includes/
│   ├── auth.php            # Session management, login, logout, require_role()
│   ├── functions.php       # CSRF, encrypt/decrypt, file upload, log_activity()
│   ├── header.php          # Global HTML header (navbar, notifications)
│   └── footer.php          # Global HTML footer (Bootstrap JS)
├── student/
│   ├── dashboard.php       # Student home page
│   ├── submit_grievance.php# Submit complaint with optional file
│   ├── my_grievances.php   # List own complaints (filterable)
│   ├── track.php           # Timeline view of one complaint + feedback
│   └── homework.php        # View homework/notes/announcements
├── parent/
│   ├── dashboard.php       # Parent home page
│   ├── children.php        # Linked children list
│   ├── submit_grievance.php# Submit on behalf of child
│   ├── child_detail.php    # Child's homework + complaints
│   └── grievances.php      # All complaints for all children
├── teacher/
│   ├── dashboard.php       # Teacher home page
│   ├── grievances.php      # Grievances assigned to teacher + update
│   ├── homework.php        # CRUD homework/notes/announcements
│   └── enter_complaint.php # Enter paper complaint on behalf of student
├── admin/
│   ├── dashboard.php       # Stats, escalation check
│   ├── grievances.php      # All grievances + filter + update
│   ├── users.php           # CRUD all users
│   ├── classes.php         # Manage classes & sections
│   ├── categories.php      # Grievance categories CRUD
│   ├── activity_log.php    # Full activity log viewer
│   ├── notifications.php   # Send bulk notifications
│   └── reports.php         # Resolution reports
├── assets/
│   ├── css/style.css       # Custom styles (Bootstrap 5 base)
│   └── js/main.js          # Validation, password strength, UX
├── uploads/                # Uploaded files (protected by .htaccess)
│   ├── .htaccess           # Block direct access
│   ├── grievances/         # Complaint attachments
│   ├── homework/           # Homework file uploads
│   └── profiles/           # Profile photos
├── sql/
│   ├── schema.sql          # All CREATE TABLE statements
│   └── seed.sql            # Sample data + demo users
├── index.php               # Landing page / redirect
├── login.php               # Login form
├── logout.php              # Destroy session + cookie
├── forgot_password.php     # OTP-based password reset
├── change_password.php     # Change password (logged-in)
├── profile.php             # View/edit profile + photo
├── notifications.php       # View all notifications
├── download.php            # Secure file download controller
├── ping.php                # Session keepalive (AJAX)
├── README.md               # This file
└── MAPPING.md              # Viva concept → file mapping
```

---

## 🧪 Testing Flows

After setup, test these flows in order:

1. **Login as Admin** → Create users, manage categories
2. **Login as Teacher** → Post homework, handle grievance
3. **Login as Student (Cl. 7)** → Submit complaint, upload file, track it
4. **Login as Student (Cl. 11)** → Submit anonymous complaint (verify encryption)
5. **Login as Parent** → View child's complaint + homework
6. **Login as Principal** → Update grievance status, view reports
7. **Admin** → View activity log, see all actions recorded

---

## ⚙️ Technical Notes

- **PHP Version:** 8.0 or higher required
- **Encryption:** AES-256-CBC via `openssl_encrypt()` — ENCRYPT_KEY in `config.php`
- **Passwords:** bcrypt (`PASSWORD_BCRYPT`) via `password_hash()`
- **Session Timeout:** 20 minutes of inactivity
- **File Uploads:** Max 2MB, allowed types: jpg, png, pdf, docx
- **CSRF:** Every POST form includes a `csrf_token()` hidden field
- **SQL Injection:** 100% PDO prepared statements — no raw user input in SQL

---

## 🐛 Common Issues

| Problem | Solution |
|---------|----------|
| Blank white page | Enable error display in `config.php` or check Apache error logs |
| "DB connection failed" | Ensure MySQL is running; check DB_USER/DB_PASS in config.php |
| File upload fails | Check `uploads/` folder exists and is writable |
| Session expires too fast | Increase SESSION_TIMEOUT in config.php |
| Images not loading | Verify BASE_URL matches your XAMPP path |
