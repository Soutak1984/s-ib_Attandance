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

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Connection Failed");
}

// Ensure shift_times table exists and has grace_period column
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
    
    // Add grace_period if not exists
    $pdo->exec("ALTER TABLE shift_times ADD COLUMN IF NOT EXISTS grace_period INT DEFAULT 15 COMMENT 'Grace period in minutes for early logins'");
} catch (PDOException $e) {
    // Ignore errors if table/column already exists
}

// Ensure employee_settings_history table exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_settings_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        finger_id VARCHAR(50) NOT NULL,
        shift TEXT NOT NULL COMMENT 'JSON of allowed shifts',
        overtime TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = overtime allowed, 0 = not allowed',
        effective_from DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Date/time when these settings take effect',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Date/time when this record was created',
        INDEX idx_finger_effective (finger_id, effective_from)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    
    // Insert default records for existing employees if no history exists
    $stmt = $pdo->query("SELECT COUNT(*) FROM employee_settings_history");
    if ($stmt->fetchColumn() == 0) {
        $emps = $pdo->query("SELECT finger_id, shift, overtime FROM employees");
        $insertStmt = $pdo->prepare("INSERT INTO employee_settings_history (finger_id, shift, overtime, effective_from) VALUES (?, ?, ?, '1970-01-01 00:00:00')");
        while ($emp = $emps->fetch(PDO::FETCH_ASSOC)) {
            $insertStmt->execute([$emp['finger_id'], $emp['shift'] ?? json_encode(['shift1']), $emp['overtime'] ?? 0]);
        }
    }
} catch (PDOException $e) {
    // Ignore errors if table already exists
}

// Ensure shift_times_history table exists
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
    
    // Insert default records for existing shift times if no history exists
    $stmt = $pdo->query("SELECT COUNT(*) FROM shift_times_history");
    if ($stmt->fetchColumn() == 0) {
        $shifts = $pdo->query("SELECT site_id, shift_name, start_time, end_time, grace_period FROM shift_times");
        $insertStmt = $pdo->prepare("INSERT INTO shift_times_history (site_id, shift_name, start_time, end_time, grace_period, effective_from) VALUES (?, ?, ?, ?, ?, '1970-01-01 00:00:00')");
        while ($shift = $shifts->fetch(PDO::FETCH_ASSOC)) {
            $insertStmt->execute([$shift['site_id'], $shift['shift_name'], $shift['start_time'], $shift['end_time'], $shift['grace_period'] ?? 15]);
        }
    }
} catch (PDOException $e) {
    // Ignore errors if table already exists
}

// Ensure holidays table exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS holidays (
        id INT AUTO_INCREMENT PRIMARY KEY,
        site_id VARCHAR(50) NOT NULL,
        holiday_date DATE NOT NULL,
        holiday_type ENUM('national', 'public', 'festive') NOT NULL,
        holiday_name VARCHAR(100) DEFAULT NULL,
        year INT NOT NULL,
        UNIQUE KEY unique_site_holiday (site_id, holiday_date),
        INDEX idx_site_year (site_id, year)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    // Ignore errors if table already exists
}


// Handle fetching holidays for a site and year (for AJAX) - PUT FIRST!
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['get_holidays'])) {
    $siteId = $_GET['site_id'];
    $year = $_GET['year'];
    
    $stmt = $pdo->prepare("SELECT * FROM holidays WHERE site_id = ? AND year = ? ORDER BY holiday_date ASC");
    $stmt->execute([$siteId, $year]);
    $holidays = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['status' => 'success', 'holidays' => $holidays]);
    exit;
}

// Handle saving a holiday
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_holiday'])) {
    $siteId = $_POST['site_id'];
    $holidayDate = $_POST['holiday_date'];
    $holidayType = $_POST['holiday_type'];
    $holidayName = $_POST['holiday_name'] ?? null;
    $year = date('Y', strtotime($holidayDate));
    
    $stmt = $pdo->prepare("INSERT INTO holidays (site_id, holiday_date, holiday_type, holiday_name, year) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE holiday_type = VALUES(holiday_type), holiday_name = VALUES(holiday_name)");
    $stmt->execute([$siteId, $holidayDate, $holidayType, $holidayName, $year]);
    
    echo json_encode(['status' => 'success', 'message' => 'Holiday saved successfully!']);
    exit;
}

