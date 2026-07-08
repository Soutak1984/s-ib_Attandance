<?php
date_default_timezone_set('Asia/Kolkata');
define('DB_HOST', 'localhost');
define('DB_NAME', 'u999069095_attendance_db');
define('DB_USER', 'u999069095_sib_admin');
define('DB_PASS', 'BnZ@200096');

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
    die("DB Connection Failed: " . $e->getMessage());
}

// First, let's check if shift_times table exists, if not create it
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS shift_times (
        id INT AUTO_INCREMENT PRIMARY KEY,
        site_id VARCHAR(50) NOT NULL,
        shift_name VARCHAR(50) NOT NULL,
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        grace_period INT DEFAULT 15 COMMENT 'Grace period in minutes for early logins',
        UNIQUE KEY unique_site_shift (site_id, shift_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "Created/verified shift_times table!<br>";
} catch (PDOException $e) {
    echo "Error with shift_times table: " . $e->getMessage() . "<br>";
}

// Add grace_period column (in case table existed before without it)
try {
    $pdo->exec("ALTER TABLE shift_times ADD COLUMN IF NOT EXISTS grace_period INT DEFAULT 15 COMMENT 'Grace period in minutes for early logins'");
    echo "Migration successful! Added/verified grace_period column!<br>";
} catch (PDOException $e) {
    echo "Migration note: " . $e->getMessage() . "<br>";
}

// Create shift_times_history table
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS shift_times_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        site_id VARCHAR(50) NOT NULL,
        shift_name VARCHAR(50) NOT NULL,
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        grace_period INT DEFAULT 15 COMMENT 'Grace period in minutes for early logins',
        effective_from DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Date/time when these settings take effect',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Date/time when this record was created',
        INDEX idx_site_shift_effective (site_id, shift_name, effective_from)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "Created/verified shift_times_history table!<br>";
} catch (PDOException $e) {
    echo "Error with shift_times_history table: " . $e->getMessage() . "<br>";
}

// Populate shift_times_history with existing data if empty
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM shift_times_history");
    if ($stmt->fetchColumn() == 0) {
        $shifts = $pdo->query("SELECT site_id, shift_name, start_time, end_time, grace_period FROM shift_times");
        $insertStmt = $pdo->prepare("INSERT INTO shift_times_history (site_id, shift_name, start_time, end_time, grace_period, effective_from) VALUES (?, ?, ?, ?, ?, '1970-01-01 00:00:00')");
        while ($shift = $shifts->fetch(PDO::FETCH_ASSOC)) {
            $insertStmt->execute([$shift['site_id'], $shift['shift_name'], $shift['start_time'], $shift['end_time'], $shift['grace_period'] ?? 15]);
        }
        echo "Populated shift_times_history with initial data!<br>";
    }
} catch (PDOException $e) {
    echo "Error populating shift_times_history: " . $e->getMessage() . "<br>";
}

// Let's test inserting a shift
try {
    $testSite = 'SITE001';
    $testShift = 'shift1';
    $stmt = $pdo->prepare("INSERT INTO shift_times (site_id, shift_name, start_time, end_time, grace_period) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE start_time = VALUES(start_time), end_time = VALUES(end_time), grace_period = VALUES(grace_period)");
    $result = $stmt->execute([$testSite, $testShift, '14:00:00', '22:00:00', 15]);
    echo "Test insert of $testShift for $testSite " . ($result ? "succeeded" : "failed") . "!<br>";
} catch (PDOException $e) {
    echo "Test insert failed: " . $e->getMessage() . "<br>";
}

// Let's show current shift_times
echo "<h3>Current shift_times:</h3><pre>";
$stmt = $pdo->query("SELECT * FROM shift_times ORDER BY site_id, shift_name");
print_r($stmt->fetchAll());
echo "</pre>";
