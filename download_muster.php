<?php
date_default_timezone_set('Asia/Kolkata');
error_reporting(E_ALL);
ini_set('display_errors', 1);

// ================= REQUIRE COMPOSER AUTOLOAD =================
require __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

try {
    // ================= DB CONFIG =================
    define('DB_HOST', 'localhost');
    define('DB_NAME', 'u999069095_attendance_db');
    define('DB_USER', 'u999069095_sib_admin');
    define('DB_PASS', 'BnZ@200096');

    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // ================= GET PARAMETERS =================
    $dateFrom   = $_GET['date_from'] ?? date('Y-m-d');
    $dateTo     = $_GET['date_to'] ?? date('Y-m-d');
    $siteId     = $_GET['site_id'] ?? '';
    $employeeName = $_GET['name'] ?? '';

    // ================= Muster ROLL FORM PARAMETERS =================
    $contractorName = $_GET['contractorName'] ?? '';
    $contractorAddress = $_GET['contractorAddress'] ?? '';
    $monthYear = $_GET['monthYear'] ?? '';
    $principalEmployer = $_GET['principalEmployer'] ?? '';
    $establishment = $_GET['establishment'] ?? '';

    // ================= GENERATE DATE RANGE =================
    function getDateRange($startDate, $endDate) {
        $dates = [];
        $currentDate = new DateTime($startDate);
        $endDateTime = new DateTime($endDate);
        
        while ($currentDate <= $endDateTime) {
            $dates[] = $currentDate->format('Y-m-d');
            $currentDate->modify('+1 day');
        }
        
        return $dates;
    }

    $dateRange = getDateRange($dateFrom, $dateTo);

    // ================= HELPER FUNCTIONS (Copied from index.php) =================
    function isTimeInShiftWithGrace($time, $shiftStart, $shiftEnd, $gracePeriod = 0) {
        $shiftStartWithGrace = date('H:i:s', strtotime($shiftStart) - $gracePeriod * 60);
        
        if ($shiftStart > $shiftEnd) {
            return $time >= $shiftStartWithGrace || $time <= $shiftEnd;
        } else {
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

    // ================= GET HOLIDAYS FOR SITE =================
    $holidays = [];
    if (!empty($siteId)) {
        $years = array_unique(array_map(function($d) { return date('Y', strtotime($d)); }, $dateRange));
        $placeholders = str_repeat('?,', count($years) - 1) . '?';
        $stmt = $pdo->prepare("SELECT * FROM holidays WHERE site_id = ? AND year IN ($placeholders)");
        $params = array_merge([$siteId], $years);
        $stmt->execute($params);
        $holidayData = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($holidayData as $h) {
            $holidays[$h['holiday_date']] = $h;
        }
    }

    // ================= GET ALL EMPLOYEE SETTINGS FOR DATE RANGE =================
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
        'shift2' => ['start' => '16:00:00', 'end' => '00:00:00', 'grace_period' => 15],
        'shift3' => ['start' => '00:00:00', 'end' => '08:00:00', 'grace_period' => 15]
    ];

    // Fetch all employee settings history for the date range
    $employeeSettingsHistory = [];
    $stmtEmpSettings = $pdo->prepare("SELECT * FROM employee_settings_history WHERE effective_from <= ? ORDER BY finger_id, effective_from DESC");
    $stmtEmpSettings->execute([$dateTo]);
    $empSettingsRaw = $stmtEmpSettings->fetchAll(PDO::FETCH_ASSOC);

    foreach ($empSettingsRaw as $es) {
        if (!isset($employeeSettingsHistory[$es['finger_id']])) {
            $employeeSettingsHistory[$es['finger_id']] = [];
        }
        $employeeSettingsHistory[$es['finger_id']][] = $es;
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

    // ================= GET EMPLOYEES =================
    $sql = "SELECT * FROM employees ORDER BY name ASC";
    $params = [];
    if (!empty($siteId)) {
        $sql = "SELECT * FROM employees WHERE site_id = ? ORDER BY name ASC";
        $params[] = $siteId;
    }
    if (!empty($employeeName)) {
        $sql = "SELECT * FROM employees WHERE name LIKE ? ORDER BY name ASC";
        $params[] = "%$employeeName%";
    }
    if (!empty($siteId) && !empty($employeeName)) {
        $sql = "SELECT * FROM employees WHERE site_id = ? AND name LIKE ? ORDER BY name ASC";
        $params = [$siteId, "%$employeeName%"];
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Create employee lookup for quick access to their details
    $employeeLookup = [];
    foreach ($employees as $emp) {
        $employeeLookup[$emp['finger_id']] = $emp;
    }

    // ================= GET DETAILED ATTENDANCE DATA =================
    $sql = "SELECT a.*, e.site_id as emp_site_id
            FROM attendance a
            LEFT JOIN employees e ON a.finger_id = e.finger_id
            WHERE a.date BETWEEN ? AND ?";
    $attendanceParams = [$dateFrom, $dateTo];
    if (!empty($siteId)) {
        $sql .= " AND a.site_id = ?";
        $attendanceParams[] = $siteId;
    }
    $sql .= " ORDER BY a.finger_id, a.date ASC, a.time ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($attendanceParams);
    $attendanceRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Group attendance by employee and date
    $groupedAttendance = [];
    foreach ($attendanceRaw as $a) {
        $groupedAttendance[$a['finger_id']][$a['date']][] = $a;
    }

    // ================= CREATE SPREADSHEET =================
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Muster Roll');

    // ================= HEADER SECTION =================
    $currentRow = 1;
    $sheet->setCellValue('A' . $currentRow, 'Prescribed under Rule 23(5)of the WB Minimum Wage Rule, 1951 & Rule 26(5) of the Minimum Wage(Central)Rule,1950 in FormV');
    $sheet->mergeCells('A' . $currentRow . ':Z' . $currentRow);
    $sheet->getStyle('A' . $currentRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $currentRow++;

    $sheet->setCellValue('A' . $currentRow, 'Prescribed under Rule78(1)(a)of the WB Contract Labour(R&A)Rule,1972&7B(1)(a)(i)of the Contract Labour(R&A)Central Rule,1971 in FormXVI');
    $sheet->mergeCells('A' . $currentRow . ':Z' . $currentRow);
    $sheet->getStyle('A' . $currentRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $currentRow += 2;

    $sheet->setCellValue('A' . $currentRow, 'Name of Contractor :');
    $sheet->setCellValue('B' . $currentRow, $contractorName);
    $sheet->setCellValue('F' . $currentRow, 'For the month of :');
    $sheet->setCellValue('G' . $currentRow, $monthYear);
    $currentRow++;

    $sheet->setCellValue('A' . $currentRow, '');
    $sheet->setCellValue('B' . $currentRow, $contractorAddress);
    $sheet->setCellValue('F' . $currentRow, 'Name & Address of Principal Employer');
    $sheet->setCellValue('G' . $currentRow, $principalEmployer);
    $currentRow++;

    $sheet->setCellValue('A' . $currentRow, '');
    $sheet->setCellValue('B' . $currentRow, '');
    $sheet->setCellValue('F' . $currentRow, 'Name & Address of Establishment/Location in which contract is carried on');
    $sheet->setCellValue('G' . $currentRow, $establishment);
    $currentRow += 2;

    // ================= Muster ROLL TABLE =================
    $tableStartRow = $currentRow;

    // Prepare headers
    $headers = ['Sno', 'Emp Code', 'Name of the employee', 'Designation'];
    foreach ($dateRange as $date) {
        $headers[] = date('d', strtotime($date));
    }
    $headers[] = 'PR';
    $headers[] = 'L'; // Leave count
    $headers[] = 'WO'; // Week Off count
    $headers[] = 'PHD'; // Public Holiday count
    $headers[] = 'NHD'; // National Holiday count
    $headers[] = 'FHD'; // Festive Holiday count
    $headers[] = 'LT'; // Late count
    $headers[] = 'OT'; // Overtime count
    $headers[] = 'TOT'; // Total Present + Holidays

    // Write headers
    for ($colIndex = 0; $colIndex < count($headers); $colIndex++) {
        $col = chr(ord('A') + $colIndex);
        $sheet->setCellValue($col . $currentRow, $headers[$colIndex]);
        // Bold header
        $sheet->getStyle($col . $currentRow)->getFont()->setBold(true);
        // Center header
        $sheet->getStyle($col . $currentRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        // Add borders
        $sheet->getStyle($col . $currentRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    }
    $currentRow++;

    // Fill in data for each employee
    $sno = 1;
    foreach ($employees as $emp) {
        $colIndex = 0;
        $fingerId = $emp['finger_id'];
        
        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $sno);
        
        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $emp['employee_id']);
        
        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $emp['name']);
        
        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $emp['designation'] ?? 'N/A');
        
        $presentCount = 0;
        $leaveCount = 0;
        $weekOffCount = 0;
        $publicHolidayCount = 0;
        $nationalHolidayCount = 0;
        $festiveHolidayCount = 0;
        $lateCount = 0;
        $overtimeCount = 0;
        
        foreach ($dateRange as $date) {
            $dayOfWeek = date('l', strtotime($date));
            $status = 'A'; // Default: Absent
            $cellValue = 'A'; // Default cell value

            // 1. Check for Holidays (PHD, NHD, FHD)
            if (isset($holidays[$date])) {
                $h = $holidays[$date];
                if ($h['holiday_type'] === 'national') {
                    $status = 'NHD';
                    $nationalHolidayCount++;
                } elseif ($h['holiday_type'] === 'public') {
                    $status = 'PHD';
                    $publicHolidayCount++;
                } elseif ($h['holiday_type'] === 'festive') {
                    $status = 'FHD';
                    $festiveHolidayCount++;
                }
                $cellValue = $status;
            }

            // 2. Check for Employee Leave (L) - overrides holidays if applicable
            foreach ($allLeaveSettings as $leave) {
                if ($leave['finger_id'] === $fingerId && $date >= $leave['start_date'] && $date <= $leave['end_date']) {
                    $status = 'L';
                    $cellValue = 'L';
                    $leaveCount++;
                    break; // Found a leave, no need to check other leaves for this day
                }
            }

            // 3. Check for Week Off (WO) - overrides holidays if applicable, but not leave
            if ($status !== 'L' && isset($processedAllWeekOff[$fingerId][$dayOfWeek])) {
                $weekOff = $processedAllWeekOff[$fingerId][$dayOfWeek];
                if ($date >= $weekOff['effective_from']) {
                    $status = 'WO';
                    $cellValue = 'WO';
                    $weekOffCount++;
                }
            }

            // 4. Check for actual attendance (P, LT, OT) - overrides all if present
            if (isset($groupedAttendance[$fingerId][$date])) {
                $entries = $groupedAttendance[$fingerId][$date];
                usort($entries, function($a, $b) {
                    return strtotime($a['time']) - strtotime($b['time']);
                });

                $loginEntry = $entries[0] ?? null;
                $logoutEntry = end($entries) ?? null;

                if ($loginEntry) {
                    $cellValue = 'P'; // Assume Present initially
                    $presentCount++;

                    $empSiteId = $loginEntry['emp_site_id'] ?? 'SITE001';
                    $empShift = null;
                    $empOvertimeAllowed = false;

                    // Get employee's historical settings for this date
                    foreach ($employeeSettingsHistory[$fingerId] ?? [] as $es) {
                        if ($date . ' 00:00:00' >= $es['effective_from']) {
                            $empShift = json_decode($es['shift'] ?? '["shift1"]', true);
                            if (!is_array($empShift)) {
                                $empShift = [$es['shift'] ?? 'shift1'];
                            }
                            $empOvertimeAllowed = (int)$es['overtime'] === 1;
                            break;
                        }
                    }
                    if (!$empShift) $empShift = ['shift1']; // Fallback

                    $siteShifts = [];
                    foreach ($empShift as $shiftName) {
                        $siteShifts[$shiftName] = getShiftForDateTime($empSiteId, $shiftName, $date . ' ' . $loginEntry['time'], $shiftTimesHistoryBySiteShift, $defaultShifts);
                    }

                    $loginShift = findMatchingShift($loginEntry['time'], $empShift, $siteShifts);

                    if ($loginShift) {
                        $shiftStartWithGrace = date('H:i:s', strtotime($loginShift['start']) + ($loginShift['grace_period'] ?? 15) * 60);
                        if ($loginEntry['time'] > $shiftStartWithGrace) {
                            $cellValue = 'LT'; // Late
                            $lateCount++;
                        }
                    } else {
                        // No matching shift for login, check if overtime allowed
                        if ($empOvertimeAllowed) {
                            $cellValue = 'OT'; // Overtime
                            $overtimeCount++;
                        }
                    }

                    // Check for overtime on logout if it's not already marked as LT
                    if ($cellValue !== 'LT' && $logoutEntry && $loginShift) {
                        if (!isTimeInShiftWithGrace($logoutEntry['time'], $loginShift['start'], $loginShift['end'], 0)) {
                            if ($empOvertimeAllowed) {
                                $cellValue = 'OT'; // Overtime
                                $overtimeCount++;
                            }
                        }
                    }
                }
            }
            
            $col = chr(ord('A') + $colIndex);
            $sheet->setCellValue($col . $currentRow, $cellValue);
            
            // Conditional formatting
            $fillColor = null;
            switch ($cellValue) {
                case 'A': $fillColor = 'FF0000'; break; // Red
                case 'P': $fillColor = '00FF00'; break; // Green
                case 'PHD': $fillColor = '4169E1'; break; // Royal Blue
                case 'NHD': $fillColor = '87CEEB'; break; // Sky Blue
                case 'FHD': $fillColor = 'ADD8E6'; break; // Light Blue
                case 'L': $fillColor = 'FFFF00'; break; // Yellow
                case 'WO': $fillColor = 'FFD700'; break; // Darker Yellow (Gold)
                case 'LT': $fillColor = 'FFA500'; break; // Orange
                case 'OT': $fillColor = 'FFC0CB'; break; // Pink
            }

            if ($fillColor) {
                $sheet->getStyle($col . $currentRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($fillColor);
            }
            
            // Add borders
            $sheet->getStyle($col . $currentRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $colIndex++;
        }
        
        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $presentCount);
        
        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $leaveCount);

        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $weekOffCount);

        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $publicHolidayCount);

        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $nationalHolidayCount);

        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $festiveHolidayCount);

        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $lateCount);

        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $overtimeCount);
        
        $col = chr(ord('A') + $colIndex++);
        $sheet->setCellValue($col . $currentRow, $presentCount + $publicHolidayCount + $nationalHolidayCount + $festiveHolidayCount + $leaveCount + $weekOffCount);
        
        // Apply borders to all cells in this row
        $lastCol = chr(ord('A') + $colIndex - 1);
        $sheet->getStyle('A' . $currentRow . ':' . $lastCol . $currentRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        // Bold PR, FHD/NHD, TOT columns
        $prCol = chr(ord('A') + $colIndex - 9); // Adjusted for new columns
        $sheet->getStyle($prCol . $currentRow . ':' . $lastCol . $currentRow)->getFont()->setBold(true);
        
        $currentRow++;
        $sno++;
    }

    // Apply borders to header row and all data rows
    $lastCol = chr(ord('A') + count($headers) - 1);
    $tableEndRow = $currentRow - 1;
    $sheet->getStyle('A' . $tableStartRow . ':' . $lastCol . $tableEndRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    // Auto-size columns
    for ($colIndex = 0; $colIndex < count($headers); $colIndex++) {
        $col = chr(ord('A') + $colIndex);
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    // ================= OUTPUT =================
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="muster_roll_' . date('Y-m-d') . '.xlsx"');
    header('Cache-Control: max-age=0');

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "<br>";
    echo "File: " . $e->getFile() . "<br>";
    echo "Line: " . $e->getLine() . "<br>";
    echo "Stack trace: <pre>" . $e->getTraceAsString() . "</pre>";
}