// Handle deleting a holiday
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_holiday'])) {
    $siteId = $_POST['site_id'];
    $holidayDate = $_POST['holiday_date'];
    
    $stmt = $pdo->prepare("DELETE FROM holidays WHERE site_id = ? AND holiday_date = ?");
    $stmt->execute([$siteId, $holidayDate]);
    
    echo json_encode(['status' => 'success', 'message' => 'Holiday deleted successfully!']);
    exit;
}

// Handle saving employee settings
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_settings'])) {
    $employeeId = $_POST['employee_id'];
    $shifts = isset($_POST['shifts']) ? json_encode($_POST['shifts']) : json_encode(['shift1']);
    $overtime = (isset($_POST['overtime']) && $_POST['overtime'] == 1) ? 1 : 0;
    
    // First, get the employee's finger_id
    $empStmt = $pdo->prepare("SELECT finger_id FROM employees WHERE employee_id = ?");
    $empStmt->execute([$employeeId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
    if (!$emp) {
        echo json_encode(['status' => 'error', 'message' => 'Employee not found!']);
        exit;
    }
    
    // Insert new record into employee_settings_history
    $now = date('Y-m-d H:i:s');
    $insertStmt = $pdo->prepare("INSERT INTO employee_settings_history (finger_id, shift, overtime, effective_from) VALUES (?, ?, ?, ?)");
    $insertStmt->execute([$emp['finger_id'], $shifts, $overtime, $now]);
    
    // Also update the employees table for backward compatibility (keep it as the "current" settings)
    $updateStmt = $pdo->prepare("UPDATE employees SET shift = ?, overtime = ? WHERE employee_id = ?");
    $updateStmt->execute([$shifts, $overtime, $employeeId]);
    
    echo json_encode(['status' => 'success', 'message' => 'Settings saved successfully!']);
    exit;
}

// Handle saving shift times
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_shift_times'])) {
    $siteId = $_POST['site_id'];
    $shifts = ['shift1', 'shift2', 'shift3'];
    $now = date('Y-m-d H:i:s');
    
    // Don't require employees to exist for site, just proceed
    
    foreach ($shifts as $shift) {
        // First, update the current shift_times table
        $stmt = $pdo->prepare("INSERT INTO shift_times (site_id, shift_name, start_time, end_time, grace_period) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE start_time = VALUES(start_time), end_time = VALUES(end_time), grace_period = VALUES(grace_period)");
        $stmt->execute([$siteId, $shift, $_POST["{$shift}_start"], $_POST["{$shift}_end"], $_POST["{$shift}_grace"]]);
        
        // Also, insert a new record into shift_times_history
        $stmtHist = $pdo->prepare("INSERT INTO shift_times_history (site_id, shift_name, start_time, end_time, grace_period, effective_from) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtHist->execute([$siteId, $shift, $_POST["{$shift}_start"], $_POST["{$shift}_end"], $_POST["{$shift}_grace"], $now]);
    }
    
    echo json_encode(['status' => 'success', 'message' => 'Shift times saved successfully!']);
    exit;
}

$siteIdFilter = $_GET['site_id'] ?? '';
$employees = $pdo->prepare("SELECT * FROM employees WHERE site_id LIKE ? ORDER BY name ASC");
$employees->execute([$siteIdFilter ? $siteIdFilter : '%']);
$employees = $employees->fetchAll();

$siteIds = $pdo->query("SELECT DISTINCT site_id FROM employees ORDER BY site_id ASC")->fetchAll(PDO::FETCH_COLUMN);

$defaultShifts = [
    'shift1' => ['start_time' => '08:00:00', 'end_time' => '16:00:00', 'grace_period' => 15],
    'shift2' => ['start_time' => '16:00:00', 'end_time' => '00:00:00', 'grace_period' => 15],
    'shift3' => ['start_time' => '00:00:00', 'end_time' => '08:00:00', 'grace_period' => 15]
];

$shiftTimes = [];
$stmt = $pdo->query("SELECT * FROM shift_times ORDER BY site_id ASC, shift_name ASC");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $shiftTimes[$row['site_id']][$row['shift_name']] = ['start_time' => $row['start_time'], 'end_time' => $row['end_time'], 'grace_period' => $row['grace_period'] ?? 15];
}

