<?php
session_start();

include 'config.php';   // Load current password

// ================= DB CONFIG =================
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

// ================= LOGIN =================
if (isset($_POST['login'])) {
    if ($_POST['username'] === $ADMIN_USER && $_POST['password'] === $ADMIN_PASS) {
        $_SESSION['logged_in'] = true;
        $_SESSION['username'] = $ADMIN_USER;
    } else {
        $error = "Invalid credentials!";
    }
}

if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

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

// ================= EMPLOYEE REPORT HANDLER =================
if (isset($_GET['get_employee_report']) && isset($_SESSION['logged_in'])) {
    define('DB_HOST', 'localhost');
    define('DB_NAME', 'u999069095_attendance_db');
    define('DB_USER', 'u999069095_sib_admin');
    define('DB_PASS', 'BnZ@200096');
    
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'DB error']);
        exit;
    }
    
    $fingerId = $_GET['finger_id'] ?? '';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';

    // Fetch employee's leave settings
    $leaveSettings = [];
    $stmtLeave = $pdo->prepare("SELECT * FROM employee_leave_settings WHERE finger_id = ? AND ((start_date <= ? AND end_date >= ?) OR (start_date <= ? AND end_date >= ?))");
    $stmtLeave->execute([$fingerId, $dateTo, $dateFrom, $dateFrom, $dateTo]);
    while ($row = $stmtLeave->fetch(PDO::FETCH_ASSOC)) {
        $leaveSettings[] = $row;
    }

    // Fetch employee's week off settings
    $weekOffSettings = [];
    $stmtWeekOff = $pdo->prepare("SELECT * FROM employee_week_off_settings WHERE finger_id = ? AND effective_from <= ? ORDER BY effective_from DESC");
    $stmtWeekOff->execute([$fingerId, $dateTo]);
    $weekOffRaw = $stmtWeekOff->fetchAll(PDO::FETCH_ASSOC);

    // Process week off settings to get the most recent for each day
    $processedWeekOff = [];
    foreach ($weekOffRaw as $wo) {
        if (!isset($processedWeekOff[$wo['day_of_week']]) || $wo['effective_from'] > $processedWeekOff[$wo['day_of_week']]['effective_from']) {
            $processedWeekOff[$wo['day_of_week']] = $wo;
        }
    }
    $weekOffSettings = array_values($processedWeekOff);
    
    // Get shift times history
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
    $defaultShifts = [
        'shift1' => ['start' => '08:00:00', 'end' => '16:00:00', 'grace_period' => 15],
        'shift2' => ['start' => '16:00:00', 'end' => '00:00:00', 'grace_period' => 15],
        'shift3' => ['start' => '00:00:00', 'end' => '08:00:00', 'grace_period' => 15]
    ];
    
    // Helper function to get shift times for a site, shift name, and datetime
    function getShiftForDateTimeReport($siteId, $shiftName, $attendanceDateTime, $shiftHistory, $defaultShifts) {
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
    
    // Get employee's attendance with historical settings
    $sql = "SELECT a.*, 
                   e.name as emp_name, 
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
            WHERE a.finger_id = ? AND a.date BETWEEN ? AND ? 
            ORDER BY a.date ASC, a.time ASC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$fingerId, $dateFrom, $dateTo]);
    $attendanceRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Process attendance to determine status and login/logout
    $processedAttendance = [];
    $isLoggedIn = false;
    $loginShift = null;
    $loginOvertimeAllowed = false;
    // Sort all entries by date and time ascending
    usort($attendanceRaw, function($a, $b) {
        $dateTimeA = strtotime($a['date'] . ' ' . $a['time']);
        $dateTimeB = strtotime($b['date'] . ' ' . $b['time']);
        return $dateTimeA - $dateTimeB;
    });
    
    foreach ($attendanceRaw as $index => $a) {
        $status = 'Ontime';
        $matchedShift = 'N/A';
        $entryType = $isLoggedIn ? 'Logout' : 'Login';
        $overtimeDuration = '';
        $attendanceDateTime = $a['date'] . ' ' . $a['time'];
        $attendanceDate = $a['date'];
        $dayOfWeek = date('l', strtotime($attendanceDate)); // e.g., Monday

        // Check for pre-approved leave
        $isOnLeave = false;
        foreach ($leaveSettings as $leave) {
            if ($attendanceDate >= $leave['start_date'] && $attendanceDate <= $leave['end_date']) {
                $status = 'On Leave';
                $matchedShift = $leave['leave_type'];
                $isOnLeave = true;
                break;
            }
        }

        // Check for week off if not on leave
        $isWeekOff = false;
        if (!$isOnLeave) {
            foreach ($weekOffSettings as $weekOff) {
                if ($dayOfWeek === $weekOff['day_of_week'] && $attendanceDate >= $weekOff['effective_from']) {
                    $status = 'Week Off';
                    $matchedShift = 'N/A';
                    $isWeekOff = true;
                    break;
                }
            }
        }
        
        if (!$isOnLeave && !$isWeekOff) {
            if (isset($a['emp_shift'])) {
                $empSiteId = $a['emp_site_id'] ?? 'SITE001';
                $allowedShifts = json_decode($a['emp_shift'] ?? '["shift1"]', true);
                if (!is_array($allowedShifts)) {
                    $allowedShifts = [$a['emp_shift'] ?? 'shift1'];
                }
                
                // Get shift times for this site at the time of attendance
                $siteShifts = [];
                foreach ($allowedShifts as $shiftName) {
                    $siteShifts[$shiftName] = getShiftForDateTimeReport($empSiteId, $shiftName, $attendanceDateTime, $shiftTimesHistoryBySiteShift, $defaultShifts);
                }
                
                $attendanceTime = $a['time'];
                
                if ($entryType === 'Login') {
                    // For login, find the matching shift
                    $loginShift = findMatchingShift($attendanceTime, $allowedShifts, $siteShifts);
                    $loginOvertimeAllowed = (isset($a['emp_overtime']) && (int)$a['emp_overtime'] === 1);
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
                        }
                    }
                    $isLoggedIn = true;
                } else {
                    // For logout, check against the login's shift
                    if ($loginShift) {
                        $matchedShift = ucfirst($loginShift['name']);
                        // Check if logout is after shift end
                        if (isTimeInShiftWithGrace($attendanceTime, $loginShift['start'], $loginShift['end'], 0)) {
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
                        $overtimeAllowed = (isset($a['emp_overtime']) && (int)$a['emp_overtime'] === 1);
                        if ($matchingShift) {
                            $matchedShift = ucfirst($matchingShift['name']);
                        } else {
                            if ($overtimeAllowed) {
                                $status = 'Overtime';
                                $matchedShift = 'Overtime';
                            } else {
                                $status = 'Outside Shift';
                            }
                        }
                    }
                    $isLoggedIn = false;
                }
            }
        }
        
        $a['status'] = $status;
        $a['entry_type'] = $entryType;
        $a['matched_shift'] = $matchedShift;
        $a['overtime_duration'] = $overtimeDuration;
        $processedAttendance[] = $a;
    }
    
    // Process data for daily duty hours
    $dailyData = [];
    
    // Group processed attendance by date
    $groupedByDate = [];
    foreach ($processedAttendance as $a) {
        if (!isset($groupedByDate[$a['date']])) {
            $groupedByDate[$a['date']] = [];
        }
        $groupedByDate[$a['date']][] = $a;
    }
    
    // Calculate duty hours per day
    foreach ($groupedByDate as $date => $entries) {
        $totalMinutes = 0;
        $isDayOff = false;
        // Check if the entire day is a leave or week off
        if (!empty($entries) && ($entries[0]['status'] === 'On Leave' || $entries[0]['status'] === 'Week Off')) {
            $isDayOff = true;
        }

        if (!$isDayOff) {
            for ($i = 0; $i < count($entries); $i += 2) {
                if (isset($entries[$i]) && isset($entries[$i+1])) {
                    $login = $entries[$i];
                    $logout = $entries[$i+1];
                    
                    $loginTime = strtotime($login['time']);
                    $logoutTime = strtotime($logout['time']);
                    
                    $diffMinutes = ($logoutTime - $loginTime) / 60;
                    if ($diffMinutes > 0) {
                        $totalMinutes += $diffMinutes;
                    } else {
                        $totalMinutes += 12 * 60; // Overnight approx
                    }
                }
            }
        }
        
        $dutyHours = $totalMinutes / 60;
        $dailyData[] = [
            'date' => $date,
            'duty_hours' => round($dutyHours, 2),
            'status' => $isDayOff ? $entries[0]['status'] : 'Present' // Add status for daily data
        ];
    }
    
    header('Content-Type: application/json');
    echo json_encode([
        'daily_data' => $dailyData,
        'attendance' => $processedAttendance
    ]);
    exit;
}

