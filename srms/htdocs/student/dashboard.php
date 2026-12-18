<?php
// Force browser to NEVER cache this dynamic page
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

session_start();
require_once '../includes/config.php';

// Authentication Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') { 
    header("Location: ../index.php?error=session"); 
    exit(); 
}

$sid = $_SESSION['student_id']; 
$uid = $_SESSION['user_id'];
$section = $_GET['section'] ?? 'dashboard';

$success_msg = '';
$error_msg = '';

// =================================================================================
// DATABASE UPDATES & POST ACTIONS
// =================================================================================

// Auto-create reports table if it doesn't exist (from previous Admin updates)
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

// Safely add sender_role column to distinguish student reports from faculty reports
$check_col = $conn->query("SHOW COLUMNS FROM student_reports LIKE 'sender_role'");
if ($check_col && $check_col->num_rows == 0) {
    $conn->query("ALTER TABLE student_reports ADD COLUMN sender_role VARCHAR(20) DEFAULT 'faculty'");
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // --- MARK NOTIFICATIONS READ (AJAX) ---
    if ($action === 'mark_notifications_read') {
        $conn->query("UPDATE student_reports SET is_read = 1 WHERE student_id = $sid AND sender_role = 'student' AND status = 'resolved'");
        exit(); 
    }
    
    // --- REPORT SUBJECT/FACULTY ISSUE ---
    elseif ($action === 'report_issue') {
        $fac_id = (int)$_POST['faculty_id'];
        $subject = $conn->real_escape_string(trim($_POST['subject_name']));
        $msg = $conn->real_escape_string(trim($_POST['report_message']));
        
        // If reporting admin-published result (fac_id=0), find a dummy faculty so Admin dashboard JOIN still shows it
        if ($fac_id == 0) {
            $any_fac = $conn->query("SELECT id FROM faculty LIMIT 1")->fetch_assoc();
            $fac_id = $any_fac ? $any_fac['id'] : 0;
        }
        $fac_id_val = $fac_id ? $fac_id : "NULL";
        $full_msg = "[Subject: $subject] " . $msg;
        
        if ($conn->query("INSERT INTO student_reports (faculty_id, student_id, message, sender_role) VALUES ($fac_id_val, $sid, '$full_msg', 'student')")) {
            $success_msg = "Report submitted to Admin successfully.";
        } else {
            $error_msg = "Failed to submit report.";
        }
    }
    
    // --- GENERAL ADMIN CONTACT ---
    elseif ($action === 'general_report') {
        $msg = $conn->real_escape_string(trim($_POST['report_message']));
        $any_fac = $conn->query("SELECT id FROM faculty LIMIT 1")->fetch_assoc();
        $fac_id_val = $any_fac ? $any_fac['id'] : "NULL";
        $full_msg = "[General Inquiry] " . $msg;
        
        if ($conn->query("INSERT INTO student_reports (faculty_id, student_id, message, sender_role) VALUES ($fac_id_val, $sid, '$full_msg', 'student')")) {
            $success_msg = "Message sent to Admin successfully.";
        } else {
            $error_msg = "Failed to send message.";
        }
    }
}

// Fetch Unread Notification Count for this Student
$unread_q = $conn->query("SELECT COUNT(*) as c FROM student_reports WHERE student_id=$sid AND sender_role='student' AND status='resolved' AND is_read=0");
$unread_count = $unread_q ? $unread_q->fetch_assoc()['c'] : 0;


// =================================================================================
// FETCH CURRENT DATA (Guarantees fresh matching for Announcements & Profile)
// =================================================================================
$p = $conn->query("SELECT s.*, u.email FROM students s JOIN users u ON s.user_id = u.id WHERE u.id = $uid")->fetch_assoc();
$dept = $conn->real_escape_string(trim($p['department']));
$course = $conn->real_escape_string(trim($p['course']));
$year = (int)$p['year'];

