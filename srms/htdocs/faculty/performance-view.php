<?php
// Force browser to NEVER cache this dynamic page
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

session_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Authentication Check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'faculty') {
    header("Location: ../index.php?error=session");
    exit();
}

$faculty_id = $_SESSION['faculty_id'];
$user_id = $_SESSION['user_id'];
$search_roll = '';
$student = null;
$results = [];

// Fetch Current Faculty Department for Security Locking
$fac_query = $conn->query("SELECT department FROM faculty WHERE user_id = $user_id");
$fac_data = $fac_query->fetch_assoc();
$faculty_dept = $conn->real_escape_string($fac_data['department'] ?? '');

// =========================================================
// UPGRADED & SECURED FORGIVING SEARCH LOGIC
// =========================================================
if (isset($_GET['search_roll']) && !empty(trim($_GET['search_roll']))) {
    $search_roll = $conn->real_escape_string(trim($_GET['search_roll']));
    
    // STRICT SECURITY: Grouped the LIKE statements and strictly forced the department match
    $stu_query = "SELECT s.*, u.email as user_email 
                  FROM students s 
                  LEFT JOIN users u ON s.user_id = u.id 
                  WHERE (s.roll_no LIKE '%$search_roll%' 
                     OR s.full_name LIKE '%$search_roll%' 
                     OR u.email LIKE '%$search_roll%')
                     AND s.department = '$faculty_dept' 
                  LIMIT 1";
                  
    $stu_res = $conn->query($stu_query);
    
    if ($stu_res && $stu_res->num_rows > 0) {
        $student = $stu_res->fetch_assoc();
        
        // Fetch their results
        $res_query = "SELECT * FROM results WHERE student_id = {$student['id']} AND status='published' ORDER BY updated_at DESC";
        $res_result = $conn->query($res_query);
        
        if ($res_result && $res_result->num_rows > 0) {
            while($row = $res_result->fetch_assoc()) {
                $results[] = $row;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Performance | SRMS</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        .confirm-modal-content { text-align: center; max-width: 400px; }
        .confirm-icon { font-size: 3rem; margin-bottom: 1rem; color: var(--warning); }
        .section-title { font-size: 0.85rem; text-transform: uppercase; letter-spacing: 1px; color: var(--primary); margin: 1rem 0 0.75rem; border-bottom: 1px solid var(--border-color); padding-bottom: 0.4rem; }
    </style>
</head>
<body>

<div class="app-layout">
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-brand">SRMS Faculty</div>
        <nav class="sidebar-nav">
            <a href="dashboard.php">📊 Dashboard</a>
            <a href="performance-view.php" class="active">📈 View Performance</a>
        </nav>
    </aside>

    <main class="main-wrapper">
        <header class="topbar">
            <div style="display: flex; align-items: center; gap: 15px;">
                <button class="mobile-toggle" onclick="toggleSidebar()">☰</button>
                <h2 style="margin:0; font-size: 1.25rem;">Student Performance Lookup</h2>
            </div>
            <div style="display: flex; gap: 10px; align-items: center;">
                <button onclick="window.location.reload();" class="btn btn-secondary btn-sm" style="background: var(--info-bg); color: var(--info); border: none; font-weight: 600;">↻ Refresh</button>
                <button onclick="requireConfirm('Are you sure you want to log out?', null, '../index.php?logout=success')" class="btn btn-secondary btn-sm" style="background: var(--danger-bg); color: var(--danger); border: none;">Logout</button>
            </div>
        </header>

        <div class="content-area">
            
            <div class="card" style="margin-bottom: 2rem;">
                <form action="" method="GET" style="display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap;">
                    <div class="form-group" style="flex-grow: 1; margin: 0; min-width: 250px;">
                        <label>Search Student in <strong><?= htmlspecialchars($faculty_dept) ?></strong> (By Roll No, Name, or Email)</label>
                        <input type="text" name="search_roll" class="form-control" value="<?php echo htmlspecialchars($search_roll); ?>" required placeholder="Enter details...">
                    </div>
                    <button type="submit" class="btn btn-primary" style="height: 36px; padding: 0 1.5rem;">Search</button>
                    <?php if(!empty($search_roll)): ?>
                        <a href="performance-view.php" class="btn btn-secondary" style="height: 36px; padding: 0.4rem 1.5rem; display: flex; align-items: center;">Clear</a>
                    <?php endif; ?>
                </form>
            </div>

            <?php if (!empty($search_roll)): ?>
                <?php if ($student): ?>
                    <div class="card" style="border-left: 4px solid var(--primary);">
                        <h2 style="margin-bottom: 0.25rem; font-size: 1.5rem;"><?php echo htmlspecialchars($student['full_name']); ?></h2>
                        <p style="color: var(--text-muted); margin: 0; font-size: 0.9rem;">
                            Roll No: <strong style="color: var(--text-main);"><?php echo htmlspecialchars($student['roll_no']); ?></strong> | 
                            Email: <strong><?php echo htmlspecialchars($student['user_email']); ?></strong> | 
                            Course: <?php echo htmlspecialchars($student['course']); ?> | 
                            Dept: <?php echo htmlspecialchars($student['department']); ?>
                        </p>
                    </div>

                    <?php if (!empty($results)): ?>
                        <div style="display: flex; gap: 1.5rem; flex-wrap: wrap;">
                            <div class="card" style="flex: 1 1 500px;">
                                <canvas id="performanceChart" height="250"></canvas>
                            </div>

                            <div class="card" style="flex: 1 1 300px;">
                                <h3 class="section-title">Result Details</h3>
                                <div class="table-responsive">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>Subject</th>
                                                <th>Total Marks</th>
                                                <th>Grade</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php 
                                            $chart_labels = [];
                                            $chart_data = [];
                                            foreach ($results as $res): 
                                                $chart_labels[] = $res['subject_name'];
                                                $chart_data[] = $res['total_marks'];
                                            ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($res['subject_name']); ?></td>
                                                    <td><strong><?php echo htmlspecialchars($res['total_marks']); ?></strong></td>
                                                    <td><span class="badge bg-info"><?php echo htmlspecialchars($res['grade']); ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <script>
                            const ctx = document.getElementById('performanceChart').getContext('2d');
                            new Chart(ctx, {
                                type: 'bar',
                                data: {
                                    labels: <?php echo json_encode($chart_labels); ?>,
                                    datasets: [{
                                        label: 'Total Marks',
                                        data: <?php echo json_encode($chart_data); ?>,
                                        backgroundColor: 'rgba(79, 70, 229, 0.2)',
                                        borderColor: 'rgba(79, 70, 229, 1)',
                                        borderWidth: 2,
                                        borderRadius: 4
                                    }]
                                },
                                options: {
                                    responsive: true,
                                    plugins: { legend: { display: false } },
                                    scales: { y: { beginAtZero: true, max: 100 } }
                                }
                            });
                        </script>
                    <?php else: ?>
                        <div class="card" style="background: var(--warning-bg); border: 1px solid #fcd34d;">
                            <p style="color: var(--warning-text); font-weight: 600; margin: 0; text-align: center;">No published results found for this student yet.</p>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="card" style="background: var(--danger-bg); border: 1px solid var(--danger-border);">
                        <p style="color: var(--danger-text); font-weight: 600; margin: 0; text-align: center;">Student not found in the <?= htmlspecialchars($faculty_dept) ?> department. Please verify the details.</p>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

        </div>
    </main>
</div>

<div id="customConfirmModal" class="modal" style="z-index: 10000; display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(17,24,39,0.7); align-items:center; justify-content:center;">
    <div class="modal-content confirm-modal-content" style="background:white; padding:2rem; border-radius:12px; max-width:400px; text-align:center;">
        <div class="confirm-icon">⚠️</div>
        <h3 style="margin-bottom: 0.5rem; font-size: 1.25rem;">Confirmation Required</h3>
        <p id="confirmMessage" style="color: var(--text-muted); margin-bottom: 2rem;">Are you sure?</p>
        <div style="display: flex; gap: 10px;">
            <button type="button" class="btn btn-primary" id="confirmYesBtn" style="flex: 1;">Yes, Proceed</button>
            <button type="button" class="btn btn-secondary" onclick="closeConfirmModal()" style="flex: 1;">Cancel</button>
        </div>
    </div>
</div>

<script>
function toggleSidebar() { document.getElementById('appSidebar').classList.toggle('active'); }

let pendingRedirect = null;
function requireConfirm(message, formId = null, redirectUrl = null) {
    document.getElementById('confirmMessage').innerText = message;
    pendingRedirect = redirectUrl;
    document.getElementById('customConfirmModal').style.display = 'flex';
}
document.getElementById('confirmYesBtn').onclick = function() {
    if (pendingRedirect) window.location.href = pendingRedirect;
    closeConfirmModal();
};
function closeConfirmModal() { document.getElementById('customConfirmModal').style.display = 'none'; pendingRedirect = null; }
</script>
</body>
</html>