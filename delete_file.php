<?php
session_start();
header('Content-Type: application/json');

// PALITAN ayon sa database.sql mo
$table = 'files';
$column = 'file_path';

function reply($ok, $msg = '') {
    echo json_encode(['success' => $ok, 'message' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(false, 'Invalid request');
if (!isset($_SESSION['user_id'])) reply(false, 'Mag-login muna');

$id = (int)(json_decode(file_get_contents('php://input'), true)['id'] ?? 0);

try {
    $pdo = new PDO('mysql:host=127.0.0.1;dbname=architrack;charset=utf8mb4', 'root', '');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmt = $pdo->prepare("SELECT $column FROM $table WHERE id = ?");
    $stmt->execute([$id]);
    $path = $stmt->fetchColumn();
    if ($path === false) reply(false, 'Walang nakitang file');

    $pdo->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]);
} catch (PDOException $e) {
    reply(false, $e->getMessage());
}

$full = __DIR__ . '/uploads/' . basename($path);
if (is_file($full)) unlink($full);

reply(true);