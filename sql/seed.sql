-- ==============================================================================
-- School Grievance and Communication System
-- Institution: Shrinath Vidyalay, Tarangphal
-- Seed Data Script: seed.sql
-- All default user passwords: 'Demo@1234'
-- ==============================================================================

USE `school_grievance`;

-- Disable FK checks during mass insertion to avoid constraint sequencing issues
SET FOREIGN_KEY_CHECKS = 0;

-- Clean existing data
TRUNCATE TABLE `remember_tokens`;
TRUNCATE TABLE `activity_logs`;
TRUNCATE TABLE `feedback`;
TRUNCATE TABLE `notifications`;
TRUNCATE TABLE `announcements`;
TRUNCATE TABLE `attachments`;
TRUNCATE TABLE `homework`;
TRUNCATE TABLE `grievance_updates`;
TRUNCATE TABLE `grievances`;
TRUNCATE TABLE `categories`;
TRUNCATE TABLE `parent_student`;
TRUNCATE TABLE `users`;
TRUNCATE TABLE `sections`;
TRUNCATE TABLE `classes`;
TRUNCATE TABLE `roles`;

SET FOREIGN_KEY_CHECKS = 1;

-- ==============================================================================
-- 1. Master Data: Roles
-- ==============================================================================
INSERT INTO `roles` (`id`, `name`, `description`) VALUES
(1, 'student', 'Enrolled student submitting grievances and viewing academics'),
(2, 'parent', 'Registered parent or guardian linked to student accounts'),
(3, 'teacher', 'Teaching staff handling classroom grievances and homework'),
(4, 'principal', 'Head of institution overseeing escalation and governance'),
(5, 'admin', 'System administrator managing configuration and user roles');

-- ==============================================================================
-- 2. Master Data: Classes (Class 5 through Class 12)
-- ==============================================================================
INSERT INTO `classes` (`id`, `name`) VALUES
(1, 'Class 5'),
(2, 'Class 6'),
(3, 'Class 7'),
(4, 'Class 8'),
(5, 'Class 9'),
(6, 'Class 10'),
(7, 'Class 11'),
(8, 'Class 12');

-- ==============================================================================
-- 3. Master Data: Sections
-- ==============================================================================
INSERT INTO `sections` (`id`, `name`) VALUES
(1, 'A'),
(2, 'B'),
(3, 'C');

-- ==============================================================================
-- 4. Master Data: Categories
-- Viva Concept: Categorization with automated role-based routing defaults
-- ==============================================================================
INSERT INTO `categories` (`id`, `name`, `description`, `default_assignee_role`) VALUES
(1, 'Academic Issues', 'Curriculum, homework doubts, syllabus completion, teaching style', 'teacher'),
(2, 'Bullying/Ragging', 'Zero-tolerance safety issues, peer harassment, physical or verbal bullying', 'principal'),
(3, 'Infrastructure', 'Classroom facilities, benches, electricity, water coolers, washrooms', 'principal'),
(4, 'Teacher Conduct', 'Teacher punctuality, unfair bias, inappropriate disciplinary behavior', 'principal'),
(5, 'Examination', 'Question paper disputes, grading discrepancies, test schedules', 'teacher'),
(6, 'Canteen/Food', 'Mid-day meal hygiene, canteen food quality, drinking water cleanliness', 'principal'),
(7, 'Transport', 'School bus delays, safety issues, driver conduct, route queries', 'principal'),
(8, 'Other', 'General queries and concerns not covered by specific categories', 'principal');

