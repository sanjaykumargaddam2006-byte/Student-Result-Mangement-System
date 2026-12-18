<?php
// Force browser to NEVER cache this dynamic page
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

session_start();
require_once '../includes/config.php';

// Authentication Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') { 
    header("Location: ../index.php"); 
    exit(); 
}

// Ensure faculty_id can be NULL for Admin posts/uploads
$conn->query("ALTER TABLE announcements MODIFY faculty_id INT NULL");
$conn->query("ALTER TABLE results MODIFY faculty_id INT NULL");

// Auto-create reports table if it doesn't exist
$conn->query("CREATE TABLE IF NOT EXISTS student_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    faculty_id INT,
    student_id INT,
    message TEXT,
    admin_reply TEXT,
    status ENUM('pending', 'resolved') DEFAULT 'pending',
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

$success_message = ''; 
$error_message = '';

// =========================================================
// 1. CSV EXPORT HANDLER (Must run before HTML output)
// =========================================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['student_action']) && $_POST['student_action'] === 'download_students') {
    if (!empty($_POST['selected_students'])) {
        $student_ids = implode(',', array_map('intval', $_POST['selected_students']));
        $export_query = "SELECT students.roll_no, students.full_name, users.email, students.course, students.department, students.year, students.contact, IFNULL(AVG(results.total_marks), 0) as average_marks 
                  FROM students JOIN users ON students.user_id = users.id LEFT JOIN results ON students.id = results.student_id 
                  WHERE students.id IN ($student_ids) GROUP BY students.id";
        $export_result = $conn->query($export_query);
        
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="Student_Export_'.date('Ymd').'.csv"');
        $output_stream = fopen('php://output', 'w');
        
        fputcsv($output_stream, ['Roll Number', 'Full Name', 'Email Address', 'Course', 'Department', 'Academic Year', 'Contact Number', 'Overall Average', 'Academic Status']);
        
        while ($row = $export_result->fetch_assoc()) {
            $average = round($row['average_marks'], 1);
            $academic_status = ($average >= 70) ? 'Excellent' : (($average > 0 && $average < 50) ? 'At Risk' : (($average == 0) ? 'No Results' : 'Good Standing'));
            fputcsv($output_stream, [$row['roll_no'], $row['full_name'], $row['email'], $row['course'], $row['department'], $row['year'], $row['contact'], $average.'%', $academic_status]);
        }
        fclose($output_stream);
        exit(); 
    } else {
        $error_message = "Please select at least one student to download.";
    }
}