if (!isset($_SESSION['logged_in'])) {
    include 'login.php';
    exit;
}

// ================= CHANGE PASSWORD =================
if (isset($_POST['change_password'])) {
    $old = $_POST['old_password'];
    $new = $_POST['new_password'];
    $confirm = $_POST['confirm_password'];

    if ($old === $ADMIN_PASS && $new === $confirm && strlen($new) >= 6) {
        // Save new password to config.php
        $newConfig = "<?php\n";
        $newConfig .= "\$ADMIN_USER = 'admin';\n";
        $newConfig .= "\$ADMIN_PASS = '" . addslashes($new) . "';\n";
        $newConfig .= "?>";

        file_put_contents('config.php', $newConfig);

        echo json_encode(['status' => 'success', 'message' => 'Password changed successfully!']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Old password incorrect or new passwords do not match.']);
    }
    exit;
}

// ================= EMPLOYEE LEAVE SETTINGS =================
if (isset($_GET['get_leave_settings']) && isset($_SESSION['logged_in'])) {
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'DB error']);
        exit;
    }
    $fingerId = $_GET['finger_id'] ?? '';
    $stmt = $pdo->prepare("SELECT * FROM employee_leave_settings WHERE finger_id = ? ORDER BY start_date DESC");
    $stmt->execute([$fingerId]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

if (isset($_POST['save_leave_settings']) && isset($_SESSION['logged_in'])) {
    error_log("Received save_leave_settings request: " . print_r($_POST, true));
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        $response = ['status' => 'error', 'message' => 'DB error: ' . $e->getMessage()];
        error_log("DB error in save_leave_settings: " . $e->getMessage());
        echo json_encode($response);
        exit;
    }
    $fingerId = $_POST['finger_id'] ?? '';
    $leaveType = $_POST['leave_type'] ?? '';
    $startDate = $_POST['start_date'] ?? '';
    $endDate = $_POST['end_date'] ?? '';

    // Server-side validation for past dates
    $today = date('Y-m-d');
    if ($startDate < $today || $endDate < $today) {
        $response = ['status' => 'error', 'message' => 'Leave dates cannot be in the past.'];
        error_log("Attempt to save past leave dates for finger_id: $fingerId");
        echo json_encode($response);
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO employee_leave_settings (finger_id, leave_type, start_date, end_date) VALUES (?, ?, ?, ?)");
    if ($stmt->execute([$fingerId, $leaveType, $startDate, $endDate])) {
        $response = ['status' => 'success', 'message' => 'Leave setting saved.'];
        error_log("Leave setting saved successfully for finger_id: $fingerId");
    } else {
        $response = ['status' => 'error', 'message' => 'Failed to save leave setting.'];
        error_log("Failed to save leave setting for finger_id: $fingerId");
    }
    echo json_encode($response);
    exit;
}

if (isset($_POST['delete_leave_setting']) && isset($_SESSION['logged_in'])) {
    error_log("Received delete_leave_setting request: " . print_r($_POST, true));
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        $response = ['status' => 'error', 'message' => 'DB error: ' . $e->getMessage()];
        error_log("DB error in delete_leave_setting: " . $e->getMessage());
        echo json_encode($response);
        exit;
    }
    $id = $_POST['id'] ?? 0;
    
    // First fetch the leave setting to check dates
    $stmtFetch = $pdo->prepare("SELECT * FROM employee_leave_settings WHERE id = ?");
    $stmtFetch->execute([$id]);
    $leaveSetting = $stmtFetch->fetch(PDO::FETCH_ASSOC);
    
    if (!$leaveSetting) {
        $response = ['status' => 'error', 'message' => 'Leave setting not found.'];
        echo json_encode($response);
        exit;
    }
    
    $today = date('Y-m-d');
    if ($leaveSetting['end_date'] < $today) {
        $response = ['status' => 'error', 'message' => 'Cannot delete leave setting that is in the past.'];
        error_log("Attempt to delete past leave setting for ID: $id");
        echo json_encode($response);
        exit;
    }
    
    $stmt = $pdo->prepare("DELETE FROM employee_leave_settings WHERE id = ?");
    if ($stmt->execute([$id])) {
        $response = ['status' => 'success', 'message' => 'Leave setting deleted.'];
        error_log("Leave setting deleted successfully for ID: $id");
    } else {
        $response = ['status' => 'error', 'message' => 'Failed to delete leave setting.'];
        error_log("Failed to delete leave setting for ID: $id");
    }
    echo json_encode($response);
    exit;
}

// ================= EMPLOYEE WEEK OFF SETTINGS =================
if (isset($_GET['get_week_off_settings']) && isset($_SESSION['logged_in'])) {
    error_log("Received get_week_off_settings request for finger_id: " . ($_GET['finger_id'] ?? 'N/A'));
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        header('Content-Type: application/json');
        $response = ['error' => 'DB error: ' . $e->getMessage()];
        error_log("DB error in get_week_off_settings: " . $e->getMessage());
        echo json_encode($response);
        exit;
    }
    $fingerId = $_GET['finger_id'] ?? '';
    $stmt = $pdo->prepare("SELECT * FROM employee_week_off_settings WHERE finger_id = ? ORDER BY effective_from DESC");
    $stmt->execute([$fingerId]);
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
    error_log("Fetched week off settings for finger_id $fingerId: " . count($result) . " records.");
    echo json_encode($result);
    exit;
}

