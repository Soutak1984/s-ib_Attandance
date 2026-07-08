<?php
session_start();
include 'config.php';

if (!isset($_SESSION['logged_in'])) {
    header("Location: index.php");
    exit;
}

define('DB_HOST', 'localhost');
define('DB_NAME', 'u999069095_attendance_db');
define('DB_USER', 'u999069095_sib_admin');
define('DB_PASS', 'BnZ@200096');

$message = ''; 
$messageType = ''; 
$backupFile = '';
$backupDir = 'backup_db/';

// Get list of backup files
$backupFiles = [];
if (is_dir($backupDir)) {
    $files = scandir($backupDir);
    foreach ($files as $file) {
        if (pathinfo($file, PATHINFO_EXTENSION) === 'sql' && $file !== '.' && $file !== '..') {
            $backupFiles[] = $file;
        }
    }
    rsort($backupFiles); // Newest first
}

// Clear Database
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_database'])) {
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Backup before clearing
        if (!is_dir($backupDir)) {
            if (!mkdir($backupDir, 0777, true)) {
                throw new Exception("Failed to create backup directory: " . $backupDir);
            }
        }
        $backupFile = $backupDir . 'db_backup_' . date('Y-m-d_H-i-s') . '.sql';
        
        // Proper database backup
        $backupContent = "-- Backup generated on " . date('Y-m-d H:i:s') . "\n";
        $backupContent .= "-- Database: " . DB_NAME . "\n\n";
        
        // Get all tables in the database
        $stmt = $pdo->query("SHOW TABLES");
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        foreach ($tables as $table) {
            $backupContent .= "--\n";
            $backupContent .= "-- Table structure for table `$table`\n";
            $backupContent .= "--\n\n";
            
            // Get table structure
            $stmt = $pdo->query("SHOW CREATE TABLE `$table`");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $backupContent .= $row['Create Table'] . ";\n\n";
            
            // Get table data
            $backupContent .= "--\n";
            $backupContent .= "-- Dumping data for table `$table`\n";
            $backupContent .= "--\n\n";
            
            $stmt = $pdo->query("SELECT * FROM `$table`");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            foreach ($rows as $row) {
                $values = array();
                foreach ($row as $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } else {
                        $values[] = $pdo->quote($value);
                    }
                }
                $backupContent .= "INSERT INTO `$table` VALUES (" . implode(', ', $values) . ");\n";
            }
            $backupContent .= "\n\n";
        }
        
        // Write the backup file and verify it was written successfully
        if (file_put_contents($backupFile, $backupContent) === false) {
            throw new Exception("Failed to write backup file to: " . $backupFile);
        }
        
        // Verify the file exists and has content
        if (!file_exists($backupFile) || filesize($backupFile) <= 0) {
            throw new Exception("Backup file was not created properly or is empty: " . $backupFile);
        }

        $tables = [];
        if (isset($_POST['tables'])) $tables = $_POST['tables'];

        $pdo->beginTransaction();
        foreach ($tables as $table) {
            if (in_array($table, ['attendance', 'shift_times', 'employees'])) {
                $pdo->exec("DELETE FROM $table");
            }
        }
        $pdo->commit();
        
        $message = "Selected tables cleared! Backup saved: " . basename($backupFile);
        $messageType = 'success';
        
        // Refresh backup files list
        $backupFiles = [];
        if (is_dir($backupDir)) {
            $files = scandir($backupDir);
            foreach ($files as $file) {
                if (pathinfo($file, PATHINFO_EXTENSION) === 'sql' && $file !== '.' && $file !== '..') {
                    $backupFiles[] = $file;
                }
            }
            rsort($backupFiles);
        }
    } catch (Exception $e) {
        if (isset($pdo)) $pdo->rollBack();
        $message = "Error: " . $e->getMessage();
        $messageType = 'error';
    }
}

