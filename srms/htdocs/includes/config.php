<?php
define('DB_HOST', 'sql100.infinityfree.com'); 
define('DB_USER', 'if0_40649391'); 
define('DB_PASS', 'sforsanju6667'); 
define('DB_NAME', 'if0_40649391_srms'); 
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    http_response_code(500);
    die("Database Connection Error: " . htmlspecialchars($conn->connect_error) . ". Please check your database credentials in config.php");
}
if (!$conn->set_charset("utf8")) {
    die("UTF8 Charset Error: " . $conn->error);
}
define('COLLEGE_NAME', 'Balaji Group of Institute');
$courses = array(
    'B.Tech' => 'Bachelor of Technology',
    'M.Tech' => 'Master of Technology',
    'Nursing' => 'Nursing Program',
    'Diploma' => 'Diploma Program'
);
$departments = array(
    'CSE' => 'Computer Science Engineering',
    'ECE' => 'Electronics and Communication Engineering',
    'ME' => 'Mechanical Engineering',
    'CE' => 'Civil Engineering',
    'EEE' => 'Electrical and Electronics Engineering'
);
$years = array(
    '1' => 'First Year',
    '2' => 'Second Year',
    '3' => 'Third Year',
    '4' => 'Fourth Year'
);
define('ROLE_ADMIN', 'admin');
define('ROLE_FACULTY', 'faculty');
define('ROLE_STUDENT', 'student');
?>