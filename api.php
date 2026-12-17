<?php
require_once 'includes.php';
$user = require_login();
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET') verify_csrf();

if (($_GET['action'] ?? '') === 'me') json_response(['user'=>$user,'csrf'=>csrf_token()]);

if (($_GET['action'] ?? '') === 'projects') {
    if ($method === 'GET') {
        $q = trim($_GET['q'] ?? '');
        $status = trim($_GET['status'] ?? '');
        $sql = 'SELECT p.*,u.name AS creator FROM projects p JOIN users u ON u.id=p.created_by WHERE 1=1';
        $params = [];
        if ($q !== '') { $sql .= ' AND (p.project_code LIKE ? OR p.project_name LIKE ? OR p.client_name LIKE ? OR p.location LIKE ?)'; $like="%$q%"; array_push($params,$like,$like,$like,$like); }
        if ($status !== '') { $sql .= ' AND p.status=?'; $params[]=$status; }
        $sql .= ' ORDER BY p.updated_at DESC';
        $stmt=$pdo->prepare($sql); $stmt->execute($params);
        json_response(['projects'=>$stmt->fetchAll()]);
    }
    $data = json_decode(file_get_contents('php://input'), true) ?? [];
    if ($method === 'POST' || $method === 'PUT') {
        $id = (int)($data['id'] ?? 0);
        $code=trim($data['project_code'] ?? '');
        $name=trim($data['project_name'] ?? '');
        if ($code==='' || $name==='') json_response(['error'=>'Project code at project name ay required.'],422);
        $client=trim($data['client_name'] ?? '');
        $location=trim($data['location'] ?? '');
        $category=trim($data['category'] ?? 'General');
        $status=$data['status'] ?? 'Planning';
        if (!in_array($status,['Planning','Ongoing','On Hold','Completed'],true)) $status='Planning';
        $desc=trim($data['description'] ?? '');
        try {
          if ($method==='POST' || $id===0) {
            $s=$pdo->prepare('INSERT INTO projects(project_code,project_name,client_name,location,category,status,description,created_by) VALUES(?,?,?,?,?,?,?,?)');
            $s->execute([$code,$name,$client,$location,$category,$status,$desc,$user['id']]);
            json_response(['ok'=>true,'id'=>(int)$pdo->lastInsertId()]);
          } else {
            $s=$pdo->prepare('UPDATE projects SET project_code=?,project_name=?,client_name=?,location=?,category=?,status=?,description=? WHERE id=?');
            $s->execute([$code,$name,$client,$location,$category,$status,$desc,$id]);
            json_response(['ok'=>true,'id'=>$id]);
          }
        } catch(PDOException $e) { json_response(['error'=>'Hindi na-save. Baka duplicate ang project code.'],409); }
    }
    if ($method==='DELETE') {
        $id=(int)($data['id'] ?? 0);
        if ($user['role']!=='admin') json_response(['error'=>'Admin lamang ang maaaring mag-delete.'],403);
        $s=$pdo->prepare('DELETE FROM projects WHERE id=?'); $s->execute([$id]);
        json_response(['ok'=>true]);
    }
}
if (($_GET['action'] ?? '') === 'sync' && $method === 'POST') {
    $body=json_decode(file_get_contents('php://input'),true) ?? [];
    $results=[];
    foreach (($body['operations'] ?? []) as $op) {
        $d=$op['data'] ?? [];
        try {
          if (($op['type'] ?? '')==='project-save') {
            $code=trim($d['project_code'] ?? ''); $name=trim($d['project_name'] ?? '');
            if (!$code || !$name) throw new Exception('Missing project code/name');
            $s=$pdo->prepare('INSERT INTO projects(project_code,project_name,client_name,location,category,status,description,created_by) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE project_name=VALUES(project_name),client_name=VALUES(client_name),location=VALUES(location),category=VALUES(category),status=VALUES(status),description=VALUES(description)');
            $s->execute([$code,$name,$d['client_name']??'', $d['location']??'', $d['category']??'General',$d['status']??'Planning',$d['description']??'',$user['id']]);
            $results[]=['key'=>$op['key']??null,'ok'=>true];
          }
        } catch(Throwable $e) { $results[]=['key'=>$op['key']??null,'ok'=>false,'error'=>$e->getMessage()]; }
    }
    json_response(['results'=>$results]);
}
json_response(['error'=>'Unknown action'],404);
