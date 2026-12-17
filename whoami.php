<?php
require_once 'includes.php';
$u = current_user();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!$u) { http_response_code(401); echo json_encode(['error' => 'login']); exit; }
echo json_encode(['id' => (int)($u['id'] ?? 0), 'role' => strtolower((string)($u['role'] ?? 'staff'))]);