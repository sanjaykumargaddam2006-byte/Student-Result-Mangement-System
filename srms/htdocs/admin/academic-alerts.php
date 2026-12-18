<?php
session_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Academic Alerts | SRMS Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .risk-high { background: var(--danger-bg); border-left: 4px solid var(--danger); }
        .risk-medium { background: var(--warning-bg); border-left: 4px solid var(--warning); }
        .risk-none { background: var(--success-bg); border-left: 4px solid var(--success); }
    </style>
</head>
<body>

<div class="app-layout">
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-brand">SRMS Admin</div>
        <nav class="sidebar-nav">
            <a href="dashboard.php?section=dashboard">📊 Overview</a>
            <a href="dashboard.php?section=faculty">👨‍🏫 Manage Faculty</a>
            <a href="dashboard.php?section=students">🎓 Manage Students</a>
            <a href="academic-alerts.php" class="active">⚠️ Academic Alerts</a>
        </nav>
    </aside>

    <main class="main-wrapper">
  <header class="topbar">
            <div style="display: flex; align-items: center; gap: 15px;">
                <button class="mobile-toggle" onclick="toggleSidebar()">☰</button>
                <h2 style="margin:0; font-size: 1.25rem;">Academic Early Warning System</h2>
            </div>
            <div style="display: flex; gap: 10px; align-items: center;">
                <button onclick="window.location.reload();" class="btn btn-secondary btn-sm" style="background: var(--info-bg); color: var(--info); border: none; font-weight: 600;">↻ Refresh</button>
                <a href="../index.php?logout=success" class="btn btn-secondary btn-sm" style="background: var(--danger-bg); color: var(--danger); border: none;">Logout</a>
            </div>
        </header>

        <div class="content-area">
            
            <div class="card risk-high">
                <h3 style="color: var(--danger);">Students At Risk</h3>
                <p style="color: var(--text-muted); margin-bottom: 1rem;">Students with 1 or more failed subjects, or an overall average below 50%.</p>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Roll No</th>
                                <th>Name & Dept</th>
                                <th>Failed Subjects</th>
                                <th>Average Marks</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $risk_query = "SELECT s.id, s.roll_no, s.full_name, s.department, s.email,
                                           COUNT(CASE WHEN r.grade = 'F' THEN 1 END) as fail_count,
                                           AVG(r.total_marks) as avg_marks
                                           FROM students s 
                                           JOIN results r ON s.id = r.student_id 
                                           GROUP BY s.id 
                                           HAVING fail_count >= 1 OR avg_marks < 50
                                           ORDER BY fail_count DESC, avg_marks ASC";
                            
                            $risk_result = $conn->query($risk_query);
                            if ($risk_result && $risk_result->num_rows > 0):
                                while ($row = $risk_result->fetch_assoc()):
                                    $avg = round($row['avg_marks'], 1);
                            ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($row['roll_no']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($row['full_name']); ?><br><small class="text-muted"><?php echo htmlspecialchars($row['department']); ?></small></td>
                                    <td><span class="badge bg-danger"><?php echo $row['fail_count']; ?></span></td>
                                    <td><?php echo $avg; ?>%</td>
                                    <td><span class="badge bg-danger"><?php echo $row['fail_count'] > 1 ? 'High Risk' : 'At Risk'; ?></span></td>
                                    <td><button class="btn btn-sm btn-danger" onclick="alert('Notification email sent to <?php echo htmlspecialchars($row['email']); ?>')">Notify</button></td>
                                </tr>
                            <?php endwhile; else: ?>
                                <tr><td colspan="6" style="text-align: center;">No students currently identified as at-risk.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card risk-none">
                <h3 style="color: var(--success);">Excellent Performers</h3>
                <div class="table-responsive" style="margin-top: 1rem;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Roll No</th>
                                <th>Name & Dept</th>
                                <th>Average Marks</th>
                                <th>Standing</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $exc_query = "SELECT s.roll_no, s.full_name, s.department, AVG(r.total_marks) as avg_marks 
                                          FROM students s JOIN results r ON s.id = r.student_id 
                                          GROUP BY s.id HAVING avg_marks >= 70 ORDER BY avg_marks DESC LIMIT 10";
                            
                            $exc_result = $conn->query($exc_query);
                            if ($exc_result && $exc_result->num_rows > 0):
                                while ($row = $exc_result->fetch_assoc()):
                            ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($row['roll_no']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($row['full_name']); ?> (<?php echo htmlspecialchars($row['department']); ?>)</td>
                                    <td><strong><?php echo round($row['avg_marks'], 1); ?>%</strong></td>
                                    <td><span class="badge bg-success">Excellent</span></td>
                                </tr>
                            <?php endwhile; else: ?>
                                <tr><td colspan="4" style="text-align: center;">No data available yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </main>
</div>

<script>
    function toggleSidebar() { document.getElementById('appSidebar').classList.toggle('active'); }
</script>
</body>
</html>