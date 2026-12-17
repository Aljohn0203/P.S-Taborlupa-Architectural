<?php
require_once 'includes.php';
$user=require_login();

// ===== DELETE =====
// Admin: kahit alin. Staff: sarili lang nilang na-upload.
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='delete') {
  verify_csrf();
  $id=(int)($_POST['id']??0);
  $q=$pdo->prepare('SELECT stored_name,uploaded_by FROM documents WHERE id=?');
  $q->execute([$id]);
  $doc=$q->fetch();
  if (!$doc) exit('Document not found.');
  if ($user['role']!=='admin' && (int)$doc['uploaded_by']!==(int)$user['id']) { http_response_code(403); exit('Hindi ka pinapayagang mag-delete ng dokumentong ito.'); }
  $path=UPLOAD_DIR.basename($doc['stored_name']);
  if (is_file($path)) unlink($path);
  $pdo->prepare('DELETE FROM documents WHERE id=?')->execute([$id]);
  header('Location: app.html#documents'); exit;
}

// ===== UPLOAD =====
if ($_SERVER['REQUEST_METHOD']==='POST') {
  verify_csrf();
  if (!isset($_FILES['document']) || $_FILES['document']['error']!==UPLOAD_ERR_OK) exit('Upload failed.');
  $f=$_FILES['document'];
  if ($f['size']>MAX_UPLOAD_BYTES) exit('Maximum file size is 10 MB.');
  $allowed=['pdf','doc','docx','xls','xlsx','jpg','jpeg','png'];
  $ext=strtolower(pathinfo($f['name'],PATHINFO_EXTENSION));
  if (!in_array($ext,$allowed,true)) exit('File type is not allowed.');
  $projectId=(int)($_POST['project_id']??0) ?: null;
  if ($projectId!==null) {
    $chk=$pdo->prepare('SELECT id FROM projects WHERE id=?');
    $chk->execute([$projectId]);
    if (!$chk->fetch()) exit('Project ID '.$projectId.' was not found. Go back and leave Project ID blank, or use a valid Project ID.');
  }
  if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR,0755,true);
  $stored=bin2hex(random_bytes(16)).'.'.$ext;
  if (!move_uploaded_file($f['tmp_name'],UPLOAD_DIR.$stored)) exit('Cannot save file.');
  $s=$pdo->prepare('INSERT INTO documents(project_id,title,original_name,stored_name,mime_type,file_size,uploaded_by) VALUES(?,?,?,?,?,?,?)');
  $s->execute([$projectId,trim($_POST['title']??$f['name']),$f['name'],$stored,$f['type'],$f['size'],$user['id']]);
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="refresh" content="2;url=app.html#documents"><title>Uploaded</title>
  <style>body{font-family:Segoe UI,Arial,sans-serif;background:#f4f7fb;display:grid;place-items:center;min-height:100vh;margin:0}
  .box{background:#fff;padding:32px 40px;border-radius:16px;box-shadow:0 4px 14px rgba(18,52,90,.12);text-align:center}
  .ok{font-size:48px;color:#198754}h2{color:#12345a;margin:8px 0}p{color:#667}</style></head>
  <body><div class="box"><div class="ok">&#10004;</div><h2>Successfully uploaded!</h2>
  <p>Babalik sa Documents...</p><a href="app.html#documents">Bumalik agad</a></div></body></html>';
  exit;
}