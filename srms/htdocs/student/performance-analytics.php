<?php
session_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: ../index.php");
    exit();
}

$student_id = $_SESSION['student_id'];
$department = $_SESSION['department'];
$year = $_SESSION['year'];

// Fetch all published results for this student
$results = [];
$res_query = "SELECT * FROM results WHERE student_id = $student_id AND status='published' ORDER BY subject_name";
$res_result = $conn->query($res_query);
if ($res_result && $res_result->num_rows > 0) {
    while($row = $res_result->fetch_assoc()) {
        $results[] = $row;
    }
}

// Prepare data for charts
$subjects = [];
$marks = [];
$total_marks_sum = 0;

foreach ($results as $res) {
    $subjects[] = $res['subject_name'];
    $marks[] = $res['total_marks'];
    $total_marks_sum += $res['total_marks'];
}

$student_avg = count($results) > 0 ? round($total_marks_sum / count($results), 1) : 0;

// Fetch Class Average
$class_avg = 0;
$class_query = "SELECT AVG(r.total_marks) as avg_marks FROM results r 
                JOIN students s ON r.student_id = s.id 
                WHERE s.department = '$department' AND s.year = $year AND r.status='published'";
$class_res = $conn->query($class_query);
if ($class_res && $class_res->num_rows > 0) {
    $class_avg = round($class_res->fetch_assoc()['avg_marks'] ?? 0, 1);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Performance Analytics | SRMS</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body>

<div class="app-layout">
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-brand">SRMS Student</div>
        <nav class="sidebar-nav">
            <a href="dashboard.php">📊 My Results</a>
            <a href="performance-analytics.php" class="active">📈 Analytics</a>
        </nav>
    </aside>

    <main class="main-wrapper">
   <header class="topbar">
            <div style="display: flex; align-items: center; gap: 15px;">
                <button class="mobile-toggle" onclick="toggleSidebar()">☰</button>
                <h2 style="margin:0; font-size: 1.25rem;">Performance Analytics</h2>
            </div>
            <div style="display: flex; gap: 10px; align-items: center;">
                <button onclick="window.location.reload();" class="btn btn-secondary btn-sm" style="background: var(--info-bg); color: var(--info); border: none; font-weight: 600;">↻ Refresh</button>
                <a href="../index.php?logout=success" class="btn btn-secondary btn-sm" style="background: var(--danger-bg); color: var(--danger); border: none;">Logout</a>
            </div>
        </header>
        <div class="content-area">
            
            <div class="stats-grid">
                <div class="stat-card">
                    <h3><?php echo count($results); ?></h3>
                    <p>Subjects Analyzed</p>
                </div>
                <div class="stat-card" style="border-left-color: var(--primary);">
                    <h3><?php echo $student_avg; ?>%</h3>
                    <p>Your Average</p>
                </div>
                <div class="stat-card" style="border-left-color: var(--info);">
                    <h3><?php echo $class_avg; ?>%</h3>
                    <p>Class Average</p>
                </div>
            </div>

            <?php if (count($results) > 0): ?>
                <div class="card" style="margin-bottom: 2rem;">
                    <h3 class="section-title">Marks Distribution across Subjects</h3>
                    <canvas id="marksChart" height="100"></canvas>
                </div>

                <div class="card">
                    <h3 class="section-title">Peer Comparison</h3>
                    <canvas id="compareChart" height="80"></canvas>
                </div>

                <script>
                    // Marks Distribution Chart
                    const ctxMarks = document.getElementById('marksChart').getContext('2d');
                    new Chart(ctxMarks, {
                        type: 'bar',
                        data: {
                            labels: <?php echo json_encode($subjects); ?>,
                            datasets: [{
                                label: 'Total Marks Obtained',
                                data: <?php echo json_encode($marks); ?>,
                                backgroundColor: 'rgba(79, 70, 229, 0.7)',
                                borderColor: 'rgba(79, 70, 229, 1)',
                                borderWidth: 1,
                                borderRadius: 4
                            }]
                        },
                        options: {
                            responsive: true,
                            scales: { y: { beginAtZero: true, max: 100 } }
                        }
                    });

                    // Peer Comparison Chart
                    const ctxCompare = document.getElementById('compareChart').getContext('2d');
                    new Chart(ctxCompare, {
                        type: 'bar',
                        data: {
                            labels: ['Your Average', 'Class Average'],
                            datasets: [{
                                label: 'Average Marks %',
                                data: [<?php echo $student_avg; ?>, <?php echo $class_avg; ?>],
                                backgroundColor: [
                                    'rgba(16, 185, 129, 0.7)', // Success Green
                                    'rgba(107, 114, 128, 0.5)' // Muted Gray
                                ],
                                borderWidth: 0,
                                borderRadius: 6
                            }]
                        },
                        options: {
                            indexAxis: 'y', // Makes it a horizontal bar chart
                            responsive: true,
                            plugins: { legend: { display: false } },
                            scales: { x: { beginAtZero: true, max: 100 } }
                        }
                    });
                </script>
            <?php else: ?>
                <div class="card" style="text-align: center; padding: 4rem 2rem;">
                    <h2 style="color: var(--text-muted);">Not Enough Data</h2>
                    <p>Analytics will be available once your results are published by the faculty.</p>
                </div>
            <?php endif; ?>

        </div>
    </main>
</div>

<script>
    function toggleSidebar() { document.getElementById('appSidebar').classList.toggle('active'); }
</script>
</body>
</html>