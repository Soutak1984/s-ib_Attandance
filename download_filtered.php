<?php
date_default_timezone_set('Asia/Kolkata');
// ================= HELPER FUNCTIONS =================
function isTimeInShiftWithGrace($time, $shiftStart, $shiftEnd, $gracePeriod = 0) {
    $shiftStartWithGrace = date('H:i:s', strtotime($shiftStart) - $gracePeriod * 60);
    
    if ($shiftStart > $shiftEnd) {
        // Overnight shift: includes end time (inclusive)
        return $time >= $shiftStartWithGrace || $time <= $shiftEnd;
    } else {
        // Same day shift
        return $time >= $shiftStartWithGrace && $time <= $shiftEnd;
    }
}

function findMatchingShift($time, $allowedShifts, $siteShifts) {
    $matchingShifts = [];
    foreach ($allowedShifts as $shiftName) {
        if (isset($siteShifts[$shiftName])) {
            $shift = $siteShifts[$shiftName];
            $grace = $shift['grace_period'] ?? 15;
            if (isTimeInShiftWithGrace($time, $shift['start'], $shift['end'], $grace)) {
                $matchingShifts[] = [
                    'name' => $shiftName,
                    'start' => $shift['start'],
                    'end' => $shift['end'],
                    'grace_period' => $grace
                ];
            }
        }
    }
    
    if (empty($matchingShifts)) {
        return null;
    }
    
    // Find shift with closest start time to the login time
    $closestShift = null;
    $minDiff = PHP_INT_MAX;
    foreach ($matchingShifts as $shift) {
        $diff = abs(strtotime($time) - strtotime($shift['start']));
        if ($diff < $minDiff) {
            $minDiff = $diff;
            $closestShift = $shift;
        }
    }
    
    return $closestShift;
}

function getTimeDifferenceMinutes($startTime, $endTime) {
    $start = strtotime($startTime);
    $end = strtotime($endTime);
    if ($end < $start) {
        $end += 86400; // Add one day
    }
    return ($end - $start) / 60;
}

function formatDuration($totalMinutes) {
    $hours = floor($totalMinutes / 60);
    $minutes = $totalMinutes % 60;
    if ($hours > 0 && $minutes > 0) {
        return $hours . 'h ' . $minutes . 'm';
    } elseif ($hours > 0) {
        return $hours . 'h';
    } else {
        return $minutes . 'm';
    }
}

// ================= DB CONFIG =================
define('DB_HOST', 'localhost');
define('DB_NAME', 'u999069095_attendance_db');
define('DB_USER', 'u999069095_sib_admin');
define('DB_PASS', 'BnZ@200096');

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Error");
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

$dateFrom   = $_GET['date_from'] ?? date("Y-m-d");
$dateTo     = $_GET['date_to'] ?? date("Y-m-d");
$siteId     = $_GET['site_id'] ?? '';
$employeeName = $_GET['name'] ?? '';

// Get all employees
$employees = $pdo->query("SELECT * FROM employees ORDER BY name ASC")->fetchAll();
$employeeLookup = [];
foreach ($employees as $e) {
    $employeeLookup[$e['finger_id']] = $e;
}

// Fetch all shift times history
$shiftTimesHistoryResult = $pdo->query("SELECT * FROM shift_times_history ORDER BY site_id, shift_name, effective_from DESC")->fetchAll();
$shiftTimesHistoryBySiteShift = [];
foreach ($shiftTimesHistoryResult as $st) {
    if (!isset($shiftTimesHistoryBySiteShift[$st['site_id']])) {
        $shiftTimesHistoryBySiteShift[$st['site_id']] = [];
    }
    if (!isset($shiftTimesHistoryBySiteShift[$st['site_id']][$st['shift_name']])) {
        $shiftTimesHistoryBySiteShift[$st['site_id']][$st['shift_name']] = [];
    }
    $shiftTimesHistoryBySiteShift[$st['site_id']][$st['shift_name']][] = [
        'start' => $st['start_time'],
        'end' => $st['end_time'],
        'grace_period' => $st['grace_period'] ?? 15,
        'effective_from' => $st['effective_from']
    ];
}

