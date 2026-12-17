<?php
require_once 'includes.php';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim($_POST['email'] ?? ''));
    $stmt = $pdo->prepare('SELECT id,name,email,password_hash,role FROM users WHERE email=?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if ($user && password_verify($_POST['password'] ?? '', $user['password_hash'])) {
        session_regenerate_id(true);
        unset($user['password_hash']);
        $_SESSION['user'] = $user;
        header('Location: app.html'); exit;
    }
    $error = 'Mali ang email o password.';
}
?>
<!doctype html><html lang="fil"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Login - P.S Taborlupa Architectural Services</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="assets/css/app.css" rel="stylesheet"></head>
<body class="auth-bg"><main class="container"><div class="auth-card">
<h3 class="fw-bold mb-1">P.S Taborlupa Architectural Services</h3><p class="text-secondary">Architectural Document Management System</p>
<?php if($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf_token())?>">
<label class="form-label">Email</label><input class="form-control mb-3" type="email" name="email" required>
<label class="form-label">Password</label><input class="form-control mb-3" type="password" name="password" required>
<button class="btn btn-primary w-100">Login</button></form>
<div style="text-align:right;margin-top:8px">
  <a href="forgot_password.php">Forgot password?</a>
</div>
<p class="mt-3 mb-0 text-center">Wala pang account? <a href="register.php">Register</a></p></div></main></body></html>