// =================================================================================
// STATS CALCULATION
// =================================================================================
$stats = $conn->query("SELECT COUNT(*) as c, AVG(total_marks) as a FROM results WHERE student_id=$sid AND status='published'")->fetch_assoc();
$avg = round($stats['a'] ?? 0, 1);
$standing = ($avg >= 70) ? 'Excellent' : (($avg < 50 && $avg > 0) ? 'At Risk' : (($avg == 0) ? 'N/A' : 'Good Standing'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard | SRMS</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .print-head { display: none; }
        .action-cell { white-space: nowrap; }
        #toast-container { position: fixed; bottom: 20px; right: 20px; z-index: 9999; display: flex; flex-direction: column; gap: 10px; }
        .toast { background: #fff; padding: 15px 25px; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.15); transform: translateX(150%); transition: transform 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); border-left: 5px solid; font-weight: 600; display: flex; align-items: center; gap: 10px; }
        .toast.show { transform: translateX(0); }
        .toast-success { border-left-color: #10b981; color: #065f46; }
        .toast-error { border-left-color: #ef4444; color: #991b1b; }
        
        @media print {
            body { background: white; color: black; font-size: 12pt; }
            .sidebar, .topbar, .stats-grid, .no-print, .card:not(#transcript-card) { display: none !important; }
            .app-layout { display: block; }
            .main-wrapper { width: 100%; margin: 0; padding: 0; }
            .content-area { padding: 0; }
            #transcript-card { border: none !important; box-shadow: none !important; padding: 0 !important; }
            .table { border: 1px solid #000; width: 100%; border-collapse: collapse; }
            .table th, .table td { border: 1px solid #000; color: black !important; padding: 10px; }
            .badge { border: 1px solid #000; background: transparent !important; color: black !important; }
            .print-head { display: block; text-align: center; margin-bottom: 2rem; border-bottom: 2px solid #000; padding-bottom: 1rem; }
        }
    </style>
</head>
<body>
<div class="app-layout">
    
    <aside class="sidebar no-print" id="appSidebar">
        <div class="sidebar-brand">SRMS Student</div>
        <nav class="sidebar-nav">
            <a href="?section=dashboard" class="<?= $section=='dashboard'?'active':'' ?>">📊 My Results</a>
            <a href="performance-analytics.php">📈 Analytics</a>
            <a href="?section=profile" class="<?= $section=='profile'?'active':'' ?>">👤 My Profile</a>
        </nav>
    </aside>

    <main class="main-wrapper">
        <header class="topbar no-print">
            <div style="display:flex; align-items:center; gap:15px;">
                <button class="mobile-toggle" onclick="document.getElementById('appSidebar').classList.toggle('active')">☰</button>
                <h2 style="margin:0; font-size:1.25rem;">Welcome, <?= htmlspecialchars($p['full_name']) ?></h2>
            </div>
            <div style="display:flex; gap:10px; align-items: center; flex-wrap: wrap;">
                <button onclick="openGeneralReportModal()" class="btn btn-warning btn-sm no-print">⚠️ Contact Admin</button>
                <button onclick="openNotifications()" class="btn btn-secondary btn-sm" style="position:relative; background: #fff; border: 1px solid var(--border-color); color: var(--text-color);">
                    🔔 Notifications
                    <?php if($unread_count > 0): ?>
                        <span id="notif-badge" style="position:absolute; top:-5px; right:-5px; background:#ef4444; color:white; border-radius:50%; padding:2px 6px; font-size:0.7rem; font-weight:bold;"><?= $unread_count ?></span>
                    <?php endif; ?>
                </button>
                <button onclick="window.location.href='?section=<?= htmlspecialchars($section) ?>';" class="btn btn-secondary btn-sm" style="background:#e0f2fe; color:#0ea5e9;">↻ Refresh</button>
                <button onclick="requireConfirm('Are you sure you want to securely log out?', null, '../index.php?logout=true')" class="btn btn-danger btn-sm">Logout</button>
            </div>
        </header>

        <div class="content-area">
            
            <?php if($success_msg): ?>
                <div class="toast toast-success show" style="position:relative; transform:none; margin-bottom:15px;">✅ <?= $success_msg ?></div>
            <?php endif; ?>
            <?php if($error_msg): ?>
                <div class="toast toast-error show" style="position:relative; transform:none; margin-bottom:15px;">❌ <?= $error_msg ?></div>
            <?php endif; ?>
            
            <div class="print-head">
                <h2>Balaji Group Of Institute</h2>
                <p><strong>Student Name:</strong> <?= htmlspecialchars($p['full_name']) ?> | <strong>Roll Number:</strong> <?= htmlspecialchars($p['roll_no']) ?></p>
                <p><strong>Course:</strong> <?= htmlspecialchars($p['course']) ?> | <strong>Department:</strong> <?= htmlspecialchars($p['department']) ?> | <strong>Year:</strong> <?= $p['year'] ?></p>
                <p style="margin-top:10px; font-size:0.8rem;">Generated on: <?= date('F d, Y h:i A') ?></p>
            </div>

            <?php if ($section === 'profile'): ?>
                <div class="card no-print" style="max-width:600px; margin:0 auto;">
                    <div style="text-align:center; margin-bottom:1.5rem;">
                        <div style="width:80px; height:80px; background:var(--info); color:white; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:2rem; margin:0 auto 1rem; font-weight:bold;">
                            <?= strtoupper(substr($p['full_name'], 0, 1)) ?>
                        </div>
                        <h2 style="margin:0;"><?= htmlspecialchars($p['full_name']) ?></h2>
                        <p style="color:var(--text-muted); margin:0;">Roll No: <strong><?= htmlspecialchars($p['roll_no']) ?></strong></p>
                    </div>

                    <h3 class="section-title" style="margin-top:0;">My Details (Locked)</h3>
                    
                    <div class="form-group">
                        <label>Email Address</label>
                        <input type="text" class="form-control" value="<?= htmlspecialchars($p['email']) ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                    </div>
                    <div class="form-group">
                        <label>Contact Number</label>
                        <input type="text" class="form-control" value="<?= htmlspecialchars($p['contact']) ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                    </div>

                    <div style="display:flex; gap:10px; margin-top: 1rem;">
                        <div class="form-group" style="flex:1;">
                            <label>Course</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($p['course']) ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                        </div>
                        <div class="form-group" style="flex:1;">
                            <label>Department</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($p['department']) ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                        </div>
                        <div class="form-group" style="flex:1;">
                            <label>Year</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($p['year']) ?>" disabled style="background:#e5e7eb; cursor:not-allowed;">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Home Address</label>
                        <textarea class="form-control" rows="2" disabled style="background:#e5e7eb; cursor:not-allowed;"><?= htmlspecialchars($p['address']) ?></textarea>
                    </div>

                    <div style="background: var(--warning-bg); padding: 1rem; border-radius: var(--radius-sm); border: 1px solid #fcd34d; text-align: center; margin-top:1.5rem;">
                        <p style="margin: 0; color: var(--warning-text); font-weight: 600; font-size: 0.85rem;">🔒 Your profile details are locked for security purposes. To request changes, please contact the System Administrator using the Contact Admin button.</p>
                    </div>
                </div>

            <?php else: ?>
                <div class="stats-grid no-print">
                    <div class="stat-card">
                        <h3><?= $stats['c'] ?></h3>
                        <p>Subjects Uploaded</p>
                    </div>
                    <div class="stat-card" style="border-left-color: var(--info);">
                        <h3><?= $avg ?>%</h3>
                        <p>Overall Average</p>
                    </div>
                    <div class="stat-card" style="border-left-color: <?= $standing==='At Risk'?'var(--danger)':'var(--success)' ?>;">
                        <h3 style="color: <?= $standing==='At Risk'?'var(--danger)':'var(--success)' ?>;"><?= $standing ?></h3>
                        <p>Academic Standing</p>
                    </div>
                </div>

                <button onclick="window.print();" class="btn btn-success no-print" style="margin-bottom:1.5rem; font-size:1rem; padding:0.5rem 1.5rem;">🖨️ Download Transcript as PDF</button>

                <div class="card" id="transcript-card">
                    <h3 class="section-title" style="margin-top:0;">Official Published Results</h3>
                    <div class="table-responsive" style="border:none;">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Subject Name</th>
                                    <th>Instructor</th>
                                    <th>Theory</th>
                                    <th>Practical</th>
                                    <th>Total</th>
                                    <th>Grade</th>
                                    <th class="no-print">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $res = $conn->query("SELECT r.*, f.full_name as faculty_name, f.id as fac_id FROM results r LEFT JOIN faculty f ON r.faculty_id = f.id WHERE r.student_id=$sid AND r.status='published' ORDER BY r.id DESC"); 
                                if ($res->num_rows > 0): while($r = $res->fetch_assoc()): 
                                ?>
                                <tr>
                                    <td><?= date('M d, Y', strtotime($r['updated_at'])) ?></td>
                                    <td><strong><?= htmlspecialchars($r['subject_name']) ?></strong></td>
                                    <td><?= htmlspecialchars($r['faculty_name'] ?? 'BGI Management') ?></td>
                                    <td><?= $r['theory_marks'] ?></td>
                                    <td><?= $r['practical_marks'] ?></td>
                                    <td><strong><?= $r['total_marks'] ?></strong></td>
                                    <td><span class="badge bg-primary"><?= $r['grade'] ?></span></td>
                                    <td class="action-cell no-print">
                                        <button class="btn btn-sm btn-warning" onclick="openSubjectReportModal('<?= addslashes($r['subject_name']) ?>', <?= $r['fac_id'] ?: 0 ?>)">⚠️ Report</button>
                                    </td>
                                </tr>
                                <?php endwhile; else: ?>
                                <tr><td colspan="8" style="text-align:center;">No results uploaded yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card no-print" style="margin-top:1.5rem;">
                    <h3 class="section-title" style="margin-top:0;">Department Announcements</h3>
                    <div style="display:flex; flex-direction:column; gap:15px;">
                        <?php 
                        // FULLY FORGIVING FUZZY MATCHING LOGIC
                        $anns = $conn->query("SELECT a.*, f.full_name FROM announcements a LEFT JOIN faculty f ON a.faculty_id = f.id 
                                              WHERE (a.department = '' OR a.department IS NULL OR LOWER(a.department) LIKE LOWER('%$dept%')) 
                                              AND (a.course = '' OR a.course IS NULL OR LOWER(a.course) LIKE LOWER('%$course%')) 
                                              AND (a.year = 0 OR a.year IS NULL OR a.year = $year) 
                                              ORDER BY a.id DESC LIMIT 10");
                        
                        if ($anns->num_rows > 0): while($r = $anns->fetch_assoc()): 
                            $auth = $r['full_name'] ? htmlspecialchars($r['full_name']) : 'BGI Management';
                        ?>
                            <div style="background:#f8fafc; padding:1.25rem; border-radius:6px; border-left:4px solid var(--info);">
                                <div style="display:flex; justify-content:space-between; margin-bottom:0.5rem;">
                                    <h4 style="margin:0; color:var(--primary);"><?= htmlspecialchars($r['title']) ?></h4>
                                    <small class="text-muted"><?= date('M d, Y', strtotime($r['created_at'])) ?></small>
                                </div>
                                <p style="margin-bottom:0.5rem; font-size:0.9rem;"><?= nl2br(htmlspecialchars($r['description'])) ?></p>
                                <small class="text-muted">Posted by: <strong><?= $auth ?></strong></small>
                            </div>
                        <?php endwhile; else: ?>
                            <p style="text-align:center; color:var(--text-muted);">No new announcements.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<div id="subjectReportModal" class="modal">
    <div class="modal-content" style="max-width:400px;">
        <h3 style="margin-top:0;">Report Subject Issue</h3>
        <p style="color:var(--text-muted); font-size:0.85rem;">Reporting issue for: <strong id="report_subject_display" style="color:var(--primary);"></strong></p>
        <form method="POST" id="formSubjectReport">
            <input type="hidden" name="action" value="report_issue">
            <input type="hidden" name="faculty_id" id="report_fac_id">
            <input type="hidden" name="subject_name" id="report_sub_name">
            <div class="form-group">
                <label>Describe the error in your result:</label>
                <textarea name="report_message" class="form-control" rows="4" required placeholder="e.g. Theory marks are calculated incorrectly..."></textarea>
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn btn-warning" style="flex:1;" onclick="requireConfirm('Submit this report to management?', 'formSubjectReport')">Send Report</button>
                <button type="button" class="btn btn-secondary" onclick="closeAllModals()" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="generalReportModal" class="modal">
    <div class="modal-content" style="max-width:400px;">
        <h3 style="margin-top:0;">Contact Administrator</h3>
        <form method="POST" id="formGeneralReport">
            <input type="hidden" name="action" value="general_report">
            <div class="form-group">
                <label>How can we help you?</label>
                <textarea name="report_message" class="form-control" rows="5" required placeholder="e.g. My father's name is spelled wrong on my profile, please update it..."></textarea>
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn btn-primary" style="flex:1;" onclick="requireConfirm('Send this message to Admin?', 'formGeneralReport')">Send Message</button>
                <button type="button" class="btn btn-secondary" onclick="closeAllModals()" style="flex:1;">Cancel</button>
            </div>
        </form>
    </div>
</div>

<div id="notificationsModal" class="modal">
    <div class="modal-content" style="max-width:600px; max-height:80vh; overflow-y:auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
            <h3 style="margin:0;">🔔 Messages & Status</h3>
            <button class="btn btn-sm btn-secondary" onclick="closeAllModals()">Close</button>
        </div>
        
        <?php
        $reports_query = $conn->query("SELECT * FROM student_reports WHERE student_id=$sid AND sender_role='student' ORDER BY created_at DESC");
        if ($reports_query && $reports_query->num_rows > 0):
            while ($rep = $reports_query->fetch_assoc()):
        ?>
            <div style="border:1px solid var(--border-color); padding:15px; margin-bottom:15px; border-radius:8px; background:<?= $rep['status'] == 'resolved' ? '#f0fdf4' : '#fffbeb' ?>;">
                <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                    <strong style="color:var(--text-color);">Your Message</strong>
                    <span class="badge <?= $rep['status']=='resolved' ? 'bg-success' : 'bg-warning' ?>"><?= ucfirst($rep['status']) ?></span>
                </div>
                <p style="font-size:0.85rem; color:var(--text-muted); margin-bottom:10px;"><?= htmlspecialchars($rep['message']) ?></p>
                
                <?php if (!empty($rep['admin_reply'])): ?>
                    <div style="background:#fff; padding:10px; border-left:4px solid var(--primary); font-size:0.85rem; border-radius:4px; box-shadow:var(--shadow-sm);">
                        <strong style="color:var(--primary);">Admin Reply:</strong> <?= htmlspecialchars($rep['admin_reply']) ?>
                    </div>
                <?php endif; ?>
                
                <div style="font-size:0.7rem; color:var(--text-muted); text-align:right; margin-top:8px;">
                    Sent on <?= date('M d, Y h:i A', strtotime($rep['created_at'])) ?>
                </div>
            </div>
        <?php endwhile; else: ?>
            <div style="text-align:center; padding: 2rem; color:var(--text-muted);">
                <span style="font-size:3rem;">📬</span>
                <p>No messages sent yet.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<div id="toast-container"></div>

<div id="customConfirmModal" class="modal" style="z-index: 10000; display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(17,24,39,0.7); align-items:center; justify-content:center;">
    <div class="modal-content" style="background:white; padding:2rem; border-radius:12px; max-width:400px; text-align:center;">
        <div style="font-size: 3rem; margin-bottom: 1rem; color: var(--warning);">⚠️</div>
        <h3 style="margin-bottom: 0.5rem;">Confirmation Required</h3>
        <p id="confirmMessage" style="color: var(--text-muted); margin-bottom: 2rem;">Are you sure?</p>
        <div style="display: flex; gap: 10px;">
            <button type="button" class="btn btn-primary" id="confirmYesBtn" style="flex: 1;">Yes, Proceed</button>
            <button type="button" class="btn btn-secondary" onclick="closeConfirmModal()" style="flex: 1;">Cancel</button>
        </div>
    </div>
</div>

<script>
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

function openSubjectReportModal(subject, facId) {
    document.getElementById('report_sub_name').value = subject;
    document.getElementById('report_fac_id').value = facId;
    document.getElementById('report_subject_display').innerText = subject;
    document.getElementById('subjectReportModal').style.display = 'flex';
}

function openGeneralReportModal() {
    document.getElementById('generalReportModal').style.display = 'flex';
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
        if (badge) badge.style.display = 'none'; 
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

function showToast(message, type = 'success') {
    const container = document.getElementById('toast-container');
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.innerHTML = type === 'success' ? `✅ ${message}` : `❌ ${message}`;
    container.appendChild(toast);
    setTimeout(() => toast.classList.add('show'), 10);
    setTimeout(() => { toast.classList.remove('show'); setTimeout(() => toast.remove(), 400); }, 3000);
}

<?php if(!empty($success_msg)): ?> showToast("<?= addslashes($success_msg) ?>", 'success'); <?php endif; ?>
<?php if(!empty($error_msg)): ?> showToast("<?= addslashes($error_msg) ?>", 'error'); <?php endif; ?>

</script>
</body>
</html>