if (isset($_POST['save_week_off_settings']) && isset($_SESSION['logged_in'])) {
    error_log("Received save_week_off_settings request: " . print_r($_POST, true));
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        $response = ['status' => 'error', 'message' => 'DB error: ' . $e->getMessage()];
        error_log("DB error in save_week_off_settings: " . $e->getMessage());
        echo json_encode($response);
        exit;
    }
    $fingerId = $_POST['finger_id'] ?? '';
    $dayOfWeek = $_POST['day_of_week'] ?? '';
    $effectiveFrom = $_POST['effective_from'] ?? '';

    $stmt = $pdo->prepare("INSERT INTO employee_week_off_settings (finger_id, day_of_week, effective_from) VALUES (?, ?, ?)");
    if ($stmt->execute([$fingerId, $dayOfWeek, $effectiveFrom])) {
        $response = ['status' => 'success', 'message' => 'Week off setting saved.'];
        error_log("Week off setting saved successfully for finger_id: $fingerId");
    } else {
        $response = ['status' => 'error', 'message' => 'Failed to save week off setting.'];
        error_log("Failed to save week off setting for finger_id: $fingerId");
    }
    echo json_encode($response);
    exit;
}

if (isset($_POST['delete_week_off_setting']) && isset($_SESSION['logged_in'])) {
    error_log("Received delete_week_off_setting request: " . print_r($_POST, true));
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        $response = ['status' => 'error', 'message' => 'DB error: ' . $e->getMessage()];
        error_log("DB error in delete_week_off_setting: " . $e->getMessage());
        echo json_encode($response);
        exit;
    }
    $id = $_POST['id'] ?? 0;
    $stmt = $pdo->prepare("DELETE FROM employee_week_off_settings WHERE id = ?");
    if ($stmt->execute([$id])) {
        $response = ['status' => 'success', 'message' => 'Week off setting deleted.'];
        error_log("Week off setting deleted successfully for ID: $id");
    } else {
        $response = ['status' => 'error', 'message' => 'Failed to delete week off setting.'];
        error_log("Failed to delete week off setting for ID: $id");
    }
    echo json_encode($response);
    exit;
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

// Ensure employee_leave_settings table exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_leave_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        finger_id VARCHAR(50) NOT NULL,
        leave_type VARCHAR(50) NOT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'approved',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_finger_id (finger_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    // Ignore errors if table already exists
}

// Ensure employee_week_off_settings table exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_week_off_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        finger_id VARCHAR(50) NOT NULL,
        day_of_week VARCHAR(10) NOT NULL COMMENT 'e.g., Sunday, Monday',
        effective_from DATE NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_finger_day_effective (finger_id, day_of_week, effective_from)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    // Ignore errors if table already exists
}

// Ensure employees table has site_id column
try {
    $pdo->exec("ALTER TABLE employees ADD COLUMN site_id VARCHAR(50) AFTER designation");
} catch (PDOException $e) {
    // Column already exists, ignore error
}