// =========================================================
// 2. ACTION HANDLERS (Students, Faculty, Announcements, Results, Reports)
// =========================================================
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action_type = $_POST['student_action'] ?? $_POST['faculty_action'] ?? $_POST['announcement_action'] ?? $_POST['result_action'] ?? '';
    
    // --- RESOLVE FACULTY REPORTS ---
    if ($action_type === 'resolve_report') {
        $report_id = (int)$_POST['report_id'];
        $reply = trim($_POST['admin_reply'] ?? '');
        if(empty($reply)) $reply = "Resolved by Admin.";
        $reply = $conn->real_escape_string($reply);
        
        $conn->query("UPDATE student_reports SET admin_reply='$reply', status='resolved', is_read=0 WHERE id=$report_id");
        $success_message = "Report marked as resolved and faculty notified.";
    }
    // --- STUDENTS ---
    elseif ($action_type === 'add_student') {
        $email_address = $conn->real_escape_string(trim($_POST['email'])); 
        $roll_number = $conn->real_escape_string(trim($_POST['roll_no']));
        if ($conn->query("SELECT id FROM users WHERE email='$email_address'")->num_rows > 0) { $error_message = "Email already in use."; }
        elseif ($conn->query("SELECT id FROM students WHERE roll_no='$roll_number'")->num_rows > 0) { $error_message = "Roll Number exists."; }
        else {
            $conn->query("INSERT INTO users (email, password, role, status) VALUES ('$email_address', '{$_POST['password']}', 'student', 'active')");
            $new_user_id = $conn->insert_id;
            $conn->query("INSERT INTO students (user_id, roll_no, full_name, father_name, course, year, department, contact, email, parent_contact, parent_email, address) VALUES ($new_user_id, '$roll_number', '{$_POST['full_name']}', '{$_POST['father_name']}', '{$_POST['course']}', {$_POST['year']}, '{$_POST['department']}', '{$_POST['contact']}', '$email_address', '{$_POST['parent_contact']}', '{$_POST['parent_email']}', '{$_POST['address']}')");
            $success_message = "Student added successfully.";
        }
    } 
    elseif ($action_type === 'bulk_upload_students') {
        if(isset($_FILES['bulk_file']) && $_FILES['bulk_file']['error'] == 0 && strtolower(pathinfo($_FILES['bulk_file']['name'], PATHINFO_EXTENSION)) === 'csv') {
            $file_handle = fopen($_FILES['bulk_file']['tmp_name'], "r"); fgetcsv($file_handle); $success_count = 0; $error_count = 0;
            while(($csv_data = fgetcsv($file_handle)) !== FALSE) {
                if(count($csv_data) >= 7) {
                    $email_address = $conn->real_escape_string(trim($csv_data[0])); $password = $conn->real_escape_string(trim($csv_data[1]));
                    $full_name = $conn->real_escape_string(trim($csv_data[2])); $roll_number = $conn->real_escape_string(trim($csv_data[3]));
                    $course_name = $conn->real_escape_string(trim($csv_data[4])); $department_name = $conn->real_escape_string(trim($csv_data[5])); $academic_year = (int)$csv_data[6];
                    $contact_number = isset($csv_data[7]) ? $conn->real_escape_string(trim($csv_data[7])) : '';
                    if ($conn->query("SELECT id FROM users WHERE email='$email_address'")->num_rows == 0 && $conn->query("SELECT id FROM students WHERE roll_no='$roll_number'")->num_rows == 0) {
                        $conn->query("INSERT INTO users (email, password, role, status) VALUES ('$email_address', '$password', 'student', 'active')");
                        $new_user_id = $conn->insert_id;
                        $conn->query("INSERT INTO students (user_id, roll_no, full_name, course, year, department, contact, email) VALUES ($new_user_id, '$roll_number', '$full_name', '$course_name', $academic_year, '$department_name', '$contact_number', '$email_address')");
                        $success_count++;
                    } else { $error_count++; }
                }
            } fclose($file_handle); $success_message = "Bulk Upload Complete! $success_count added. $error_count skipped.";
        } else { $error_message = "Invalid file. CSV required."; }
    }
    elseif ($action_type === 'bulk_upload_results') {
        if(isset($_FILES['bulk_file']) && $_FILES['bulk_file']['error'] == 0 && strtolower(pathinfo($_FILES['bulk_file']['name'], PATHINFO_EXTENSION)) === 'csv') {
            $file_handle = fopen($_FILES['bulk_file']['tmp_name'], "r"); fgetcsv($file_handle); $success_count = 0; $error_count = 0;
            while(($csv_data = fgetcsv($file_handle)) !== FALSE) {
                if(count($csv_data) >= 4) {
                    $roll_number = $conn->real_escape_string(trim($csv_data[0])); 
                    $subject_name = $conn->real_escape_string(trim($csv_data[1]));
                    $theory_marks = (float)$csv_data[2]; 
                    $practical_marks = (float)$csv_data[3]; 
                    $total_marks = $theory_marks + $practical_marks;
                    
                    $grade_letter = 'F';
                    if ($total_marks >= 90) $grade_letter = 'A+';
                    elseif ($total_marks >= 80) $grade_letter = 'A';
                    elseif ($total_marks >= 70) $grade_letter = 'B+';
                    elseif ($total_marks >= 60) $grade_letter = 'B';
                    elseif ($total_marks >= 50) $grade_letter = 'C';
                    
                    $student_query = $conn->query("SELECT id, course, year, department FROM students WHERE roll_no='$roll_number'");
                    if($student_query && $student_query->num_rows > 0) { 
                        $student_data = $student_query->fetch_assoc();
                        $stu_id = $student_data['id'];
                        $res_check = $conn->query("SELECT id FROM results WHERE student_id=$stu_id AND subject_name='$subject_name'");
                        if ($res_check->num_rows > 0) {
                            $conn->query("UPDATE results SET theory_marks=$theory, practical_marks=$practical, total_marks=$total, grade='$grade_letter', status='published', faculty_id=NULL WHERE student_id=$stu_id AND subject_name='$subject_name'");
                        } else {
                            $conn->query("INSERT INTO results (student_id, faculty_id, subject_name, course, year, department, theory_marks, practical_marks, total_marks, grade, status) VALUES ($stu_id, NULL, '$subject_name', '{$student_data['course']}', {$student_data['year']}, '{$student_data['department']}', $theory_marks, $practical_marks, $total_marks, '$grade_letter', 'published')");
                        }
                        $success_count++;
                    } else { $error_count++; }
                }
            } fclose($file_handle); $success_message = "Bulk Result Upload Complete! $success_count records saved. $error_count skipped.";
        } else { $error_message = "Invalid file. CSV required."; }
    }
    elseif ($action_type === 'edit_student') {
        $target_user_id = (int)$_POST['user_id']; $email_address = $conn->real_escape_string(trim($_POST['email']));
        if ($conn->query("SELECT id FROM users WHERE email='$email_address' AND id != $target_user_id")->num_rows > 0) { $error_message = "Email in use."; }
        else {
            $conn->query("UPDATE users SET email='$email_address' WHERE id=$target_user_id");
            $conn->query("UPDATE students SET full_name='{$_POST['full_name']}', roll_no='{$_POST['roll_no']}', course='{$_POST['course']}', department='{$_POST['department']}', year={$_POST['year']}, email='$email_address', contact='{$_POST['contact']}', father_name='{$_POST['father_name']}', parent_contact='{$_POST['parent_contact']}', parent_email='{$_POST['parent_email']}', address='{$_POST['address']}' WHERE id={$_POST['student_id']}");
            $success_message = "Student details updated.";
        }
    } 
    elseif ($action_type === 'delete_student') { 
        $conn->query("DELETE FROM students WHERE user_id={$_POST['user_id']}"); 
        $conn->query("DELETE FROM users WHERE id={$_POST['user_id']}"); 
        $success_message = "Student deleted."; 
    }
    elseif ($action_type === 'toggle_status') { 
        $new_status = ($_POST['current_status'] === 'active') ? 'blocked' : 'active'; 
        $conn->query("UPDATE users SET status='$new_status' WHERE id={$_POST['user_id']}"); 
        $success_message = "Account status updated."; 
    }
    elseif ($action_type === 'reset_password') { 
        $new_pwd = $conn->real_escape_string(trim($_POST['new_password']));
        $conn->query("UPDATE users SET password='$new_pwd' WHERE id={$_POST['user_id']}"); 
        $success_message = "Password reset successfully."; 
    }

    // --- FACULTY ---
    elseif ($action_type === 'add_faculty') {
        $email_address = $conn->real_escape_string(trim($_POST['email']));
        if ($conn->query("SELECT id FROM users WHERE email='$email_address'")->num_rows > 0) { $error_message = "Email exists."; }
        else {
            $conn->query("INSERT INTO users (email, password, role, status) VALUES ('$email_address', '{$_POST['password']}', 'faculty', 'active')");
            $new_user_id = $conn->insert_id;
            $conn->query("INSERT INTO faculty (user_id, full_name, department, email, designation) VALUES ($new_user_id, '{$_POST['full_name']}', '{$_POST['department']}', '$email_address', '{$_POST['designation']}')");
            $success_message = "Faculty added.";
        }
    } 
    elseif ($action_type === 'bulk_upload_faculty') {
        if(isset($_FILES['bulk_file']) && $_FILES['bulk_file']['error'] == 0 && strtolower(pathinfo($_FILES['bulk_file']['name'], PATHINFO_EXTENSION)) === 'csv') {
            $file_handle = fopen($_FILES['bulk_file']['tmp_name'], "r"); fgetcsv($file_handle); $success_count = 0; $error_count = 0;
            while(($csv_data = fgetcsv($file_handle)) !== FALSE) {
                if(count($csv_data) >= 5) {
                    $email_address = $conn->real_escape_string(trim($csv_data[0])); $password = $conn->real_escape_string(trim($csv_data[1]));
                    $full_name = $conn->real_escape_string(trim($csv_data[2])); $department_name = $conn->real_escape_string(trim($csv_data[3]));
                    $designation = $conn->real_escape_string(trim($csv_data[4])); $contact_number = isset($csv_data[5]) ? $conn->real_escape_string(trim($csv_data[5])) : '';
                    if ($conn->query("SELECT id FROM users WHERE email='$email_address'")->num_rows == 0) {
                        $conn->query("INSERT INTO users (email, password, role, status) VALUES ('$email_address', '$password', 'faculty', 'active')");
                        $new_user_id = $conn->insert_id;
                        $conn->query("INSERT INTO faculty (user_id, full_name, department, email, designation, contact) VALUES ($new_user_id, '$full_name', '$department_name', '$email_address', '$designation', '$contact_number')");
                        $success_count++;
                    } else { $error_count++; }
                }
            } fclose($file_handle); $success_message = "Bulk Faculty Upload Complete! $success_count added. $error_count skipped.";
        } else { $error_message = "Invalid file. CSV required."; }
    }
    elseif ($action_type === 'edit_faculty') {
        $target_user_id = (int)$_POST['user_id']; $email_address = $conn->real_escape_string(trim($_POST['email']));
        if ($conn->query("SELECT id FROM users WHERE email='$email_address' AND id != $target_user_id")->num_rows > 0) { $error_message = "Email in use."; }
        else {
            $conn->query("UPDATE users SET email='$email_address' WHERE id=$target_user_id");
            $conn->query("UPDATE faculty SET full_name='{$_POST['full_name']}', department='{$_POST['department']}', designation='{$_POST['designation']}', email='$email_address', contact='{$_POST['contact']}' WHERE id={$_POST['faculty_id']}");
            $success_message = "Faculty details updated.";
        }
    } 
    elseif ($action_type === 'delete_faculty') { 
        $conn->query("DELETE FROM faculty WHERE user_id={$_POST['user_id']}"); 
        $conn->query("DELETE FROM users WHERE id={$_POST['user_id']}"); 
        $success_message = "Faculty deleted."; 
    }
    
    // --- ANNOUNCEMENTS ---
    elseif ($action_type === 'post_announcement') { 
        $title = $conn->real_escape_string(trim($_POST['title']));
        $desc = $conn->real_escape_string(trim($_POST['description']));
        $course = $conn->real_escape_string(trim($_POST['course'] ?? ''));
        $year = (int)($_POST['year'] ?? 0);
        $dept = $conn->real_escape_string(trim($_POST['department'] ?? ''));

        $conn->query("INSERT INTO announcements (faculty_id, title, description, course, year, department) VALUES (NULL, '$title', '$desc', '$course', $year, '$dept')"); 
        $success_message = "Announcement posted successfully."; 
    } 
    elseif ($action_type === 'edit_announcement') { 
        $ann_id = (int)$_POST['announcement_id'];
        $title = $conn->real_escape_string(trim($_POST['title']));
        $desc = $conn->real_escape_string(trim($_POST['description']));
        $course = $conn->real_escape_string(trim($_POST['course'] ?? ''));
        $year = (int)($_POST['year'] ?? 0);
        $dept = $conn->real_escape_string(trim($_POST['department'] ?? ''));

        $conn->query("UPDATE announcements SET title='$title', description='$desc', course='$course', year=$year, department='$dept' WHERE id=$ann_id"); 
        $success_message = "Announcement updated successfully."; 
    }
    elseif ($action_type === 'delete_announcement') { 
        $conn->query("DELETE FROM announcements WHERE id=".(int)$_POST['announcement_id']); 
        $success_message = "Announcement deleted."; 
    }

    // --- RESULTS (EDIT / DELETE) ---
    elseif ($action_type === 'edit_result') {
        $result_id = (int)$_POST['result_id'];
        $theory_marks = (float)$_POST['theory_marks'];
        $practical_marks = (float)$_POST['practical_marks'];
        $total_marks = $theory_marks + $practical_marks;
        
        $grade_letter = 'F';
        if ($total_marks >= 90) $grade_letter = 'A+';
        elseif ($total_marks >= 80) $grade_letter = 'A';
        elseif ($total_marks >= 70) $grade_letter = 'B+';
        elseif ($total_marks >= 60) $grade_letter = 'B';
        elseif ($total_marks >= 50) $grade_letter = 'C';

        $conn->query("UPDATE results SET theory_marks=$theory_marks, practical_marks=$practical_marks, total_marks=$total_marks, grade='$grade_letter' WHERE id=$result_id");
        $success_message = "Student result updated successfully.";
    }
    elseif ($action_type === 'delete_result') {
        $conn->query("DELETE FROM results WHERE id=".(int)$_POST['result_id']);
        $success_message = "Result deleted permanently.";
    }
}

// Fetch Admin Notification Count (Pending Reports)
$unread_q = $conn->query("SELECT COUNT(*) as c FROM student_reports WHERE status='pending'");
$pending_reports_count = $unread_q ? $unread_q->fetch_assoc()['c'] : 0;

// =========================================================
// 3. GLOBAL SEARCH LOGIC
// =========================================================
$current_section = $_GET['section'] ?? 'dashboard';
$search_results = []; 
$search_term = '';

