<?php
date_default_timezone_set('Asia/Kolkata');
error_reporting(E_ALL);
ini_set('display_errors', 1);

use PhpOffice\PhpSpreadsheet\Spreadsheet;

echo "Testing PhpSpreadsheet...<br>";

try {
    require __DIR__ . '/vendor/autoload.php';
    echo "Autoload loaded successfully!<br>";
    
    $spreadsheet = new Spreadsheet();
    echo "Spreadsheet object created!<br>";
    
    echo "All tests passed!";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "<br>";
    echo "Stack trace: " . $e->getTraceAsString();
}
