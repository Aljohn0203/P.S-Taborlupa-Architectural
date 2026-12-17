<?php
require_once 'includes.php';

if (($_SESSION['user']['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Admin lamang.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: users.php'); exit;
}
verify_csrf();

$id = (int)($_POST['user_id'] ?? 0);
if ($id === (int)$_SESSION['user']['id']) {
    exit('Hindi mo mabubura ang sarili mong account. <a href="users.php">Bumalik</a>');
}

try {
    $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
} catch (PDOException $e) {
    exit('Hindi mabura dahil may records pang naka-link sa user na ito. <a href="users.php">Bumalik</a>');
}
header('Location: users.php'); exit;