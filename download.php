<?php
require_once 'includes.php';
$user=require_login();

$id=(int)($_GET['id']??0);
$q=$pdo->prepare('SELECT stored_name,original_name,uploaded_by FROM documents WHERE id=?');
$q->execute([$id]);
$row=$q->fetch();
if (!$row) { http_response_code(404); exit('Document not found.'); }

// Admin: lahat. Staff: sarili lang nilang na-upload.
if ($user['role']!=='admin' && (int)$row['uploaded_by']!==(int)$user['id']) {
  http_response_code(403);
  exit('Hindi mo puwedeng buksan ang dokumentong ito.');
}

$path=UPLOAD_DIR.basename($row['stored_name']);
if (!is_file($path)) { http_response_code(404); exit('File is missing on the server.'); }

$safe=preg_replace('/[^\w.\- ]+/u','_',$row['original_name']);
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="'.$safe.'"; filename*=UTF-8\'\''.rawurlencode($row['original_name']));
header('Content-Length: '.filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);