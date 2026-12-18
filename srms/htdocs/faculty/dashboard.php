<?php
// Force browser to NEVER cache this dynamic page
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

session_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'faculty') {
    header("Location: ../index.php?error=session");
    exit();
}

// Auto-create reports table for the new feature if it doesn't exist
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

$faculty_id = $_SESSION['faculty_id'] ?? 0;
$user_id = $_SESSION['user_id'];
$success_msg = '';
$error_msg = '';

// Fetch Current Faculty Profile Data EARLY so we know their Department for Security
$profile_query = "SELECT f.*, u.email FROM faculty f JOIN users u ON f.user_id = u.id WHERE u.id = $user_id";
$profile_data = $conn->query($profile_query)->fetch_assoc();
$faculty_dept = $profile_data['department'] ?? '';

// =========================================================
// ACTION HANDLERS
// =========================================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // --- MARK NOTIFICATIONS READ (AJAX) ---
    if ($action === 'mark_notifications_read') {
        $conn->query("UPDATE student_reports SET is_read = 1 WHERE faculty_id = $faculty_id AND status = 'resolved'");
        exit(); // Stop execution for background AJAX call
    }
    
    // --- EDIT RESULT (MARKS) - FACULTY RESTRICTED ---
    elseif ($action === 'edit_result') {
        $result_id = (int)$_POST['result_id'];
        $theory = (float)$_POST['theory_marks'];
        $practical = (float)$_POST['practical_marks'];
        $total = $theory + $practical;
        
        $grade = 'F';
        if ($total >= 90) $grade = 'A+';
        elseif ($total >= 80) $grade = 'A';
        elseif ($total >= 70) $grade = 'B+';
        elseif ($total >= 60) $grade = 'B';
        elseif ($total >= 50) $grade = 'C';

        // SECURITY CHECK: Ensure the result belongs to a student in THEIR department
        $check_res = $conn->query("SELECT s.department FROM results r JOIN students s ON r.student_id = s.id WHERE r.id=$result_id")->fetch_assoc();
        
        if ($check_res && strcasecmp(trim($check_res['department']), trim($faculty_dept)) === 0) {
            $conn->query("UPDATE results SET theory_marks=$theory, practical_marks=$practical, total_marks=$total, grade='$grade' WHERE id=$result_id");
            $success_msg = "Student marks updated successfully.";
        } else {
            $error_msg = "Access Denied: You cannot edit marks for students outside your department.";
        }
    }
    
    // --- REPORT STUDENT TO ADMIN ---
    elseif ($action === 'report_student') {
        $stu_id = (int)$_POST['student_id'];
        $msg = $conn->real_escape_string(trim($_POST['report_message']));
        
        if ($conn->query("INSERT INTO student_reports (faculty_id, student_id, message) VALUES ($faculty_id, $stu_id, '$msg')")) {
            $success_msg = "Report successfully submitted to Admin.";
        } else {
            $error_msg = "Failed to submit report.";
        }
    }

    // --- SINGLE RESULT UPLOAD ---
    elseif ($action === 'upload_result') {
        $roll_no = $conn->real_escape_string(trim($_POST['roll_no']));
        $subject = $conn->real_escape_string(trim($_POST['subject_name']));
        $theory = (float)$_POST['theory_marks'];
        $practical = (float)$_POST['practical_marks'];
        $total = $theory + $practical;
        
        $grade = 'F';
        if ($total >= 90) $grade = 'A+';
        elseif ($total >= 80) $grade = 'A';
        elseif ($total >= 70) $grade = 'B+';
        elseif ($total >= 60) $grade = 'B';
        elseif ($total >= 50) $grade = 'C';

        $stu_check = $conn->query("SELECT id, course, year, department FROM students WHERE roll_no='$roll_no'");
        if ($stu_check->num_rows > 0) {
            $stu = $stu_check->fetch_assoc();
            
            // SECURITY CHECK: Ensure student department matches faculty department
            if (strcasecmp(trim($stu['department']), trim($faculty_dept)) !== 0) {
                $error_msg = "Access Denied: This student belongs to the " . htmlspecialchars($stu['department']) . " department. You can only edit results for " . htmlspecialchars($faculty_dept) . " students.";
            } else {
                $stu_id = $stu['id'];
                
                $res_check = $conn->query("SELECT id FROM results WHERE student_id=$stu_id AND subject_name='$subject'");
                if ($res_check->num_rows > 0) {
                    $conn->query("UPDATE results SET theory_marks=$theory, practical_marks=$practical, total_marks=$total, grade='$grade', status='published', faculty_id=$faculty_id WHERE student_id=$stu_id AND subject_name='$subject'");
                    $success_msg = "Result updated successfully.";
                } else {
                    $conn->query("INSERT INTO results (student_id, faculty_id, subject_name, course, year, department, theory_marks, practical_marks, total_marks, grade, status) VALUES ($stu_id, $faculty_id, '$subject', '{$stu['course']}', {$stu['year']}, '{$stu['department']}', $theory, $practical, $total, '$grade', 'published')");
                    $success_msg = "New result published successfully.";
                }
            }
        } else {
            $error_msg = "Student with Roll Number '$roll_no' not found.";
        }
    }
    // --- BULK CSV UPLOAD ---
    elseif ($action === 'bulk_upload') {
        if (isset($_FILES['bulk_file']) && $_FILES['bulk_file']['error'] == 0) {
            $fileExtension = strtolower(pathinfo($_FILES['bulk_file']['name'], PATHINFO_EXTENSION));
            if ($fileExtension === 'csv') {
                $handle = fopen($_FILES['bulk_file']['tmp_name'], "r");
                fgetcsv($handle); // Skip header row
                
                $successCount = 0;
                $errorCount = 0;
                $deptMismatchCount = 0;
                
                while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
                    if (count($data) >= 4) {
                        $roll_no = $conn->real_escape_string(trim($data[0]));
                        $subject = $conn->real_escape_string(trim($data[1]));
                        $theory = (float)$data[2];
                        $practical = (float)$data[3];
                        $total = $theory + $practical;
                        
                        $grade = 'F';
                        if ($total >= 90) $grade = 'A+';
                        elseif ($total >= 80) $grade = 'A';
                        elseif ($total >= 70) $grade = 'B+';
                        elseif ($total >= 60) $grade = 'B';
                        elseif ($total >= 50) $grade = 'C';

                        $stu_check = $conn->query("SELECT id, course, year, department FROM students WHERE roll_no='$roll_no'");
                        if ($stu_check->num_rows > 0) {
                            $stu = $stu_check->fetch_assoc();
                            
                            // SECURITY CHECK: Enforce Department Validation on Bulk Uploads
                            if (strcasecmp(trim($stu['department']), trim($faculty_dept)) !== 0) {
                                $deptMismatchCount++;
                            } else {
                                $stu_id = $stu['id'];
                                $res_check = $conn->query("SELECT id FROM results WHERE student_id=$stu_id AND subject_name='$subject'");
                                if ($res_check->num_rows > 0) {
                                    $conn->query("UPDATE results SET theory_marks=$theory, practical_marks=$practical, total_marks=$total, grade='$grade', status='published', faculty_id=$faculty_id WHERE student_id=$stu_id AND subject_name='$subject'");
                                } else {
                                    $conn->query("INSERT INTO results (student_id, faculty_id, subject_name, course, year, department, theory_marks, practical_marks, total_marks, grade, status) VALUES ($stu_id, $faculty_id, '$subject', '{$stu['course']}', {$stu['year']}, '{$stu['department']}', $theory, $practical, $total, '$grade', 'published')");
                                }
                                $successCount++;
                            }
                        } else {
                            $errorCount++;
                        }
                    }
                }
                fclose($handle);
                
                // Formulate smart success/error messages based on outcome
                $success_msg = "Bulk Upload Complete! $successCount records saved.";
                if ($errorCount > 0 || $deptMismatchCount > 0) {
                    $error_msg = "";
                    if ($errorCount > 0) $error_msg .= "$errorCount skipped (Roll Number not found). ";
                    if ($deptMismatchCount > 0) $error_msg .= "$deptMismatchCount skipped (Belonged to a different Department).";
                }
                
            } else {
                $error_msg = "Invalid file. Please upload a .csv file only.";
            }
        } else {
            $error_msg = "Please select a valid CSV file to upload.";
        }
    }
    // --- ANNOUNCEMENTS ---
    elseif ($action === 'post_announcement') {
        $title = $conn->real_escape_string(trim($_POST['title']));
        $desc = $conn->real_escape_string(trim($_POST['description']));
        $course = $conn->real_escape_string(trim($_POST['course'] ?? ''));
        $year = (int)($_POST['year'] ?? 0);
        $dept = $conn->real_escape_string(trim($_POST['department'] ?? ''));
        
        if ($conn->query("INSERT INTO announcements (faculty_id, title, description, course, year, department) VALUES ($faculty_id, '$title', '$desc', '$course', $year, '$dept')")) {
            $success_msg = "Announcement posted successfully.";
        } else {
            $error_msg = "Error posting announcement.";
        }
    }
    elseif ($action === 'edit_announcement') {
        $ann_id = (int)$_POST['announcement_id'];
        $title = $conn->real_escape_string(trim($_POST['title']));
        $desc = $conn->real_escape_string(trim($_POST['description']));
        
        if ($conn->query("UPDATE announcements SET title='$title', description='$desc' WHERE id=$ann_id AND faculty_id=$faculty_id")) {
            $success_msg = "Announcement updated.";
        }
    }
    elseif ($action === 'delete_announcement') {
        $ann_id = (int)$_POST['announcement_id'];
        if ($conn->query("DELETE FROM announcements WHERE id=$ann_id AND faculty_id=$faculty_id")) {
            $success_msg = "Announcement deleted.";
        }
    }
}

