<?php
// Force browser to NEVER cache this dynamic page
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

session_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

// 1. Fixed Authorization Check (Using session directly for stability)
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'faculty') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access.']);
    exit();
}

$user_id = (int)$_SESSION['user_id'];
$roll_no = trim($_GET['roll_no'] ?? '');

if (empty($roll_no)) {
    echo json_encode(['success' => false, 'message' => 'Roll number is required.']);
    exit();
}

$roll_no = $conn->real_escape_string($roll_no);

// 2. Fetch the Logged-in Faculty's Department for Security
$fac_query = $conn->query("SELECT department FROM faculty WHERE user_id = $user_id");
$fac_data = $fac_query->fetch_assoc();
$faculty_dept = $fac_data['department'] ?? '';

// 3. Fixed SQL Query to include Department
$student_query = "SELECT id, full_name, roll_no, department FROM students WHERE roll_no = '$roll_no'";
$student_result = $conn->query($student_query);

if (!$student_result) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . htmlspecialchars($conn->error)]);
    exit();
}

if ($student_result->num_rows == 0) {
    echo json_encode(['success' => false, 'message' => 'Student not found in the system.']);
    exit();
}

$student = $student_result->fetch_assoc();

// 4. STRICT SECURITY LOCK: Ensure departments match before revealing data
if (strcasecmp(trim($student['department']), trim($faculty_dept)) !== 0) {
    echo json_encode(['success' => false, 'message' => 'Access Denied: You cannot view results for students outside your department.']);
    exit();
}

$student_id = $student['id'];

// 5. Get student results
$results_query = "SELECT subject_name, theory_marks, practical_marks, total_marks, grade, updated_at 
                  FROM results 
                  WHERE student_id = $student_id AND status = 'published'
                  ORDER BY updated_at DESC";
$results_result = $conn->query($results_query);

$results = [];
$total_marks = 0;
$count = 0;

if ($results_result && $results_result->num_rows > 0) {
    while ($row = $results_result->fetch_assoc()) {
        $results[] = [
            'subject_name' => $row['subject_name'],
            'theory_marks' => $row['theory_marks'],
            'practical_marks' => $row['practical_marks'],
            'total_marks' => $row['total_marks'],
            'grade' => $row['grade']
        ];
        $total_marks += floatval($row['total_marks']);
        $count++;
    }
}

$average_marks = $count > 0 ? round($total_marks / $count, 2) : 0;

// 6. Return successful JSON
echo json_encode([
    'success' => true,
    'student_name' => $student['full_name'],
    'roll_no' => $student['roll_no'],
    'total_subjects' => $count,
    'average_marks' => $average_marks,
    'results' => $results
]);
?>