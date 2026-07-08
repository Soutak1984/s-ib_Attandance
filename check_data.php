
<?php
include 'config.php';

define('DB_HOST', 'localhost');
define('DB_NAME', 'u999069095_attendance_db');
define('DB_USER', 'u999069095_sib_admin');
define('DB_PASS', 'BnZ@200096');

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Connection Failed: " . $e->getMessage());
}

echo "<h1>Employees Table</h1>";
$stmt = $pdo->query("SELECT * FROM employees ORDER BY name ASC");
$employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "<pre>";
print_r($employees);
echo "</pre>";

echo "<h1>Attendance Table (latest 10)</h1>";
$stmt2 = $pdo->query("SELECT * FROM attendance ORDER BY date DESC, time DESC LIMIT 10");
$attendance = $stmt2->fetchAll(PDO::FETCH_ASSOC);
echo "<pre>";
print_r($attendance);
echo "</pre>";
?>