// Fetch Notification Count
$unread_q = $conn->query("SELECT COUNT(*) as c FROM student_reports WHERE faculty_id=$faculty_id AND status='resolved' AND is_read=0");
$unread_count = $unread_q ? $unread_q->fetch_assoc()['c'] : 0;

// Determine Section
$section = $_GET['section'] ?? 'dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Faculty Portal | SRMS</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .confirm-modal-content { text-align: center; max-width: 400px; }
        .confirm-icon { font-size: 3rem; margin-bottom: 1rem; color: var(--warning); }
        .section-title { font-size: 0.85rem; text-transform: uppercase; letter-spacing: 1px; color: var(--primary); margin: 1rem 0 0.75rem; border-bottom: 1px solid var(--border-color); padding-bottom: 0.4rem; }
        
        /* Action buttons layout fix */
        .action-cell { white-space: nowrap; }
        .action-cell button { margin-right: 4px; margin-bottom: 4px; }
        
        #toast-container { position: fixed; bottom: 20px; right: 20px; z-index: 9999; display: flex; flex-direction: column; gap: 10px; }
        .toast { background: #fff; padding: 15px 25px; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.15); transform: translateX(150%); transition: transform 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); border-left: 5px solid; font-weight: 600; display: flex; align-items: center; gap: 10px; }
        .toast.show { transform: translateX(0); }
        .toast-success { border-left-color: #10b981; color: #065f46; }
        .toast-error { border-left-color: #ef4444; color: #991b1b; }
    </style>
</head>
<body>

<div class="app-layout">
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-brand">SRMS Faculty</div>
        <nav class="sidebar-nav">
            <a href="?section=dashboard" class="<?php echo $section === 'dashboard' ? 'active' : ''; ?>">📊 Dashboard</a>
            <a href="?section=students" class="<?php echo $section === 'students' ? 'active' : ''; ?>">🎓 My Students</a>
            <a href="performance-view.php">📈 View Performance</a>
            <a href="?section=profile" class="<?php echo $section === 'profile' ? 'active' : ''; ?>">👤 My Profile</a>
        </nav>
    </aside>

    <main class="main-wrapper">
        <header class="topbar">
            <div style="display: flex; align-items: center; gap: 15px;">
                <button class="mobile-toggle" onclick="toggleSidebar()">☰</button>
                <h2 style="margin:0; font-size: 1.25rem;">Welcome, <?php echo htmlspecialchars($_SESSION['user_name']); ?></h2>
            </div>
            <div style="display: flex; gap: 10px; align-items: center;">
                <button onclick="openNotifications()" class="btn btn-secondary btn-sm" style="position:relative; background: #fff; border: 1px solid var(--border-color); color: var(--text-color);">
                    🔔 Notifications
                    <?php if($unread_count > 0): ?>
                        <span id="notif-badge" style="position:absolute; top:-5px; right:-5px; background:#ef4444; color:white; border-radius:50%; padding:2px 6px; font-size:0.7rem; font-weight:bold;"><?= $unread_count ?></span>
                    <?php endif; ?>
                </button>
                <button onclick="window.location.href='?section=<?= htmlspecialchars($section) ?>';" class="btn btn-secondary btn-sm" style="background: var(--info-bg); color: var(--info); border: none; font-weight: 600;">↻ Refresh</button>
                <button onclick="requireConfirm('Are you sure you want to log out?', null, '../index.php?logout=true')" class="btn btn-secondary btn-sm" style="background: var(--danger-bg); color: var(--danger); border: none;">Logout</button>
            </div>
        </header>

        <div class="content-area">
            
            <?php if ($section === 'profile'): ?>
                <div class="card" style="max-width: 600px; margin: 0 auto;">
                    <div style="text-align: center; margin-bottom: 1.5rem;">
                        <div style="width: 80px; height: 80px; background: var(--primary); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 2rem; margin: 0 auto 1rem; font-weight: bold;">
                            <?php echo strtoupper(substr($profile_data['full_name'], 0, 1)); ?>
                        </div>
                        <h2 style="margin: 0;"><?php echo htmlspecialchars($profile_data['full_name']); ?></h2>
                        <p style="color: var(--text-muted); margin: 0;"><?php echo htmlspecialchars($profile_data['designation']); ?> | <?php echo htmlspecialchars($profile_data['department']); ?></p>
                    </div>

                    <div>
                        <h4 class="section-title">Login Credentials</h4>
                        <div style="display:flex; gap:10px;">
                            <div class="form-group" style="flex:1;">
                                <label>Email Address</label>
                                <input type="email" class="form-control" value="<?php echo htmlspecialchars($profile_data['email']); ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                            </div>
                            <div class="form-group" style="flex:1;">
                                <label>Password</label>
                                <input type="password" class="form-control" value="********" disabled style="background:#e5e7eb; cursor:not-allowed;">
                            </div>
                        </div>

                        <h4 class="section-title">Personal Information</h4>
                        <div class="form-group">
                            <label>Full Name</label>
                            <input type="text" class="form-control" value="<?php echo htmlspecialchars($profile_data['full_name']); ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                        </div>
                        <div class="form-group">
                            <label>Contact Number</label>
                            <input type="text" class="form-control" value="<?php echo htmlspecialchars($profile_data['contact']); ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                        </div>

                        <h4 class="section-title">Professional Identity</h4>
                        <div style="display:flex; gap:10px; margin-bottom: 1.5rem;">
                            <div class="form-group" style="flex:1; margin:0;">
                                <label>Department</label>
                                <input type="text" class="form-control" value="<?php echo htmlspecialchars($profile_data['department']); ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                            </div>
                            <div class="form-group" style="flex:1; margin:0;">
                                <label>Designation</label>
                                <input type="text" class="form-control" value="<?php echo htmlspecialchars($profile_data['designation']); ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                            </div>
                        </div>
                        
                        <div style="background: var(--warning-bg); padding: 1rem; border-radius: var(--radius-sm); border: 1px solid #fcd34d; text-align: center;">
                            <p style="margin: 0; color: var(--warning-text); font-weight: 600; font-size: 0.85rem;">🔒 Your profile details are locked for security purposes. To request changes, please contact the System Administrator.</p>
                        </div>
                    </div>
                </div>

            <?php elseif ($section === 'students'): ?>
                <div class="card">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; flex-wrap:wrap; gap:10px;">
                        <h2 style="margin:0;">Students Directory (<?= htmlspecialchars($faculty_dept) ?>)</h2>
                        <input type="text" id="stuSearch" onkeyup="searchLocalStudents()" placeholder="Search by Name, Roll No..." class="form-control" style="max-width:300px; border-radius:50px; padding-left:20px;">
                    </div>
                    <div class="table-responsive">
                        <table class="table" id="myDeptTable">
                            <thead>
                                <tr><th>Roll No</th><th>Full Name</th><th>Course & Year</th><th>Contact</th><th>Actions</th></tr>
                            </thead>
                            <tbody>
                                <?php
                                // STRICT ENFORCEMENT: ONLY fetch students from the Faculty's EXACT Department
                                $dept_stus = $conn->query("SELECT s.*, u.email FROM students s JOIN users u ON s.user_id = u.id WHERE s.department='$faculty_dept' ORDER BY s.roll_no ASC");
                                if($dept_stus && $dept_stus->num_rows > 0):
                                    while($s = $dept_stus->fetch_assoc()):
                                        $sid = $s['id'];
                                        $stu_results = [];
                                        $res_q = $conn->query("SELECT id, subject_name, theory_marks, practical_marks, total_marks, grade FROM results WHERE student_id=$sid AND status='published' ORDER BY id DESC");
                                        if($res_q && $res_q->num_rows > 0){
                                            while($rq = $res_q->fetch_assoc()){
                                                $stu_results[] = $rq;
                                            }
                                        }
                                ?>
                                    <tr class="stu-row">
                                        <td><strong><?= htmlspecialchars($s['roll_no']) ?></strong></td>
                                        <td><?= htmlspecialchars($s['full_name']) ?></td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($s['course']) ?></span> Yr <?= $s['year'] ?></td>
                                        <td><?= htmlspecialchars($s['contact']) ?></td>
                                        <td class="action-cell">
                                            <button class="btn btn-sm btn-secondary" onclick='openViewDetailsModal(<?= json_encode($s, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>👁️ View Details</button>
                                            
                                            <button class="btn btn-sm btn-info" 
                                                    data-name="<?= htmlspecialchars($s['full_name'], ENT_QUOTES) ?>" 
                                                    data-roll="<?= htmlspecialchars($s['roll_no'], ENT_QUOTES) ?>" 
                                                    data-results="<?= htmlspecialchars(json_encode($stu_results), ENT_QUOTES, 'UTF-8') ?>" 
                                                    onclick="openViewResultsModal(this)">📊 View & Edit Results</button>
                                                    
                                            <button class="btn btn-sm btn-warning" onclick="openReportModal(<?= $s['id'] ?>, '<?= addslashes($s['full_name']) ?>')">⚠️ Report Error</button>
                                        </td>
                                    </tr>
                                <?php endwhile; else: ?>
                                    <tr><td colspan="5" style="text-align:center;">No students found in your department.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <script>
                    function searchLocalStudents() {
                        let val = document.getElementById('stuSearch').value.toLowerCase();
                        document.querySelectorAll('.stu-row').forEach(row => {
                            row.style.display = row.innerText.toLowerCase().includes(val) ? '' : 'none';
                        });
                    }
                </script>

            <?php else: ?>
                <?php 
                    $res_count = $conn->query("SELECT COUNT(*) as c FROM results WHERE faculty_id=$faculty_id")->fetch_assoc()['c'];
                    $ann_count = $conn->query("SELECT COUNT(*) as c FROM announcements WHERE faculty_id=$faculty_id")->fetch_assoc()['c'];
                ?>
                <div class="stats-grid">
                    <div class="stat-card">
                        <h3><?php echo $res_count; ?></h3>
                        <p>Results Uploaded</p>
                    </div>
                    <div class="stat-card" style="border-left-color: var(--info);">
                        <h3><?php echo $ann_count; ?></h3>
                        <p>Announcements Posted</p>
                    </div>
                </div>

                <div style="display: flex; gap: 1.5rem; flex-wrap: wrap;">
                    
                    <div class="card" style="flex: 1 1 350px; border: 2px dashed var(--primary); background: #f8fafc;">
                        <h3 class="section-title" style="margin-top:0;">Bulk Upload (CSV)</h3>
                        <p style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 1rem;">Upload an Excel/CSV file to publish hundreds of results instantly.</p>
                        <a href="data:text/csv;charset=utf-8,Roll_No,Subject_Name,Theory_Marks,Practical_Marks%0A24C31A66B1,Mathematics,45,40%0A24C31A66B2,Physics,38,42" download="sample_bulk_results.csv" class="btn btn-sm btn-secondary" style="margin-bottom: 1rem; display: inline-block;">📥 Download Sample CSV Format</a>
                        
                        <form method="POST" enctype="multipart/form-data" id="formBulkUpload">
                            <input type="hidden" name="action" value="bulk_upload">
                            <div class="form-group">
                                <input type="file" name="bulk_file" accept=".csv" class="form-control" style="background: white; padding: 0.4rem;" required>
                            </div>
                            <button type="button" class="btn btn-success btn-block" onclick="requireConfirm('Upload and process this CSV file?', 'formBulkUpload')">Upload Bulk CSV</button>
                        </form>
                    </div>

                    <div class="card" style="flex: 1 1 350px;">
                        <h3 class="section-title" style="margin-top:0;">Single Result Upload</h3>
                        <form method="POST" id="formUploadRes">
                            <input type="hidden" name="action" value="upload_result">
                            <div style="display:flex; gap:10px;">
                                <div class="form-group" style="flex:1;"><label>Student Roll No</label><input type="text" name="roll_no" class="form-control" required></div>
                                <div class="form-group" style="flex:2;"><label>Subject Name</label><input type="text" name="subject_name" class="form-control" required></div>
                            </div>
                            <div style="display:flex; gap:10px;">
                                <div class="form-group" style="flex:1;"><label>Theory Marks</label><input type="number" step="0.1" name="theory_marks" class="form-control" required></div>
                                <div class="form-group" style="flex:1;"><label>Practical Marks</label><input type="number" step="0.1" name="practical_marks" class="form-control" required></div>
                            </div>
                            <button type="button" class="btn btn-primary btn-block" onclick="requireConfirm('Publish this result to the student portal?', 'formUploadRes')">Publish Result</button>
                        </form>
                    </div>
                </div>

                <div class="card" style="margin-top: 1.5rem;">
                    <h3 class="section-title" style="margin-top:0;">Post Announcement</h3>
                    <form method="POST" id="formPostAnn">
                        <input type="hidden" name="action" value="post_announcement">
                        <div style="display:flex; gap:10px;">
                            <div class="form-group" style="flex:1;"><label>Title</label><input type="text" name="title" class="form-control" required></div>
                            <div class="form-group" style="flex:2;"><label>Message</label><input type="text" name="description" class="form-control" required></div>
                        </div>
                        <p style="font-size:0.75rem; color:var(--text-muted); margin-bottom:0.4rem;">Targeting Filters (Leave blank to broadcast to all):</p>
                        <div style="display:flex; gap:10px; margin-bottom: 1rem;">
                            <input type="text" name="course" placeholder="Course" class="form-control">
                            <input type="number" name="year" placeholder="Year" class="form-control">
                            <input type="text" name="department" placeholder="Department" class="form-control">
                        </div>
                        <button type="button" class="btn btn-info" onclick="requireConfirm('Post this announcement?', 'formPostAnn')">Broadcast Message</button>
                    </form>
                </div>

                <div class="card">
                    <h3 class="section-title">All Announcements</h3>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Author</th>
                                    <th>Title</th>
                                    <th>Filters</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $ann = $conn->query("SELECT a.*, f.full_name FROM announcements a LEFT JOIN faculty f ON a.faculty_id = f.id ORDER BY a.created_at DESC LIMIT 15");
                                if ($ann && $ann->num_rows > 0):
                                    while ($row = $ann->fetch_assoc()):
                                        $is_mine = ($row['faculty_id'] == $faculty_id);
                                        $author = $row['full_name'] ? htmlspecialchars($row['full_name']) : '<span style="color:var(--primary); font-weight:600;">BGI Management</span>';
                                ?>
                                    <tr>
                                        <td><small class="text-muted"><?php echo date('M d, Y', strtotime($row['created_at'])); ?></small></td>
                                        <td><?php echo $author; ?></td>
                                        <td><strong><?php echo htmlspecialchars($row['title']); ?></strong></td>
                                        <td>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars($row['course'] ?: 'All'); ?></span>
                                            <span class="badge bg-secondary"><?php echo $row['year'] ? 'Yr '.$row['year'] : 'All'; ?></span>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars($row['department'] ?: 'All'); ?></span>
                                        </td>
                                        <td class="action-cell">
                                            <?php if ($is_mine): ?>
                                                <button class="btn btn-sm btn-primary" onclick="openEditAnnModal(<?php echo $row['id']; ?>, '<?php echo addslashes($row['title']); ?>', '<?php echo addslashes($row['description']); ?>')">Edit</button>
                                                <form id="frm_del_ann_<?php echo $row['id']; ?>" method="POST" style="margin:0; display:inline-block;">
                                                    <input type="hidden" name="action" value="delete_announcement">
                                                    <input type="hidden" name="announcement_id" value="<?php echo $row['id']; ?>">
                                                    <button type="button" class="btn btn-sm btn-danger" onclick="requireConfirm('Delete this announcement?', 'frm_del_ann_<?php echo $row['id']; ?>')">Delete</button>
                                                </form>
                                            <?php else: ?>
                                                <span class="badge bg-info">🔒 View Only</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endwhile; else: ?>
                                    <tr><td colspan="5" style="text-align:center;">No announcements posted yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<div id="viewResultsModal" class="modal">
    <div class="modal-content" style="max-width: 650px;">
        <h3 style="margin-top:0;">📊 Student Academic Performance</h3>
        <p style="color:var(--text-muted); font-size:0.85rem; margin-bottom:1rem;">Viewing results for: <strong id="vr_stu_name" style="color:var(--primary);"></strong> (<span id="vr_stu_roll"></span>)</p>
        
        <div class="table-responsive">
            <table class="table" style="margin: 0;">
                <thead>
                    <tr><th>Subject</th><th>Theory</th><th>Practical</th><th>Total</th><th>Grade</th><th>Action</th></tr>
                </thead>
                <tbody id="vr_tbody">
                    </tbody>
            </table>
        </div>
        
        <div style="margin-top:1.5rem; text-align:right;">
            <button class="btn btn-secondary" onclick="closeAllModals()">Close Window</button>
        </div>
    </div>
</div>

<div id="editResultModal" class="modal" style="z-index:1001;">
    <div class="modal-content" style="max-width: 400px;">
        <h3 style="margin-top:0;">✏️ Edit Result Marks</h3>
        <form method="POST" id="formEditResult">
            <input type="hidden" name="action" value="edit_result">
            <input type="hidden" name="result_id" id="edit_result_id">
            <div class="form-group"><label>Subject</label><input type="text" id="edit_result_subject" class="form-control" disabled style="background:#f3f4f6;"></div>
            <div style="display:flex; gap:10px;">
                <div class="form-group" style="flex:1;"><label>Theory Marks</label><input type="number" step="0.1" name="theory_marks" id="edit_result_theory" class="form-control" required></div>
                <div class="form-group" style="flex:1;"><label>Practical Marks</label><input type="number" step="0.1" name="practical_marks" id="edit_result_practical" class="form-control" required></div>
            </div>
            <p style="font-size: 0.8rem; color: var(--text-muted); margin-bottom:1.5rem;">*Total and Grade will calculate automatically.</p>
            <div style="display: flex; gap: 10px;">
                <button type="button" class="btn btn-primary" style="flex: 1;" onclick="requireConfirm('Save new marks for this subject?', 'formEditResult')">Save Marks</button>
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('editResultModal').style.display='none'" style="flex: 1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="viewStudentDetailsModal" class="modal">
    <div class="modal-content" style="max-width: 600px;">
        <h3 style="margin-top:0; color:var(--primary);">👁️ Student Details</h3>
        <p style="font-size:0.8rem; color:var(--text-muted); margin-bottom:1rem;">These details are strictly Read-Only.</p>
        
        <div style="display:flex;gap:10px;">
            <div class="form-group" style="flex:1;"><label>Full Name</label><input type="text" id="vd_name" class="form-control" disabled style="background:#f3f4f6;"></div>
            <div class="form-group" style="flex:1;"><label>Roll No</label><input type="text" id="vd_roll" class="form-control" disabled style="background:#f3f4f6;"></div>
        </div>
        <div style="display:flex;gap:10px;">
            <div class="form-group" style="flex:1;"><label>Email</label><input type="email" id="vd_email" class="form-control" disabled style="background:#f3f4f6;"></div>
            <div class="form-group" style="flex:1;"><label>Student Contact</label><input type="text" id="vd_contact" class="form-control" disabled style="background:#f3f4f6;"></div>
        </div>
        <div style="display:flex;gap:10px;">
            <div class="form-group" style="flex:1;"><label>Father's Name</label><input type="text" id="vd_father" class="form-control" disabled style="background:#f3f4f6;"></div>
            <div class="form-group" style="flex:1;"><label>Parent Contact</label><input type="text" id="vd_pcontact" class="form-control" disabled style="background:#f3f4f6;"></div>
        </div>
        <div class="form-group">
            <label>Address</label>
            <textarea id="vd_address" class="form-control" rows="2" disabled style="background:#f3f4f6;"></textarea>
        </div>
        
        <div style="margin-top:1.5rem; text-align:right;">
            <button type="button" class="btn btn-secondary" onclick="closeAllModals()">Close Details</button>
        </div>
    </div>
</div>

<div id="editAnnModal" class="modal">
    <div class="modal-content">
        <h3>Edit Announcement</h3>
        <form method="POST" id="formEditAnn">
            <input type="hidden" name="action" value="edit_announcement">
            <input type="hidden" name="announcement_id" id="edit_ann_id">
            <div class="form-group"><label>Title</label><input type="text" name="title" id="edit_ann_title" class="form-control" required></div>
            <div class="form-group"><label>Description</label><textarea name="description" id="edit_ann_desc" class="form-control" rows="4" required></textarea></div>
            <div style="display: flex; gap: 10px; margin-top: 1.5rem;">
                <button type="button" class="btn btn-primary" style="flex: 1;" onclick="requireConfirm('Save changes to this announcement?', 'formEditAnn')">Save Changes</button>
                <button type="button" class="btn btn-secondary" onclick="closeAllModals()" style="flex: 1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="reportStudentModal" class="modal">
    <div class="modal-content" style="max-width:400px;">
        <h3 style="margin-top:0;">Report Error to Admin</h3>
        <p style="color:var(--text-muted); font-size:0.85rem;">Reporting regarding: <strong id="report_stu_name" style="color:var(--primary);"></strong></p>
        <form method="POST" id="formReportStu">
            <input type="hidden" name="action" value="report_student">
            <input type="hidden" name="student_id" id="report_stu_id">
            <div class="form-group">
                <label>Describe the error or requested change:</label>
                <textarea name="report_message" class="form-control" rows="4" required placeholder="e.g. Email is incorrect, Roll No typo, etc..."></textarea>
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn btn-warning" style="flex:1;" onclick="requireConfirm('Submit this report to management?', 'formReportStu')">Send Report</button>
                <button type="button" class="btn btn-secondary" onclick="closeAllModals()" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="notificationsModal" class="modal">
    <div class="modal-content" style="max-width:600px; max-height:80vh; overflow-y:auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
            <h3 style="margin:0;">🔔 Status & Notifications</h3>
            <button class="btn btn-sm btn-secondary" onclick="closeAllModals()">Close</button>
        </div>
        
        <?php
        $reports_query = $conn->query("SELECT r.*, s.full_name as student_name FROM student_reports r JOIN students s ON r.student_id = s.id WHERE r.faculty_id=$faculty_id ORDER BY r.created_at DESC");
        if ($reports_query && $reports_query->num_rows > 0):
            while ($rep = $reports_query->fetch_assoc()):
        ?>
            <div style="border:1px solid var(--border-color); padding:15px; margin-bottom:15px; border-radius:8px; background:<?= $rep['status'] == 'resolved' ? '#f0fdf4' : '#fffbeb' ?>;">
                <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                    <strong style="color:var(--text-color);">Student: <?= htmlspecialchars($rep['student_name']) ?></strong>
                    <span class="badge <?= $rep['status']=='resolved' ? 'bg-success' : 'bg-warning' ?>"><?= ucfirst($rep['status']) ?></span>
                </div>
                <p style="font-size:0.85rem; color:var(--text-muted); margin-bottom:10px;"><strong>You reported:</strong> <?= htmlspecialchars($rep['message']) ?></p>
                
                <?php if (!empty($rep['admin_reply'])): ?>
                    <div style="background:#fff; padding:10px; border-left:4px solid var(--primary); font-size:0.85rem; border-radius:4px; box-shadow:var(--shadow-sm);">
                        <strong style="color:var(--primary);">Admin Reply:</strong> <?= htmlspecialchars($rep['admin_reply']) ?>
                    </div>
                <?php endif; ?>
                
                <div style="font-size:0.7rem; color:var(--text-muted); text-align:right; margin-top:8px;">
                    Reported on <?= date('M d, Y h:i A', strtotime($rep['created_at'])) ?>
                </div>
            </div>
        <?php endwhile; else: ?>
            <div style="text-align:center; padding: 2rem; color:var(--text-muted);">
                <span style="font-size:3rem;">📬</span>
                <p>No reports submitted yet. You're all caught up!</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<div id="toast-container"></div>
<div id="customConfirmModal" class="modal" style="z-index: 10000; display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(17,24,39,0.7); align-items:center; justify-content:center;">
    <div class="modal-content confirm-modal-content" style="background:white; padding:2rem; border-radius:12px; max-width:400px; text-align:center;">
        <div class="confirm-icon">⚠️</div>
        <h3 style="margin-bottom: 0.5rem; border:none;">Confirmation Required</h3>
        <p id="confirmMessage" style="color: var(--text-muted); margin-bottom: 2rem;">Are you sure?</p>
        <div style="display: flex; gap: 10px;">
            <button type="button" class="btn btn-primary" id="confirmYesBtn" style="flex: 1;">Yes, Proceed</button>
            <button type="button" class="btn btn-secondary" onclick="closeConfirmModal()" style="flex: 1;">Cancel</button>
        </div>
    </div>
</div>

<script>
function toggleSidebar() { document.getElementById('appSidebar').classList.toggle('active'); }

function showToast(message, type = 'success') {
    const container = document.getElementById('toast-container');
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.innerHTML = type === 'success' ? `✅ ${message}` : `❌ ${message}`;
    container.appendChild(toast);
    setTimeout(() => toast.classList.add('show'), 10);
    setTimeout(() => { toast.classList.remove('show'); setTimeout(() => toast.remove(), 400); }, 3000);
}

<?php if(!empty($success_msg)): ?> showToast("<?php echo addslashes($success_msg); ?>", 'success'); <?php endif; ?>
<?php if(!empty($error_msg)): ?> showToast("<?php echo addslashes($error_msg); ?>", 'error'); <?php endif; ?>

let pendingForm = null, pendingRedirect = null;
function requireConfirm(message, formId = null, redirectUrl = null) {
    document.getElementById('confirmMessage').innerText = message;
    pendingForm = formId ? document.getElementById(formId) : null;
    pendingRedirect = redirectUrl;
    document.getElementById('customConfirmModal').style.display = 'flex';
}

document.getElementById('confirmYesBtn').onclick = function() {
    if (pendingForm) pendingForm.submit();
    else if (pendingRedirect) window.location.href = pendingRedirect;
    closeConfirmModal();
};

function closeConfirmModal() { 
    document.getElementById('customConfirmModal').style.display = 'none'; 
    pendingForm = pendingRedirect = null; 
}

function openEditAnnModal(id, title, desc) {
    document.getElementById('edit_ann_id').value = id;
    document.getElementById('edit_ann_title').value = title;
    document.getElementById('edit_ann_desc').value = desc;
    document.getElementById('editAnnModal').style.display = 'flex';
}

// Open View Details Modal (Read-Only)
function openViewDetailsModal(data) {
    document.getElementById('vd_name').value = data.full_name || 'N/A';
    document.getElementById('vd_roll').value = data.roll_no || 'N/A';
    document.getElementById('vd_email').value = data.email || 'N/A';
    document.getElementById('vd_contact').value = data.contact || 'N/A';
    document.getElementById('vd_father').value = data.father_name || 'N/A';
    document.getElementById('vd_pcontact').value = data.parent_contact || 'N/A';
    document.getElementById('vd_address').value = data.address || 'N/A';
    document.getElementById('viewStudentDetailsModal').style.display = 'flex';
}

// Open View Results Modal (Populates the table via JS)
function openViewResultsModal(btnElement) {
    const name = btnElement.getAttribute('data-name');
    const roll = btnElement.getAttribute('data-roll');
    const results = JSON.parse(btnElement.getAttribute('data-results') || "[]");
    
    document.getElementById('vr_stu_name').innerText = name;
    document.getElementById('vr_stu_roll').innerText = roll;
    
    const tbody = document.getElementById('vr_tbody');
    tbody.innerHTML = ''; // clear old rows
    
    if (results.length > 0) {
        results.forEach(res => {
            const tr = document.createElement('tr');
            // Safely escape the subject name for the onclick function
            const escapedSubject = res.subject_name.replace(/'/g, "\\'");
            tr.innerHTML = `
                <td><strong>${res.subject_name}</strong></td>
                <td>${res.theory_marks}</td>
                <td>${res.practical_marks}</td>
                <td><strong>${res.total_marks}</strong></td>
                <td><span class="badge bg-primary">${res.grade}</span></td>
                <td><button class="btn btn-sm btn-primary" onclick="openEditResultModal(${res.id}, '${escapedSubject}', ${res.theory_marks}, ${res.practical_marks})">✏️ Edit</button></td>
            `;
            tbody.appendChild(tr);
        });
    } else {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; color:var(--text-muted);">No results published yet.</td></tr>`;
    }
    
    document.getElementById('viewResultsModal').style.display = 'flex';
}

// Open Edit Result Marks Modal
function openEditResultModal(id, subject, theory, practical) {
    document.getElementById('edit_result_id').value = id;
    document.getElementById('edit_result_subject').value = subject;
    document.getElementById('edit_result_theory').value = theory;
    document.getElementById('edit_result_practical').value = practical;
    // We do not close viewResultsModal here, so it stays in background or just opens over it
    document.getElementById('editResultModal').style.display = 'flex';
}

function openReportModal(stu_id, stu_name) {
    document.getElementById('report_stu_id').value = stu_id;
    document.getElementById('report_stu_name').innerText = stu_name;
    document.getElementById('reportStudentModal').style.display = 'flex';
}

function openNotifications() {
    document.getElementById('notificationsModal').style.display = 'flex';
    
    // Background request to mark as read
    fetch('dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=mark_notifications_read'
    }).then(() => {
        let badge = document.getElementById('notif-badge');
        if (badge) badge.style.display = 'none'; // Instantly hide the red notification dot
    });
}

function closeAllModals() { 
    document.querySelectorAll('.modal').forEach(m => { 
        if(m.id !== 'customConfirmModal') m.style.display = 'none'; 
    }); 
}

window.onclick = function(e) { 
    if (e.target.classList.contains('modal') && e.target.id !== 'customConfirmModal') closeAllModals(); 
}
</script>
</body>
</html>