-- ==============================================================================
-- 5. Seed Users
-- Password for all seed users is 'Demo@1234'
-- Bcrypt Hash: generated with PHP password_hash('Demo@1234', PASSWORD_BCRYPT).
-- ==============================================================================
INSERT INTO `users` (
    `id`, `name`, `email`, `mobile`, `roll_number`, `password_hash`, 
    `role`, `class_id`, `section_id`, `profile_photo`, `is_active`
) VALUES
(
    1,
    'Admin User',
    'admin@shrinathvidyalay.edu',
    '9000000001',
    NULL,
    '$2y$10$I3duY9gDt68/GjoOHqbty..1DdPfoQLOPGolR1vfiLVCgkRwUD9KS',
    'admin',
    NULL,
    NULL,
    NULL,
    1
),
(
    2,
    'Principal Sharma',
    'principal@shrinathvidyalay.edu',
    '9000000002',
    NULL,
    '$2y$10$I3duY9gDt68/GjoOHqbty..1DdPfoQLOPGolR1vfiLVCgkRwUD9KS',
    'principal',
    NULL,
    NULL,
    NULL,
    1
),
(
    3,
    'Smt. Priya Patil',
    'priya.patil@shrinathvidyalay.edu',
    '9000000003',
    NULL,
    '$2y$10$I3duY9gDt68/GjoOHqbty..1DdPfoQLOPGolR1vfiLVCgkRwUD9KS',
    'teacher',
    3, -- Class 7
    1, -- Section A
    NULL,
    1
),
(
    4,
    'Rahul Desai',
    NULL,
    NULL,
    '2024-7A-001',
    '$2y$10$I3duY9gDt68/GjoOHqbty..1DdPfoQLOPGolR1vfiLVCgkRwUD9KS',
    'student',
    3, -- Class 7
    1, -- Section A
    NULL,
    1
),
(
    5,
    'Priya Kulkarni',
    NULL,
    NULL,
    '2024-11A-001',
    '$2y$10$I3duY9gDt68/GjoOHqbty..1DdPfoQLOPGolR1vfiLVCgkRwUD9KS',
    'student',
    7, -- Class 11
    1, -- Section A
    NULL,
    1
),
(
    6,
    'Suresh Desai',
    'suresh.desai@gmail.com',
    '9876543210',
    NULL,
    '$2y$10$I3duY9gDt68/GjoOHqbty..1DdPfoQLOPGolR1vfiLVCgkRwUD9KS',
    'parent',
    NULL,
    NULL,
    NULL,
    1
);

-- ==============================================================================
-- 6. Parent - Student Mapping
-- Parent Suresh Desai (id=6) linked to Student Rahul Desai (id=4)
-- ==============================================================================
INSERT INTO `parent_student` (`id`, `parent_id`, `student_id`) VALUES
(1, 6, 4);

-- ==============================================================================
-- 7. Seed Grievances
-- 3 Sample tickets covering varied priorities, statuses, categories, and anonymous reporting
-- ==============================================================================
INSERT INTO `grievances` (
    `id`, `ticket_id`, `user_id`, `submitted_by`, `category_id`, 
    `title`, `description`, `description_encrypted`, `incident_date`, 
    `priority`, `status`, `is_anonymous`, `assigned_to`, `escalated`, 
    `class_id`, `section_id`
) VALUES
(
    1,
    'GRV-2026-0001',
    4, -- Rahul Desai
    NULL,
    1, -- Academic Issues
    'Homework not explained properly',
    'Mathematics homework questions from Chapter 4 Linear Equations were given without formula explanation in class. Many students are struggling with step-by-step methods.',
    0,
    '2026-10-09',
    'Medium',
    'Under Review',
    0,
    3, -- Assigned to Teacher Priya Patil
    0,
    3, -- Class 7
    1  -- Section A
),
(
    2,
    'GRV-2026-0002',
    5, -- Priya Kulkarni
    NULL,
    3, -- Infrastructure
    'Broken fan in class 11',
    'The ceiling fan near row 3 is vibrating heavily and making loud screeching noise during afternoon lectures. Needs maintenance.',
    0,
    '2026-10-10',
    'Low',
    'Submitted',
    0,
    NULL,
    0,
    7, -- Class 11
    1  -- Section A
),
(
    3,
    'GRV-2026-0003',
    4, -- Rahul Desai (identity hidden in public views due to is_anonymous=1)
    NULL,
    2, -- Bullying/Ragging
    'Anonymous bullying complaint',
    'Senior students are intimidating younger students near the bicycle stand after 4 PM and blocking the exit gate.',
    0,
    '2026-10-11',
    'High',
    'In Progress',
    1, -- Anonymous
    2, -- Assigned to Principal Sharma
    0,
    3, -- Class 7
    1  -- Section A
);

