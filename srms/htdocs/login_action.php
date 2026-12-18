<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: index.php");
    exit();
}

$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');

if (empty($username) || empty($password)) {
    header("Location: index.php?error=empty_fields");
    exit();
}
$student = null;
$user = null;


if (strpos($username, '@') === false) {
    $roll_no_check = $conn->real_escape_string($username);
    $roll_query = "SELECT s.*, u.password, u.status, u.id as user_id, u.role FROM students s 
                   JOIN users u ON s.user_id = u.id 
                   WHERE s.roll_no = '$roll_no_check'";
    $roll_result = $conn->query($roll_query);

    if ($roll_result && $roll_result->num_rows > 0) {
        $student = $roll_result->fetch_assoc();
        if ($student['status'] === 'blocked') {
            header("Location: index.php?error=blocked");
            exit();
        }
        if (verifyPassword($password, $student['password'])) {
            $_SESSION['user_id'] = $student['user_id'];
            $_SESSION['student_id'] = $student['id'];
            $_SESSION['role'] = 'student';
            $_SESSION['roll_no'] = $student['roll_no'];
            $_SESSION['user_name'] = $student['full_name'];
            
            
            $_SESSION['department'] = $student['department'];
            $_SESSION['year'] = $student['year'];
            $_SESSION['email'] = $student['email'];
            
            header("Location: student/dashboard.php");
            exit();
        }
    }
} 

else {
    $email = $conn->real_escape_string($username);
    $user_query = "SELECT * FROM users WHERE email = '$email'";
    $user_result = $conn->query($user_query);

    if ($user_result && $user_result->num_rows > 0) {
        $user = $user_result->fetch_assoc();
        
        if ($user['status'] === 'blocked') {
            header("Location: index.php?error=blocked");
            exit();
        }
        
        if (!verifyPassword($password, $user['password'])) {
            header("Location: index.php?error=invalid_credentials");
            exit();
        }
        
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['role'] = $user['role'];
        
        if ($user['role'] === 'student') {
            
            $student_query = "SELECT * FROM students WHERE user_id = " . $user['id'];
            $student_result = $conn->query($student_query);
            if ($student_result && $student_result->num_rows > 0) {
                $student = $student_result->fetch_assoc();
                $_SESSION['student_id'] = $student['id'];
                $_SESSION['roll_no'] = $student['roll_no'];
                $_SESSION['user_name'] = $student['full_name'];
                
                
                $_SESSION['department'] = $student['department'];
                $_SESSION['year'] = $student['year'];
                $_SESSION['email'] = $user['email'];
            }
            header("Location: student/dashboard.php");
            exit();
        } elseif ($user['role'] === 'faculty') {
            
            $faculty_query = "SELECT * FROM faculty WHERE user_id = " . $user['id'];
            $faculty_result = $conn->query($faculty_query);
            if ($faculty_result && $faculty_result->num_rows > 0) {
                $faculty = $faculty_result->fetch_assoc();
                $_SESSION['faculty_id'] = $faculty['id'];
                $_SESSION['user_name'] = $faculty['full_name'];
            }
            header("Location: faculty/dashboard.php");
            exit();
        } elseif ($user['role'] === 'admin') {
            $_SESSION['user_name'] = $email;
            header("Location: admin/dashboard.php");
            exit();
        }
    }
}

header("Location: index.php?error=invalid_credentials");
exit();
?>