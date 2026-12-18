<?php
session_start();
require_once 'config.php';

function isLoggedIn() {
    return isset($_SESSION['user_id']) && isset($_SESSION['role']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header("Location: /srms/index.php");
        exit();
    }
}

function hasRole($role) {
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}

function sanitizeInput($data) {
    if ($data === null || $data === '') {
        return '';
    }
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

function hashPassword($password) {
    return $password;
}

function verifyPassword($password, $hash) {
    return $password === $hash;
}

function logout() {
    session_destroy();
    header("Location: /srms/index.php");
    exit();
}

function getUserByEmail($email, $conn) {
    if (empty($email) || !$conn) {
        return null;
    }
    $email = $conn->real_escape_string($email);
    $query = "SELECT * FROM users WHERE email = '$email'";
    $result = $conn->query($query);
    
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    return null;
}

function getStudentByRollNo($rollNo, $conn) {
    $rollNo = $conn->real_escape_string($rollNo);
    $query = "SELECT * FROM students WHERE roll_no = '$rollNo'";
    $result = $conn->query($query);
    
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    return null;
}

function displayAlert($type, $message) {
    echo "<div class='alert alert-" . $type . "' role='alert'>";
    echo $message;
    echo "</div>";
}

function createTables($conn) {

    $users_sql = "CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(100) UNIQUE NOT NULL,
        password VARCHAR(255) NOT NULL,
        role ENUM('admin', 'faculty', 'student') NOT NULL,
        status ENUM('active', 'blocked', 'inactive') DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )";
    if (!$conn->query($users_sql)) {
        return false;
    }

    $students_sql = "CREATE TABLE IF NOT EXISTS students (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT,
        roll_no VARCHAR(50) UNIQUE NOT NULL,
        full_name VARCHAR(100) NOT NULL,
        father_name VARCHAR(100),
        course VARCHAR(50),
        year INT,
        department VARCHAR(50),
        contact VARCHAR(10),
        email VARCHAR(100),
        parent_contact VARCHAR(10),
        parent_email VARCHAR(100),
        address TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )";
    if (!$conn->query($students_sql)) {
        return false;
    }

    $faculty_sql = "CREATE TABLE IF NOT EXISTS faculty (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT,
        full_name VARCHAR(100) NOT NULL,
        department VARCHAR(50),
        email VARCHAR(100),
        contact VARCHAR(10),
        designation VARCHAR(100),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id)
    )";
    if (!$conn->query($faculty_sql)) {
        return false;
    }

    $results_sql = "CREATE TABLE IF NOT EXISTS results (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT,
        faculty_id INT,
        subject_name VARCHAR(100),
        course VARCHAR(50),
        year INT,
        department VARCHAR(50),
        theory_marks DECIMAL(5,2),
        practical_marks DECIMAL(5,2),
        total_marks DECIMAL(5,2),
        grade VARCHAR(2),
        status ENUM('pending', 'verified', 'published') DEFAULT 'pending',
        uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(id),
        FOREIGN KEY (faculty_id) REFERENCES faculty(id)
    )";
    if (!$conn->query($results_sql)) {
        return false;
    }

    $announcements_sql = "CREATE TABLE IF NOT EXISTS announcements (
        id INT AUTO_INCREMENT PRIMARY KEY,
        faculty_id INT,
        course VARCHAR(50),
        year INT,
        department VARCHAR(50),
        title VARCHAR(200),
        description TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (faculty_id) REFERENCES faculty(id)
    )";
    if (!$conn->query($announcements_sql)) {
        return false;
    }

    return true;
}

function generatePassword() {
    return substr(md5(time()), 0, 8);
}

function getStudentResults($studentId, $conn) {
    $studentId = (int)$studentId;
    $query = "SELECT r.*, s.roll_no, s.full_name, f.full_name as faculty_name 
              FROM results r 
              JOIN students s ON r.student_id = s.id 
              LEFT JOIN faculty f ON r.faculty_id = f.id 
              WHERE r.student_id = $studentId AND r.status = 'published' 
              ORDER BY r.updated_at DESC";
    
    return $conn->query($query);
}

function getCourses() {
    global $courses;
    return $courses;
}

function getDepartments() {
    global $departments;
    return $departments;
}

function getYears() {
    global $years;
    return $years;
}
?>
