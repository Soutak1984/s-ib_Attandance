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

$stmt = $pdo->query("SELECT * FROM employees ORDER BY employee_id");
$employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

$shiftTimesStmt = $pdo->query("SELECT * FROM shift_times ORDER BY site_id, shift_name");
$shiftTimes = [];
while ($row = $shiftTimesStmt->fetch(PDO::FETCH_ASSOC)) {
    if (!isset($shiftTimes[$row['site_id']])) $shiftTimes[$row['site_id']] = [];
    $shiftTimes[$row['site_id']][$row['shift_name']] = [
        'start' => substr($row['start_time'], 0, 5),
        'end' => substr($row['end_time'], 0, 5)
    ];
}

$message = ''; $messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['create_employee'])) {
        try {
            $ins = $pdo->prepare("INSERT INTO employees (finger_id, employee_id, name, site_id) VALUES (?, ?, ?, ?)");
            $ins->execute([$_POST['new_finger_id'], $_POST['new_employee_id'], $_POST['new_employee_name'], $_POST['new_site_id']]);
            $message = "Employee created!"; $messageType = 'success';
        } catch (Exception $e) {
            $message = "Error: " . $e->getMessage(); $messageType = 'error';
        }
    } elseif (isset($_POST['quick_add'])) {
        try {
            $empStmt = $pdo->prepare("SELECT * FROM employees WHERE employee_id = ?");
            $empStmt->execute([$_POST['employee_id']]);
            $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
            if (!$emp) throw new Exception("Employee not found!");

            $t1 = DateTime::createFromFormat('H:i', $_POST['time1']);
            $t2 = DateTime::createFromFormat('H:i', $_POST['time2']);
            $date2 = $_POST['attendance_date'];
            if ($t2 <= $t1) {
                $dObj = new DateTime($_POST['attendance_date']);
                $dObj->modify('+1 day');
                $date2 = $dObj->format('Y-m-d');
            }

            $ins = $pdo->prepare("INSERT INTO attendance (finger_id, employee_id, site_id, date, time, minute_key) VALUES (?, ?, ?, ?, ?, ?)");
            $ins->execute([$emp['finger_id'], $emp['employee_id'], $emp['site_id'], $_POST['attendance_date'], $_POST['time1'].':00', $_POST['attendance_date'].'_'.$_POST['time1']]);
            $ins->execute([$emp['finger_id'], $emp['employee_id'], $emp['site_id'], $date2, $_POST['time2'].':00', $date2.'_'.$_POST['time2']]);
            
            $message = "Login + Logout added!"; $messageType = 'success';
        } catch (Exception $e) {
            $message = "Error: " . $e->getMessage(); $messageType = 'error';
        }
    } else {
        try {
            $empStmt = $pdo->prepare("SELECT * FROM employees WHERE employee_id = ?");
            $empStmt->execute([$_POST['employee_id']]);
            $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
            if (!$emp) throw new Exception("Employee not found!");
            
            $ins = $pdo->prepare("INSERT INTO attendance (finger_id, employee_id, site_id, date, time, minute_key) VALUES (?, ?, ?, ?, ?, ?)");
            $count = intval($_POST['num_entries']);
            for($i=0; $i<$count; $i++) {
                $t = strtotime($_POST['attendance_time']) + ($i * 300);
                $time = date('H:i:00', $t);
                $ins->execute([$emp['finger_id'], $emp['employee_id'], $emp['site_id'], $_POST['attendance_date'], $time, $_POST['attendance_date'].'_'.substr($time,0,5)]);
            }
            $message = "Added $count entries!"; $messageType = 'success';
        } catch (Exception $e) {
            $message = "Error: " . $e->getMessage(); $messageType = 'error';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mock Entry - SIB Attendance</title>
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
        
        .main-content { padding: 2rem; max-width: 800px; margin: 0 auto; display: flex; flex-direction: column; gap: 2rem; }
        
        .card { background: var(--white); border-radius: var(--radius); padding: 1.5rem; box-shadow: var(--shadow); }
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; }
        .card-title { font-size: 1.1rem; font-weight: 600; color: var(--gray-900); display: flex; align-items: center; gap: 0.5rem; }
        
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .form-group { display: flex; flex-direction: column; gap: 0.4rem; margin-bottom: 1rem; }
        .form-label { font-size: 0.8rem; font-weight: 600; color: var(--gray-500); }
        .form-input { padding: 0.6rem 0.8rem; border: 1px solid var(--gray-200); border-radius: 8px; font-family: inherit; font-size: 0.9rem; outline: none; }
        .form-input:focus { border-color: var(--primary-light); }
        
        .btn { padding: 0.8rem 1.2rem; border-radius: 8px; border: none; font-weight: 600; font-size: 0.9rem; cursor: pointer; display: inline-flex; align-items: center; gap: 0.5rem; transition: all 0.2s; justify-content: center; }
        .btn-primary { background: var(--primary-light); color: var(--white); width: 100%; }
        .btn-outline { background: transparent; border: 1px solid var(--gray-200); color: var(--gray-700); width: 100%; }
        
        .quick-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.8rem; margin-top: 1rem; }
        .quick-btn { padding: 0.6rem; border-radius: 8px; border: 1px solid var(--gray-200); background: var(--gray-50); cursor: pointer; font-size: 0.8rem; font-weight: 600; text-align: center; }
        .quick-btn:hover { background: var(--primary-light); color: var(--white); border-color: var(--primary-light); }
        
        .message { padding: 1rem; border-radius: 8px; margin-bottom: 1rem; font-size: 0.9rem; text-align: center; }
        .message-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .message-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        
        #create-form { display: none; margin-top: 1.5rem; padding-top: 1.5rem; border-top: 2px dashed var(--gray-100); }
    </style>