// Default shift times if not set
$defaultShifts = [
    'shift1' => ['start' => '08:00:00', 'end' => '16:00:00', 'grace_period' => 15],
    'shift2' => ['start' => '16:00:00', 'end' => '24:00:00', 'grace_period' => 15],
    'shift3' => ['start' => '00:00:00', 'end' => '08:00:00', 'grace_period' => 15]
];

// Helper function to get shift times for a site, shift name, and datetime
function getShiftForDateTimeDownload($siteId, $shiftName, $attendanceDateTime, $shiftHistory, $defaultShifts) {
    if (!isset($shiftHistory[$siteId]) || !isset($shiftHistory[$siteId][$shiftName])) {
        return $defaultShifts[$shiftName] ?? null;
    }
    foreach ($shiftHistory[$siteId][$shiftName] as $shift) {
        if (strtotime($shift['effective_from']) <= strtotime($attendanceDateTime)) {
            return $shift;
        }
    }
    return $defaultShifts[$shiftName] ?? null;
}

$sql = "
    SELECT a.date, a.time, a.site_id, a.finger_id, a.employee_id, 
           e.name as emp_name, e.department, e.designation,
           e.site_id as emp_site_id,
           (SELECT sh.shift 
            FROM employee_settings_history sh 
            WHERE sh.finger_id = a.finger_id 
              AND sh.effective_from <= CONCAT(a.date, ' ', a.time)
            ORDER BY sh.effective_from DESC 
            LIMIT 1) as emp_shift,
           (SELECT sh.overtime 
            FROM employee_settings_history sh 
            WHERE sh.finger_id = a.finger_id 
              AND sh.effective_from <= CONCAT(a.date, ' ', a.time)
            ORDER BY sh.effective_from DESC 
            LIMIT 1) as emp_overtime
    FROM attendance a 
    LEFT JOIN employees e ON a.finger_id = e.finger_id 
    WHERE a.date BETWEEN ? AND ?
";
$params = [$dateFrom, $dateTo];

if (!empty($siteId)) {
    $sql .= " AND a.site_id = ?";
    $params[] = $siteId;
}
if (!empty($employeeName)) {
    $sql .= " AND e.name LIKE ?";
    $params[] = "%$employeeName%";
}

$sql .= " ORDER BY a.date DESC, a.time DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$recordsRaw = $stmt->fetchAll();

// Group records by employee
$groupedByEmployee = [];
foreach ($recordsRaw as $row) {
    if (!isset($groupedByEmployee[$row['finger_id']])) {
        $groupedByEmployee[$row['finger_id']] = [];
    }
    $groupedByEmployee[$row['finger_id']][] = $row;
}

