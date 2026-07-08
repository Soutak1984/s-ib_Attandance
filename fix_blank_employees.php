<?php
include 'config.php';

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Connection Failed: " . $e->getMessage());
}

// Employees to fix (from your logs and previous data)
$employeesToFix = [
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

echo "Fixing employees...\n";

$updateStmt = $pdo->prepare("
    UPDATE employees
    SET employee_id = ?, name = ?, department = ?, designation = ?, site_id = ?
    WHERE finger_id = ?
");

foreach ($employeesToFix as $emp) {
    $updateStmt->execute([
        $emp['employee_id'],
        $emp['name'],
        $emp['department'],
        $emp['designation'],
        $emp['site_id'],
        $emp['finger_id']
    ]);
    echo "Updated employee with finger_id: " . $emp['finger_id'] . "\n";
}

echo "Done!\n";
?>