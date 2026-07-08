<?php
include 'config.php';

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Connection Failed: " . $e->getMessage());
}

// Get all employees
$employees = $pdo->query("SELECT * FROM employees")->fetchAll(PDO::FETCH_ASSOC);

foreach ($employees as $emp) {
    // Get all unique site IDs from attendance for this employee
    $attendanceSitesStmt = $pdo->prepare("
        SELECT DISTINCT site_id 
        FROM attendance 
        WHERE finger_id = ? 
        AND site_id IS NOT NULL 
        AND site_id != ''
    ");
    $attendanceSitesStmt->execute([$emp['finger_id']]);
    $attendanceSites = $attendanceSitesStmt->fetchAll(PDO::FETCH_COLUMN);

    // Merge with existing site IDs from employee
    $existingSiteIds = array_filter(explode(',', $emp['site_id'] ?? ''));
    $allSiteIds = array_unique(array_merge($existingSiteIds, $attendanceSites));
    sort($allSiteIds);
    $newSiteId = implode(',', $allSiteIds);

    // Update employee
    $updateStmt = $pdo->prepare("
        UPDATE employees 
        SET site_id = ? 
        WHERE finger_id = ?
    ");
    $updateStmt->execute([$newSiteId, $emp['finger_id']]);

    echo "Updated employee (finger_id: {$emp['finger_id']}) with site IDs: {$newSiteId}\n";
}

echo "\nDone!\n";
?>