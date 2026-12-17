<?php
require_once __DIR__ . '/config.php';

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}
function require_login(): array {
    $u = current_user();
    if (!$u) { header('Location: login.php'); exit; }
    return $u;
}
function require_admin(): array {
    $u = require_login();
    if ($u['role'] !== 'admin') { http_response_code(403); exit('Admin access only.'); }
    return $u;
}
function json_response(array $data, int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void {
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!$sent || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419); exit('Invalid security token. Refresh the page.');
    }
}

// ===== PRIVACY NG DOCUMENTS =====
// Admin: lahat. Staff: yung uploader ay hindi admin.
function doc_visibility_sql(array $user): string {
  return strtolower((string)($user['role'] ?? ''))==='admin'
    ? '1=1'
    : "(u.role IS NOT NULL AND LOWER(u.role) <> 'admin')";
}

// Para sa download/preview ng iisang file
function can_view_doc(PDO $pdo, array $user, int $id): bool {
  $q=$pdo->prepare('SELECT d.id FROM documents d LEFT JOIN users u ON u.id=d.uploaded_by WHERE d.id=? AND '.doc_visibility_sql($user));
  $q->execute([$id]);
  return (bool)$q->fetch();
}