// Also, let's update existing employees' site_id to match their latest attendance record, if available
try {
    $updateStmt = $pdo->prepare("
        UPDATE employees e
        INNER JOIN (
            SELECT finger_id, site_id
            FROM attendance a1
            WHERE created_at = (
                SELECT MAX(created_at)
                FROM attendance a2
                WHERE a2.finger_id = a1.finger_id
            )
        ) latest_att ON e.finger_id = latest_att.finger_id
        SET e.site_id = latest_att.site_id
        WHERE e.site_id IS NULL OR e.site_id = ''
    ");
    $updateStmt->execute();
} catch (PDOException $e) {
    // Ignore errors
}

// Filters and Data
$dateFrom   = $_GET['date_from'] ?? date("Y-m-d");
$dateTo     = $_GET['date_to']   ?? date("Y-m-d");
$siteId     = $_GET['site_id']   ?? '';
$employeeName = $_GET['name']    ?? '';

$employees = $pdo->query("SELECT * FROM employees ORDER BY name ASC")->fetchAll();

// Get filtered employees for the Employees table display
$filteredEmployees = $employees;
if (!empty($siteId)) {
    $filteredEmployees = array_filter($employees, function($e) use ($siteId) {
        return $e['site_id'] === $siteId;
    });
}

// Create employee lookup array for quick access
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

// Fetch all leave settings for the date range
$allLeaveSettings = [];
$stmtAllLeave = $pdo->prepare("SELECT * FROM employee_leave_settings WHERE (start_date <= ? AND end_date >= ?) OR (start_date <= ? AND end_date >= ?)");
$stmtAllLeave->execute([$dateTo, $dateFrom, $dateFrom, $dateTo]);
while ($row = $stmtAllLeave->fetch(PDO::FETCH_ASSOC)) {
    $allLeaveSettings[] = $row;
}

// Fetch all week off settings for the date range
$allWeekOffSettings = [];
$stmtAllWeekOff = $pdo->prepare("SELECT * FROM employee_week_off_settings WHERE effective_from <= ? ORDER BY effective_from DESC");
$stmtAllWeekOff->execute([$dateTo]);
$allWeekOffRaw = $stmtAllWeekOff->fetchAll(PDO::FETCH_ASSOC);

// Process all week off settings to get the most recent for each employee and day
$processedAllWeekOff = [];
foreach ($allWeekOffRaw as $wo) {
    if (!isset($processedAllWeekOff[$wo['finger_id']])) {
        $processedAllWeekOff[$wo['finger_id']] = [];
    }
    if (!isset($processedAllWeekOff[$wo['finger_id']][$wo['day_of_week']]) || $wo['effective_from'] > $processedAllWeekOff[$wo['finger_id']][$wo['day_of_week']]['effective_from']) {
        $processedAllWeekOff[$wo['finger_id']][$wo['day_of_week']] = $wo;
    }
}

// Default shift times if not set
$defaultShifts = [
    'shift1' => ['start' => '08:00:00', 'end' => '16:00:00', 'grace_period' => 15],
    'shift2' => ['start' => '16:00:00', 'end' => '00:00:00', 'grace_period' => 15],
    'shift3' => ['start' => '00:00:00', 'end' => '08:00:00', 'grace_period' => 15]
];

// Helper function to get shift times for a site, shift name, and datetime
function getShiftForDateTime($siteId, $shiftName, $attendanceDateTime, $shiftHistory, $defaultShifts) {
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

// Get attendance data with employee details and historical settings
$sql = "SELECT a.*, 
               e.name as emp_name, 
               e.employee_id as emp_employee_id,
               e.department as emp_department,
               e.designation as emp_designation,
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
        WHERE a.date BETWEEN ? AND ?";
$params = [$dateFrom, $dateTo];

if (!empty($siteId)) { $sql .= " AND a.site_id = ?"; $params[] = $siteId; }
if (!empty($employeeName)) { $sql .= " AND e.name LIKE ?"; $params[] = "%$employeeName%"; }
$sql .= " ORDER BY a.date DESC, a.time DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$attendanceRaw = $stmt->fetchAll();

// Group attendance by employee
$groupedByEmployee = [];
foreach ($attendanceRaw as $a) {
    if (!isset($groupedByEmployee[$a['finger_id']])) {
        $groupedByEmployee[$a['finger_id']] = [];
    }
    $groupedByEmployee[$a['finger_id']][] = $a;
}

// Process attendance to determine status and login/logout
$attendance = [];
foreach ($groupedByEmployee as $fingerId => $employeeEntries) {
    // Sort all employee entries by date and time ascending
    usort($employeeEntries, function($a, $b) {
        $dateTimeA = strtotime($a['date'] . ' ' . $a['time']);
        $dateTimeB = strtotime($b['date'] . ' ' . $b['time']);
        return $dateTimeA - $dateTimeB;
    });
    
    $isLoggedIn = false;
    $loginShift = null;
    $loginOvertimeAllowed = false;
    foreach ($employeeEntries as $index => $a) {
        $status = 'Ontime';
        $entryType = $isLoggedIn ? 'Logout' : 'Login';
        $matchedShift = '';
        $overtimeDuration = '';
        $attendanceDateTime = $a['date'] . ' ' . $a['time'];
        $attendanceDate = $a['date'];
        $dayOfWeek = date('l', strtotime($attendanceDate)); // e.g., Monday

        // Check for pre-approved leave for this employee
        $isOnLeave = false;
        foreach ($allLeaveSettings as $leave) {
            if ($leave['finger_id'] === $fingerId && $attendanceDate >= $leave['start_date'] && $attendanceDate <= $leave['end_date']) {
                $status = 'On Leave';
                $matchedShift = $leave['leave_type'];
                $isOnLeave = true;
                break;
            }
        }

        // Check for week off if not on leave for this employee
        $isWeekOff = false;
        if (!$isOnLeave && isset($processedAllWeekOff[$fingerId][$dayOfWeek])) {
            $weekOff = $processedAllWeekOff[$fingerId][$dayOfWeek];
            if ($attendanceDate >= $weekOff['effective_from']) {
                $status = 'Week Off';
                $matchedShift = 'N/A';
                $isWeekOff = true;
            }
        }
        
        if (!$isOnLeave && !$isWeekOff) {
            if (isset($a['emp_shift'])) {
                $empSiteId = $a['emp_site_id'] ?? 'SITE001';
                
                // Get employee's allowed shifts
                $allowedShifts = json_decode($a['emp_shift'] ?? '["shift1"]', true);
                if (!is_array($allowedShifts)) {
                    $allowedShifts = [$a['emp_shift'] ?? 'shift1'];
                }
                
                // Get shift times for this site at the time of attendance
                $siteShifts = [];
                foreach ($allowedShifts as $shiftName) {
                    $siteShifts[$shiftName] = getShiftForDateTime($empSiteId, $shiftName, $attendanceDateTime, $shiftTimesHistoryBySiteShift, $defaultShifts);
                }
                
                $attendanceTime = $a['time'];
                
                if ($entryType === 'Login') {
                    // For login, find the matching shift
                    $loginShift = findMatchingShift($attendanceTime, $allowedShifts, $siteShifts);
                    $loginOvertimeAllowed = (isset($a['emp_overtime']) && (int)$a['emp_overtime'] === 1);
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
                        if (isTimeInShiftWithGrace($attendanceTime, $loginShift['start'], $loginShift['end'], 0)) {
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
                        $overtimeAllowed = (isset($a['emp_overtime']) && (int)$a['emp_overtime'] === 1);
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
        }
        
        $a['status'] = $status;
        $a['entry_type'] = $entryType;
        $a['matched_shift'] = $matchedShift;
        $a['overtime_duration'] = $overtimeDuration;
        $attendance[] = $a;
    }
}

// Sort final attendance by Employee ID ascending, then by Date ascending, then by Time ascending
usort($attendance, function($a, $b) {
    if ($a['employee_id'] !== $b['employee_id']) {
        return strcmp($a['employee_id'], $b['employee_id']);
    }
    if ($a['date'] !== $b['date']) {
        return strcmp($a['date'], $b['date']);
    }
    return strcmp($a['time'], $b['time']);
});
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - S&IB Attendance Dashboard</title>
    <link rel="icon" href="images/favicon.png" type="image/png">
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
        
        .main-content { padding: 2rem; max-width: 1400px; margin: 0 auto; display: flex; flex-direction: column; gap: 2rem; }
        
        .card { background: var(--white); border-radius: var(--radius); padding: 1.5rem; box-shadow: var(--shadow); }
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; }
        .card-title { font-size: 1.1rem; font-weight: 600; color: var(--gray-900); display: flex; align-items: center; gap: 0.5rem; }
        
        .filters { display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end; }
        .form-group { display: flex; flex-direction: column; gap: 0.4rem; }
        .form-label { font-size: 0.8rem; font-weight: 600; color: var(--gray-500); }
        .form-input { padding: 0.6rem 0.8rem; border: 1px solid var(--gray-200); border-radius: 8px; font-family: inherit; font-size: 0.9rem; outline: none; transition: border-color 0.2s; }
        .form-input:focus { border-color: var(--primary-light); }
        
        .btn { padding: 0.6rem 1.2rem; border-radius: 8px; border: none; font-weight: 600; font-size: 0.9rem; cursor: pointer; display: inline-flex; align-items: center; gap: 0.5rem; transition: all 0.2s; }
        .btn-primary { background: var(--primary-light); color: var(--white); }
        .btn-primary:hover { background: var(--primary); transform: translateY(-1px); }
        .btn-success { background: var(--success); color: var(--white); }
        .btn-success:hover { background: #059669; }
        .btn-outline { background: transparent; border: 1px solid var(--gray-200); color: var(--gray-700); }
        .btn-outline:hover { background: var(--gray-50); }
        .btn-sm { padding: 0.4rem 0.8rem; font-size: 0.8rem; }
        
        .table-container { overflow-x: auto; max-height: 480px; overflow-y: auto; border: 1px solid var(--gray-100); border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; text-align: center; }
        th { background: var(--gray-50); color: var(--gray-500); font-size: 0.75rem; font-weight: 600; text-transform: uppercase; padding: 1rem; position: sticky; top: 0; z-index: 10; border-bottom: 1px solid var(--gray-200); }
        td { padding: 1rem; font-size: 0.9rem; border-bottom: 1px solid var(--gray-100); }
        tr:last-child td { border-bottom: none; }
        tr:hover td { background: var(--gray-50); }
        
        .badge { padding: 0.3rem 0.6rem; border-radius: 6px; font-size: 0.75rem; font-weight: 700; }
        .badge-ontime { background: #dcfce7; color: #166534; }
        .badge-late { background: #fee2e2; color: #991b1b; }
        .badge-early { background: #ffedd5; color: #9a3412; }
        .badge-overtime { background: #fef9c3; color: #854d0e; }
        .badge-outside { background: #f3f4f6; color: #4b5563; }
        
        .entry-type { padding: 0.2rem 0.5rem; border-radius: 4px; font-size: 0.75rem; font-weight: 600; }
        .entry-login { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; }
        .entry-logout { background: #fff1f2; color: #9f1239; border: 1px solid #fecdd3; }
        
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; backdrop-filter: blur(4px); }
        .modal-content { background: var(--white); margin: 5vh auto; padding: 2rem; width: 90%; max-width: 900px; border-radius: var(--radius); max-height: 90vh; overflow-y: auto; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1); }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; border-bottom: 1px solid var(--gray-100); padding-bottom: 1rem; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.5rem; }
        .stat-card { background: var(--white); padding: 1.5rem; border-radius: var(--radius); box-shadow: var(--shadow); display: flex; flex-direction: column; gap: 0.5rem; border-left: 4px solid var(--primary-light); }
        .stat-value { font-size: 1.75rem; font-weight: 700; color: var(--gray-900); }
        .stat-label { font-size: 0.8rem; font-weight: 600; color: var(--gray-500); }

        @media (max-width: 768px) {
            .header { flex-direction: column; gap: 1rem; padding: 1rem; }
            .nav-links { font-size: 0.8rem; gap: 0.8rem; }
            .main-content { padding: 1rem; }
            .filters { flex-direction: column; align-items: stretch; }
        }
    </style>
</head>
<body>

<header class="header">
    <div class="logo">
        <i class="fas fa-chart-line"></i>
        S&IB Attendance Dashboard
    </div>
    <nav class="nav-links">
        <a href="setup.php"><i class="fas fa-cog"></i> Setup</a>
        <a href="mock_attendance.php"><i class="fas fa-plus"></i> Mock Entry</a>
        <a href="clear_db.php"><i class="fas fa-trash"></i> Clear DB</a>
        <a href="#" onclick="showChangePasswordModal()"><i class="fas fa-key"></i> Password</a>
        <a href="?logout"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </nav>
</header>

<div class="main-content">
    <div class="stats-grid">
        <div class="stat-card">
            <span class="stat-label">Filtered Records</span>
            <span class="stat-value"><?= count($attendance) ?></span>
        </div>
        <div class="stat-card" style="border-left-color: var(--secondary);">
            <span class="stat-label">Total Employees</span>
            <span class="stat-value"><?= count($employees) ?></span>
        </div>
        <div class="stat-card" style="border-left-color: var(--success);">
            <span class="stat-label">Today's Date</span>
            <span class="stat-value"><?= date('M d, Y') ?></span>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-filter"></i> Search & Filters</div>
        </div>
        <form method="GET" class="filters">
            <div class="form-group">
                <label class="form-label">From Date</label>
                <input type="date" name="date_from" class="form-input" value="<?= $dateFrom ?>">
            </div>
            <div class="form-group">
                <label class="form-label">To Date</label>
                <input type="date" name="date_to" class="form-input" value="<?= $dateTo ?>">
            </div>
            <div class="form-group">
                <label class="form-label">Site ID</label>
                <input type="text" name="site_id" class="form-input" list="siteIdList" value="<?= htmlspecialchars($siteId) ?>" placeholder="All Sites">
                <datalist id="siteIdList">
                    <option value="">All Sites</option>
                    <?php 
                    $uniqueSitesStmt = $pdo->query("
                        SELECT DISTINCT site_id FROM (
                            SELECT site_id FROM employees WHERE site_id IS NOT NULL AND site_id != ''
                            UNION
                            SELECT site_id FROM attendance WHERE site_id IS NOT NULL AND site_id != ''
                        ) AS combined_sites ORDER BY site_id ASC
                    ");
                    $uniqueSites = $uniqueSitesStmt->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($uniqueSites as $site): ?>
                        <option value="<?= htmlspecialchars($site) ?>"><?= htmlspecialchars($site) ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="form-group">
                <label class="form-label">Employee Name</label>
                <input type="text" name="name" class="form-input" value="<?= htmlspecialchars($employeeName) ?>" placeholder="Search name...">
            </div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Apply</button>
            <a href="index.php" class="btn btn-outline">Reset</a>
        </form>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-list"></i> Filtered Attendance</div>
            <div style="display: flex; gap: 0.5rem;">
                <button onclick="downloadFilteredReport()" class="btn btn-success btn-sm"><i class="fas fa-download"></i> CSV Report</button>
                <button onclick="downloadMusterRoll()" class="btn btn-primary btn-sm"><i class="fas fa-file-csv"></i> Muster Roll</button>
            </div>
        </div>
        <?php if(empty($attendance)): ?>
            <div style="text-align: center; padding: 3rem; color: var(--gray-500);">No records found.</div>
        <?php else: ?>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Finger ID</th>
                        <th>Emp ID</th>
                        <th>Name</th>
                        <th>Site</th>
                        <th>Date</th>
                        <th>Time</th>
                        <th>Entry</th>
                        <th>Shift</th>
                        <th>Status</th>
                        <th>Overtime</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($attendance as $a): ?>
                    <tr>
                        <td><?= $a['finger_id'] ?></td>
                        <td><?= $a['emp_employee_id'] ?? $a['employee_id'] ?></td>
                        <td><strong><?= htmlspecialchars($a['emp_name'] ?? 'Unknown') ?></strong></td>
                        <td><?= htmlspecialchars($a['site_id'] ?? 'N/A') ?></td>
                        <td><?= $a['date'] ?></td>
                        <td><?= $a['time'] ?></td>
                        <td>
                            <span class="entry-type <?= $a['entry_type'] === 'Login' ? 'entry-login' : 'entry-logout' ?>">
                                <?= $a['entry_type'] ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars($a['matched_shift'] ?? 'N/A') ?></td>
                        <td>
                            <span class="badge 
                                <?php 
                                if ($a['status'] === 'Ontime') echo 'badge-ontime';
                                elseif ($a['status'] === 'Late') echo 'badge-late';
                                elseif ($a['status'] === 'Early Exit') echo 'badge-early';
                                elseif ($a['status'] === 'Overtime') echo 'badge-overtime';
                                else echo 'badge-outside';
                                ?>">
                                <?= $a['status'] ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars($a['overtime_duration'] ?? '') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-users"></i> Employee Roster</div>
        </div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Finger ID</th>
                        <th>Emp ID</th>
                        <th>Name</th>
                        <th>Dept</th>
                        <th>Designation</th>
                        <th>Site</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($filteredEmployees as $e): ?>
                    <tr>
                        <td><?= $e['finger_id'] ?></td>
                        <td><?= $e['employee_id'] ?></td>
                        <td><strong><?= htmlspecialchars($e['name']) ?></strong></td>
                        <td><?= htmlspecialchars($e['department']) ?></td>
                        <td><?= htmlspecialchars($e['designation']) ?></td>
                        <td><?= htmlspecialchars($e['site_id'] ?? 'SITE001') ?></td>
                        <td>
                            <button onclick="showEmployeeReport('<?= $e['finger_id'] ?>', '<?= $e['employee_id'] ?>', '<?= htmlspecialchars($e['name']) ?>', '<?= $dateFrom ?>', '<?= $dateTo ?>')" class="btn btn-outline btn-sm">
                                <i class="fas fa-chart-bar"></i> Report
                            </button>
                            <button onclick="showEmployeeSettingsModal('<?= $e['finger_id'] ?>', '<?= htmlspecialchars($e['name']) ?>')" class="btn btn-outline btn-sm">
                                <i class="fas fa-cog"></i> Settings
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Change Password Modal -->
<div id="changePassModal" class="modal">
    <div class="modal-content" style="max-width: 400px;">
        <div class="modal-header">
            <h3>Change Password</h3>
            <button onclick="hideModal('changePassModal')" style="border:none; background:none; font-size:1.5rem; cursor:pointer;">&times;</button>
        </div>
        <div id="modalMessage" style="margin-bottom:1rem;"></div>
        <form id="changePassForm" style="display:flex; flex-direction:column; gap:1rem;">
            <div class="form-group">
                <label class="form-label">Old Password</label>
                <input type="password" id="old_password" class="form-input" required>
            </div>
            <div class="form-group">
                <label class="form-label">New Password</label>
                <input type="password" id="new_password" class="form-input" required minlength="6">
            </div>
            <div class="form-group">
                <label class="form-label">Confirm New Password</label>
                <input type="password" id="confirm_password" class="form-input" required>
            </div>
            <button type="button" onclick="changePassword()" class="btn btn-primary">Save Changes</button>
        </form>
    </div>
</div>

<!-- Employee Report Modal -->
<div id="employeeReportModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="reportTitle">Employee Report</h3>
            <div style="display:flex; gap:0.5rem;">
                <button onclick="downloadEmployeeReport()" class="btn btn-success btn-sm"><i class="fas fa-download"></i> CSV</button>
                <button onclick="hideModal('employeeReportModal')" class="btn btn-outline btn-sm"><i class="fas fa-times"></i></button>
            </div>
        </div>
        <div id="reportContent">Loading report...</div>
    </div>
</div>

<!-- Muster Roll Form Modal -->
<div id="musterRollModal" class="modal">
    <div class="modal-content" style="max-width: 600px;">
        <div class="modal-header">
            <h3>Muster Roll Details</h3>
            <button onclick="hideModal('musterRollModal')" style="border:none; background:none; font-size:1.5rem; cursor:pointer;">&times;</button>
        </div>
        <form id="musterRollForm" style="display:flex; flex-direction:column; gap:1rem;">
            <div class="form-group">
                <label class="form-label">Name of Contractor</label>
                <input type="text" id="contractorName" class="form-input" required value="">
            </div>
            <div class="form-group">
                <label class="form-label">Contractor Address</label>
                <input type="text" id="contractorAddress" class="form-input" required value="">
            </div>
            <div class="form-group">
                <label class="form-label">For the month-year of :</label>
                <input type="text" id="monthYear" class="form-input" required value="">
            </div>
            <div class="form-group">
                <label class="form-label">Name & Address of Principal Employer</label>
                <input type="text" id="principalEmployer" class="form-input" required value="">
            </div>
            <div class="form-group">
                <label class="form-label">Name & Address of Establishment/Location in which contract is carried on</label>
                <input type="text" id="establishment" class="form-input" required value="">
            </div>
            <button type="button" onclick="submitMusterRoll()" class="btn btn-primary"><i class="fas fa-download"></i> Download Muster Roll</button>
        </form>
    </div>
</div>

<!-- Employee Settings Modal -->
<div id="employeeSettingsModal" class="modal">
    <div class="modal-content" style="max-width: 700px;">
        <div class="modal-header">
            <h3 id="employeeSettingsTitle">Employee Settings for </h3>
            <button onclick="hideModal('employeeSettingsModal')" style="border:none; background:none; font-size:1.5rem; cursor:pointer;">&times;</button>
        </div>
        <div class="modal-body">
            <h4>Pre-Approved Leave</h4>
            <form id="leaveSettingsForm" style="display:flex; flex-direction:column; gap:1rem; margin-bottom: 2rem;">
                <input type="hidden" id="leaveFingerId">
                <div class="form-group">
                    <label class="form-label">Leave Type</label>
                    <input type="text" id="leaveType" class="form-input" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Start Date</label>
                    <input type="date" id="leaveStartDate" class="form-input" required>
                </div>
                <div class="form-group">
                    <label class="form-label">End Date</label>
                    <input type="date" id="leaveEndDate" class="form-input" required>
                </div>
                <button type="button" onclick="saveLeaveSettings()" class="btn btn-primary">Add Leave</button>
            </form>
            
            <div class="table-container" style="margin-bottom: 2rem;">
                <table id="leaveSettingsTable">
                    <thead>
                        <tr>
                            <th>Leave Type</th>
                            <th>Start Date</th>
                            <th>End Date</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <!-- Leave settings will be loaded here -->
                    </tbody>
                </table>
            </div>

            <h4>Week Off Settings</h4>
            <form id="weekOffSettingsForm" style="display:flex; flex-direction:column; gap:1rem;">
                <input type="hidden" id="weekOffFingerId">
                <div class="form-group">
                    <label class="form-label">Day of Week</label>
                    <select id="weekOffDay" class="form-input" required>
                        <option value="Monday">Monday</option>
                        <option value="Tuesday">Tuesday</option>
                        <option value="Wednesday">Wednesday</option>
                        <option value="Thursday">Thursday</option>
                        <option value="Friday">Friday</option>
                        <option value="Saturday">Saturday</option>
                        <option value="Sunday">Sunday</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Effective From</label>
                    <input type="date" id="weekOffEffectiveFrom" class="form-input" required>
                </div>
                <button type="button" onclick="saveWeekOffSettings()" class="btn btn-primary">Add Week Off</button>
            </form>

            <div class="table-container">
                <table id="weekOffSettingsTable">
                    <thead>
                        <tr>
                            <th>Day of Week</th>
                            <th>Effective From</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <!-- Week off settings will be loaded here -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
let currentReportData = null;
let currentEmployeeName = '';
let currentEmployeeId = '';
let currentFingerId = ''; // To store the finger_id for settings

function showChangePasswordModal() {
    document.getElementById('changePassModal').style.display = 'block';
    document.getElementById('modalMessage').innerHTML = '';
}

function hideModal(id) {
    document.getElementById(id).style.display = 'none';
}

function showEmployeeReport(fingerId, empId, empName, dateFrom, dateTo) {
    document.getElementById('reportTitle').innerHTML = `<i class="fas fa-user"></i> ${empName} (${empId})`;
    document.getElementById('reportContent').innerHTML = '<div style="text-align:center; padding:2rem;"><i class="fas fa-spinner fa-spin"></i> Loading report...</div>';
    document.getElementById('employeeReportModal').style.display = 'block';
    currentEmployeeName = empName;
    currentEmployeeId = empId;
    
    fetch(`index.php?get_employee_report=1&finger_id=${fingerId}&date_from=${dateFrom}&date_to=${dateTo}`)
    .then(r => r.json())
    .then(data => {
        currentReportData = data;
        renderReport(data);
    })
    .catch(err => {
        document.getElementById('reportContent').innerHTML = 'Error loading report.';
        console.error(err);
    });
}

function renderReport(data) {
    let html = `
        <div style="margin-bottom: 2rem;">
            <h4 style="margin-bottom: 1rem; font-size: 0.9rem; color: var(--gray-500);">DAILY DUTY HOURS</h4>
            <canvas id="dutyGraph" width="800" height="300" style="width:100%; border:1px solid var(--gray-100); border-radius:8px;"></canvas>
        </div>
        
        <h4 style="margin-bottom: 1rem; font-size: 0.9rem; color: var(--gray-500);">ATTENDANCE LOG</h4>
        <div class="table-container" style="max-height: 400px;">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Time</th>
                        <th>Entry</th>
                        <th>Shift</th>
                        <th>Status</th>
                        <th>Overtime</th>
                    </tr>
                </thead>
                <tbody>
    `;
    
    data.attendance.forEach(entry => {
        let entryClass = entry.entry_type === 'Login' ? 'entry-login' : 'entry-logout';
        let badgeClass = 'badge-ontime';
        if (entry.status === 'Late') badgeClass = 'badge-late';
        else if (entry.status === 'Early Exit') badgeClass = 'badge-early';
        else if (entry.status === 'Overtime') badgeClass = 'badge-overtime';
        else if (entry.status === 'Outside Shift') badgeClass = 'badge-outside';
        
        html += `
            <tr>
                <td>${entry.date}</td>
                <td>${entry.time}</td>
                <td><span class="entry-type ${entryClass}">${entry.entry_type}</span></td>
                <td>${entry.matched_shift}</td>
                <td><span class="badge ${badgeClass}">${entry.status}</span></td>
                <td>${entry.overtime_duration || ''}</td>
            </tr>
        `;
    });
    
    html += `</tbody></table></div>`;
    document.getElementById('reportContent').innerHTML = html;
    drawDutyGraph(data.daily_data);
}

function drawDutyGraph(dailyData) {
    const canvas = document.getElementById('dutyGraph');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0,0,canvas.width,canvas.height);
    
    if (dailyData.length === 0) {
        ctx.font = '14px Inter';
        ctx.fillStyle = '#666';
        ctx.textAlign = 'center';
        ctx.fillText('No duty hours logged', canvas.width/2, canvas.height/2);
        return;
    }
    
    let maxHours = Math.max(8, ...dailyData.map(d => d.duty_hours));
    const padding = 60;
    const graphWidth = canvas.width - 2 * padding;
    const graphHeight = canvas.height - 2 * padding;
    const barWidth = Math.max(20, graphWidth / dailyData.length - 15);
    const spacing = (graphWidth - barWidth * dailyData.length) / (dailyData.length + 1);
    
    ctx.strokeStyle = '#e5e7eb';
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(padding, padding);
    ctx.lineTo(padding, canvas.height - padding);
    ctx.lineTo(canvas.width - padding, canvas.height - padding);
    ctx.stroke();
    
    ctx.font = '10px Inter';
    ctx.fillStyle = '#9ca3af';
    ctx.textAlign = 'right';
    for (let i = 0; i <= 4; i++) {
        const y = canvas.height - padding - (i/4) * graphHeight;
        ctx.fillText(Math.round(maxHours * i/4) + 'h', padding - 10, y + 4);
        ctx.beginPath();
        ctx.moveTo(padding, y);
        ctx.lineTo(canvas.width - padding, y);
        ctx.stroke();
    }
    
    dailyData.forEach((d, i) => {
        const x = padding + spacing + i * (barWidth + spacing);
        const h = (d.duty_hours / maxHours) * graphHeight;
        const y = canvas.height - padding - h;
        
        ctx.fillStyle = d.duty_hours >= 8 ? '#10b981' : d.duty_hours >= 6 ? '#f59e0b' : '#ef4444';
        
        // Rounded bar
        ctx.beginPath();
        ctx.roundRect(x, y, barWidth, h, [4, 4, 0, 0]);
        ctx.fill();
        
        ctx.fillStyle = '#374151';
        ctx.textAlign = 'center';
        ctx.save();
        ctx.translate(x + barWidth/2, canvas.height - padding + 20);
        ctx.rotate(-0.5);
        ctx.fillText(d.date.split('-').slice(1).join('/'), 0, 0);
        ctx.restore();
        
        ctx.fillStyle = '#111827';
        ctx.font = 'bold 10px Inter';
        ctx.fillText(d.duty_hours + 'h', x + barWidth/2, y - 8);
    });
}

function downloadEmployeeReport() {
    if (!currentReportData) return;
    let csv = `Date,Time,Entry,Shift,Status\n`;
    currentReportData.attendance.forEach(e => csv += `${e.date},${e.time},${e.entry_type},${e.matched_shift},${e.status}\n`);
    const blob = new Blob([csv], { type: 'text/csv' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `report_${currentEmployeeId}.csv`;
    a.click();
}

async function changePassword() {
    const old = document.getElementById('old_password').value;
    const newP = document.getElementById('new_password').value;
    const confirmP = document.getElementById('confirm_password').value;
    
    const res = await fetch('', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: `change_password=1&old_password=${encodeURIComponent(old)}&new_password=${encodeURIComponent(newP)}&confirm_password=${encodeURIComponent(confirmP)}`
    });
    const data = await res.json();
    const msg = document.getElementById('modalMessage');
    msg.innerHTML = `<div class="badge" style="background:${data.status==='success'?'#dcfce7':'#fee2e2'}; color:${data.status==='success'?'#166534':'#991b1b'}; width:100%; text-align:center;">${data.message}</div>`;
    if (data.status === 'success') setTimeout(() => window.location.href = '?logout', 1500);
}

function downloadFilteredReport() {
    const params = new URLSearchParams(window.location.search);
    window.location.href = `download_filtered.php?${params.toString()}`;
}

function downloadMusterRoll() {
    document.getElementById('musterRollModal').style.display = 'block';
}

function submitMusterRoll() {
    const params = new URLSearchParams(window.location.search);
    params.append('contractorName', document.getElementById('contractorName').value);
    params.append('contractorAddress', document.getElementById('contractorAddress').value);
    params.append('monthYear', document.getElementById('monthYear').value);
    params.append('principalEmployer', document.getElementById('principalEmployer').value);
    params.append('establishment', document.getElementById('establishment').value);
    
    window.location.href = `download_muster.php?${params.toString()}`;
    hideModal('musterRollModal');
}

// Employee Settings Functions
function showEmployeeSettingsModal(fingerId, empName) {
    currentFingerId = fingerId;
    document.getElementById('employeeSettingsTitle').innerHTML = `<i class="fas fa-user-cog"></i> Employee Settings for ${empName}`;
    document.getElementById('leaveFingerId').value = fingerId;
    document.getElementById('weekOffFingerId').value = fingerId;
    
    loadLeaveSettings(fingerId);
    loadWeekOffSettings(fingerId);

    document.getElementById('employeeSettingsModal').style.display = 'block';
}

function loadLeaveSettings(fingerId) {
    fetch(`index.php?get_leave_settings=1&finger_id=${fingerId}`)
        .then(response => response.json())
        .then(data => {
            const tableBody = document.getElementById('leaveSettingsTable').getElementsByTagName('tbody')[0];
            tableBody.innerHTML = '';
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            
            data.forEach(leave => {
                const endDate = new Date(leave.end_date);
                endDate.setHours(0, 0, 0, 0);
                const isPast = endDate < today;
                
                const row = tableBody.insertRow();
                row.innerHTML = `
                    <td>${leave.leave_type}</td>
                    <td>${leave.start_date}</td>
                    <td>${leave.end_date}</td>
                    <td>${leave.status}</td>
                    <td>
                        <button 
                            onclick="deleteLeaveSetting(${leave.id}, '${leave.end_date}')" 
                            class="btn btn-danger btn-sm" 
                            ${isPast ? 'disabled style="opacity:0.5; cursor:not-allowed;"' : ''}
                        >
                            Delete
                        </button>
                    </td>
                `;
            });
        })
        .catch(error => console.error('Error loading leave settings:', error));
}

function saveLeaveSettings() {
    console.log("saveLeaveSettings() called");
    const fingerId = document.getElementById('leaveFingerId').value;
    const leaveType = document.getElementById('leaveType').value;
    const startDate = document.getElementById('leaveStartDate').value;
    const endDate = document.getElementById('leaveEndDate').value;

    // --- New Validation: Check for past dates ---
    const today = new Date();
    today.setHours(0, 0, 0, 0); // Normalize to start of day for comparison

    const selectedStartDate = new Date(startDate);
    selectedStartDate.setHours(0, 0, 0, 0);

    const selectedEndDate = new Date(endDate);
    selectedEndDate.setHours(0, 0, 0, 0);

    if (selectedStartDate < today || selectedEndDate < today) {
        alert('Leave dates cannot be in the past. Please select future dates.');
        return; // Stop the function if validation fails
    }
    // --- End New Validation ---

    console.log('Attempting to save leave settings:', { fingerId, leaveType, startDate, endDate });

    fetch('index.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `save_leave_settings=1&finger_id=${fingerId}&leave_type=${leaveType}&start_date=${startDate}&end_date=${endDate}`
    })
    .then(response => {
        if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
        }
        return response.json();
    })
    .then(data => {
        console.log('Response from saveLeaveSettings:', data);
        if (data.status === 'success') {
            alert('Leave setting saved successfully!');
            loadLeaveSettings(fingerId);
            document.getElementById('leaveSettingsForm').reset();
        } else {
            alert('Error saving leave setting: ' + data.message);
        }
    })
    .catch(error => console.error('Error saving leave settings:', error));
}

function deleteLeaveSetting(id, endDate) {
    // Check client-side first
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const leaveEndDate = new Date(endDate);
    leaveEndDate.setHours(0, 0, 0, 0);
    
    if (leaveEndDate < today) {
        alert('Cannot delete leave setting that is in the past.');
        return;
    }
    
    if (!confirm('Are you sure you want to delete this leave setting?')) return;

    console.log('Attempting to delete leave setting with ID:', id);

    fetch('index.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `delete_leave_setting=1&id=${id}`
    })
    .then(response => {
        if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
        }
        return response.json();
    })
    .then(data => {
        console.log('Response from deleteLeaveSetting:', data);
        if (data.status === 'success') {
            alert('Leave setting deleted successfully!');
            loadLeaveSettings(currentFingerId);
        } else {
            alert('Error deleting leave setting: ' + data.message);
        }
    })
    .catch(error => console.error('Error deleting leave settings:', error));
}

function loadWeekOffSettings(fingerId) {
    fetch(`index.php?get_week_off_settings=1&finger_id=${fingerId}`)
        .then(response => response.json())
        .then(data => {
            const tableBody = document.getElementById('weekOffSettingsTable').getElementsByTagName('tbody')[0];
            tableBody.innerHTML = '';
            data.forEach(weekOff => {
                const row = tableBody.insertRow();
                row.innerHTML = `
                    <td>${weekOff.day_of_week}</td>
                    <td>${weekOff.effective_from}</td>
                    <td>
                        <button onclick="deleteWeekOffSetting(${weekOff.id})" class="btn btn-danger btn-sm">Delete</button>
                    </td>
                `;
            });
        })
        .catch(error => console.error('Error loading week off settings:', error));
}

function saveWeekOffSettings() {
    console.log("saveWeekOffSettings() called");
    const fingerId = document.getElementById('weekOffFingerId').value;
    const dayOfWeek = document.getElementById('weekOffDay').value;
    const effectiveFrom = document.getElementById('weekOffEffectiveFrom').value;

    console.log('Attempting to save week off settings:', { fingerId, dayOfWeek, effectiveFrom });

    fetch('index.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `save_week_off_settings=1&finger_id=${fingerId}&day_of_week=${dayOfWeek}&effective_from=${effectiveFrom}`
    })
    .then(response => {
        if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
        }
        return response.json();
    })
    .then(data => {
        console.log('Response from saveWeekOffSettings:', data);
        if (data.status === 'success') {
            alert('Week off setting saved successfully!');
            loadWeekOffSettings(fingerId);
            document.getElementById('weekOffSettingsForm').reset();
        } else {
            alert('Error saving week off setting: ' + data.message);
        }
    })
    .catch(error => console.error('Error saving week off settings:', error));
}

function deleteWeekOffSetting(id) {
    if (!confirm('Are you sure you want to delete this week off setting?')) return;

    console.log('Attempting to delete week off setting with ID:', id);

    fetch('index.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: `delete_week_off_setting=1&id=${id}`
    })
    .then(response => {
        if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
        }
        return response.json();
    })
    .then(data => {
        console.log('Response from deleteWeekOffSetting:', data);
        if (data.status === 'success') {
            alert('Week off setting deleted successfully!');
            loadWeekOffSettings(currentFingerId);
        } else {
            alert('Error deleting week off setting: ' + data.message);
        }
    })
    .catch(error => console.error('Error deleting week off settings:', error));
}

// Initial chart.js load
document.addEventListener('DOMContentLoaded', () => {
    // Load Chart.js library
    const script = document.createElement('script');
    script.src = 'https://cdn.jsdelivr.net/npm/chart.js';
    script.onload = () => {
        console.log('Chart.js loaded');
    };
    document.head.appendChild(script);
});

</script>

</body>
</html>