// Process records to determine status and login/logout
$records = [];
foreach ($groupedByEmployee as $fingerId => $employeeEntries) {
    // Sort group by date and time ascending
    usort($employeeEntries, function($a, $b) {
        $dateTimeA = strtotime($a['date'] . ' ' . $a['time']);
        $dateTimeB = strtotime($b['date'] . ' ' . $b['time']);
        return $dateTimeA - $dateTimeB;
    });
    
    $isLoggedIn = false;
    $loginShift = null;
    $loginOvertimeAllowed = false;
    foreach ($employeeEntries as $index => $row) {
        $status = 'Ontime';
        $isAutoLogout = false;
        $entryType = $isLoggedIn ? 'Logout' : 'Login';
        $matchedShift = '';
        $overtimeDuration = '';
        $attendanceDateTime = $row['date'] . ' ' . $row['time'];
        
        if (isset($row['emp_shift'])) {
            $empSiteId = $row['emp_site_id'] ?? 'SITE001';
            
            // Get employee's allowed shifts
            $allowedShifts = json_decode($row['emp_shift'] ?? '["shift1"]', true);
            if (!is_array($allowedShifts)) {
                $allowedShifts = [$row['emp_shift'] ?? 'shift1'];
            }
            
            // Get shift times for this site at the time of attendance
            $siteShifts = [];
            foreach ($allowedShifts as $shiftName) {
                $siteShifts[$shiftName] = getShiftForDateTimeDownload($empSiteId, $shiftName, $attendanceDateTime, $shiftTimesHistoryBySiteShift, $defaultShifts);
            }
            
            $attendanceTime = $row['time'];
            
            if ($entryType === 'Login') {
                // For login, find the matching shift
                $loginShift = findMatchingShift($attendanceTime, $allowedShifts, $siteShifts);
                $loginOvertimeAllowed = (isset($row['emp_overtime']) && (int)$row['emp_overtime'] === 1);
                if ($loginShift) {
                    $matchedShift = ucfirst($loginShift['name']);
                    // Calculate the latest allowed time (shift start + grace period)
                    $shiftStartWithGrace = date('H:i:s', strtotime($loginShift['start']) + $loginShift['grace_period'] * 60);
                    if ($attendanceTime > $shiftStartWithGrace) {
                        $status = 'Late';
                    }
                } else {
                    if ($loginOvertimeAllowed) {
                        $status = 'Overtime';
                        $matchedShift = 'Overtime';
                    } else {
                        $status = 'Outside Shift';
                        $matchedShift = 'N/A';
                    }
                }
                $isLoggedIn = true;
            } else {
                // For logout, check against the login's shift
                if ($loginShift) {
                    $matchedShift = ucfirst($loginShift['name']);
                    // Check if logout is after shift end
                    if (isTimeInShiftWithGrace($attendanceTime, $loginShift['start'], $loginShift['end'], 0)) { // No grace for logout
                        if ($attendanceTime < $loginShift['end']) {
                            $status = 'Early Exit';
                        }
                    } else {
                        // Logout is after shift end - check overtime (use login's overtime allowed setting)
                        if ($loginOvertimeAllowed) {
                            $status = 'Overtime';
                            $matchedShift = 'Overtime';
                            // Calculate overtime duration: shift end to logout time
                            $overtimeMinutes = getTimeDifferenceMinutes($loginShift['end'], $attendanceTime);
                            $overtimeDuration = formatDuration($overtimeMinutes);
                        } else {
                            $status = 'Outside Shift';
                            $matchedShift = 'N/A';
                        }
                    }
                } else {
                    // No login shift - check normal matching
                    $matchingShift = findMatchingShift($attendanceTime, $allowedShifts, $siteShifts);
                    $overtimeAllowed = (isset($row['emp_overtime']) && (int)$row['emp_overtime'] === 1);
                    if ($matchingShift) {
                        $matchedShift = ucfirst($matchingShift['name']);
                    } else {
                        if ($overtimeAllowed) {
                            $status = 'Overtime';
                            $matchedShift = 'Overtime';
                        } else {
                            $status = 'Outside Shift';
                            $matchedShift = 'N/A';
                        }
                    }
                }
                $isLoggedIn = false;
            }
        }
        
        $row['status'] = $status;
        $row['entry_type'] = $entryType;
        $row['is_auto_logout'] = $isAutoLogout;
        $row['matched_shift'] = $matchedShift;
        $row['overtime_duration'] = $overtimeDuration;
        $records[] = $row;
    }
}

// Sort final records by Employee ID ascending, then by Date ascending, then by Time ascending
usort($records, function($a, $b) {
    // First sort by Employee ID
    if ($a['employee_id'] !== $b['employee_id']) {
        return strcmp($a['employee_id'], $b['employee_id']);
    }
    // Then by Date
    if ($a['date'] !== $b['date']) {
        return strcmp($a['date'], $b['date']);
    }
    // Then by Time
    return strcmp($a['time'], $b['time']);
});

header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="attendance_filtered_' . date('Y-m-d') . '.csv"');

$output = fopen('php://output', 'w');
fputcsv($output, ['Date', 'Time', 'Site ID', 'Finger ID', 'Employee ID', 'Name', 'Department', 'Designation', 'Entry Type', 'Shift', 'Status', 'Overtime']);

foreach ($records as $row) {
    fputcsv($output, [
        $row['date'],
        $row['time'],
        $row['site_id'],
        $row['finger_id'],
        $row['employee_id'],
        $row['emp_name'],
        $row['department'],
        $row['designation'],
        $row['entry_type'] ?? '',
        $row['matched_shift'] ?? 'N/A',
        $row['status'],
        $row['overtime_duration'] ?? ''
    ]);
}
fclose($output);
exit;
