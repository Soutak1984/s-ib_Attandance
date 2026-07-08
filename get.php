<?php
date_default_timezone_set('Asia/Kolkata');
/**
 * ESP32 Fingerprint Attendance System - FULL SERVER
 * Features: Employee + Attendance + Name Support
 */

// Log incoming request
$logFile = __DIR__ . '/fingerprint_device_logs.log';
$logEntry = date('Y-m-d H:i:s') . " - " . $_SERVER['REQUEST_METHOD'] . " " . $_SERVER['REQUEST_URI'] . "\n";
$logEntry .= "GET: " . print_r($_GET, true) . "\n";
$logEntry .= "POST: " . print_r($_POST, true) . "\n";
$logEntry .= "---\n";
file_put_contents($logFile, $logEntry, FILE_APPEND);

header('Content-Type: application/json');

// ================= DATABASE CONFIG =================
define('DB_HOST', 'localhost');
define('DB_NAME', 'u999069095_attendance_db');
define('DB_USER', 'u999069095_sib_admin');
define('DB_PASS', 'BnZ@200096');

// ================= CONNECT DB =================
try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (PDOException $e) {
    die(json_encode(["success"=>false, "message"=>"DB error: ".$e->getMessage()]));
}

// ================= CREATE TABLES =================
$pdo->exec("
CREATE TABLE IF NOT EXISTS employees (
    id INT AUTO_INCREMENT PRIMARY KEY,
    finger_id INT UNIQUE NOT NULL,
    employee_id VARCHAR(50) UNIQUE NOT NULL,
    name VARCHAR(100) NOT NULL,
    department VARCHAR(100),
    designation VARCHAR(100),
    site_id VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
");

// Add site_id column if it doesn't exist
try {
    $pdo->exec("ALTER TABLE employees ADD COLUMN site_id VARCHAR(50) AFTER designation");
} catch (PDOException $e) {
    // Column already exists, ignore error
}

$pdo->exec("
CREATE TABLE IF NOT EXISTS attendance (
    id INT AUTO_INCREMENT PRIMARY KEY,
    finger_id INT NOT NULL,
    employee_id VARCHAR(50) NOT NULL,
    date DATE NOT NULL,
    time TIME NOT NULL,
    minute_key VARCHAR(20) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(finger_id),
    INDEX(date),
    UNIQUE KEY unique_minute_attendance (finger_id, minute_key)
) ENGINE=InnoDB;
");

// ================= RESPONSE FUNCTION =================
function response($success, $message, $data = null) {
    echo json_encode([
        "success" => $success,
        "message" => $message,
        "data" => $data
    ]);
    exit;
}

// ================= REQUEST METHOD =================
$method = $_SERVER['REQUEST_METHOD'];

// ================= POST =================
if ($method === 'POST') {
    $action = $_POST['action'] ?? '';

    // ---------------- ADD / UPDATE EMPLOYEE ----------------
    if ($action === 'upload_employee') {
        $fingerId     = $_POST['finger_id'] ?? '';
        $employeeId   = $_POST['employee_id'] ?? '';
        $name         = $_POST['name'] ?? '';
        $department   = $_POST['department'] ?? '';
        $designation  = $_POST['designation'] ?? '';
        $siteId       = $_POST['site_id'] ?? '';

        if (!$fingerId || !$employeeId || !$name) {
            response(false, "Missing fields");
        }

        // Check if employee already exists
        $checkStmt = $pdo->prepare("SELECT site_id FROM employees WHERE finger_id = ?");
        $checkStmt->execute([$fingerId]);
        $existingEmp = $checkStmt->fetch(PDO::FETCH_ASSOC);

        $newSiteId = $siteId;
        if ($existingEmp) {
            // Merge existing site IDs with new one, remove duplicates
            $existingSiteIds = array_filter(explode(',', $existingEmp['site_id']));
            if (!in_array($siteId, $existingSiteIds)) {
                $existingSiteIds[] = $siteId;
            }
            sort($existingSiteIds);
            $newSiteId = implode(',', $existingSiteIds);
        }

        $stmt = $pdo->prepare("
            INSERT INTO employees (finger_id, employee_id, name, department, designation, site_id)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                name=VALUES(name),
                department=VALUES(department),
                designation=VALUES(designation),
                site_id=VALUES(site_id)
        ");
        $stmt->execute([$fingerId, $employeeId, $name, $department, $designation, $newSiteId]);
        
        response(true, "Employee saved successfully");
    }
    
    
// ---------------- DELETE EMPLOYEE ----------------
if ($action === 'delete_employee') {
    $fingerId = $_POST['finger_id'] ?? '';

    if (!$fingerId) {
        response(false, "Missing finger_id");
    }

    $stmt = $pdo->prepare("DELETE FROM employees WHERE finger_id = ?");
    $stmt->execute([$fingerId]);

    $deleted = $stmt->rowCount() > 0;

    response(true, $deleted ? "Employee deleted successfully" : "Employee not found");
}

// ---------------- ATTENDANCE ----------------
if ($action === 'upload_attendance') {

    $fingerId     = $_POST['finger_id'] ?? '';
    $employeeId   = $_POST['employee_id'] ?? '';
    $date         = $_POST['date'] ?? date("Y-m-d");
    $time         = $_POST['time'] ?? date("H:i:s");
    $siteId       = $_POST['site_id'] ?? 'SITE001';   // ← Default fallback
    $name         = $_POST['name'] ?? '';
    $department   = $_POST['department'] ?? '';
    $designation  = $_POST['designation'] ?? '';

    // If employee exists, get their current employee ID
    $checkEmpStmt = $pdo->prepare("SELECT employee_id FROM employees WHERE finger_id = ?");
    $checkEmpStmt->execute([$fingerId]);
    $existingEmp = $checkEmpStmt->fetch(PDO::FETCH_ASSOC);
    if ($existingEmp) {
        $employeeId = $existingEmp['employee_id'];
    }

    if (!$fingerId || !$employeeId) {
        response(false, "Missing fields");
    }

    $minuteKey = date("Y-m-d_H:i", strtotime("$date $time"));

    $check = $pdo->prepare("SELECT id FROM attendance WHERE finger_id = ? AND minute_key = ?");
    $check->execute([$fingerId, $minuteKey]);

    if ($check->rowCount() > 0) {
        response(false, "Already marked for this minute");
    }

    // Update or insert employee with provided info
    $updateFields = ['finger_id', 'employee_id'];
    $updateValues = [$fingerId, $employeeId];
    $updatePlaceholders = ['?', '?'];
    $onDuplicateUpdate = [];

    if (!empty($name)) {
        $updateFields[] = 'name';
        $updateValues[] = $name;
        $updatePlaceholders[] = '?';
        $onDuplicateUpdate[] = 'name = VALUES(name)';
    }
    if (!empty($department)) {
        $updateFields[] = 'department';
        $updateValues[] = $department;
        $updatePlaceholders[] = '?';
        $onDuplicateUpdate[] = 'department = VALUES(department)';
    }
    if (!empty($designation)) {
        $updateFields[] = 'designation';
        $updateValues[] = $designation;
        $updatePlaceholders[] = '?';
        $onDuplicateUpdate[] = 'designation = VALUES(designation)';
    }

    // Check if employee already exists to merge site IDs
    $checkEmpStmt = $pdo->prepare("SELECT site_id FROM employees WHERE finger_id = ?");
    $checkEmpStmt->execute([$fingerId]);
    $existingEmp = $checkEmpStmt->fetch(PDO::FETCH_ASSOC);
    $newSiteId = $siteId;
    if ($existingEmp && !empty($siteId)) {
        // Merge existing site IDs with new one, remove duplicates
        $existingSiteIds = array_filter(explode(',', $existingEmp['site_id']));
        if (!in_array($siteId, $existingSiteIds)) {
            $existingSiteIds[] = $siteId;
        }
        sort($existingSiteIds);
        $newSiteId = implode(',', $existingSiteIds);
    }

    if (!empty($siteId)) {
        $updateFields[] = 'site_id';
        $updateValues[] = $newSiteId;
        $updatePlaceholders[] = '?';
        $onDuplicateUpdate[] = 'site_id = VALUES(site_id)';
    }

    $updateEmployeeSql = "
        INSERT INTO employees (" . implode(', ', $updateFields) . ")
        VALUES (" . implode(', ', $updatePlaceholders) . ")
        ON DUPLICATE KEY UPDATE " . implode(', ', $onDuplicateUpdate) . "
    ";
    $updateParams = $updateValues;
    
    $updateStmt = $pdo->prepare($updateEmployeeSql);
    $updateStmt->execute($updateParams);

    $stmt = $pdo->prepare("
        INSERT INTO attendance 
        (finger_id, employee_id, site_id, date, time, minute_key)
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([$fingerId, $employeeId, $siteId, $date, $time, $minuteKey]);

    response(true, "Attendance marked successfully");
}

    response(false, "Invalid action");
}

// ================= GET =================
if ($method === 'GET') {
    $action = $_GET['action'] ?? '';

    // ---------------- GET ATTENDANCE WITH NAME ----------------
    if ($action === 'get_attendance') {
        $date = $_GET['date'] ?? '';

        $sql = "
            SELECT a.*, e.name, e.department, e.designation 
            FROM attendance a 
            LEFT JOIN employees e ON a.finger_id = e.finger_id 
            WHERE 1=1
        ";
        $params = [];

        if ($date) {
            $sql .= " AND a.date = ?";
            $params[] = $date;
        }

        $sql .= " ORDER BY a.date DESC, a.time DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        response(true, "Attendance fetched", $stmt->fetchAll());
    }

    // ---------------- GET EMPLOYEES ----------------
    if ($action === 'get_employees') {
        $stmt = $pdo->query("SELECT * FROM employees ORDER BY name ASC");
        response(true, "Employees fetched", $stmt->fetchAll());
    }

    response(false, "Invalid action");
}

response(false, "Method not allowed");
?>