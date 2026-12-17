<?php
require_once 'includes.php';
require_admin();
if ($_SERVER['REQUEST_METHOD']==='POST') {
 verify_csrf();
 $id=(int)($_POST['id']??0); $role=$_POST['role']??'staff';
 if (in_array($role,['admin','staff'],true)) { $s=$pdo->prepare('UPDATE users SET role=? WHERE id=?'); $s->execute([$role,$id]); }
 header('Location: users.php'); exit;
}
$users=$pdo->query('SELECT id,name,email,role,created_at FROM users ORDER BY created_at DESC')->fetchAll();
?>
<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>User management</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><style>
body{background:linear-gradient(135deg,#eef4ff,#f6f9ff)!important;font-family:"Segoe UI",system-ui,Arial,sans-serif;min-height:100vh;margin:0}
body::before{content:"P.S Taborlupa Architectural Services";display:block;background:linear-gradient(90deg,#12345a,#0d6efd);color:#fff;font-weight:700;font-size:24px;padding:18px 28px;box-shadow:0 2px 8px rgba(0,0,0,.15);margin-bottom:28px}
h1,h2{color:#12345a;font-weight:700}
a[href*="app.html"]{display:inline-block;background:#fff;color:#12345a;padding:8px 16px;border:1px solid #d0d5dd;border-radius:10px;text-decoration:none;font-weight:600;margin:6px 0 20px}
a[href*="app.html"]:hover{background:#12345a;color:#fff}
table{width:100%;background:#fff;border-collapse:separate!important;border-spacing:0;border-radius:16px;overflow:hidden;box-shadow:0 4px 14px rgba(18,52,90,.10)}
th{background:#12345a!important;color:#fff!important;font-weight:600;padding:14px 16px!important;border:0!important}
td{padding:14px 16px!important;border-top:1px solid #eef1f6!important;vertical-align:middle}
tbody tr:hover td{background:#f3f7ff!important}
td:nth-child(3){font-weight:600;color:#12345a;text-transform:capitalize}
select{border-radius:10px!important;border:1px solid #d0d5dd!important;padding:8px 12px!important}
button,.btn{border-radius:10px!important;font-weight:600!important;background:#12345a!important;border-color:#12345a!important;color:#fff!important}
button:hover,.btn:hover{background:#0d2744!important}
</style></head><body class="container py-4">
<h3>User Management</h3>
<a href="app.html">Back to app</a>
<div class="table-responsive mt-3">
<table class="table">
  <tr><th>Name</th><th>Email</th><th>Role</th><th>Change role</th></tr>
  <?php foreach($users as $u): ?>
  <tr>
    <td><?=htmlspecialchars($u['name'])?></td>
    <td><?=htmlspecialchars($u['email'])?></td>
    <td><?=$u['role']?></td>
    <td>
      <div class="d-flex align-items-center gap-2">

        <form method="post" class="d-flex gap-2 m-0">
          <input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf_token())?>">
          <input type="hidden" name="id" value="<?=$u['id']?>">
          <select class="form-select" name="role" style="width:140px;flex:none">
            <option value="staff" <?=$u['role']==='staff'?'selected':''?>>Staff</option>
            <option value="admin" <?=$u['role']==='admin'?'selected':''?>>Admin</option>
          </select>
          <button class="btn btn-primary">Save</button>
        </form>

        <form method="post" action="delete_user.php" class="m-0"
      onsubmit="return confirm('Sigurado ka bang buburahin ang user na ito?')">
  <input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf_token())?>">
  <input type="hidden" name="user_id" value="<?=(int)$u['id']?>">
  <button style="background:#c0392b !important;border:1px solid #c0392b !important;color:#fff !important;border-radius:10px;padding:8px 14px;font-weight:600">Delete</button>
</form>

      </div>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
</body></html>    
