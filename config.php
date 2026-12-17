<?php
declare(strict_types=1);
session_start();

define('APP_NAME', 'P.S Taborlupa Architectural Services');
define('BASE_URL', ''); // Example subfolder: '/P.S Taborlupa Architectural Services'. Leave blank at domain root.
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('MAX_UPLOAD_BYTES', 10 * 1024 * 1024); // 10 MB

$DB_HOST = 'localhost';
$DB_NAME = 'architrack';
$DB_USER = 'root';
$DB_PASS = ''; // Set your hosting database password here.

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
         PDO::ATTR_EMULATE_PREPARES => false]
    );
} catch (PDOException $e) {
    http_response_code(500);
    exit('Database connection failed. Check config.php database settings.');
}