if (!empty(trim($_GET['search'] ?? ''))) {
    $search_term = $conn->real_escape_string(trim($_GET['search']));
    $search_query = $conn->query("
        SELECT 'Student' AS role_type, students.id, students.full_name, users.email, students.department, students.roll_no AS primary_identifier, users.id as user_id, users.status, users.password, students.roll_no, students.course, students.year, students.contact, students.father_name, students.parent_contact, students.parent_email, students.address, NULL as designation,
        (SELECT COUNT(*) FROM student_reports WHERE student_id = students.id AND status='pending') as active_reports
        FROM students JOIN users ON students.user_id = users.id 
        WHERE students.full_name LIKE '%$search_term%' OR students.roll_no LIKE '%$search_term%' OR users.email LIKE '%$search_term%' OR students.department LIKE '%$search_term%' 
        UNION ALL 
        SELECT 'Faculty' AS role_type, faculty.id, faculty.full_name, users.email, faculty.department, faculty.designation AS primary_identifier, users.id as user_id, users.status, users.password, NULL as roll_no, NULL as course, NULL as year, faculty.contact, NULL as father_name, NULL as parent_contact, NULL as parent_email, NULL as address, faculty.designation,
        0 as active_reports 
        FROM faculty JOIN users ON faculty.user_id = users.id 
        WHERE faculty.full_name LIKE '%$search_term%' OR users.email LIKE '%$search_term%' OR faculty.department LIKE '%$search_term%'
    ");
    if($search_query) { while($row = $search_query->fetch_assoc()) { $search_results[] = $row; } }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | SRMS</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .student-checkbox { transform: scale(1.3); cursor: pointer; }
        .overview-table th { background: var(--primary); color: white; }
        .filter-group { display: flex; gap: 10px; margin-bottom: 1rem; align-items: center; background: white; padding: 10px 15px; border-radius: var(--radius-md); box-shadow: var(--shadow-sm); border: 1px solid var(--border-color); flex-wrap: wrap;}
        .filter-group select { padding: 0.4rem 0.8rem; border-radius: var(--radius-sm); border: 1px solid var(--border-color); font-size: 0.85rem; outline: none; background: #f9fafb; cursor:pointer;}
        
        /* CSS FIX to prevent forms from splitting action buttons onto multiple lines */
        .action-cell { white-space: nowrap; }
        .action-cell form { display: inline-block; margin: 0; }
        .action-cell button, .action-cell a { margin-right: 4px; margin-bottom: 4px; }
    </style>
</head>
<body>
<div class="app-layout">
    
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-brand">SRMS Admin</div>
        <nav class="sidebar-nav">
            <a href="?section=dashboard" class="<?= $current_section=='dashboard'&&empty($search_term)?'active':'' ?>">📊 Overview Dashboard</a>
            <a href="?section=faculty" class="<?= $current_section=='faculty'&&empty($search_term)?'active':'' ?>">👨‍🏫 Manage Faculty</a>
            <a href="?section=students" class="<?= ($current_section=='students'||$current_section=='view_result')&&empty($search_term)?'active':'' ?>">🎓 Manage Students</a>
            <a href="?section=announcements" class="<?= $current_section=='announcements'&&empty($search_term)?'active':'' ?>">📢 Announcements</a>
            <a href="academic-alerts.php">⚠️ Academic Alerts</a>
        </nav>
    </aside>

    <main class="main-wrapper">
        <header class="topbar">
            <div style="display:flex;align-items:center;gap:15px;">
                <button class="mobile-toggle" onclick="document.getElementById('appSidebar').classList.toggle('active')">☰</button>
                <h2>Admin Portal</h2>
            </div>
            <div style="display:flex;gap:10px; align-items: center;">
                <button onclick="document.getElementById('adminNotifModal').style.display='flex'" class="btn btn-secondary btn-sm" style="position:relative; background: #fff; border: 1px solid var(--border-color); color: var(--text-color);">
                    🔔 Notifications
                    <?php if($pending_reports_count > 0): ?>
                        <span style="position:absolute; top:-5px; right:-5px; background:#ef4444; color:white; border-radius:50%; padding:2px 6px; font-size:0.7rem; font-weight:bold;"><?= $pending_reports_count ?></span>
                    <?php endif; ?>
                </button>
                <button onclick="window.location.href='?section=<?= htmlspecialchars($current_section) ?>';" class="btn btn-secondary btn-sm" style="background:#e0f2fe;color:#0ea5e9;">↻ Refresh</button>
                <button onclick="requireConfirm('Are you sure you want to securely log out?', null, '../index.php?logout=true')" class="btn btn-danger btn-sm">Logout</button>
            </div>
        </header>

        <div class="content-area">

            <?php if($success_message): ?>
                <div class="toast toast-success show" style="position:relative; transform:none; margin-bottom:15px;">✅ <?= $success_message ?></div>
            <?php endif; ?>
            <?php if($error_message): ?>
                <div class="toast toast-error show" style="position:relative; transform:none; margin-bottom:15px;">❌ <?= $error_message ?></div>
            <?php endif; ?>

            <form action="" method="GET" style="display:flex; gap:10px; max-width:600px; margin-bottom:1.5rem;">
                <input type="hidden" name="section" value="<?= htmlspecialchars($current_section) ?>">
                <input type="text" name="search" class="form-control" placeholder="Search Names, Emails, Roll Numbers, or Departments..." value="<?= htmlspecialchars($search_term) ?>" style="border-radius:50px; padding-left:20px; border:1px solid var(--primary);">
                <button type="submit" class="btn btn-primary" style="border-radius:50px; padding:0 25px;">Search</button>
                <?php if(!empty($search_term)): ?>
                    <a href="?section=<?= htmlspecialchars($current_section) ?>" class="btn btn-secondary" style="border-radius:50px;">Clear</a>
                <?php endif; ?>
            </form>

            <?php if(!empty($search_term)): ?>
                <div class="card">
                    <h3 class="section-title" style="margin-top:0;">Search Results</h3>
                    <?php if(empty($search_results)): ?>
                        <p>No matches found.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table">
                                <tr><th>Role</th><th>Name & Email</th><th>Department & ID</th><th>Status</th><th>Actions</th></tr>
                                <?php foreach($search_results as $row): ?>
                                <tr>
                                    <td><span class="badge <?= $row['role_type']=='Student'?'bg-info':'bg-primary' ?>"><?= $row['role_type'] ?></span></td>
                                    <td>
                                        <strong><?= htmlspecialchars($row['full_name']) ?></strong>
                                        <?php if($row['role_type'] == 'Student' && $row['active_reports'] > 0): ?>
                                            <br><span class="badge bg-warning" style="font-size:0.7rem; margin-top:3px;">⚠️ Reported</span>
                                        <?php endif; ?>
                                        <br><small><?= htmlspecialchars($row['email']) ?></small>
                                    </td>
                                    <td><strong><?= htmlspecialchars($row['primary_identifier']) ?></strong><br><small><?= htmlspecialchars($row['department']) ?></small></td>
                                    <td><span class="badge <?= $row['status']=='active'?'bg-success':'bg-danger' ?>"><?= $row['status'] ?></span></td>
                                    <td class="action-cell">
                                        <?php if ($row['role_type'] === 'Student'): ?>
                                            <a href="?section=view_result&id=<?= $row['id'] ?>" class="btn btn-sm btn-info" style="color:white;">Results</a>
                                            <button type="button" class="btn btn-sm btn-primary" onclick='openEditStudentModal(<?= json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                                            <button onclick="openResetPasswordModal(<?= $row['user_id'] ?>, 'student_action')" class="btn btn-sm btn-secondary">Password</button>
                                            <form method="POST"><input type="hidden" name="student_action" value="toggle_status"><input type="hidden" name="user_id" value="<?= $row['user_id'] ?>"><input type="hidden" name="current_status" value="<?= $row['status'] ?>"><button class="btn btn-sm <?= $row['status']=='active'?'btn-warning':'btn-success' ?>"><?= $row['status']=='active'?'Block':'Unblock' ?></button></form>
                                            <form method="POST" onsubmit="return confirm('Delete this user?');"><input type="hidden" name="student_action" value="delete_student"><input type="hidden" name="user_id" value="<?= $row['user_id'] ?>"><button class="btn btn-sm btn-danger">Delete</button></form>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-sm btn-primary" onclick='openEditFacultyModal(<?= json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                                            <button onclick="openResetPasswordModal(<?= $row['user_id'] ?>, 'faculty_action')" class="btn btn-sm btn-secondary">Password</button>
                                            <form method="POST"><input type="hidden" name="faculty_action" value="toggle_status"><input type="hidden" name="user_id" value="<?= $row['user_id'] ?>"><input type="hidden" name="current_status" value="<?= $row['status'] ?>"><button class="btn btn-sm <?= $row['status']=='active'?'btn-warning':'btn-success' ?>"><?= $row['status']=='active'?'Block':'Unblock' ?></button></form>
                                            <form method="POST" onsubmit="return confirm('Delete this user?');"><input type="hidden" name="faculty_action" value="delete_faculty"><input type="hidden" name="user_id" value="<?= $row['user_id'] ?>"><button class="btn btn-sm btn-danger">Delete</button></form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

            <?php else: if ($current_section == 'dashboard'): ?>
                <?php 
                $count_students = $conn->query("SELECT COUNT(*) as count FROM users WHERE role='student'")->fetch_assoc()['count']; 
                $count_faculty = $conn->query("SELECT COUNT(*) as count FROM users WHERE role='faculty'")->fetch_assoc()['count']; 
                $count_results = $conn->query("SELECT COUNT(*) as count FROM results")->fetch_assoc()['count'];
                $count_announcements = $conn->query("SELECT COUNT(*) as count FROM announcements")->fetch_assoc()['count'];
                ?>
                <div class="stats-grid">
                    <div class="stat-card"><h3><?= $count_faculty ?></h3><p>Total Faculty</p></div>
                    <div class="stat-card"><h3><?= $count_students ?></h3><p>Total Students</p></div>
                    <div class="stat-card" style="border-left-color: var(--success);"><h3><?= $count_results ?></h3><p>Results Uploaded</p></div>
                    <div class="stat-card" style="border-left-color: var(--warning);"><h3><?= $count_announcements ?></h3><p>Active Notices</p></div>
                </div>

                <div style="display: flex; gap: 1.5rem; flex-wrap: wrap;">
                    <div class="card" style="flex: 1 1 100%;">
                        <div style="display:flex; justify-content:space-between; align-items:center;">
                            <h3 class="section-title" style="margin:0; border:none;">Detailed Academic Breakdown (Students)</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="table overview-table">
                                <thead>
                                    <tr>
                                        <th>Course</th>
                                        <th>Department / Branch</th>
                                        <th>1st Year</th>
                                        <th>2nd Year</th>
                                        <th>3rd Year</th>
                                        <th>4th Year</th>
                                        <th>Total Enrolled</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    // Advanced Pivot Query to show Years dynamically across rows
                                    $academic_matrix_query = $conn->query("
                                        SELECT course, department, 
                                            SUM(CASE WHEN year = 1 THEN 1 ELSE 0 END) as year_1,
                                            SUM(CASE WHEN year = 2 THEN 1 ELSE 0 END) as year_2,
                                            SUM(CASE WHEN year = 3 THEN 1 ELSE 0 END) as year_3,
                                            SUM(CASE WHEN year = 4 THEN 1 ELSE 0 END) as year_4,
                                            COUNT(*) as total_students
                                        FROM students 
                                        WHERE course != '' AND department != '' 
                                        GROUP BY course, department 
                                        ORDER BY course ASC, department ASC
                                    ");
                                    
                                    if ($academic_matrix_query && $academic_matrix_query->num_rows > 0):
                                        while($matrix_row = $academic_matrix_query->fetch_assoc()):
                                    ?>
                                        <tr>
                                            <td><strong><?= htmlspecialchars($matrix_row['course']) ?></strong></td>
                                            <td><span class="badge bg-secondary"><?= htmlspecialchars($matrix_row['department']) ?></span></td>
                                            <td><?= $matrix_row['year_1'] ?> Students</td>
                                            <td><?= $matrix_row['year_2'] ?> Students</td>
                                            <td><?= $matrix_row['year_3'] ?> Students</td>
                                            <td><?= $matrix_row['year_4'] ?> Students</td>
                                            <td><strong style="color:var(--primary);"><?= $matrix_row['total_students'] ?></strong></td>
                                        </tr>
                                    <?php endwhile; else: ?>
                                        <tr><td colspan="7" style="text-align:center;">No academic data available. Please add students.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="card" style="flex: 1 1 100%;">
                        <h3 class="section-title" style="margin:0; border:none;">Faculty Distribution by Department</h3>
                        <div class="table-responsive">
                            <table class="table overview-table">
                                <thead>
                                    <tr><th>Department Name</th><th>Total Active Faculty</th></tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $faculty_dept_query = $conn->query("SELECT department, COUNT(*) as faculty_count FROM faculty WHERE department != '' GROUP BY department ORDER BY faculty_count DESC");
                                    if ($faculty_dept_query && $faculty_dept_query->num_rows > 0):
                                        while($faculty_row = $faculty_dept_query->fetch_assoc()):
                                    ?>
                                        <tr>
                                            <td><strong><?= htmlspecialchars($faculty_row['department']) ?></strong></td>
                                            <td><span class="badge bg-info"><?= $faculty_row['faculty_count'] ?> Members</span></td>
                                        </tr>
                                    <?php endwhile; else: ?>
                                        <tr><td colspan="2" style="text-align:center;">No faculty data available.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            
            <?php elseif ($current_section == 'students'): ?>
                <div style="display:flex; gap: 1.5rem; flex-wrap: wrap; margin-bottom: 1.5rem;">
                    <div class="card" style="flex: 1; border: 2px dashed var(--primary); background: #f8fafc; margin-bottom: 0;">
                        <div style="display:flex; justify-content:space-between; align-items:center;">
                            <h3 class="section-title" style="margin:0; border:none;">Bulk Upload Students (CSV)</h3>
                            <a href="data:text/csv;charset=utf-8,Email,Password,Full_Name,Roll_No,Course,Department,Year,Contact,Father_Name,Parent_Contact,Parent_Email,Address%0Astudent1@mail.com,pass123,John%20Doe,24C31A1001,BTech,CSE,1,9876543210,Robert,9876543211,p@mail.com,123%20Street" download="sample_students.csv" class="btn btn-sm btn-secondary">📥 Sample CSV</a>
                        </div>
                        <form method="POST" enctype="multipart/form-data" style="display:flex; gap:10px; margin-top:10px;" id="formBulkUploadStudents">
                            <input type="hidden" name="student_action" value="bulk_upload_students">
                            <input type="file" name="bulk_file" accept=".csv" class="form-control" required style="background:white; padding:0.4rem;">
                            <button type="button" class="btn btn-success" onclick="requireConfirm('Upload and process this CSV?', 'formBulkUploadStudents')">Upload CSV</button>
                        </form>
                    </div>

                    <div class="card" style="flex: 1; border: 2px dashed var(--info); background: #f0f9ff; margin-bottom: 0;">
                        <div style="display:flex; justify-content:space-between; align-items:center;">
                            <h3 class="section-title" style="margin:0; border:none;">Bulk Upload Results (CSV)</h3>
                            <a href="data:text/csv;charset=utf-8,Roll_No,Subject_Name,Theory_Marks,Practical_Marks%0A24C31A1001,Mathematics,45,40" download="sample_bulk_results.csv" class="btn btn-sm btn-secondary">📥 Sample CSV</a>
                        </div>
                        <form method="POST" enctype="multipart/form-data" style="display:flex; gap:10px; margin-top:10px;" id="formBulkUploadResults">
                            <input type="hidden" name="student_action" value="bulk_upload_results">
                            <input type="file" name="bulk_file" accept=".csv" class="form-control" required style="background:white; padding:0.4rem;">
                            <button type="button" class="btn btn-info" onclick="requireConfirm('Upload and process results?', 'formBulkUploadResults')">Upload CSV</button>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <form method="POST" id="hiddenDownloadForm" style="display:none;"></form>

                    <div class="filter-group">
                        <strong style="font-size:0.85rem; color:var(--primary);">Live Filters:</strong>
                        <select id="filter_course" onchange="filterStudentsTable()"><option value="">All Courses</option></select>
                        <select id="filter_department" onchange="filterStudentsTable()"><option value="">All Departments</option></select>
                        <select id="filter_year" onchange="filterStudentsTable()"><option value="">All Years</option></select>
                        <select id="filter_status" onchange="filterStudentsTable()">
                            <option value="">All Statuses & Issues</option>
                            <option value="excellent">Excellent (>= 70%)</option>
                            <option value="good">Good (50% - 69%)</option>
                            <option value="at risk">At Risk (< 50%)</option>
                            <option value="no results">No Results</option>
                            <option value="reported">⚠️ Reported Issues</option>
                        </select>
                    </div>

                    <div style="display:flex; justify-content:space-between; margin-bottom:1rem; align-items:center; flex-wrap:wrap; gap:10px;">
                        <h2 style="margin:0;">Students Directory</h2>
                        <div style="display:flex; align-items:center; gap:10px; flex-wrap: wrap;">
                            <span id="selectedCount" style="align-self:center; font-weight:bold; color:var(--primary); font-size:1.1rem; margin-right:5px; background:var(--info-bg); padding:5px 12px; border-radius:8px;">0 Selected</span>
                            
                            <button type="button" id="selectAllBtn" class="btn btn-secondary" onclick="toggleSelectAll()">☑️ Select All</button>
                            <button type="button" class="btn btn-warning" onclick="selectAtRisk()">⚠️ Select At Risk</button>
                            <button type="button" class="btn btn-primary" onclick="downloadSelectedCSV()">📥 Download Selected</button>
                            <button type="button" class="btn btn-success" onclick="document.getElementById('addStudentModal').style.display='flex'">+ Add Single</button>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table" id="studentsTable">
                            <thead>
                                <tr>
                                    <th style="width: 40px;">Select</th>
                                    <th>Roll No</th>
                                    <th>Name</th>
                                    <th>Average</th>
                                    <th>Status</th>
                                    <th>Account</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $courses_list = []; $departments_list = []; $years_list = [];
                                $students_list = $conn->query("SELECT students.*, users.email, users.status, users.password, IFNULL(AVG(results.total_marks), 0) as average_marks, (SELECT COUNT(*) FROM student_reports WHERE student_id = students.id AND status='pending') as active_reports FROM students JOIN users ON students.user_id=users.id LEFT JOIN results ON students.id = results.student_id GROUP BY students.id ORDER BY students.roll_no ASC"); 
                                while($student_row = $students_list->fetch_assoc()): 
                                    $average_score = round($student_row['average_marks'], 1);
                                    $is_student_at_risk = ($average_score > 0 && $average_score < 50) ? 'true' : 'false';
                                    
                                    // Extract Plain Text Status for the Filter
                                    $raw_status = ($average_score >= 70) ? 'excellent' : (($average_score > 0 && $average_score < 50) ? 'at risk' : 'good');
                                    if ($average_score == 0) $raw_status = 'no results';
                                    
                                    // Format HTML Badge for the Table
                                    $academic_status = ($average_score >= 70) ? '<span class="badge bg-success">Excellent</span>' : (($average_score > 0 && $average_score < 50) ? '<span class="badge bg-danger">At Risk</span>' : '<span class="badge bg-info">Good</span>');
                                    if ($average_score == 0) $academic_status = '<span class="badge bg-secondary">No Results</span>';
                                    
                                    // Collect unique values for dynamic filters
                                    if(!empty($student_row['course'])) $courses_list[$student_row['course']] = $student_row['course'];
                                    if(!empty($student_row['department'])) $departments_list[$student_row['department']] = $student_row['department'];
                                    if(!empty($student_row['year'])) $years_list[$student_row['year']] = $student_row['year'];
                                ?>
                                    <tr class="stu-data-row" data-course="<?= htmlspecialchars($student_row['course']) ?>" data-department="<?= htmlspecialchars($student_row['department']) ?>" data-year="<?= htmlspecialchars($student_row['year']) ?>" data-status="<?= $raw_status ?>" data-reported="<?= $student_row['active_reports'] > 0 ? 'true' : 'false' ?>">
                                        <td><input type="checkbox" value="<?= $student_row['id'] ?>" class="student-checkbox" data-risk="<?= $is_student_at_risk ?>"></td>
                                        <td><strong><?= htmlspecialchars($student_row['roll_no']) ?></strong></td>
                                        <td>
                                            <?= htmlspecialchars($student_row['full_name']) ?>
                                            <?php if($student_row['active_reports'] > 0): ?>
                                                <br><span class="badge bg-warning" style="font-size:0.7rem; margin-top:3px;">⚠️ Reported</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><strong><?= $average_score ?>%</strong></td>
                                        <td><?= $academic_status ?></td>
                                        <td><span class="badge <?= $student_row['status']=='active'?'bg-success':'bg-danger' ?>"><?= $student_row['status'] ?></span></td>
                                        <td class="action-cell">
                                            <a href="?section=view_result&id=<?= $student_row['id'] ?>" class="btn btn-sm btn-info" style="color:white;">Results</a>
                                            <button type="button" class="btn btn-sm btn-primary" onclick='openEditStudentModal(<?= json_encode($student_row, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                                            <button type="button" class="btn btn-sm btn-secondary" onclick="openResetPasswordModal(<?= $student_row['user_id'] ?>, 'student_action')">Password</button>
                                            
                                            <form id="form_toggle_student_<?= $student_row['user_id'] ?>" method="POST">
                                                <input type="hidden" name="student_action" value="toggle_status">
                                                <input type="hidden" name="user_id" value="<?= $student_row['user_id'] ?>">
                                                <input type="hidden" name="current_status" value="<?= $student_row['status'] ?>">
                                                <button type="button" class="btn btn-sm <?= $student_row['status']=='active'?'btn-warning':'btn-success' ?>" onclick="requireConfirm('Change account status?', 'form_toggle_student_<?= $student_row['user_id'] ?>')"><?= $student_row['status']=='active'?'Block':'Unblock' ?></button>
                                            </form>
                                            <form id="form_delete_student_<?= $student_row['user_id'] ?>" method="POST">
                                                <input type="hidden" name="student_action" value="delete_student">
                                                <input type="hidden" name="user_id" value="<?= $student_row['user_id'] ?>">
                                                <button type="button" class="btn btn-sm btn-danger" onclick="requireConfirm('Delete student completely?', 'form_delete_student_<?= $student_row['user_id'] ?>')">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <script>
    // Populate Filters Dynamically
    const courseArray = <?= json_encode(array_values($courses_list)) ?>;
    const deptArray = <?= json_encode(array_values($departments_list)) ?>;
    const yearArray = <?= json_encode(array_values($years_list)) ?>;
    
    courseArray.sort().forEach(c => document.getElementById('filter_course').insertAdjacentHTML('beforeend', `<option value="${c}">${c}</option>`));
    deptArray.sort().forEach(d => document.getElementById('filter_department').insertAdjacentHTML('beforeend', `<option value="${d}">${d}</option>`));
    yearArray.sort().forEach(y => document.getElementById('filter_year').insertAdjacentHTML('beforeend', `<option value="${y}">Year ${y}</option>`));

    function filterStudentsTable() {
        const filterC = document.getElementById('filter_course').value.toLowerCase();
        const filterD = document.getElementById('filter_department').value.toLowerCase();
        const filterY = document.getElementById('filter_year').value;
        const filterS = document.getElementById('filter_status').value.toLowerCase(); // Academic Status Filter

        document.querySelectorAll('.stu-data-row').forEach(row => {
            const c = row.dataset.course.toLowerCase();
            const d = row.dataset.department.toLowerCase();
            const y = row.dataset.year;
            const s = row.dataset.status.toLowerCase();
            const isReported = row.dataset.reported === 'true';

            const matchC = (filterC === '' || c === filterC);
            const matchD = (filterD === '' || d === filterD);
            const matchY = (filterY === '' || y === filterY);
            
            let matchS = false;
            if (filterS === '') matchS = true;
            else if (filterS === 'reported') matchS = isReported;
            else matchS = (s === filterS);

            row.style.display = (matchC && matchD && matchY && matchS) ? '' : 'none';
        });
        
        // After filtering, recount visible selected
        updateSelectedCount();
    }

    // Toggle Select All Logic
    let isAllSelected = false;

    function toggleSelectAll() {
        isAllSelected = !isAllSelected; 
        const checkboxes = document.querySelectorAll('.student-checkbox');
        const btn = document.getElementById('selectAllBtn');

        checkboxes.forEach(checkbox => {
            const row = checkbox.closest('tr');
            if (row.style.display !== 'none') {
                checkbox.checked = isAllSelected;
            }
        });

        if (isAllSelected) {
            btn.innerHTML = '☐ Deselect All';
            btn.classList.replace('btn-secondary', 'btn-danger');
        } else {
            btn.innerHTML = '☑️ Select All';
            btn.classList.replace('btn-danger', 'btn-secondary'); 
        }
        
        updateSelectedCount();
    }
    
    // Select At Risk Logic
    function selectAtRisk() {
        document.querySelectorAll('.student-checkbox').forEach(checkbox => {
            const row = checkbox.closest('tr');
            if (row.style.display !== 'none') {
                checkbox.checked = (checkbox.dataset.risk === 'true');
            }
        });
        updateSelectedCount();
    }

    // Update Counter Span
    function updateSelectedCount() {
        const count = document.querySelectorAll('.student-checkbox:checked').length;
        document.getElementById('selectedCount').innerText = count + ' Selected';
    }

    // Attach Event Listeners to checkboxes manually checked
    document.querySelectorAll('.student-checkbox').forEach(cb => {
        cb.addEventListener('change', updateSelectedCount);
    });
</script>

            <?php elseif ($current_section == 'faculty'): ?>
                <div class="card" style="border: 2px dashed var(--primary); background: #f8fafc; margin-bottom: 1.5rem;">
                    <div style="display:flex; justify-content:space-between; align-items:center;">
                        <h3 class="section-title" style="margin:0; border:none;">Bulk Upload Faculty (CSV)</h3>
                        <a href="data:text/csv;charset=utf-8,Email,Password,Full_Name,Department,Designation,Contact%0Afaculty1@mail.com,pass123,Dr.%20Smith,CSE,Professor,9876543210" download="sample_faculty.csv" class="btn btn-sm btn-secondary">📥 Sample CSV</a>
                    </div>
                    <form method="POST" enctype="multipart/form-data" style="display:flex; gap:10px; margin-top:10px;" id="formBulkFacultyUpload">
                        <input type="hidden" name="faculty_action" value="bulk_upload_faculty">
                        <input type="file" name="bulk_file" accept=".csv" class="form-control" required style="background:white; padding:0.4rem;">
                        <button type="button" class="btn btn-success" onclick="requireConfirm('Upload and process this CSV?', 'formBulkFacultyUpload')">Upload CSV</button>
                    </form>
                </div>

                <div class="card">
                    <div class="filter-group">
                        <strong style="font-size:0.85rem; color:var(--primary);">Live Filters:</strong>
                        <select id="fac_filter_department" onchange="filterFacultyTable()"><option value="">All Departments</option></select>
                    </div>

                    <div style="display:flex;justify-content:space-between;margin-bottom:1rem; align-items:center;">
                        <h2 style="margin:0;">Faculty Directory</h2>
                        <button class="btn btn-primary" onclick="document.getElementById('addFacultyModal').style.display='flex'">+ Add Single</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr><th>Name & Email</th><th>Department</th><th>Status</th><th>Action</th></tr>
                            </thead>
                            <tbody>
                                <?php 
                                $faculty_departments_list = [];
                                $faculty_list = $conn->query("SELECT faculty.*, users.email, users.status, users.password FROM faculty JOIN users ON faculty.user_id=users.id"); 
                                while($faculty_row = $faculty_list->fetch_assoc()): 
                                    if(!empty($faculty_row['department'])) $faculty_departments_list[$faculty_row['department']] = $faculty_row['department'];
                                ?>
                                    <tr class="fac-data-row" data-department="<?= htmlspecialchars($faculty_row['department']) ?>">
                                        <td><strong><?= htmlspecialchars($faculty_row['full_name']) ?></strong><br><small class="text-muted"><?= htmlspecialchars($faculty_row['email']) ?></small></td>
                                        <td><?= htmlspecialchars($faculty_row['department']) ?><br><small class="text-muted"><?= htmlspecialchars($faculty_row['designation']) ?></small></td>
                                        <td><span class="badge <?= $faculty_row['status']=='active'?'bg-success':'bg-danger' ?>"><?= $faculty_row['status'] ?></span></td>
                                        <td class="action-cell">
                                            <button type="button" class="btn btn-sm btn-primary" onclick='openEditFacultyModal(<?= json_encode($faculty_row, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                                            <button type="button" class="btn btn-sm btn-secondary" onclick="openResetPasswordModal(<?= $faculty_row['user_id'] ?>, 'faculty_action')">Password</button>
                                            
                                            <form id="form_toggle_faculty_<?= $faculty_row['user_id'] ?>" method="POST">
                                                <input type="hidden" name="faculty_action" value="toggle_status">
                                                <input type="hidden" name="user_id" value="<?= $faculty_row['user_id'] ?>">
                                                <input type="hidden" name="current_status" value="<?= $faculty_row['status'] ?>">
                                                <button type="button" class="btn btn-sm <?= $faculty_row['status']=='active'?'btn-warning':'btn-success' ?>" onclick="requireConfirm('Change account status?', 'form_toggle_faculty_<?= $faculty_row['user_id'] ?>')"><?= $faculty_row['status']=='active'?'Block':'Unblock' ?></button>
                                            </form>
                                            <form id="form_delete_faculty_<?= $faculty_row['user_id'] ?>" method="POST">
                                                <input type="hidden" name="faculty_action" value="delete_faculty">
                                                <input type="hidden" name="user_id" value="<?= $faculty_row['user_id'] ?>">
                                                <button type="button" class="btn btn-sm btn-danger" onclick="requireConfirm('Delete faculty completely?', 'form_delete_faculty_<?= $faculty_row['user_id'] ?>')">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <script>
                    const facDeptArray = <?= json_encode(array_values($faculty_departments_list)) ?>;
                    facDeptArray.sort().forEach(d => document.getElementById('fac_filter_department').insertAdjacentHTML('beforeend', `<option value="${d}">${d}</option>`));

                    function filterFacultyTable() {
                        const filterDept = document.getElementById('fac_filter_department').value.toLowerCase();
                        document.querySelectorAll('.fac-data-row').forEach(row => {
                            const d = row.dataset.department.toLowerCase();
                            row.style.display = (filterDept === '' || d === filterDept) ? '' : 'none';
                        });
                    }
                </script>
            
            <?php elseif ($current_section == 'announcements'): ?>
                <div class="card" style="margin-bottom:2rem;">
                    <h3 class="section-title">Post Global Notice</h3>
                    <form method="POST" id="formAddAnnouncement">
                        <input type="hidden" name="announcement_action" value="post_announcement">
                        <div class="form-group"><label>Title</label><input type="text" name="title" class="form-control" required placeholder="Title Announcement"></div>
                        <div class="form-group"><label>Message</label><textarea name="description" class="form-control" rows="3" required placeholder="Announcement Description"></textarea></div>
                        <div style="display:flex;gap:10px;margin-bottom:1rem;">
                            <input type="text" name="department" placeholder="Department" class="form-control">
                            <input type="text" name="course" placeholder="Course" class="form-control">
                            <input type="number" name="year" placeholder="Year" class="form-control">
                        </div>
                        <button type="button" class="btn btn-info" onclick="requireConfirm('Broadcast this notice?', 'formAddAnnouncement')">Broadcast Notice</button>
                    </form>
                </div>
                <div class="card">
                    <h3 class="section-title">Active Notices</h3>
                    <div class="table-responsive">
                 
                        <table class="table">
                            <tr><th>Date</th><th>Author</th><th>Title</th><th>Department</th><th>Action</th></tr>
                            <?php 
                            // Fetch ALL announcements properly
                            $announcement_list = $conn->query("SELECT announcements.*, faculty.full_name as author_name FROM announcements LEFT JOIN faculty ON announcements.faculty_id = faculty.id ORDER BY announcements.id DESC"); 
                            while($announcement_row = $announcement_list->fetch_assoc()): 
                                $display_author = $announcement_row['author_name'] ? htmlspecialchars($announcement_row['author_name']) : '<strong style="color:var(--primary);">BGI Management</strong>';
                            ?>
                                <tr>
                                    <td><?= date('M d, Y',strtotime($announcement_row['created_at'])) ?></td>
                                    <td><?= $display_author ?></td>
                                    <td><strong><?= htmlspecialchars($announcement_row['title']) ?></strong></td>
                                    <td>
                                        <span class="badge bg-secondary"><?= htmlspecialchars($announcement_row['course'])?:'All' ?></span>
                                        <span class="badge bg-secondary"><?= $announcement_row['year']?'Yr '.$announcement_row['year']:'All' ?></span>
                                        <span class="badge bg-secondary"><?= htmlspecialchars($announcement_row['department'])?:'All' ?></span>
                                    </td>
                                    <td class="action-cell">
                                        <button class="btn btn-sm btn-primary" onclick="openEditAnnouncementModal(<?= $announcement_row['id'] ?>, '<?= addslashes($announcement_row['title']) ?>', '<?= addslashes($announcement_row['description']) ?>', '<?= addslashes($announcement_row['course']) ?>', '<?= $announcement_row['year'] ?>', '<?= addslashes($announcement_row['department']) ?>')">Edit</button>
                                        <form id="form_delete_announcement_<?= $announcement_row['id'] ?>" method="POST" style="display:inline;">
                                            <input type="hidden" name="announcement_action" value="delete_announcement">
                                            <input type="hidden" name="announcement_id" value="<?= $announcement_row['id'] ?>">
                                            <button type="button" class="btn btn-sm btn-danger" onclick="requireConfirm('Delete announcement?', 'form_delete_announcement_<?= $announcement_row['id'] ?>')">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </table>
                    </div>
                </div>

            <?php elseif ($current_section === 'view_result' && isset($_GET['id'])): 
                $view_student_id = (int)$_GET['id'];
                $student_info_query = $conn->query("SELECT * FROM students WHERE id = $view_student_id");
                if ($student_info_query && $student_info_query->num_rows > 0) { $current_student = $student_info_query->fetch_assoc(); } 
                else { echo "<script>window.location.href='dashboard.php?section=students';</script>"; exit(); }
            ?>
                <div class="card">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                        <div>
                            <h2 style="margin:0;">Academic Results</h2>
                            <p style="color: var(--text-muted); margin:0;">Student: <strong><?php echo htmlspecialchars($current_student['full_name']); ?></strong> (<?php echo htmlspecialchars($current_student['roll_no']); ?>)</p>
                        </div>
                        <a href="?section=students" class="btn btn-secondary btn-sm">← Back to Students</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr><th>Subject Name</th><th>Faculty Name</th><th>Theory</th><th>Practical</th><th>Total</th><th>Grade</th><th>Actions</th></tr>
                            </thead>
                            <tbody>
                                <?php
                                $student_results_query = "SELECT results.*, faculty.full_name as faculty_name FROM results LEFT JOIN faculty ON results.faculty_id = faculty.id WHERE results.student_id = $view_student_id ORDER BY results.updated_at DESC";
                                $student_results_list = $conn->query($student_results_query);
                                if ($student_results_list && $student_results_list->num_rows > 0):
                                    while ($result_row = $student_results_list->fetch_assoc()):
                                ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($result_row['subject_name']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($result_row['faculty_name'] ?? 'BGI Management'); ?></td>
                                        <td><?php echo htmlspecialchars($result_row['theory_marks']); ?></td>
                                        <td><?php echo htmlspecialchars($result_row['practical_marks']); ?></td>
                                        <td><strong><?php echo htmlspecialchars($result_row['total_marks']); ?></strong></td>
                                        <td><span class="badge bg-info"><?php echo htmlspecialchars($result_row['grade']); ?></span></td>
                                        <td class="action-cell">
                                            <button type="button" class="btn btn-sm btn-primary" onclick="openEditResultModal(<?php echo $result_row['id']; ?>, '<?php echo addslashes($result_row['subject_name']); ?>', <?php echo $result_row['theory_marks']; ?>, <?php echo $result_row['practical_marks']; ?>)">Edit</button>
                                            <form id="form_delete_result_<?= $result_row['id'] ?>" method="POST" style="margin:0;">
                                                <input type="hidden" name="result_action" value="delete_result">
                                                <input type="hidden" name="result_id" value="<?= $result_row['id'] ?>">
                                                <button type="button" class="btn btn-sm btn-danger" onclick="requireConfirm('Delete this result permanently?', 'form_delete_result_<?= $result_row['id'] ?>')">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endwhile; else: ?>
                                    <tr><td colspan="7" style="text-align: center;">No results uploaded yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; endif; ?>
        </div>
    </main>
</div>

<div id="adminNotifModal" class="modal">
    <div class="modal-content" style="max-width: 600px; max-height: 80vh; overflow-y: auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
            <h3 style="margin:0;">🔔 Pending Reports from Faculty</h3>
            <button class="btn btn-sm btn-secondary" onclick="document.getElementById('adminNotifModal').style.display='none'">Close</button>
        </div>
        
        <?php
        $reports_query = $conn->query("SELECT r.*, f.full_name as fac_name, s.full_name as stu_name, s.roll_no FROM student_reports r JOIN faculty f ON r.faculty_id = f.id JOIN students s ON r.student_id = s.id WHERE r.status='pending' ORDER BY r.created_at ASC");
        if ($reports_query && $reports_query->num_rows > 0):
            while ($rep = $reports_query->fetch_assoc()):
        ?>
            <div style="border:1px solid var(--border-color); padding:15px; margin-bottom:15px; border-radius:8px; background:#fffbeb;">
                <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                    <strong style="color:var(--text-color);">Reported by: <?= htmlspecialchars($rep['fac_name']) ?></strong>
                    <span class="badge bg-warning">Action Required</span>
                </div>
                <p style="font-size:0.85rem; margin-bottom:5px;"><strong>Student:</strong> <?= htmlspecialchars($rep['stu_name']) ?> (<?= htmlspecialchars($rep['roll_no']) ?>)</p>
                <p style="font-size:0.85rem; color:var(--text-muted); margin-bottom:10px; background:#f9fafb; padding:8px; border-radius:4px; border-left: 3px solid var(--warning);">"<?= htmlspecialchars($rep['message']) ?>"</p>
                
                <form method="POST" id="form_resolve_<?= $rep['id'] ?>" style="margin:0;">
                    <input type="hidden" name="student_action" value="resolve_report">
                    <input type="hidden" name="report_id" value="<?= $rep['id'] ?>">
                    <textarea name="admin_reply" class="form-control" rows="2" placeholder="Type reply to faculty (Optional)..." style="margin-bottom:10px;"></textarea>
                    <div style="display:flex; justify-content:flex-end;">
                        <button type="button" class="btn btn-sm btn-success" onclick="requireConfirm('Mark issue as resolved?', 'form_resolve_<?= $rep['id'] ?>')">✔️ Resolve Issue</button>
                    </div>
                </form>
                <div style="font-size:0.7rem; color:var(--text-muted); text-align:right; margin-top:8px;">
                    Reported on <?= date('M d, Y h:i A', strtotime($rep['created_at'])) ?>
                </div>
            </div>
        <?php endwhile; else: ?>
            <div style="text-align:center; padding: 2rem; color:var(--text-muted);">
                <span style="font-size:3rem;">✅</span>
                <p>No pending reports. All issues are resolved!</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<div id="toast-container"></div>

<div id="customConfirmModal" class="modal" style="z-index: 10000; display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(17,24,39,0.7); align-items:center; justify-content:center;">
    <div class="modal-content" style="background:white; padding:2rem; border-radius:12px; max-width:400px; text-align:center;">
        <div style="font-size: 3rem; margin-bottom: 1rem; color: var(--warning);">⚠️</div>
        <h3 style="margin-bottom: 0.5rem; border:none;">Confirmation Required</h3>
        <p id="confirmMessage" style="color: var(--text-muted); margin-bottom: 2rem;">Are you sure?</p>
        <div style="display: flex; gap: 10px;">
            <button type="button" class="btn btn-primary" id="confirmYesBtn" style="flex: 1;">Yes, Proceed</button>
            <button type="button" class="btn btn-secondary" onclick="closeConfirmModal()" style="flex: 1;">Cancel</button>
        </div>
    </div>
</div>

<div id="addStudentModal" class="modal">
    <div class="modal-content" style="max-width: 700px;">
        <h3 style="margin-top:0;">Add Single Student</h3>
        <form method="POST" id="formAddSingleStudent">
            <input type="hidden" name="student_action" value="add_student">
            <h4 class="section-title">Credentials</h4>
            <div style="display:flex;gap:10px;"><input type="email" name="email" class="form-control" placeholder="Email Address" required><input type="text" name="password" class="form-control" placeholder="Password" required></div>
            <h4 class="section-title">Academics</h4>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="full_name" class="form-control" placeholder="Full Name" required><input type="text" name="roll_no" class="form-control" placeholder="Roll Number" required></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="course" class="form-control" placeholder="Course Name (e.g. BTech)" required><input type="text" name="department" class="form-control" placeholder="Department (e.g. CSM)" required><input type="number" name="year" class="form-control" placeholder="Academic Year" required></div>
            <h4 class="section-title">Optional Details</h4>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="contact" class="form-control" placeholder="Contact Number"><input type="text" name="father_name" class="form-control" placeholder="Father's Name"></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="parent_contact" class="form-control" placeholder="Parent Contact"><input type="email" name="parent_email" class="form-control" placeholder="Parent Email"></div>
            <div style="margin-top:10px;"><textarea name="address" class="form-control" placeholder="Home Address"></textarea></div>
            <div style="margin-top:1.5rem;display:flex;gap:10px;">
                <button type="button" class="btn btn-success" style="flex:1;" onclick="requireConfirm('Create student account?', 'formAddSingleStudent')">Save Student</button>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.modal').style.display='none'" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="editStudentModal" class="modal">
    <div class="modal-content" style="max-width: 700px;">
        <h3 style="margin-top:0;">Edit Student Details</h3>
        <form method="POST" id="formEditStudent">
            <input type="hidden" name="student_action" value="edit_student">
            <input type="hidden" name="student_id" id="edit_student_id">
            <input type="hidden" name="user_id" id="edit_student_user_id">
            <div style="display:flex;gap:10px;"><input type="email" name="email" id="edit_student_email" class="form-control" required><input type="hidden" name="password" id="edit_student_password"></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="full_name" id="edit_student_name" class="form-control" required><input type="text" name="roll_no" id="edit_student_roll" class="form-control" required></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="course" id="edit_student_course" class="form-control" required><input type="text" name="department" id="edit_student_dept" class="form-control" required><input type="number" name="year" id="edit_student_year" class="form-control" required></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="contact" id="edit_student_contact" class="form-control" placeholder="Contact"><input type="text" name="father_name" id="edit_student_father" class="form-control" placeholder="Father"></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="parent_contact" id="edit_student_pcontact" class="form-control" placeholder="Parent Contact"><input type="email" name="parent_email" id="edit_student_pemail" class="form-control" placeholder="Parent Email"></div>
            <div style="margin-top:10px;"><textarea name="address" id="edit_student_address" class="form-control" placeholder="Address"></textarea></div>
            <div style="margin-top:1.5rem;display:flex;gap:10px;">
                <button type="button" class="btn btn-primary" style="flex:1;" onclick="requireConfirm('Update student details?', 'formEditStudent')">Update Changes</button>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.modal').style.display='none'" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="addFacultyModal" class="modal">
    <div class="modal-content">
        <h3 style="margin-top:0;">Add Single Faculty</h3>
        <form method="POST" id="formAddSingleFaculty">
            <input type="hidden" name="faculty_action" value="add_faculty">
            <h4 class="section-title">Credentials</h4>
            <div style="display:flex;gap:10px;"><input type="email" name="email" class="form-control" placeholder="Email Address" required><input type="text" name="password" class="form-control" placeholder="Password" required></div>
            <h4 class="section-title">Details</h4>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="full_name" class="form-control" placeholder="Full Name" required><input type="text" name="department" class="form-control" placeholder="Department" required></div>
            <div style="margin-top:10px;"><input type="text" name="designation" class="form-control" placeholder="Designation" required></div>
            <div style="margin-top:1.5rem;display:flex;gap:10px;">
                <button type="button" class="btn btn-success" style="flex:1;" onclick="requireConfirm('Create faculty account?', 'formAddSingleFaculty')">Save Faculty</button>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.modal').style.display='none'" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="editFacultyModal" class="modal">
    <div class="modal-content">
        <h3 style="margin-top:0;">Edit Faculty Details</h3>
        <form method="POST" id="formEditFaculty">
            <input type="hidden" name="faculty_action" value="edit_faculty">
            <input type="hidden" name="faculty_id" id="edit_faculty_id">
            <input type="hidden" name="user_id" id="edit_faculty_user_id">
            <div style="display:flex;gap:10px;"><input type="email" name="email" id="edit_faculty_email" class="form-control" required><input type="hidden" name="password" id="edit_faculty_password"></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="full_name" id="edit_faculty_name" class="form-control" required><input type="text" name="department" id="edit_faculty_dept" class="form-control" required></div>
            <div style="display:flex;gap:10px;margin-top:10px;"><input type="text" name="designation" id="edit_faculty_designation" class="form-control" required><input type="text" name="contact" id="edit_faculty_contact" class="form-control" placeholder="Contact Number"></div>
            <div style="margin-top:1.5rem;display:flex;gap:10px;">
                <button type="button" class="btn btn-primary" style="flex:1;" onclick="requireConfirm('Update faculty details?', 'formEditFaculty')">Update Changes</button>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.modal').style.display='none'" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="resetPasswordModal" class="modal">
    <div class="modal-content" style="max-width:400px;">
        <h3 style="margin-top:0;">Reset Password</h3>
        <form method="POST" id="formResetPassword">
            <input type="hidden" name="" id="reset_password_action_name">
            <input type="hidden" name="user_id" id="reset_password_user_id">
            <div class="form-group"><label>New Password</label><input type="text" name="new_password" class="form-control" required placeholder="Type new password"></div>
            <div style="display:flex;gap:10px;">
                <button type="button" class="btn btn-warning" style="flex:1;" onclick="requireConfirm('Apply new password?', 'formResetPassword')">Reset Password</button>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.modal').style.display='none'" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="editAnnouncementModal" class="modal">
    <div class="modal-content">
        <h3>Edit Announcement</h3>
        <form method="POST" id="formEditAnnouncement">
            <input type="hidden" name="announcement_action" value="edit_announcement">
            <input type="hidden" name="announcement_id" id="edit_announcement_id">
            <div class="form-group"><label>Title</label><input type="text" name="title" id="edit_announcement_title" class="form-control" required></div>
            <div class="form-group"><label>Description</label><textarea name="description" id="edit_announcement_description" class="form-control" rows="4" required></textarea></div>
            <div style="display:flex; gap:10px;">
                <div class="form-group" style="flex:1;"><label>Course</label><input type="text" name="course" id="edit_announcement_course" class="form-control"></div>
                <div class="form-group" style="flex:1;"><label>Year</label><input type="number" name="year" id="edit_announcement_year" class="form-control"></div>
                <div class="form-group" style="flex:1;"><label>Department</label><input type="text" name="department" id="edit_announcement_department" class="form-control"></div>
            </div>
            <div style="display: flex; gap: 10px; margin-top: 1.5rem;">
                <button type="button" class="btn btn-primary" style="flex: 1;" onclick="requireConfirm('Save changes?', 'formEditAnnouncement')">Save Changes</button>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.modal').style.display='none'" style="flex: 1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="editResultModal" class="modal">
    <div class="modal-content" style="max-width: 400px;">
        <h3>Edit Result Marks</h3>
        <form method="POST" id="formEditResult">
            <input type="hidden" name="result_action" value="edit_result">
            <input type="hidden" name="result_id" id="edit_result_id">
            <div class="form-group"><label>Subject</label><input type="text" id="edit_result_subject" class="form-control" disabled style="background:#f3f4f6;"></div>
            <div style="display:flex; gap:10px;">
                <div class="form-group" style="flex:1;"><label>Theory Marks</label><input type="number" step="0.1" name="theory_marks" id="edit_result_theory" class="form-control" required></div>
                <div class="form-group" style="flex:1;"><label>Practical Marks</label><input type="number" step="0.1" name="practical_marks" id="edit_result_practical" class="form-control" required></div>
            </div>
            <p style="font-size: 0.8rem; color: var(--text-muted); margin-bottom:1.5rem;">*Total and Grade will calculate automatically.</p>
            <div style="display: flex; gap: 10px;">
                <button type="button" class="btn btn-primary" style="flex: 1;" onclick="requireConfirm('Save new marks for this subject?', 'formEditResult')">Save Marks</button>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.modal').style.display='none'" style="flex: 1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
// -----------------------------------------------------
// NOTIFICATIONS AND CONFIRMATIONS
// -----------------------------------------------------
function showToast(message, type = 'success') {
    const container = document.getElementById('toast-container');
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.innerHTML = type === 'success' ? `✅ ${message}` : `❌ ${message}`;
    container.appendChild(toast);
    setTimeout(() => toast.classList.add('show'), 10);
    setTimeout(() => { toast.classList.remove('show'); setTimeout(() => toast.remove(), 400); }, 3000);
}

<?php if(!empty($success_message)): ?> showToast("<?= addslashes($success_message) ?>", 'success'); <?php endif; ?>
<?php if(!empty($error_message)): ?> showToast("<?= addslashes($error_message) ?>", 'error'); <?php endif; ?>

let currentPendingForm = null;
let currentPendingRedirect = null;

function requireConfirm(message, formId = null, redirectUrl = null) {
    document.getElementById('confirmMessage').innerText = message;
    currentPendingForm = formId ? document.getElementById(formId) : null;
    currentPendingRedirect = redirectUrl;
    document.getElementById('customConfirmModal').style.display = 'flex';
}

document.getElementById('confirmYesBtn').onclick = function() {
    if (currentPendingForm) currentPendingForm.submit();
    else if (currentPendingRedirect) window.location.href = currentPendingRedirect;
    closeConfirmModal();
};

function closeConfirmModal() { 
    document.getElementById('customConfirmModal').style.display = 'none'; 
    currentPendingForm = null; 
    currentPendingRedirect = null;
}

// -----------------------------------------------------
// CSV DOWNLOAD SCRIPT (Decoupled to fix HTML Nesting)
// -----------------------------------------------------
function downloadSelectedCSV() {
    const checkedBoxes = document.querySelectorAll('.student-checkbox:checked');
    if(checkedBoxes.length === 0) { 
        showToast('Please select at least one student.', 'error'); 
        return; 
    }
    
    const hiddenForm = document.getElementById('hiddenDownloadForm');
    hiddenForm.innerHTML = '<input type="hidden" name="student_action" value="download_students">';
    
    checkedBoxes.forEach(checkbox => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'selected_students[]';
        input.value = checkbox.value;
        hiddenForm.appendChild(input);
    });
    
    hiddenForm.submit();
}

// -----------------------------------------------------
// MODAL TRIGGERS
// -----------------------------------------------------
function openEditStudentModal(data) {
    document.getElementById('edit_student_id').value = data.id || data.student_id || '';
    document.getElementById('edit_student_user_id').value = data.user_id || data.uid || '';
    document.getElementById('edit_student_email').value = data.email || '';
    document.getElementById('edit_student_password').value = data.password || '';
    document.getElementById('edit_student_name').value = data.full_name || '';
    document.getElementById('edit_student_roll').value = data.roll_no || data.primary_identifier || data.pid || '';
    document.getElementById('edit_student_course').value = data.course || '';
    document.getElementById('edit_student_dept').value = data.department || '';
    document.getElementById('edit_student_year').value = data.year || 1;
    document.getElementById('edit_student_contact').value = data.contact || '';
    document.getElementById('edit_student_father').value = data.father_name || '';
    document.getElementById('edit_student_pcontact').value = data.parent_contact || '';
    document.getElementById('edit_student_pemail').value = data.parent_email || '';
    document.getElementById('edit_student_address').value = data.address || '';
    document.getElementById('editStudentModal').style.display = 'flex';
}

function openEditFacultyModal(data) {
    document.getElementById('edit_faculty_id').value = data.id || '';
    document.getElementById('edit_faculty_user_id').value = data.user_id || data.uid || '';
    document.getElementById('edit_faculty_email').value = data.email || '';
    document.getElementById('edit_faculty_password').value = data.password || '';
    document.getElementById('edit_faculty_name').value = data.full_name || '';
    document.getElementById('edit_faculty_dept').value = data.department || '';
    document.getElementById('edit_faculty_designation').value = data.designation || data.designation || data.desig || '';
    document.getElementById('edit_faculty_contact').value = data.contact || '';
    document.getElementById('editFacultyModal').style.display = 'flex';
}

function openResetPasswordModal(user_id, action_name) {
    document.getElementById('reset_password_user_id').value = user_id;
    document.getElementById('reset_password_action_name').name = action_name;
    document.getElementById('reset_password_action_name').value = 'reset_password';
    document.getElementById('resetPasswordModal').style.display = 'flex';
}

function openEditAnnouncementModal(id, title, description, course, year, department) {
    document.getElementById('edit_announcement_id').value = id;
    document.getElementById('edit_announcement_title').value = title;
    document.getElementById('edit_announcement_description').value = description;
    document.getElementById('edit_announcement_course').value = course;
    document.getElementById('edit_announcement_year').value = year;
    document.getElementById('edit_announcement_department').value = department;
    document.getElementById('editAnnouncementModal').style.display = 'flex';
}

function openEditResultModal(id, subject, theory, practical) {
    document.getElementById('edit_result_id').value = id;
    document.getElementById('edit_result_subject').value = subject;
    document.getElementById('edit_result_theory').value = theory;
    document.getElementById('edit_result_practical').value = practical;
    document.getElementById('editResultModal').style.display = 'flex';
}

function toggleSidebar() { document.getElementById('appSidebar').classList.toggle('active'); }

window.onclick = function(event) {
    if (event.target.classList.contains('modal') && event.target.id !== 'customConfirmModal') {
        event.target.style.display = "none";
    }
}
</script>
</body>
</html>