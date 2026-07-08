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

// Employees to update from your log data
$employeesToUpdate = [
    [
        'finger_id' => 1,
        'employee_id' => 'k0001',
        'name' => 'koushik',
        'department' => 'finance',
        'designation' => 'manager',
        'site_id' => 'FACTORY_SITE002'
    ],
    [
        'finger_id' => 2,
        'employee_id' => 'D100',
        'name' => 'deep',
        'department' => 'mechanical',
        'designation' => 'designer',
        'site_id' => 'FACTORY_SITE002'
    ]
];

// Update or insert each employee
$updateStmt = $pdo->prepare("
    INSERT INTO employees (finger_id, employee_id, name, department, designation, site_id)
    VALUES (?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE
        employee_id = VALUES(employee_id),
        name = VALUES(name),
        department = VALUES(department),
        designation = VALUES(designation),
        site_id = VALUES(site_id)
");

foreach ($employeesToUpdate as $emp) {
    $updateStmt->execute([
        $emp['finger_id'],
        $emp['employee_id'],
        $emp['name'],
        $emp['department'],
        $emp['designation'],
        $emp['site_id']
    ]);
    echo "Updated/inserted employee with finger_id: " . $emp['finger_id'] . "\n";
}

echo "Done!\n";
?>