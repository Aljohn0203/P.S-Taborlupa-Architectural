<?php
ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);
session_start();

/* ====== I-EDIT KUNG KAILANGAN ====== */
const DB_HOST = '127.0.0.1';
const DB_NAME = 'architrack';
const DB_USER = 'root';
const DB_PASS = '';
/* =================================== */

const UPLOAD_DIR = __DIR__ . '/uploads/';
const MAX_BYTES = 10485760; // 10 MB
const ALLOWED_EXT = ['pdf','doc','docx','xls','xlsx','csv','ppt','pptx','jpg','jpeg','png','gif','webp','txt','dwg','dxf','zip'];
const INLINE_MIME = ['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];

function clean() { while (ob_get_level() > 0) { ob_end_clean(); } }
function out($data, $code = 200) {
    clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function cut($value, $max) {
    if (!is_scalar($value)) return '';
    $value = trim((string)$value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
}
function contentOk($path, $ext) {
    if (in_array($ext, ['jpg','jpeg','png','gif','webp'], true)) return @getimagesize($path) !== false;
    if ($ext === 'pdf') { $h = @file_get_contents($path, false, null, 0, 5); return $h !== false && strpos($h, '%PDF') === 0; }
    if (in_array($ext, ['docx','xlsx','pptx','zip'], true)) { $h = @file_get_contents($path, false, null, 0, 2); return $h === 'PK'; }
    return true;
}

$s = $_SESSION ?? [];
$uid = $s['user_id'] ?? $s['uid'] ?? $s['id'] ?? ($s['user']['id'] ?? null);
$role = $s['role'] ?? $s['user_role'] ?? ($s['user']['role'] ?? 'staff');
if (!$uid) out(['error' => 'Hindi ka naka-login.'], 401);
$uid = (int)$uid;
$isAdmin = (strtolower(trim((string)$role)) === 'admin');
// Admin: lahat. Staff: sarili at upload ng ibang staff, hindi ang kay admin.
function visSql($isAdmin, $uid) {
    return $isAdmin
        ? '1=1'
        : "(d.uploaded_by = " . (int)$uid . " OR (u.role IS NOT NULL AND LOWER(u.role) <> 'admin'))";
}

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Exception $e) { out(['error' => 'Hindi makakonekta sa database: ' . $e->getMessage()], 500); }

try {
    switch ($_GET['api'] ?? '') {

    case 'list':
        $dcols = array_column($pdo->query('SHOW COLUMNS FROM documents')->fetchAll(), 'Field');
        $ucols = array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(), 'Field');
        $dateCol = null; $nameCol = null;
        foreach (['created_at','uploaded_at','date_uploaded','created'] as $c) { if (in_array($c, $dcols, true)) { $dateCol = $c; break; } }
        foreach (['name','full_name','username'] as $c) { if (in_array($c, $ucols, true)) { $nameCol = $c; break; } }
        $dateSql = $dateCol ? "d.$dateCol" : 'NULL';
        $nameSql = $nameCol ? "u.$nameCol" : "''";
        $rows = $pdo->query("SELECT d.id, d.project_id, d.title, d.original_name, d.file_size, d.uploaded_by,
                                    $dateSql AS uploaded_at, $nameSql AS uploader, p.project_name, p.project_code
                             FROM documents d
                             LEFT JOIN users u ON u.id = d.uploaded_by
                                                          LEFT JOIN projects p ON p.id = d.project_id
                             WHERE " . visSql($isAdmin, $uid) . "
                             ORDER BY d.id DESC LIMIT 1000")->fetchAll();
                             
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['project_id'] = $r['project_id'] !== null ? (int)$r['project_id'] : null;
            $r['file_size'] = (int)$r['file_size'];
            $r['can_delete'] = $isAdmin || (int)$r['uploaded_by'] === $uid;
        }
        unset($r);
        out(['items' => $rows]);

    case 'upload':
        if (empty($_FILES['files'])) out(['error' => 'Walang file na natanggap. Posibleng masyadong malaki; tingnan ang upload_max_filesize at post_max_size sa php.ini.'], 400);
        $pid = (int)($_POST['project_id'] ?? 0);
        if ($pid) {
            $st = $pdo->prepare('SELECT id FROM projects WHERE id = ?');
            $st->execute([$pid]);
            if (!$st->fetch()) $pid = 0;
        }
        $title = cut($_POST['title'] ?? '', 255);
        if (!is_dir(UPLOAD_DIR)) { @mkdir(UPLOAD_DIR, 0775, true); }
        $names = (array)$_FILES['files']['name'];
        $one = count($names) === 1;
        $saved = 0; $errors = [];
        foreach ($names as $i => $orig) {
            $err = $_FILES['files']['error'][$i];
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            $orig = cut(preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', (string)$orig))), 255);
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) { $errors[] = "$orig: masyadong malaki"; continue; }
            if ($err !== UPLOAD_ERR_OK) { $errors[] = "$orig: nabigo ang upload (code $err)"; continue; }
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if (!in_array($ext, ALLOWED_EXT, true)) { $errors[] = "$orig: hindi pinapayagang uri ng file"; continue; }
            $size = (int)$_FILES['files']['size'][$i];
            if ($size <= 0 || $size > MAX_BYTES) { $errors[] = "$orig: dapat hindi lalampas sa 10 MB"; continue; }
            $tmp = $_FILES['files']['tmp_name'][$i];
            if (!contentOk($tmp, $ext)) { $errors[] = "$orig: hindi tugma ang laman sa uri ng file"; continue; }
            $stored = bin2hex(random_bytes(16)) . '.' . $ext;
            $dest = UPLOAD_DIR . $stored;
            if (!move_uploaded_file($tmp, $dest)) { $errors[] = "$orig: hindi ma-save sa uploads folder"; continue; }
            $mime = function_exists('mime_content_type') ? (string)@mime_content_type($dest) : '';
            if ($mime === '') $mime = 'application/octet-stream';
            $t = ($one && $title !== '') ? $title : cut(pathinfo($orig, PATHINFO_FILENAME), 255);
            try {
                $pdo->prepare('INSERT INTO documents (project_id, title, original_name, stored_name, mime_type, file_size, uploaded_by) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$pid ?: null, $t, $orig, $stored, $mime, $size, $uid]);
                $saved++;
            } catch (Throwable $e) {
                @unlink($dest);
                $errors[] = "$orig: " . $e->getMessage();
            }
        }
        out(['ok' => $saved > 0, 'saved' => $saved, 'errors' => $errors]);

    case 'rename':
    case 'delete':
        $in = json_decode(file_get_contents('php://input'), true);
        $id = (int)($in['id'] ?? 0);
        $st = $pdo->prepare('SELECT id, stored_name, uploaded_by FROM documents WHERE id = ?');
        $st->execute([$id]);
        $d = $st->fetch();
        if (!$d) out(['error' => 'Hindi nahanap ang dokumento.'], 404);
        if (!($isAdmin || (int)$d['uploaded_by'] === $uid)) out(['error' => 'Wala kang pahintulot na baguhin o burahin ito.'], 403);
        if ($_GET['api'] === 'rename') {
            $t = cut($in['title'] ?? '', 255);
            if ($t === '') out(['error' => 'Ilagay ang pamagat.'], 400);
            $pdo->prepare('UPDATE documents SET title = ? WHERE id = ?')->execute([$t, $id]);
            out(['ok' => true]);
        }
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
        $path = UPLOAD_DIR . basename((string)$d['stored_name']);
        if (is_file($path)) @unlink($path);
        out(['ok' => true]);

    case 'file':
                $st = $pdo->prepare('SELECT d.original_name, d.stored_name, d.mime_type
                             FROM documents d LEFT JOIN users u ON u.id = d.uploaded_by
                             WHERE d.id = ? AND ' . visSql($isAdmin, $uid));
        $st->execute([(int)($_GET['id'] ?? 0)]);
        $d = $st->fetch();
        $path = $d ? UPLOAD_DIR . basename((string)$d['stored_name']) : '';
        if (!$d || !is_file($path)) out(['error' => 'Hindi nahanap ang file.'], 404);
        $ext = strtolower(pathinfo($d['stored_name'], PATHINFO_EXTENSION));
        $inline = (($_GET['mode'] ?? '') === 'view') && isset(INLINE_MIME[$ext]);
        $mime = $inline ? INLINE_MIME[$ext] : ($d['mime_type'] ?: 'application/octet-stream');
        $fname = $d['original_name'] ?: ('document.' . $ext);
        clean();
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="document.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($fname));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;

    default:
        out(['error' => 'Hindi kilalang action.'], 400);
    }
} catch (Throwable $e) { out(['error' => 'Error sa server: ' . $e->getMessage()], 500); }