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
    die("Error: " . $e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Check - SIB Attendance</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: url('images/dashboard_background.jpg') no-repeat center center fixed; background-size: cover; color: #333; padding: 2rem; }
        .container { max-width: 1000px; margin: 0 auto; }
        h1 { font-size: 1.5rem; margin-bottom: 1rem; color: #1e3a8a; border-bottom: 2px solid #e5e7eb; padding-bottom: 0.5rem; }
        .card { background: #fff; padding: 1.5rem; border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); margin-bottom: 2rem; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 0.85rem; }
        th { background: #f9fafb; text-align: left; padding: 10px; border-bottom: 2px solid #e5e7eb; font-weight: 600; }
        td { padding: 10px; border-bottom: 1px solid #f3f4f6; }
        tr:hover td { background: #f9fafb; }
        .nav { margin-bottom: 2rem; }
        .nav a { text-decoration: none; color: #2563eb; font-weight: 600; font-size: 0.9rem; }
    </style>
</head>
<body>
<div class="container">
    <div class="nav"><a href="index.php">← Back to Dashboard</a></div>

    <h1>Attendance Table Schema</h1>
    <div class="card">
        <table>
            <thead><tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th><th>Extra</th></tr></thead>
            <tbody>
                <?php
                $stmt = $pdo->query("DESCRIBE attendance");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    echo "<tr>";
                    foreach ($row as $val) echo "<td>" . htmlspecialchars($val) . "</td>";
                    echo "</tr>";
                }
                ?>
            </tbody>
        </table>
    </div>

    <h1>Shift Times Table</h1>
    <div class="card">
        <?php
        $stmt2 = $pdo->query("SELECT * FROM shift_times ORDER BY site_id, shift_name");
        $shifts = $stmt2->fetchAll(PDO::FETCH_ASSOC);
        if (count($shifts) > 0) {
            echo "<table><thead><tr>";
            foreach (array_keys($shifts[0]) as $col) echo "<th>" . htmlspecialchars($col) . "</th>";
            echo "</tr></thead><tbody>";
            foreach ($shifts as $row) {
                echo "<tr>";
                foreach ($row as $val) echo "<td>" . htmlspecialchars($val) . "</td>";
                echo "</tr>";
            }
            echo "</tbody></table>";
        } else {
            echo "<p style='color:#666;'>No shift times found.</p>";
        }
        ?>
    </div>

    <h1>Employees Table</h1>
    <div class="card">
        <?php
        $stmt3 = $pdo->query("SELECT * FROM employees ORDER BY employee_id");
        $emps = $stmt3->fetchAll(PDO::FETCH_ASSOC);
        if (count($emps) > 0) {
            echo "<table><thead><tr>";
            foreach (array_keys($emps[0]) as $col) echo "<th>" . htmlspecialchars($col) . "</th>";
            echo "</tr></thead><tbody>";
            foreach ($emps as $row) {
                echo "<tr>";
                foreach ($row as $val) echo "<td>" . htmlspecialchars($val) . "</td>";
                echo "</tr>";
            }
            echo "</tbody></table>";
        } else {
            echo "<p style='color:#666;'>No employees found.</p>";
        }
        ?>
    </div>
</div>
</body>
</html>