-- ==============================================================================
-- 8. Grievance Updates Timeline
-- Audit history trail for GRV-2026-0001
-- ==============================================================================
INSERT INTO `grievance_updates` (`id`, `grievance_id`, `updated_by`, `status`, `remarks`) VALUES
(
    1,
    1,
    3, -- Smt. Priya Patil
    'Under Review',
    'Acknowledged ticket. Reviewing the homework problem set and lesson plan with math coordinator.'
),
(
    2,
    1,
    3, -- Smt. Priya Patil
    'In Progress',
    'Discussed with subject teacher. A dedicated 30-minute revision session has been scheduled for upcoming Monday morning.'
);

-- ==============================================================================
-- 9. Homework & Study Material
-- 3 Entries for Class 7 Section A
-- ==============================================================================
INSERT INTO `homework` (
    `id`, `teacher_id`, `class_id`, `section_id`, 
    `subject`, `title`, `description`, `due_date`, `type`, `is_active`
) VALUES
(
    1,
    3, -- Smt. Priya Patil
    3, -- Class 7
    1, -- Section A
    'Mathematics',
    'Chapter 4 Linear Equations Practice Set 4.2',
    'Complete questions 1 to 8 in your homework notebook. Show all intermediate simplification steps clearly.',
    '2026-10-15',
    'Homework',
    1
),
(
    2,
    3, -- Smt. Priya Patil
    3, -- Class 7
    1, -- Section A
    'Science',
    'Notes: Plant Cell & Animal Cell Diagrams',
    'Download and study the comparative notes on organelles. Prepare neat diagrams with labels for Friday quiz.',
    '2026-10-18',
    'Notes',
    1
),
(
    3,
    3, -- Smt. Priya Patil
    3, -- Class 7
    1, -- Section A
    'English',
    'Essay: My Visit to an Agricultural Fair',
    'Write a 250-word descriptive essay highlighting local farming innovations and exhibitions observed.',
    '2026-10-20',
    'Homework',
    1
);

-- ==============================================================================
-- 10. Announcements
-- School-wide notice by Principal and class-specific notice by Teacher
-- ==============================================================================
INSERT INTO `announcements` (`id`, `created_by`, `class_id`, `section_id`, `title`, `content`, `is_active`) VALUES
(
    1,
    2, -- Principal Sharma
    NULL, -- All classes
    NULL, -- All sections
    'Annual Sports Meet 2026 Schedule',
    'Shrinath Vidyalay Annual Sports Day will take place on 24th October 2026. Selection trials for track & field events will commence next Tuesday after school hours.',
    1
),
(
    2,
    3, -- Smt. Priya Patil
    3, -- Class 7
    1, -- Section A
    'Parent-Teacher Meeting for Class 7-A',
    'Dear Parents, our mid-term Parent-Teacher Meeting (PTM) is scheduled for this Saturday between 10:00 AM and 1:00 PM in Room 12 to review student progress.',
    1
);

-- ==============================================================================
-- 11. Notifications
-- Sample notification center items
-- ==============================================================================
INSERT INTO `notifications` (`id`, `user_id`, `title`, `message`, `link`, `is_read`) VALUES
(
    1,
    4, -- Rahul Desai
    'Grievance Status Updated',
    'Your grievance GRV-2026-0001 status changed to Under Review.',
    'grievances/view.php?ticket=GRV-2026-0001',
    0
),
(
    2,
    6, -- Suresh Desai (Parent)
    'New Homework Assigned',
    'Mathematics homework "Practice Set 4.2" has been assigned for Rahul Desai. Due Date: 15-Oct-2026.',
    'homework/index.php',
    0
);