</head>
<body>

<header class="header">
    <div class="logo">
        <i class="fas fa-plus-circle"></i>
        Mock Attendance
    </div>
    <nav class="nav-links">
        <a href="index.php"><i class="fas fa-arrow-left"></i> Dashboard</a>
        <a href="setup.php"><i class="fas fa-cog"></i> Setup</a>
        <a href="clear_db.php"><i class="fas fa-trash"></i> Clear DB</a>
        <a href="index.php?logout"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </nav>
</header>

<div class="main-content">
    <?php if($message): ?>
        <div class="message message-<?= $messageType ?>"><?= $message ?></div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-keyboard"></i> Manual Entry</div>
        </div>
        <form method="POST">
            <div class="form-group">
                <label class="form-label">Select Employee</label>
                <input type="text" name="employee_id" class="form-input" list="empList" id="emp_input" placeholder="Type or select employee ID..." required>
                <datalist id="empList">
                    <?php foreach ($employees as $emp): ?>
                        <option value="<?= $emp['employee_id'] ?>"><?= $emp['name'] ?> (<?= $emp['site_id'] ?>)</option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            
            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label">Date</label>
                    <input type="date" name="attendance_date" class="form-input" id="date_input" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Time</label>
                    <input type="time" name="attendance_time" class="form-input" value="<?= date('H:i') ?>">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">Number of Entries (spaced 5 mins)</label>
                <input type="number" name="num_entries" class="form-input" value="1" min="1" max="20">
            </div>

            <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> Add Entry</button>
        </form>

        <div style="margin-top: 2rem;">
            <div class="card-title" style="font-size: 0.9rem;"><i class="fas fa-bolt"></i> Quick Shift Actions</div>
            <div class="quick-grid">
                <button type="button" class="quick-btn" onclick="quickAdd(1)">Shift 1</button>
                <button type="button" class="quick-btn" onclick="quickAdd(2)">Shift 2</button>
                <button type="button" class="quick-btn" onclick="quickAdd(3)">Shift 3</button>
            </div>
        </div>

        <button type="button" class="btn btn-outline" style="margin-top: 2rem;" onclick="document.getElementById('create-form').style.display='block'">
            <i class="fas fa-user-plus"></i> Create New Employee
        </button>

        <div id="create-form">
            <div class="card-title" style="margin-bottom: 1rem;"><i class="fas fa-id-badge"></i> New Employee</div>
            <form method="POST">
                <div class="form-grid">
                    <div class="form-group"><label class="form-label">Emp ID</label><input type="text" name="new_employee_id" class="form-input" required></div>
                    <div class="form-group"><label class="form-label">Name</label><input type="text" name="new_employee_name" class="form-input" required></div>
                </div>
                <div class="form-grid">
                    <div class="form-group"><label class="form-label">Finger ID</label><input type="number" name="new_finger_id" class="form-input" required></div>
                    <div class="form-group"><label class="form-label">Site ID</label><input type="text" name="new_site_id" class="form-input" value="SITE001" required></div>
                </div>
                <button type="submit" name="create_employee" class="btn btn-success"><i class="fas fa-check"></i> Create</button>
            </form>
        </div>
    </div>
</div>

<script>
const employees = <?= json_encode($employees) ?>;
const shiftTimes = <?= json_encode($shiftTimes) ?>;
const defaults = { shift1: {s:'08:00',e:'17:00'}, shift2: {s:'16:00',e:'00:00'}, shift3: {s:'00:00',e:'08:00'} };

function quickAdd(num) {
    const eid = document.getElementById('emp_input').value;
    if (!eid) return alert('Select employee first!');
    
    const emp = employees.find(e => e.employee_id === eid);
    const sid = emp ? emp.site_id : 'SITE001';
    const sname = 'shift' + num;
    const times = (shiftTimes[sid] && shiftTimes[sid][sname]) ? shiftTimes[sid][sname] : defaults[sname];
    
    const form = document.createElement('form');
    form.method = 'POST';
    form.style.display = 'none';
    
    const fields = {
        quick_add: 1,
        employee_id: eid,
        attendance_date: document.getElementById('date_input').value,
        time1: times.start || times.s,
        time2: times.end || times.e
    };
    
    for (let k in fields) {
        const input = document.createElement('input');
        input.name = k;
        input.value = fields[k];
        form.appendChild(input);
    }
    
    document.body.appendChild(form);
    form.submit();
}
</script>
</body>
</html>