// Restore Database
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore_database'])) {
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        if (isset($_POST['backup_file'])) {
            $selectedFile = $_POST['backup_file'];
            $filePath = $backupDir . $selectedFile;
            
            if (file_exists($filePath)) {
                $sqlContent = file_get_contents($filePath);
                
                // First, disable foreign key checks
                $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
                
                // Get all tables to clear them
                $stmt = $pdo->query("SHOW TABLES");
                $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
                
                // Clear all tables
                foreach ($tables as $table) {
                    $pdo->exec("DELETE FROM `$table`");
                    $pdo->exec("ALTER TABLE `$table` AUTO_INCREMENT = 1");
                }
                
                // Parse and execute SQL statements
                $statements = [];
                $currentStatement = '';
                $lines = explode("\n", $sqlContent);
                
                foreach ($lines as $line) {
                    $trimmedLine = trim($line);
                    // Skip comments
                    if (empty($trimmedLine) || strpos($trimmedLine, '--') === 0) {
                        continue;
                    }
                    $currentStatement .= $line . "\n";
                    // Check if statement ends with semicolon
                    if (substr($trimmedLine, -1) === ';') {
                        $statements[] = trim($currentStatement);
                        $currentStatement = '';
                    }
                }
                
                // Execute all statements
                $pdo->beginTransaction();
                foreach ($statements as $stmt) {
                    // Skip CREATE TABLE statements since tables already exist
                    if (stripos($stmt, 'CREATE TABLE') === false) {
                        $pdo->exec($stmt);
                    }
                }
                $pdo->commit();
                
                // Re-enable foreign key checks
                $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
                
                $message = "Database restored successfully from: " . $selectedFile;
                $messageType = 'success';
            } else {
                $message = "Error: Backup file not found!";
                $messageType = 'error';
            }
        } else {
            $message = "Error: No backup file selected!";
            $messageType = 'error';
        }
    } catch (Exception $e) {
        if (isset($pdo)) {
            $pdo->rollBack();
            $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        }
        $message = "Error restoring database: " . $e->getMessage();
        $messageType = 'error';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Utility - SIB Attendance</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        :root {
            --primary: #1e3a8a;
            --secondary: #0d9488;
            --danger: #ef4444;
            --gray-50: #f9fafb;
            --gray-100: #f3f4f6;
            --gray-200: #e5e7eb;
            --gray-500: #6b7280;
            --gray-900: #111827;
            --white: #ffffff;
            --radius: 12px;
            --shadow: 0 4px 6px -1px rgba(0,0,0,0.1), 0 2px 4px -1px rgba(0,0,0,0.06);
        }
        body { font-family: 'Inter', sans-serif; background: url('images/dashboard_background.jpg') no-repeat center center fixed; background-size: cover; color: var(--gray-700); min-height: 100vh; display: flex; flex-direction: column; }
        
        .header { background: var(--primary); color: var(--white); padding: 1rem 2rem; display: flex; justify-content: space-between; align-items: center; box-shadow: var(--shadow); }
        .logo { display: flex; align-items: center; gap: 0.75rem; font-size: 1.25rem; font-weight: 700; }
        
        .main-content { flex: 1; padding: 2rem; max-width: 700px; margin: 0 auto; width: 100%; display: flex; flex-direction: column; gap: 1.5rem; }
        
        .card { background: var(--white); border-radius: var(--radius); padding: 2rem; box-shadow: var(--shadow); }
        .card-header { text-align: center; margin-bottom: 2rem; }
        .card-title { font-size: 1.5rem; font-weight: 700; color: var(--gray-900); margin-bottom: 0.5rem; }
        .warning-icon { font-size: 3rem; color: var(--danger); margin-bottom: 1rem; }
        .success-icon { font-size: 3rem; color: var(--secondary); margin-bottom: 1rem; }
        
        .alert { background: #fff1f2; color: #9f1239; border: 1px solid #fecdd3; padding: 1rem; border-radius: 8px; font-size: 0.9rem; margin-bottom: 2rem; line-height: 1.5; }
        .info-alert { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; }
        
        .form-group { margin-bottom: 1.5rem; }
        .checkbox-group { display: flex; flex-direction: column; gap: 0.8rem; background: var(--gray-50); padding: 1rem; border-radius: 8px; border: 1px solid var(--gray-200); }
        .checkbox-item { display: flex; align-items: center; gap: 0.75rem; cursor: pointer; font-size: 0.95rem; font-weight: 500; }
        .checkbox-item input { width: 18px; height: 18px; cursor: pointer; }
        
        .btn { padding: 0.8rem 1.5rem; border-radius: 8px; border: none; font-weight: 700; font-size: 0.95rem; cursor: pointer; display: inline-flex; align-items: center; gap: 0.5rem; transition: all 0.2s; justify-content: center; width: 100%; }
        .btn-danger { background: var(--danger); color: var(--white); }
        .btn-danger:hover { background: #dc2626; transform: translateY(-1px); }
        .btn-primary { background: var(--primary); color: var(--white); }
        .btn-primary:hover { background: #1e40af; transform: translateY(-1px); }
        .btn-outline { background: transparent; border: 1px solid var(--gray-200); color: var(--gray-700); margin-top: 1rem; text-decoration: none; }
        
        .message { padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem; font-size: 0.9rem; text-align: center; font-weight: 600; }
        .message-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .message-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        
        .form-input { width: 100%; padding: 0.8rem; border: 1px solid var(--gray-200); border-radius: 8px; font-family: inherit; font-size: 0.95rem; }
        .form-label { display: block; margin-bottom: 0.5rem; font-size: 0.85rem; font-weight: 700; color: var(--gray-500); }
    </style>
</head>
<body>

<header class="header">
    <div class="logo"><i class="fas fa-database"></i> Database Utility</div>
    <div class="nav-links"><a href="index.php" style="color:var(--white); text-decoration:none; font-size:0.9rem; font-weight:500;">Dashboard</a></div>
</header>

<div class="main-content">
    <?php if($message): ?>
        <div class="message message-<?= $messageType ?>"><?= $message ?></div>
    <?php endif; ?>

    <!-- Clear Database Section -->
    <div class="card">
        <div class="card-header">
            <div class="warning-icon"><i class="fas fa-exclamation-triangle"></i></div>
            <h1 class="card-title">Clear Database</h1>
            <p style="color:var(--gray-500); font-size:0.9rem;">Select tables to clear. This action is permanent.</p>
        </div>

        <div class="alert">
            <strong>Warning:</strong> A full SQL backup will be automatically generated and saved in the <code>backup_db/</code> folder before any data is deleted.
        </div>

        <form method="POST" onsubmit="return confirm('Are you absolutely sure? This cannot be undone!')">
            <div class="form-group">
                <label class="form-label">SELECT TABLES</label>
                <div class="checkbox-group">
                    <label class="checkbox-item"><input type="checkbox" name="tables[]" value="attendance" checked> Attendance Records</label>
                    <label class="checkbox-item"><input type="checkbox" name="tables[]" value="shift_times"> Shift Time Settings</label>
                    <label class="checkbox-item"><input type="checkbox" name="tables[]" value="employees"> Employee Roster</label>
                </div>
            </div>

            <button type="submit" name="clear_database" class="btn btn-danger"><i class="fas fa-trash-alt"></i> Clear Selected Data</button>
            <a href="index.php" class="btn btn-outline">Cancel & Return</a>
        </form>
    </div>

    <!-- Restore Database Section -->
    <div class="card">
        <div class="card-header">
            <div class="success-icon"><i class="fas fa-undo-alt"></i></div>
            <h1 class="card-title">Restore Database</h1>
            <p style="color:var(--gray-500); font-size:0.9rem;">Select a backup to restore your database.</p>
        </div>

        <div class="alert info-alert">
            <strong>Info:</strong> Restoring will overwrite all current data with the selected backup.
        </div>

        <form method="POST" onsubmit="return confirm('Are you sure you want to restore this backup? This will overwrite current data!')">
            <div class="form-group">
                <label class="form-label">SELECT BACKUP FILE</label>
                <select name="backup_file" class="form-input" required>
                    <option value="">-- Choose a backup file --</option>
                    <?php foreach ($backupFiles as $file): ?>
                        <option value="<?= htmlspecialchars($file) ?>"><?= htmlspecialchars($file) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button type="submit" name="restore_database" class="btn btn-primary"><i class="fas fa-upload"></i> Upload DB</button>
        </form>
    </div>
</div>

</body>
</html>