$selectedSiteForShift = $siteIdFilter ?: ($siteIds[0] ?? '');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Setup - SIB Attendance</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        :root {
            --primary: #1e3a8a;
            --primary-light: #2563eb;
            --secondary: #0d9488;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
            --gray-50: #f9fafb;
            --gray-100: #f3f4f6;
            --gray-200: #e5e7eb;
            --gray-500: #6b7280;
            --gray-700: #374151;
            --gray-900: #111827;
            --white: #ffffff;
            --radius: 12px;
            --shadow: 0 4px 6px -1px rgba(0,0,0,0.1), 0 2px 4px -1px rgba(0,0,0,0.06);
        }
        body { font-family: 'Inter', sans-serif; background: url('images/dashboard_background.jpg') no-repeat center center fixed; background-size: cover; color: var(--gray-700); }
        
        .header { background: var(--primary); color: var(--white); padding: 1rem 2rem; display: flex; justify-content: space-between; align-items: center; box-shadow: var(--shadow); position: sticky; top: 0; z-index: 100; }
        .logo { display: flex; align-items: center; gap: 0.75rem; font-size: 1.25rem; font-weight: 700; }
        .nav-links { display: flex; gap: 1.5rem; }
        .nav-links a { color: rgba(255,255,255,0.8); text-decoration: none; font-size: 0.9rem; font-weight: 500; transition: color 0.2s; }
        .nav-links a:hover { color: var(--white); }
        
        .main-content { padding: 2rem; max-width: 1200px; margin: 0 auto; display: flex; flex-direction: column; gap: 2rem; }
        
        .card { background: var(--white); border-radius: var(--radius); padding: 1.5rem; box-shadow: var(--shadow); }
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; }
        .card-title { font-size: 1.1rem; font-weight: 600; color: var(--gray-900); display: flex; align-items: center; gap: 0.5rem; }
        
        .filters { display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end; margin-bottom: 1.5rem; }
        .form-group { display: flex; flex-direction: column; gap: 0.4rem; }
        .form-label { font-size: 0.8rem; font-weight: 600; color: var(--gray-500); }
        .form-input { padding: 0.6rem 0.8rem; border: 1px solid var(--gray-200); border-radius: 8px; font-family: inherit; font-size: 0.9rem; outline: none; transition: border-color 0.2s; }
        .form-input:focus { border-color: var(--primary-light); }
        
        .btn { padding: 0.6rem 1.2rem; border-radius: 8px; border: none; font-weight: 600; font-size: 0.9rem; cursor: pointer; display: inline-flex; align-items: center; gap: 0.5rem; transition: all 0.2s; }
        .btn-primary { background: var(--primary-light); color: var(--white); }
        .btn-primary:hover { background: var(--primary); transform: translateY(-1px); }
        .btn-success { background: var(--success); color: var(--white); }
        .btn-outline { background: transparent; border: 1px solid var(--gray-200); color: var(--gray-700); }
        
        .table-container { overflow-x: auto; max-height: 500px; overflow-y: auto; border: 1px solid var(--gray-100); border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; text-align: center; }
        th { background: var(--gray-50); color: var(--gray-500); font-size: 0.75rem; font-weight: 600; text-transform: uppercase; padding: 1rem; position: sticky; top: 0; z-index: 10; border-bottom: 1px solid var(--gray-200); }
        td { padding: 1rem; font-size: 0.9rem; border-bottom: 1px solid var(--gray-100); }
        
        .shift-badge { padding: 0.2rem 0.5rem; border-radius: 4px; font-size: 0.75rem; font-weight: 600; border: 1px solid var(--gray-200); display: flex; align-items: center; gap: 0.3rem; }
        .shift-group { display: flex; gap: 0.5rem; justify-content: center; }
        
        .message { padding: 1rem; border-radius: 8px; margin-bottom: 1rem; font-size: 0.9rem; display: none; }
        .message-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .message-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        
        input[type="time"] { padding: 0.4rem; border-radius: 4px; border: 1px solid var(--gray-200); }
        .calendar-container { display: grid; grid-template-columns: repeat(7, 1fr); gap: 0.5rem; }
        .calendar-day { aspect-ratio: 1; border: 1px solid var(--gray-200); border-radius: 8px; display: flex; flex-direction: column; align-items: center; justify-content: center; cursor: pointer; transition: all 0.2s; padding: 0.25rem; }
        .calendar-day:hover { background: var(--gray-50); }
        .calendar-day-header { font-size: 0.7rem; color: var(--gray-500); font-weight: 600; }
        .calendar-day-number { font-size: 0.9rem; font-weight: 600; margin-top: 0.25rem; }
        .calendar-day.today { border-color: var(--primary); background: #e0e7ff; }
        .calendar-day.holiday-national { background: #dbeafe; border-color: #3b82f6; }
        .calendar-day.holiday-public { background: #fef3c7; border-color: #f59e0b; }
        .calendar-day.holiday-festive { background: #fce7f3; border-color: #ec4899; }
        .holiday-type-badge { font-size: 0.55rem; padding: 0.1rem 0.3rem; border-radius: 4px; margin-top: 0.25rem; font-weight: 600; }
        .holiday-type-badge.national { background: #3b82f6; color: white; }
        .holiday-type-badge.public { background: #f59e0b; color: white; }
        .holiday-type-badge.festive { background: #ec4899; color: white; }
        .holiday-list { display: flex; flex-direction: column; gap: 0.5rem; max-height: 300px; overflow-y: auto; }
        .holiday-item { display: flex; justify-content: space-between; align-items: center; padding: 0.75rem; border: 1px solid var(--gray-200); border-radius: 8px; }
        .calendar-nav { display: flex; gap: 1rem; align-items: center; margin-bottom: 1rem; }
        .calendar-nav button { background: transparent; border: 1px solid var(--gray-200); border-radius: 8px; padding: 0.5rem 1rem; cursor: pointer; font-weight: 600; }
        .calendar-nav button:hover { background: var(--gray-50); }
        select.form-input { min-width: 120px; }
    </style>
</head>
<body>

<header class="header">
    <div class="logo">
        <i class="fas fa-cog"></i>
        Employee Setup
    </div>
    <nav class="nav-links">
        <a href="index.php"><i class="fas fa-arrow-left"></i> Dashboard</a>
        <a href="mock_attendance.php"><i class="fas fa-plus"></i> Mock Entry</a>
        <a href="clear_db.php"><i class="fas fa-trash"></i> Clear DB</a>
        <a href="index.php?logout"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </nav>
</header>

<div class="main-content">
    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-filter"></i> Filter by Site</div>
        </div>
        <form method="GET" class="filters">
            <div class="form-group">
                <label class="form-label">Site ID</label>
                <input type="text" name="site_id" class="form-input" list="siteIdList" value="<?= htmlspecialchars($siteIdFilter) ?>" placeholder="All Sites">
                <datalist id="siteIdList">
                    <option value="">All Sites</option>
                    <?php foreach ($siteIds as $site): ?>
                        <option value="<?= htmlspecialchars($site) ?>"><?= htmlspecialchars($site) ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <button type="submit" class="btn btn-primary">Apply</button>
            <a href="setup.php" class="btn btn-outline">Reset</a>
        </form>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-clock"></i> Shift Time Management</div>
        </div>
        <div id="shift-time-message" class="message"></div>
        <?php if(!$selectedSiteForShift): ?>
            <div style="text-align:center; padding:2rem; color:var(--gray-500);">No sites available.</div>
        <?php else: ?>
            <div style="margin-bottom: 1.5rem; font-size: 0.9rem; font-weight: 600; color: var(--primary);">
                Managing shifts for: <?= htmlspecialchars($selectedSiteForShift) ?>
            </div>
            <div class="table-container">
                <table>
                    <thead>
                        <tr><th>Shift</th><th>Start Time</th><th>End Time</th><th>Grace Period (mins)</th></tr>
                    </thead>
                    <tbody>
                        <?php 
                        $siteShifts = $shiftTimes[$selectedSiteForShift] ?? $defaultShifts;
                        foreach (['shift1', 'shift2', 'shift3'] as $shift):
                            $times = $siteShifts[$shift] ?? $defaultShifts[$shift];
                        ?>
                        <tr>
                            <td><strong><?= ucfirst($shift) ?></strong></td>
                            <td><input type="time" id="<?= $selectedSiteForShift ?>-<?= $shift ?>-start" value="<?= substr($times['start_time'], 0, 5) ?>"></td>
                            <td><input type="time" id="<?= $selectedSiteForShift ?>-<?= $shift ?>-end" value="<?= substr($times['end_time'], 0, 5) ?>"></td>
                            <td><input type="number" id="<?= $selectedSiteForShift ?>-<?= $shift ?>-grace" value="<?= $times['grace_period'] ?>" min="0" step="1"></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button onclick="saveShiftTimes('<?= $selectedSiteForShift ?>')" class="btn btn-success" style="margin-top:1.5rem;"><i class="fas fa-save"></i> Save Shift Times</button>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-calendar-alt"></i> Holiday Management</div>
        </div>
        <div id="holiday-message" class="message"></div>
        <?php if(!$selectedSiteForShift): ?>
            <div style="text-align:center; padding:2rem; color:var(--gray-500);">No sites available.</div>
        <?php else: ?>
            <div style="margin-bottom: 1.5rem; font-size: 0.9rem; font-weight: 600; color: var(--primary);">
                Managing holidays for: <?= htmlspecialchars($selectedSiteForShift) ?>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 2rem;">
                <!-- Calendar View -->
                <div>
                    <div class="calendar-nav">
                        <button onclick="changeMonth(-1)"><i class="fas fa-chevron-left"></i></button>
                        <div style="font-weight: 700; font-size: 1.1rem;" id="current-month-year"></div>
                        <button onclick="changeMonth(1)"><i class="fas fa-chevron-right"></i></button>
                        <div style="margin-left: auto;">
                            <select id="holiday-year-select" class="form-input" onchange="changeYear(this.value)">
                                <?php for ($y = date('Y') - 2; $y <= date('Y') + 2; $y++): ?>
                                    <option value="<?= $y ?>" <?= $y == date('Y') ? 'selected' : '' ?>><?= $y ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    </div>
                    <div class="calendar-container" id="calendar-container"></div>
                </div>

                <!-- Holiday Details & List -->
                <div>
                    <div id="holiday-form" style="margin-bottom: 1.5rem; display: none;">
                        <h4 style="margin-bottom: 1rem;">Add/Edit Holiday</h4>
                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label class="form-label">Holiday Date</label>
                            <input type="date" id="holiday-date-input" class="form-input" readonly>
                        </div>
                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label class="form-label">Holiday Type</label>
                            <select id="holiday-type-input" class="form-input">
                                <option value="national">National Holiday</option>
                                <option value="public">Public Holiday</option>
                                <option value="festive">Festive Holiday</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label class="form-label">Holiday Name</label>
                            <input type="text" id="holiday-name-input" class="form-input" placeholder="e.g., Republic Day">
                        </div>
                        <div style="display: flex; gap: 0.5rem;">
                            <button onclick="saveHoliday('<?= $selectedSiteForShift ?>')" class="btn btn-success"><i class="fas fa-save"></i> Save</button>
                            <button onclick="deleteHoliday('<?= $selectedSiteForShift ?>')" class="btn btn-outline" id="delete-holiday-btn" style="display: none;"><i class="fas fa-trash"></i> Delete</button>
                            <button onclick="cancelHolidayForm()" class="btn btn-outline"><i class="fas fa-times"></i> Cancel</button>
                        </div>
                    </div>
                    <div>
                        <h4 style="margin-bottom: 1rem;">Holidays for Selected Year</h4>
                        <div class="holiday-list" id="holiday-list"></div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-users-cog"></i> Employee Settings</div>
        </div>
        <div id="message" class="message"></div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Emp ID</th>
                        <th>Name</th>
                        <th>Site</th>
                        <th>Shifts</th>
                        <th>Overtime</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($employees as $e): 
                        $currShifts = json_decode($e['shift'] ?? '["shift1"]', true);
                        if (!is_array($currShifts)) $currShifts = [$e['shift'] ?? 'shift1'];
                    ?>
                    <tr>
                        <td><?= htmlspecialchars($e['employee_id']) ?></td>
                        <td><strong><?= htmlspecialchars($e['name']) ?></strong></td>
                        <td><?= htmlspecialchars($e['site_id'] ?? 'SITE001') ?></td>
                        <td>
                            <div class="shift-group">
                                <?php foreach(['shift1', 'shift2', 'shift3'] as $s): ?>
                                <label class="shift-badge">
                                    <input type="checkbox" class="shift-check" data-emp="<?= $e['employee_id'] ?>" value="<?= $s ?>" <?= in_array($s, $currShifts) ? 'checked' : '' ?>>
                                    <?= substr($s, -1) ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </td>
                        <td>
                            <input type="checkbox" id="ot_<?= $e['employee_id'] ?>" <?= ($e['overtime'] == 1) ? 'checked' : '' ?>>
                        </td>
                        <td>
                            <button onclick="saveSettings('<?= $e['employee_id'] ?>')" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Save</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
async function showMsg(id, text, type) {
    const el = document.getElementById(id);
    el.textContent = text;
    el.className = `message message-${type}`;
    el.style.display = 'block';
    setTimeout(() => el.style.display = 'none', 3000);
}

async function saveSettings(eid) {
    const checks = document.querySelectorAll(`.shift-check[data-emp="${eid}"]:checked`);
    const shifts = Array.from(checks).map(c => c.value);
    const ot = document.getElementById(`ot_${eid}`).checked ? 1 : 0;
    
    const body = new URLSearchParams({ save_settings: 1, employee_id: eid, overtime: ot });
    shifts.forEach((s, i) => body.append(`shifts[${i}]`, s));
    
    const res = await fetch('', { method: 'POST', body });
    const data = await res.json();
    showMsg('message', data.message, data.status);
}

async function saveShiftTimes(sid) {
    const body = new URLSearchParams({ save_shift_times: 1, site_id: sid });
    ['shift1', 'shift2', 'shift3'].forEach(s => {
        body.append(`${s}_start`, document.getElementById(`${sid}-${s}-start`).value + ':00');
        body.append(`${s}_end`, document.getElementById(`${sid}-${s}-end`).value + ':00');
        body.append(`${s}_grace`, document.getElementById(`${sid}-${s}-grace`).value);
    });
    
    const res = await fetch('', { method: 'POST', body });
    const data = await res.json();
    showMsg('shift-time-message', data.message, data.status);
}

// Holiday Management
<?php if($selectedSiteForShift): ?>
let currentYear = <?= date('Y') ?>;
let currentMonth = <?= date('m') - 1 ?>;
let holidays = [];
let selectedDate = null;

const monthNames = ["January", "February", "March", "April", "May", "June", 
                    "July", "August", "September", "October", "November", "December"];
const dayNames = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];

async function initHolidays() {
    await fetchHolidays();
    renderCalendar();
}

async function fetchHolidays() {
    // Create a clean URL without conflicting parameters
    const url = new URL(window.location.href);
    url.search = ''; // Clear all existing search params
    url.searchParams.set('get_holidays', '1');
    url.searchParams.set('site_id', '<?= $selectedSiteForShift ?>');
    url.searchParams.set('year', currentYear.toString());
    
    const res = await fetch(url);
    const data = await res.json();
    if (data.status === 'success') {
        holidays = data.holidays;
        renderHolidayList();
    }
}

function renderCalendar() {
    const container = document.getElementById('calendar-container');
    const monthYearEl = document.getElementById('current-month-year');
    
    monthYearEl.textContent = `${monthNames[currentMonth]} ${currentYear}`;
    
    const firstDay = new Date(currentYear, currentMonth, 1).getDay();
    const daysInMonth = new Date(currentYear, currentMonth + 1, 0).getDate();
    const today = new Date();
    
    let html = '';
    
    // Day headers
    dayNames.forEach(day => {
        html += `<div class="calendar-day-header" style="text-align:center; padding:0.5rem;">${day}</div>`;
    });
    
    // Empty cells before first day
    for (let i = 0; i < firstDay; i++) {
        html += `<div class="calendar-day" style="opacity:0.3; cursor:default;"></div>`;
    }
    
    // Days of month
    for (let day = 1; day <= daysInMonth; day++) {
        const dateStr = `${currentYear}-${String(currentMonth + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
        const holiday = holidays.find(h => h.holiday_date === dateStr);
        const isToday = today.getFullYear() === currentYear && today.getMonth() === currentMonth && today.getDate() === day;
        
        let classes = 'calendar-day';
        if (isToday) classes += ' today';
        if (holiday) classes += ` holiday-${holiday.holiday_type}`;
        
        let holidayBadge = '';
        if (holiday) {
            const typeName = holiday.holiday_type.charAt(0).toUpperCase() + holiday.holiday_type.slice(1);
            holidayBadge = `<div class="holiday-type-badge ${holiday.holiday_type}">${typeName}</div>`;
        }
        
        html += `<div class="${classes}" onclick="selectDate('${dateStr}')">
                    <div class="calendar-day-number">${day}</div>
                    ${holidayBadge}
                </div>`;
    }
    
    container.innerHTML = html;
}

function selectDate(dateStr) {
    selectedDate = dateStr;
    const holiday = holidays.find(h => h.holiday_date === dateStr);
    
    document.getElementById('holiday-form').style.display = 'block';
    document.getElementById('holiday-date-input').value = dateStr;
    
    if (holiday) {
        document.getElementById('holiday-type-input').value = holiday.holiday_type;
        document.getElementById('holiday-name-input').value = holiday.holiday_name || '';
        document.getElementById('delete-holiday-btn').style.display = 'inline-flex';
    } else {
        document.getElementById('holiday-type-input').value = 'national';
        document.getElementById('holiday-name-input').value = '';
        document.getElementById('delete-holiday-btn').style.display = 'none';
    }
}

function cancelHolidayForm() {
    selectedDate = null;
    document.getElementById('holiday-form').style.display = 'none';
}

async function saveHoliday(sid) {
    if (!selectedDate) return;
    
    // Create clean URL
    const url = new URL(window.location.href);
    url.search = '';
    
    const body = new URLSearchParams({
        save_holiday: 1,
        site_id: sid,
        holiday_date: document.getElementById('holiday-date-input').value,
        holiday_type: document.getElementById('holiday-type-input').value,
        holiday_name: document.getElementById('holiday-name-input').value
    });
    
    const res = await fetch(url, { method: 'POST', body });
    const data = await res.json();
    showMsg('holiday-message', data.message, data.status);
    
    await fetchHolidays();
    renderCalendar();
    cancelHolidayForm();
}

async function deleteHoliday(sid) {
    if (!selectedDate) return;
    if (!confirm('Are you sure you want to delete this holiday?')) return;
    
    // Create clean URL
    const url = new URL(window.location.href);
    url.search = '';
    
    const body = new URLSearchParams({
        delete_holiday: 1,
        site_id: sid,
        holiday_date: selectedDate
    });
    
    const res = await fetch(url, { method: 'POST', body });
    const data = await res.json();
    showMsg('holiday-message', data.message, data.status);
    
    await fetchHolidays();
    renderCalendar();
    cancelHolidayForm();
}

function changeMonth(delta) {
    currentMonth += delta;
    if (currentMonth > 11) {
        currentMonth = 0;
        currentYear++;
    } else if (currentMonth < 0) {
        currentMonth = 11;
        currentYear--;
    }
    document.getElementById('holiday-year-select').value = currentYear;
    fetchHolidays().then(renderCalendar);
}

function changeYear(year) {
    currentYear = parseInt(year);
    fetchHolidays().then(renderCalendar);
}

function renderHolidayList() {
    const listEl = document.getElementById('holiday-list');
    if (holidays.length === 0) {
        listEl.innerHTML = '<div style="color:var(--gray-500); text-align:center; padding:2rem;">No holidays set for this year.</div>';
        return;
    }
    
    let html = '';
    holidays.forEach(h => {
        const date = new Date(h.holiday_date);
        const formattedDate = date.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
        const typeName = h.holiday_type.charAt(0).toUpperCase() + h.holiday_type.slice(1);
        html += `<div class="holiday-item">
                    <div>
                        <div style="font-weight:600;">${h.holiday_name || typeName + ' Holiday'}</div>
                        <div style="font-size:0.8rem; color:var(--gray-500);">${formattedDate}</div>
                    </div>
                    <div class="holiday-type-badge ${h.holiday_type}">${typeName}</div>
                </div>`;
    });
    listEl.innerHTML = html;
}

// Initialize on page load
initHolidays();
<?php endif; ?>
</script>
</body>
</html>
