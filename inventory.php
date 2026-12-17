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

const SECTIONS = ['E', 'P', 'S', 'A'];

function out($data, $code = 200) {
    while (ob_get_level() > 0) { ob_end_clean(); }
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
function cleanRows($rows) {
    $items = [];
    if (!is_array($rows)) return $items;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $items[] = [
            'qty' => cut($r['qty'] ?? '', 30),
            'unit' => cut($r['unit'] ?? '', 30),
            'description' => cut($r['description'] ?? '', 500),
            'brand' => cut($r['brand'] ?? '', 150),
            'location' => cut($r['location'] ?? '', 150),
            'remarks' => cut($r['remarks'] ?? '', 300),
            'photo' => max(0, (int)($r['photo'] ?? 0)),
        ];
        if (count($items) >= 500) break;
    }
    return $items;
}
function blankSection() {
    return [
        'project' => '', 'scope_of_work' => '', 'reference_no' => '', 'form_date' => null,
        'prepared_by' => '', 'prepared_pos' => 'APPRENTICE',
        'prepared_by_2' => '', 'prepared_pos_2' => '',
        'prepared_by_3' => '', 'prepared_pos_3' => '',
        'rows' => [],
    ];
}
/* Gawing {E:{...},P:{...},S:{...},A:{...}} ang laman ng items. Sinusuportahan ang mga lumang form. */
function toSections($raw, $group, $rec = []) {
    $data = json_decode($raw, true);
    if (!is_array($data)) $data = [];
    $out = [];
    foreach (SECTIONS as $k) { $out[$k] = blankSection(); }

    // Bagong format
    if (isset($data['sections']) && is_array($data['sections'])) {
        foreach (SECTIONS as $k) {
            if (isset($data['sections'][$k]) && is_array($data['sections'][$k])) {
                $out[$k] = array_merge($out[$k], $data['sections'][$k]);
            }
            $out[$k]['rows'] = cleanRows($out[$k]['rows'] ?? []);
        }
        return $out;
    }

    // Lumang format: iisa ang detalye para sa lahat ng tab
    $isMap = isset($data['E']) || isset($data['P']) || isset($data['S']) || isset($data['A']);
    $g = in_array($group, SECTIONS, true) ? $group : 'A';
    foreach (SECTIONS as $k) {
        $out[$k]['project'] = (string)($rec['project'] ?? '');
        $out[$k]['scope_of_work'] = (string)($rec['scope_of_work'] ?? '');
        $out[$k]['reference_no'] = (string)($rec['reference_no'] ?? '');
        $out[$k]['form_date'] = $rec['form_date'] ?? null;
        $out[$k]['prepared_by'] = (string)($rec['prepared_by'] ?? '');
        $out[$k]['prepared_by_2'] = (string)($rec['prepared_by_2'] ?? '');
        $out[$k]['prepared_by_3'] = (string)($rec['prepared_by_3'] ?? '');
        if ($isMap) $out[$k]['rows'] = cleanRows($data[$k] ?? []);
    }
    if (!$isMap) $out[$g]['rows'] = cleanRows($data);
    return $out;
}
/* Larawan galing sa browser (data URL). Maliit na JPEG lang ang tinatanggap. */
function decodePhoto($d) {
    if (!is_string($d) || strpos($d, 'data:image/') !== 0) return null;
    $c = strpos($d, ',');
    if ($c === false) return null;
    $b64 = substr($d, $c + 1);
    $bin = base64_decode($b64, true);
    if ($bin === false || $bin === '' || strlen($bin) > 450000) return null;
    $info = @getimagesizefromstring($bin);
    if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return null;
    return [$b64, $info['mime']];
}

$s = $_SESSION ?? [];
$uid = $s['user_id'] ?? $s['uid'] ?? $s['id'] ?? ($s['user']['id'] ?? null);
$role = $s['role'] ?? $s['user_role'] ?? ($s['user']['role'] ?? 'staff');
$uname = $s['name'] ?? $s['user_name'] ?? $s['full_name'] ?? ($s['user']['name'] ?? '');
if (!$uid) {
    if (isset($_GET['api'])) out(['error' => 'Hindi ka naka-login.'], 401);
    header('Location: login.php'); exit;
}
$uid = (int)$uid;
$isAdmin = (strtolower(trim((string)$role)) === 'admin');

/* ---------------- API ---------------- */
if (isset($_GET['api'])) {
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Exception $e) { out(['error' => 'Hindi makakonekta sa database: ' . $e->getMessage()], 500); }

    $can = function ($row) { return true; };   // lahat ng naka-login (admin at staff) ay puwedeng mag-edit

    try {
        switch ($_GET['api']) {

        case 'list':
            $rows = $pdo->query('SELECT id, form_group, project, reference_no, form_date, prepared_by, created_by, updated_at FROM material_inventory ORDER BY updated_at DESC LIMIT 300')->fetchAll();
            foreach ($rows as &$r) {
                $r['can_edit'] = $can($r);
                $r['can_delete'] = $isAdmin;
            }
            unset($r);
            out(['items' => $rows]);

        case 'get':
            $st = $pdo->prepare('SELECT * FROM material_inventory WHERE id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r) out(['error' => 'Hindi nahanap ang form.'], 404);
            $r['sections'] = toSections($r['items'], $r['form_group'], $r);
            // Mga dagdag na tab (pangalan, kulay, at laman) kung mayroon
            $dj = json_decode($r['items'], true);
            $r['meta'] = (is_array($dj) && is_array($dj['meta'] ?? null)) ? $dj['meta'] : [];
            foreach ($r['meta'] as $m) {
                $mk = is_array($m) ? (string)($m['key'] ?? '') : '';
                if ($mk !== '' && !isset($r['sections'][$mk]) && is_array($dj['sections'][$mk] ?? null)) {
                    $x = array_merge(blankSection(), $dj['sections'][$mk]);
                    $x['rows'] = cleanRows($x['rows'] ?? []);
                    $r['sections'][$mk] = $x;
                }
            }
            unset($r['items']);
            $r['can_edit'] = $can($r);
            out($r);

        case 'save':
            $in = json_decode(file_get_contents('php://input'), true);
            if (!is_array($in)) out(['error' => 'Hindi valid ang data.'], 400);

            // Listahan ng mga tab (pangalan at kulay). Kung wala, E, P, S, A ang gagamitin.
            $meta = []; $keys = [];
            foreach ((is_array($in['meta'] ?? null) ? $in['meta'] : []) as $m) {
                if (!is_array($m)) continue;
                $mk = substr(preg_replace('/[^A-Za-z0-9]/', '', (string)($m['key'] ?? '')), 0, 20);
                if ($mk === '' || isset($keys[$mk]) || count($keys) >= 30) continue;
                $mc = $m['color'] ?? '';
                $mn = cut($m['name'] ?? '', 60);
                $keys[$mk] = true;
                                $meta[] = ['key' => $mk, 'name' => $mn !== '' ? $mn : $mk, 'color' => (is_string($mc) && preg_match('/^#[0-9a-fA-F]{6}$/', $mc)) ? $mc : '#1e88e5', 'hidden' => !empty($m['hidden'])];
            }
            if (!$meta) {
                foreach (SECTIONS as $dk) { $keys[$dk] = true; $meta[] = ['key' => $dk, 'name' => $dk, 'color' => '#1e88e5']; }
            }
            $keyList = array_map('strval', array_keys($keys));
            $group = in_array($in['form_group'] ?? '', $keyList, true) ? $in['form_group'] : $keyList[0];
            $given = is_array($in['sections'] ?? null) ? $in['sections'] : [];
            $sections = [];
            foreach ($keyList as $k) {
                $sec = is_array($given[$k] ?? null) ? $given[$k] : [];
                $d = $sec['form_date'] ?? '';
                $sections[$k] = [
                    'project' => cut($sec['project'] ?? '', 255),
                    'scope_of_work' => cut($sec['scope_of_work'] ?? '', 255),
                    'reference_no' => cut($sec['reference_no'] ?? '', 100),
                    'form_date' => (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null,
                    'prepared_by' => cut($sec['prepared_by'] ?? '', 150),
                    'prepared_pos' => cut($sec['prepared_pos'] ?? '', 100),
                    'prepared_by_2' => cut($sec['prepared_by_2'] ?? '', 150),
                    'prepared_pos_2' => cut($sec['prepared_pos_2'] ?? '', 100),
                    'prepared_by_3' => cut($sec['prepared_by_3'] ?? '', 150),
                    'prepared_pos_3' => cut($sec['prepared_pos_3'] ?? '', 100),
                    'rows' => cleanRows($sec['rows'] ?? []),
                ];
            }

            // Ang ipapakita sa listahan: ang kasalukuyang tab, o ang unang tab na may laman
            $main = $sections[$group];
            if ($main['project'] === '' && $main['reference_no'] === '') {
                foreach ($keyList as $k) {
                    if ($sections[$k]['project'] !== '' || $sections[$k]['reference_no'] !== '') { $main = $sections[$k]; break; }
                }
            }

            $fields = [
                'form_group' => in_array($group, SECTIONS, true) ? $group : 'E',
                'project' => $main['project'],
                'scope_of_work' => $main['scope_of_work'],
                'reference_no' => $main['reference_no'],
                'form_date' => $main['form_date'],
                'prepared_by' => $main['prepared_by'],
                'prepared_by_2' => $main['prepared_by_2'],
                'prepared_by_3' => $main['prepared_by_3'],
                'items' => json_encode(['sections' => $sections, 'meta' => $meta], JSON_UNESCAPED_UNICODE),
            ];
            // Gamitin lang ang mga column na umiiral sa table
            $cols = array_column($pdo->query('SHOW COLUMNS FROM material_inventory')->fetchAll(), 'Field');
            $fields = array_intersect_key($fields, array_flip($cols));

            $id = (int)($in['id'] ?? 0);
            if ($id) {
                $st = $pdo->prepare('SELECT created_by FROM material_inventory WHERE id = ?');
                $st->execute([$id]); $r = $st->fetch();
                if (!$r) out(['error' => 'Hindi nahanap ang form.'], 404);
                if (!$can($r)) out(['error' => 'Wala kang pahintulot na baguhin ito.'], 403);
                $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($fields)));
                $pdo->prepare("UPDATE material_inventory SET $set WHERE id = ?")->execute(array_merge(array_values($fields), [$id]));
            } else {
                $fields['created_by'] = $uid;
                $names = implode(', ', array_keys($fields));
                $marks = implode(', ', array_fill(0, count($fields), '?'));
                $pdo->prepare("INSERT INTO material_inventory ($names) VALUES ($marks)")->execute(array_values($fields));
                $id = (int)$pdo->lastInsertId();
            }
            out(['ok' => true, 'id' => $id]);

        case 'delete':
            $in = json_decode(file_get_contents('php://input'), true);
            $id = (int)($in['id'] ?? 0);
            if (!$isAdmin) out(['error' => 'Admin lang ang puwedeng mag-delete ng form.'], 403);
            $st = $pdo->prepare('SELECT id FROM material_inventory WHERE id = ?');
            $st->execute([$id]);
            if (!$st->fetch()) out(['error' => 'Hindi nahanap.'], 404);
            $pdo->prepare('DELETE FROM material_inventory WHERE id = ?')->execute([$id]);
            out(['ok' => true]);

        /* ---------- Materials Catalog (may larawan) ---------- */
        case 'cat_list':
            $rows = $pdo->query("SELECT id, name, keywords, (photo IS NOT NULL AND photo <> '') AS has_photo, UNIX_TIMESTAMP(updated_at) AS v FROM material_catalog ORDER BY name ASC LIMIT 2000")->fetchAll();
            foreach ($rows as &$r) {
                $r['id'] = (int)$r['id'];
                $r['has_photo'] = (bool)$r['has_photo'];
                $r['v'] = (int)$r['v'];
                $r['keywords'] = (string)$r['keywords'];
            }
            unset($r);
            out(['items' => $rows, 'can_delete' => $isAdmin]);

        case 'cat_save':
            $in = json_decode(file_get_contents('php://input'), true);
            if (!is_array($in)) out(['error' => 'Hindi valid ang data.'], 400);
            $name = cut($in['name'] ?? '', 150);
            if ($name === '') out(['error' => 'Kailangan ng pangalan ng materyal.'], 400);
            $kw = cut($in['keywords'] ?? '', 255);
            $photo = null; $mime = null;
            if (isset($in['photo']) && $in['photo'] !== '' && $in['photo'] !== null) {
                $p = decodePhoto($in['photo']);
                if (!$p) out(['error' => 'Hindi valid o masyadong malaki ang larawan.'], 400);
                list($photo, $mime) = $p;
            }
            $id = (int)($in['id'] ?? 0);
            if (!$id) {
                // kung may materyal nang kapareho ang pangalan, ito ang i-update (walang doble)
                $st = $pdo->prepare('SELECT id FROM material_catalog WHERE LOWER(name) = LOWER(?) LIMIT 1');
                $st->execute([$name]);
                $ex = $st->fetch();
                if ($ex) $id = (int)$ex['id'];
            }
            if ($id) {
                $st = $pdo->prepare('SELECT id FROM material_catalog WHERE id = ?');
                $st->execute([$id]);
                if (!$st->fetch()) out(['error' => 'Hindi nahanap ang materyal.'], 404);
                $sets = ['name = ?']; $params = [$name];
                if (array_key_exists('keywords', $in)) { $sets[] = 'keywords = ?'; $params[] = $kw; }
                if ($photo !== null) { $sets[] = 'photo = ?'; $params[] = $photo; $sets[] = 'photo_mime = ?'; $params[] = $mime; }
                $params[] = $id;
                $pdo->prepare('UPDATE material_catalog SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
            } else {
                $pdo->prepare('INSERT INTO material_catalog (name, keywords, photo, photo_mime, created_by) VALUES (?,?,?,?,?)')
                    ->execute([$name, $kw, $photo, $mime, $uid]);
                $id = (int)$pdo->lastInsertId();
            }
            out(['ok' => true, 'id' => $id]);

        case 'cat_delete':
            $in = json_decode(file_get_contents('php://input'), true);
            if (!$isAdmin) out(['error' => 'Admin lang ang puwedeng mag-delete sa catalog.'], 403);
            $pdo->prepare('DELETE FROM material_catalog WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
            out(['ok' => true]);

        case 'photo':
            $st = $pdo->prepare('SELECT photo, photo_mime FROM material_catalog WHERE id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r || $r['photo'] === null || $r['photo'] === '') { while (ob_get_level() > 0) { ob_end_clean(); } http_response_code(404); exit; }
            $bin = base64_decode($r['photo'], true);
            if ($bin === false) { while (ob_get_level() > 0) { ob_end_clean(); } http_response_code(404); exit; }
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: ' . ($r['photo_mime'] ?: 'image/jpeg'));
            header('Cache-Control: private, max-age=86400');
            header('Content-Length: ' . strlen($bin));
            echo $bin;
            exit;

        default:
            out(['error' => 'Hindi kilalang action.'], 400);
        }
    } catch (Throwable $e) { out(['error' => 'Error sa server: ' . $e->getMessage()], 500); }
}
?>
<!doctype html>
<html lang="fil"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Material Inventory - P.S Taborlupa Architectural Services</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  body{background:#f3f6fb}
  .sheet{background:#fff;border-radius:14px;padding:24px;max-width:1150px;margin:0 auto}
  .title{font-size:2rem;font-weight:700;letter-spacing:.5px;text-align:center}
  .grid-info{display:grid;grid-template-columns:130px 1fr 150px 220px;gap:6px 10px;align-items:center;margin:18px 0}
  .grid-info label{text-align:right;font-weight:500}
  .inv th{background:#d9d9d9;text-align:center;border:2px solid #000!important;font-weight:600}
  .inv td{border:1px solid #000!important;padding:0}
  .inv td input{width:100%;border:0;padding:6px 8px;background:transparent;outline:none}
  .inv td input:focus{background:#eef4ff}
  .inv tbody tr:nth-child(odd) td{background:#f1f1f1}
  .sigs{display:flex;gap:28px;justify-content:center;flex-wrap:wrap;margin-top:28px}
  .sig{width:300px;text-align:center}
  .sig .nm{width:100%;border:0;border-bottom:1px solid #000;text-align:center;font-size:1.1rem;padding:4px;background:transparent;outline:none}
  .sig .cap{font-size:.8rem;margin-top:4px}
  .sig .pos{border:0;border-bottom:1px dotted #999;text-align:left;font-size:.8rem;width:140px;background:transparent;outline:none}
  .tabs{display:flex;gap:4px;flex-wrap:wrap;border-top:1px solid #d5dde8;margin-top:22px;padding-top:10px}
  .tabbtn{border:0;background:#f1f3f7;padding:8px 18px;border-radius:8px 8px 0 0;font-weight:600;color:#44546a;border-bottom:4px solid var(--c)}
  .tabbtn:hover{background:#e6eaf2}
  .tabbtn.on{background:#fff;color:#000;box-shadow:0 -2px 0 #dfe5ef inset;border-bottom-width:5px}
  .secname{font-size:1.05rem;font-weight:600;text-align:center;margin-bottom:6px}
  .tabs{align-items:flex-end}
  .addtab{border:0;background:#f1f3f7;width:38px;height:38px;border-radius:8px;font-size:1.4rem;font-weight:700;color:#44546a;line-height:1}
  .addtab:hover{background:#e0e6f0}
  .tabbtn{white-space:nowrap}
  .caret{margin-left:8px;opacity:.7;padding:0 4px;border-radius:4px}
  .caret:hover{background:#e0e6f0;opacity:1}
  .dd{position:fixed;z-index:999;background:#fff;border:1px solid #cfd8e6;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.18);padding:6px;min-width:200px}
  .dd button{display:block;width:100%;text-align:left;border:0;background:transparent;padding:7px 10px;border-radius:6px}
  .dd button:hover:not(:disabled){background:#eef4ff}
  .dd button:disabled{opacity:.4}
  .dd .sw{display:inline-block;width:22px;height:22px;border-radius:50%;margin:3px;cursor:pointer;box-shadow:0 0 0 1px #ccc;border:2px solid #fff}
  /* larawan ng materyal at catalog */
  .inv td.ph{width:64px;text-align:center}
  .thumb{width:44px;height:44px;object-fit:cover;border-radius:6px;cursor:zoom-in;display:block;margin:2px auto}
    .addph{border:1px solid #0d5bc6;background:#fff;color:#111;height:30px;padding:0 8px;border-radius:8px;display:block;margin:2px auto;font-size:.85rem;white-space:nowrap}
  .addph:hover{background:#eef4ff}
  .sugg{position:fixed;z-index:1200;background:#fff;border:1px solid #cfd8e6;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.2);padding:4px;max-height:340px;overflow:auto}
  .sugg .si{display:flex;align-items:center;gap:10px;padding:5px 8px;border-radius:6px;cursor:pointer}
  .sugg .si:hover,.sugg .si.on{background:#eef4ff}
  .sugg .si img,.sugg .ni{width:44px;height:44px;object-fit:cover;border-radius:6px;flex:none}
  .ni{background:#eef1f6;display:inline-block}
  .ov{position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:2000;display:flex;align-items:center;justify-content:center;padding:16px}
  .lb{background:#fff;border-radius:12px;padding:14px;max-width:min(92vw,560px);text-align:center}
  .lb img{max-width:100%;max-height:70vh;border-radius:8px}
  .cm{background:#fff;border-radius:12px;padding:18px;width:min(96vw,860px);max-height:90vh;overflow:auto}
  .cm .row-i{display:flex;align-items:center;gap:12px;padding:8px 0;border-top:1px solid #edf1f6}
  .cm .row-i img,.cm .row-i .ni{width:56px;height:56px;object-fit:cover;border-radius:8px;flex:none}
  @media print{
    body{background:#fff}.no-print{display:none!important}.sheet{padding:0;max-width:none}
    input,select{border:0!important;background:transparent!important;appearance:none}
    .inv td input{padding:4px 6px}.rm{display:none}.sig .pos{border:0}
    .sigs{flex-wrap:nowrap!important;justify-content:space-between;gap:16px;margin-top:40px}
    .sig{flex:1 1 0;width:auto!important;min-width:0}
    .sig .nm{border-bottom:1px solid #000!important;text-align:center}
    .sig .cap{display:flex;justify-content:center;align-items:baseline;gap:6px}
    .sig .pos{text-align:left;width:auto!important;field-sizing:content;min-width:0;flex:0 0 auto;border:0!important}
    .sig .pos::placeholder{color:transparent}
  }
</style></head>
<body>
<nav class="navbar navbar-dark bg-primary no-print"><div class="container-fluid">
  <a class="navbar-brand fw-bold" href="app.html">&larr; P.S Taborlupa Architectural Services</a>
  <span class="text-white small">Material Inventory</span>
</div></nav>

<div class="container-fluid py-3">
  <div id="msg" class="no-print"></div>
  <div id="view"></div>
</div>

<script>
const ME = <?= json_encode($uname) ?>;
const GROUPS = { E: '"E" AMA-004', P: '"P" AMA-003', S: '"S" AMA-002', A: '"A" AMA-001' };
const COLORS = { E: '#e53935', P: '#1e88e5', S: '#d81b60', A: '#43a047' };
const DEFAULT_GROUPS = Object.assign({}, GROUPS), DEFAULT_COLORS = Object.assign({}, COLORS);
const PALETTE = ['#e53935','#1e88e5','#d81b60','#43a047','#fb8c00','#8e24aa','#00897b','#6d4c41','#546e7a'];
function applyMeta(meta) {
  Object.keys(GROUPS).forEach(k => { delete GROUPS[k]; delete COLORS[k]; });
  if (Array.isArray(meta) && meta.length) {
    meta.forEach(m => { GROUPS[m.key] = m.name; COLORS[m.key] = m.color; });
  } else {
    Object.assign(GROUPS, DEFAULT_GROUPS); Object.assign(COLORS, DEFAULT_COLORS);
  }
}
function metaList() { return Object.keys(GROUPS).map(k => ({ key: k, name: GROUPS[k], color: COLORS[k] })); }
const COLS = [['qty','QTY'],['unit','UNIT'],['description','DESCRIPTION'],['brand','BRAND'],['remarks','REMARKS']];
const SIGS = [
  { n: 'prepared_by',   p: 'prepared_pos',   label: 'PREPARED BY' },
  { n: 'prepared_by_2', p: 'prepared_pos_2', label: 'CHECKED BY' },
  { n: 'prepared_by_3', p: 'prepared_pos_3', label: 'APPROVED BY' }
];
let cur = null, saving = false;
let CAT = [], CAT_ADMIN = false, catErr = '', rowQuery = '';

const $ = (s) => document.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const norm = (s) => String(s ?? '').toLowerCase();
const today = () => new Date().toISOString().slice(0, 10);
const blankRow = () => ({ qty:'', unit:'', description:'', brand:'', sremarks:'', photo: 0 });
const blankRows = (n) => Array.from({ length: n }, blankRow);
const blankSection = () => ({
  project: '', scope_of_work: '', reference_no: '', form_date: today(),
  prepared_by: ME, prepared_pos: 'APPRENTICE',
  prepared_by_2: '', prepared_pos_2: '', prepared_by_3: '', prepared_pos_3: '',
  rows: blankRows(10)
});

function note(text, ok) {
  $('#msg').innerHTML = text ? '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' py-2">' + esc(text) + '</div>' : '';
  if (ok) setTimeout(() => { $('#msg').innerHTML = ''; }, 2500);
}
async function api(path, body) {
  const r = await fetch('inventory.php?api=' + path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {});
  let j; try { j = await r.json(); } catch (e) { throw new Error('Hindi tama ang sagot ng server (HTTP ' + r.status + ').'); }
  if (!r.ok || j.error) throw new Error(j.error || 'May error.');
  return j;
}

/* ---------- Materials Catalog (larawan ng mga materyal) ---------- */
const photoUrl = (c) => 'inventory.php?api=photo&id=' + c.id + '&v=' + c.v;
const catById = (id) => CAT.find(c => Number(c.id) === Number(id));
async function loadCat() {
  try { const r = await api('cat_list'); CAT = r.items || []; CAT_ADMIN = !!r.can_delete; catErr = ''; }
  catch (e) { CAT = []; catErr = e.message; }
}
function photoCellHTML(id) {
  const c = id ? catById(id) : null;
  if (c && c.has_photo) return '<img class="thumb" src="' + photoUrl(c) + '" data-zoom="' + c.id + '" title="' + esc(c.name) + '">';
    return '<button type="button" class="addph" data-addph title="Magdagdag ng larawan">📷 Add</button>';
}
function refreshThumbs() {
  if (!cur || !document.getElementById('rows')) return;
  document.querySelectorAll('#rows tr').forEach(tr => { tr.querySelector('.ph').innerHTML = photoCellHTML(Number(tr.dataset.photo) || 0); });
  const e = document.getElementById('caterr');
  if (e) e.innerHTML = catErr ? '<div class="alert alert-warning py-1 small no-print">Hindi pa gumagana ang Materials Catalog. Gawin muna ang SQL para sa material_catalog sa phpMyAdmin. (' + esc(catErr) + ')</div>' : '';
}
function fileToDataUrl(file, max) {
  max = max || 480;
  return new Promise((res, rej) => {
    const fr = new FileReader();
    fr.onerror = () => rej(new Error('Hindi mabasa ang larawan.'));
    fr.onload = () => {
      const img = new Image();
      img.onerror = () => rej(new Error('Hindi valid na larawan.'));
      img.onload = () => {
        const s = Math.min(1, max / Math.max(img.width, img.height));
        const w = Math.max(1, Math.round(img.width * s)), h = Math.max(1, Math.round(img.height * s));
        const c = document.createElement('canvas'); c.width = w; c.height = h;
        const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, w, h); x.drawImage(img, 0, 0, w, h);
        res(c.toDataURL('image/jpeg', 0.82));
      };
      img.src = fr.result;
    };
    fr.readAsDataURL(file);
  });
}
function pickFile(cb) {
  const f = document.createElement('input');
  f.type = 'file'; f.accept = 'image/*'; f.style.display = 'none';
  document.body.appendChild(f);
  f.onchange = () => { const file = f.files[0]; f.remove(); if (file) cb(file); };
  f.click();
}
function overlay(html) {
  const o = document.createElement('div');
  o.className = 'ov no-print'; o.innerHTML = html;
  document.body.appendChild(o);
  const close = () => o.remove();
  o.addEventListener('mousedown', e => { if (e.target === o) close(); });
  o.addEventListener('click', e => { if (e.target.dataset && e.target.dataset.a === 'close') close(); });
  return { o: o, close: close };
}
function zoom(id, tr) {
  const c = catById(id); if (!c || !c.has_photo) return;
  const ov = overlay('<div class="lb"><img src="' + photoUrl(c) + '"><div class="fw-semibold mt-2">' + esc(c.name) + '</div>' +
    '<div class="mt-2 d-flex gap-2 justify-content-center">' + (cur && cur.can_edit ? '<button class="btn btn-sm btn-outline-danger" data-a="clear">Alisin sa row</button>' : '') +
    '<button class="btn btn-sm btn-secondary" data-a="close">Isara</button></div></div>');
  ov.o.addEventListener('click', e => {
    if (e.target.dataset && e.target.dataset.a === 'clear') {
      tr.dataset.photo = 0; tr.querySelector('.ph').innerHTML = photoCellHTML(0); ov.close();
    }
  });
}
function addPhotoForRow(tr) {
  if (!cur || !cur.can_edit) return;
  pickFile(async (file) => {
    try {
      const desc = tr.querySelector('[data-k="description"]');
      let name = (desc.value || '').trim();
      if (!name) {
        name = (prompt('Pangalan ng materyal para sa larawang ito (hal. Paint brush):') || '').trim();
        if (!name) return;
        desc.value = name;
      }
      const dataUrl = await fileToDataUrl(file);
      const r = await api('cat_save', { name: name, photo: dataUrl });
      await loadCat();
      tr.dataset.photo = r.id;
      tr.querySelector('.ph').innerHTML = photoCellHTML(r.id);
      note('Na-save ang larawan sa Materials Catalog.', true);
    } catch (e) { note(e.message); }
  });
}

/* mga mungkahi habang nagta-type sa DESCRIPTION */
let suggFor = null;
function matchCat(q) {
  q = norm(q).trim();
  if (q.length < 2) return [];
  const words = q.split(/\s+/);
  return CAT.filter(c => { const hay = norm(c.name + ' ' + (c.keywords || '')); return words.every(w => hay.includes(w)); })
    .sort((a, b) => (norm(a.name).startsWith(q) ? 0 : 1) - (norm(b.name).startsWith(q) ? 0 : 1) || a.name.localeCompare(b.name))
    .slice(0, 8);
}
function hideSugg() { const d = document.getElementById('sugg'); if (d) d.remove(); suggFor = null; }
function showSugg(input) {
  const list = matchCat(input.value);
  hideSugg();
  if (!list.length) return;
  const d = document.createElement('div');
  d.id = 'sugg'; d.className = 'sugg no-print';
  d.innerHTML = list.map(c => '<div class="si" data-id="' + c.id + '">' + (c.has_photo ? '<img src="' + photoUrl(c) + '">' : '<span class="ni"></span>') + '<span>' + esc(c.name) + '</span></div>').join('');
  document.body.appendChild(d);
  const r = input.getBoundingClientRect();
  d.style.left = r.left + 'px'; d.style.top = (r.bottom + 2) + 'px'; d.style.minWidth = Math.max(r.width, 260) + 'px';
  suggFor = input;
  d.onmousedown = (e) => { e.preventDefault(); const it = e.target.closest('.si'); if (it) pickCat(Number(it.dataset.id)); };
}
function pickCat(id) {
  const c = catById(id), input = suggFor;
  if (!c || !input) return;
  input.value = c.name;
  const tr = input.closest('tr');
  tr.dataset.photo = c.id;
  tr.querySelector('.ph').innerHTML = photoCellHTML(c.id);
  hideSugg(); input.focus();
}
document.addEventListener('click', (e) => { if (!e.target.closest('#sugg')) hideSugg(); });
window.addEventListener('scroll', hideSugg, true);
window.addEventListener('resize', hideSugg);

/* paghahanap sa listahan ng mga materyal */
function applyRowFilter() {
  const q = norm(rowQuery).trim();
  const trs = [...document.querySelectorAll('#rows tr')];
  let shown = 0;
  trs.forEach(tr => {
    const hay = [...tr.querySelectorAll('input[data-k]')].map(i => i.value).join(' ').toLowerCase();
    const ok = !q || q.split(/\s+/).every(w => hay.includes(w));
    tr.style.display = ok ? '' : 'none';
    if (ok) shown++;
  });
  const n = document.getElementById('rowq-n');
  if (n) n.textContent = q ? (shown + ' sa ' + trs.length + ' ang tugma') : '';
}
window.addEventListener('beforeprint', () => { document.querySelectorAll('#rows tr').forEach(t => { t.style.display = ''; }); });
window.addEventListener('afterprint', applyRowFilter);

/* Catalog manager */
function openCatalog() {
  let pending = null;
  const ov = overlay('<div class="cm">' +
    '<div class="d-flex justify-content-between align-items-center mb-2"><h5 class="m-0">Materials Catalog</h5><button class="btn btn-sm btn-secondary" data-a="close">Isara</button></div>' +
    '<div class="small text-secondary mb-2">Ilagay dito ang mga materyal at ang larawan nito. Kapag nag-type ka sa DESCRIPTION ng form, lalabas ang mga larawang tumutugma.</div>' +
    '<div class="d-flex gap-2 mb-1 flex-wrap"><input class="form-control" style="flex:2;min-width:180px" id="cm-name" placeholder="Pangalan (hal. Paint brush)">' +
    '<input class="form-control" style="flex:2;min-width:180px" id="cm-kw" placeholder="Iba pang tawag (opsyonal, hal. brotsa)">' +
    '<button class="btn btn-outline-secondary text-nowrap" id="cm-file">Piliin ang larawan</button>' +
    '<button class="btn btn-primary text-nowrap" id="cm-add">Idagdag</button></div>' +
    '<div class="small text-secondary mb-2" id="cm-fn"></div><div id="cm-msg"></div>' +
    '<input class="form-control mb-2" id="cm-q" placeholder="Hanapin sa catalog..."><div id="cm-list"></div></div>');
  const o = ov.o, listEl = o.querySelector('#cm-list'), qEl = o.querySelector('#cm-q'), msgEl = o.querySelector('#cm-msg');
  const say = (t, ok) => { msgEl.innerHTML = t ? '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' py-1 small">' + esc(t) + '</div>' : ''; };
  function draw() {
    const q = norm(qEl.value).trim();
    const items = CAT.filter(c => !q || norm(c.name + ' ' + (c.keywords || '')).includes(q));
    if (catErr) { listEl.innerHTML = '<div class="alert alert-danger py-2">' + esc(catErr) + '</div>'; return; }
    listEl.innerHTML = items.length ? items.map(c =>
      '<div class="row-i">' + (c.has_photo ? '<img src="' + photoUrl(c) + '">' : '<span class="ni"></span>') +
      '<div class="flex-grow-1"><div class="fw-semibold">' + esc(c.name) + '</div><div class="small text-secondary">' + esc(c.keywords || '') + '</div></div>' +
      '<button class="btn btn-sm btn-outline-primary" data-act="photo" data-id="' + c.id + '">Larawan</button>' +
      '<button class="btn btn-sm btn-outline-secondary" data-act="edit" data-id="' + c.id + '">Edit</button>' +
      (CAT_ADMIN ? '<button class="btn btn-sm btn-outline-danger" data-act="del" data-id="' + c.id + '">Delete</button>' : '') + '</div>'
    ).join('') : '<div class="text-secondary py-3 text-center">Wala pang materyal sa catalog.</div>';
  }
  const after = async () => { await loadCat(); draw(); refreshThumbs(); };
  draw();
  qEl.oninput = draw;
  o.querySelector('#cm-file').onclick = () => pickFile(async (file) => {
    try { pending = await fileToDataUrl(file); o.querySelector('#cm-fn').textContent = 'Napili: ' + file.name; say(''); }
    catch (e) { say(e.message); }
  });
  o.querySelector('#cm-add').onclick = async () => {
    const name = o.querySelector('#cm-name').value.trim();
    if (!name) { say('Ilagay ang pangalan ng materyal.'); return; }
    try {
      await api('cat_save', { name: name, keywords: o.querySelector('#cm-kw').value.trim(), photo: pending });
      o.querySelector('#cm-name').value = ''; o.querySelector('#cm-kw').value = ''; o.querySelector('#cm-fn').textContent = ''; pending = null;
      say('Naidagdag.', true); await after();
    } catch (e) { say(e.message); }
  };
  listEl.onclick = async (e) => {
    const b = e.target.closest('[data-act]'); if (!b) return;
    const c = catById(b.dataset.id); if (!c) return;
    try {
      if (b.dataset.act === 'photo') {
        pickFile(async (file) => {
          try { const d = await fileToDataUrl(file); await api('cat_save', { id: c.id, name: c.name, photo: d }); say('Napalitan ang larawan.', true); await after(); }
          catch (er) { say(er.message); }
        });
      } else if (b.dataset.act === 'edit') {
        const nm = prompt('Pangalan ng materyal:', c.name); if (!nm || !nm.trim()) return;
        const kw = prompt('Iba pang tawag (opsyonal):', c.keywords || '');
        await api('cat_save', { id: c.id, name: nm.trim(), keywords: kw === null ? c.keywords : kw });
        say('Na-save.', true); await after();
      } else if (b.dataset.act === 'del') {
        if (!confirm('I-delete ang "' + c.name + '" sa catalog?')) return;
        await api('cat_delete', { id: c.id });
        say('Na-delete.', true); await after();
      }
    } catch (er) { say(er.message); }
  };
}

/* ---------- listahan ng mga na-save ---------- */
async function showList() {
  cur = null; closeMenu(); hideSugg(); rowQuery = '';
  const vv = $('#view'); vv.onclick = null; vv.oninput = null; vv.onfocusout = null; vv.onkeydown = null;
  let items = [];
  try { items = (await api('list')).items; } catch (e) { note(e.message); }
  $('#view').innerHTML = `
    <div class="sheet">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h3 class="m-0">Material Inventory List</h3>
        <button class="btn btn-primary" id="newBtn">+ New Form</button>
      </div>
      <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>Reference No.</th><th>Project</th><th>Date</th><th>Prepared by</th><th></th></tr></thead>
        <tbody>${items.length ? items.map(i => `<tr>
          <td>${esc(i.reference_no) || '—'}</td><td>${esc(i.project) || '—'}</td>
          <td>${esc(i.form_date) || '—'}</td><td>${esc(i.prepared_by) || '—'}</td>
          <td class="text-end">
            <button class="btn btn-sm btn-outline-primary" data-open="${i.id}">Open</button>
            ${i.can_delete ? `<button class="btn btn-sm btn-outline-danger" data-del="${i.id}">Delete</button>` : ''}
          </td></tr>`).join('') : '<tr><td colspan="5" class="text-center text-secondary py-4">Wala pang naka-save. Pindutin ang + New Form.</td></tr>'}
        </tbody></table></div>
    </div>`;
  $('#newBtn').onclick = () => {
    applyMeta([]);
    const sections = {};
    Object.keys(GROUPS).forEach(k => { sections[k] = blankSection(); });
    cur = { id: null, form_group: 'E', sections: sections, can_edit: true };
    renderEditor();
  };
  document.querySelectorAll('[data-open]').forEach(b => b.onclick = async () => {
    try {
      cur = await api('get&id=' + b.dataset.open);
      applyMeta(cur.meta || []);
      if (!cur.sections) cur.sections = {};
      Object.keys(GROUPS).forEach(k => {
        const sec = Object.assign(blankSection(), cur.sections[k] || {});
        if (!sec.form_date) sec.form_date = '';
        if (!sec.rows || !sec.rows.length) sec.rows = blankRows(10);
        cur.sections[k] = sec;
      });
      if (!GROUPS[cur.form_group]) cur.form_group = Object.keys(GROUPS)[0];
      renderEditor();
    } catch (e) { note(e.message); }
  });
  document.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => {
    if (!confirm('I-delete ang form na ito (kasama ang lahat ng tab)?')) return;
    try { await api('delete', { id: Number(b.dataset.del) }); note('Na-delete.', true); showList(); } catch (e) { note(e.message); }
  });
}

/* ---------- editor ng form ---------- */
function readDom() {
  const g = cur.form_group;
  const sec = Object.assign({}, cur.sections[g]);
  sec.project = $('#f-project').value;
  sec.scope_of_work = $('#f-scope').value;
  sec.reference_no = $('#f-ref').value;
  sec.form_date = $('#f-date').value;
  SIGS.forEach((s, i) => {
    sec[s.n] = $('#f-n' + i).value;
    sec[s.p] = $('#f-p' + i).value;
  });
  sec.rows = [...document.querySelectorAll('#rows tr')].map(tr => {
    const r = {}; tr.querySelectorAll('input[data-k]').forEach(i => { r[i.dataset.k] = i.value; });
    r.photo = Number(tr.dataset.photo) || 0;
    return r;
  });
  const sections = Object.assign({}, cur.sections);
  sections[g] = sec;
  return Object.assign({}, cur, { sections: sections });
}
function hasContent(f) {
  return Object.values(f.sections).some(s =>
    s.project || s.scope_of_work || s.reference_no || s.rows.some(r => Object.values(r).join('')));
}

function renderEditor() {
  closeMenu(); hideSugg();
  const f = cur, g = f.form_group, sec = f.sections[g], ro = f.can_edit ? '' : 'disabled';
  $('#view').innerHTML = `
    <div class="sheet">
      <div class="no-print d-flex flex-wrap gap-2 mb-3">
        <button class="btn btn-outline-secondary" id="backBtn">&larr; Mga Form</button>
        <span class="flex-grow-1"></span>
        <button class="btn btn-primary" id="saveBtn" ${ro}>Save</button>
        <button class="btn btn-success" id="xlsBtn">Download Excel</button>
        <button class="btn btn-outline-dark" id="printBtn">Print</button>
      </div>
      <div class="d-flex align-items-center gap-3">
        <img src="assets/icons/pstlogo.png" alt="" style="height:90px" onerror="this.style.display='none'">
        <div class="title flex-grow-1">MATERIAL INVENTORY LIST</div>
      </div>
      <div class="grid-info">
        <label>PROJECT:</label><input class="form-control" id="f-project" value="${esc(sec.project)}" ${ro}>
        <label>REFERENCE NO:</label><input class="form-control" id="f-ref" value="${esc(sec.reference_no)}" ${ro}>
        <label>SCOPE OF WORK:</label><input class="form-control" id="f-scope" value="${esc(sec.scope_of_work)}" ${ro}>
        <label>DATE:</label><input type="date" class="form-control" id="f-date" value="${esc(sec.form_date || '')}" ${ro}>
      </div>
      <div class="secname">${esc(GROUPS[g])}</div>
      <div class="no-print d-flex gap-2 align-items-center mb-2">
        <input class="form-control" id="rowq" placeholder="Hanapin sa listahan (materyal, brand, lokasyon...)" value="${esc(rowQuery)}" autocomplete="off">
        <span class="small text-secondary text-nowrap" id="rowq-n"></span>
        <button class="btn btn-outline-secondary text-nowrap" id="catBtn">Materials Catalog</button>
      </div>
      <div id="caterr"></div>
      <div class="table-responsive"><table class="table inv mb-2">
        <thead><tr>${COLS.map(c => `<th>${c[1]}</th>`).join('')}<th class="no-print" style="width:64px">PHOTO</th><th class="no-print" style="width:40px;border:0!important;background:transparent"></th></tr></thead>
        <tbody id="rows">${sec.rows.map(rowHTML).join('')}</tbody>
      </table></div>
      <button class="btn btn-sm btn-outline-primary no-print" id="addRow" ${ro}>+ Add Row</button>
      <div class="sigs">
        ${SIGS.map((s, i) => `<div class="sig">
          <input class="nm" id="f-n${i}" value="${esc(sec[s.n])}" ${ro}>
          <div class="cap">${s.label}: <input class="pos" id="f-p${i}" value="${esc(sec[s.p])}" placeholder="posisyon" ${ro}></div>
        </div>`).join('')}
      </div>
      <div class="tabs no-print">
        <button class="addtab" id="addTab" title="Magdagdag ng bagong tab" ${ro}>+</button>
        ${Object.keys(GROUPS).map(k => `<button class="tabbtn ${k === g ? 'on' : ''}" data-tab="${k}" style="--c:${COLORS[k]}" title="Double-click para i-rename">${esc(GROUPS[k])}${k === g ? '<span class="caret" data-menu="' + k + '">&#9662;</span>' : ''}</button>`).join('')}
      </div>
    </div>`;
  $('#backBtn').onclick = async () => { if (await autosave()) showList(); };
  $('#saveBtn').onclick = () => save(true);
  $('#xlsBtn').onclick = exportXls;
  $('#printBtn').onclick = () => window.print();
  $('#catBtn').onclick = openCatalog;
  $('#addRow').onclick = () => { cur = readDom(); rowQuery = ''; cur.sections[cur.form_group].rows.push(blankRow()); renderEditor(); };
  document.querySelectorAll('.rm').forEach(b => b.onclick = () => {
    cur = readDom();
    const rows = cur.sections[cur.form_group].rows;
    rows.splice(Number(b.dataset.i), 1);
    if (!rows.length) rows.push(blankRow());
    renderEditor();
  });
  document.querySelectorAll('[data-tab]').forEach(b => b.onclick = async () => {
    const k = b.dataset.tab; if (k === cur.form_group) return;
    cur = readDom();
    if (!(await autosave())) return;   // kapag nabigo ang pag-save, hindi lilipat para hindi mawala ang laman
    rowQuery = ''; cur.form_group = k; renderEditor();
  });
  bindTabTools();

  const v = $('#view');
  const isDesc = (t) => t && t.matches && t.matches('#rows input[data-k="description"]');
  v.onclick = (e) => {
    const z = e.target.closest('[data-zoom]');
    if (z) { zoom(Number(z.dataset.zoom), z.closest('tr')); return; }
    const a = e.target.closest('[data-addph]');
    if (a) addPhotoForRow(a.closest('tr'));
  };
  v.oninput = (e) => {
    const t = e.target;
    if (t.id === 'rowq') { rowQuery = t.value; applyRowFilter(); return; }
    if (isDesc(t)) {
      const tr = t.closest('tr');
      if (!t.value.trim() && Number(tr.dataset.photo)) { tr.dataset.photo = 0; tr.querySelector('.ph').innerHTML = photoCellHTML(0); }
      showSugg(t);
    }
  };
  v.onfocusout = (e) => {
    const t = e.target;
    if (!isDesc(t)) return;
    hideSugg();
    const tr = t.closest('tr');
    if (!Number(tr.dataset.photo)) {
      const m = CAT.find(c => norm(c.name) === norm(t.value).trim());
      if (m) { tr.dataset.photo = m.id; tr.querySelector('.ph').innerHTML = photoCellHTML(m.id); }
    }
  };
  v.onkeydown = (e) => {
    if (!isDesc(e.target)) return;
    const d = document.getElementById('sugg'); if (!d) return;
    const items = [...d.querySelectorAll('.si')];
    let i = items.findIndex(x => x.classList.contains('on'));
    if (e.key === 'ArrowDown') { e.preventDefault(); i = (i + 1) % items.length; }
    else if (e.key === 'ArrowUp') { e.preventDefault(); i = (i <= 0 ? items.length : i) - 1; }
    else if (e.key === 'Enter' && i >= 0) { e.preventDefault(); pickCat(Number(items[i].dataset.id)); return; }
    else if (e.key === 'Escape') { hideSugg(); return; }
    else return;
    items.forEach((x, j) => x.classList.toggle('on', j === i));
  };
  refreshThumbs();
  applyRowFilter();
}

/* ---------- mga gamit ng tab: + / Rename / Kulay / Duplicate / Ilipat / Delete ---------- */
function newKey() { return 'x' + Math.random().toString(36).slice(2, 8); }
function closeMenu() { const m = document.getElementById('ddmenu'); if (m) m.remove(); }
document.addEventListener('click', closeMenu);

function setOrder(order) {
  const g = Object.assign({}, GROUPS), c = Object.assign({}, COLORS);
  Object.keys(GROUPS).forEach(k => { delete GROUPS[k]; delete COLORS[k]; });
  order.forEach(k => { GROUPS[k] = g[k]; COLORS[k] = c[k]; });
}
async function persistCur() {
  if (saving) return;
  saving = true;
  try {
    const r = await api('save', Object.assign({}, cur, { meta: metaList() }));
    cur.id = r.id;
  } catch (e) { note(e.message); }
  finally { saving = false; }
}
/* kunin muna ang laman ng screen, ibahin ang listahan ng tab, i-save, tapos i-redraw */
async function tabChange(fn) {
  cur = readDom();
  fn();
  rowQuery = '';
  if (cur.can_edit && (cur.id || hasContent(cur))) await persistCur();
  renderEditor();
}
function renameTab(key) {
  const name = prompt('Bagong pangalan ng tab:', GROUPS[key]);
  if (!name || !name.trim()) return;
  tabChange(() => { GROUPS[key] = name.trim().slice(0, 60); });
}
function openTabMenu(key, anchor) {
  closeMenu();
  const keys = Object.keys(GROUPS), idx = keys.indexOf(key);
  const d = document.createElement('div');
  d.className = 'dd no-print'; d.id = 'ddmenu';
  d.innerHTML = `
    <button data-a="rename">Rename</button>
    <button data-a="dup">Duplicate</button>
    <div class="px-2 pt-1 small text-secondary">Kulay</div>
    <div class="px-1 pb-1">${PALETTE.map(c => `<span class="sw" data-c="${c}" style="background:${c}"></span>`).join('')}</div>
    <button data-a="left" ${idx === 0 ? 'disabled' : ''}>Ilipat sa kaliwa</button>
    <button data-a="right" ${idx === keys.length - 1 ? 'disabled' : ''}>Ilipat sa kanan</button>
    <button data-a="del" class="text-danger" ${keys.length > 1 ? '' : 'disabled'}>Delete</button>`;
  document.body.appendChild(d);
  const r = anchor.getBoundingClientRect();
  d.style.left = Math.max(8, Math.min(r.left, window.innerWidth - 220)) + 'px';
  d.style.bottom = (window.innerHeight - r.top + 4) + 'px';
  d.onclick = (e) => {
    e.stopPropagation();
    const a = e.target.dataset.a, c = e.target.dataset.c;
    if (c) { closeMenu(); tabChange(() => { COLORS[key] = c; }); return; }
    if (!a || e.target.disabled) return;
    closeMenu();
    if (a === 'rename') renameTab(key);
    else if (a === 'dup') tabChange(() => {
      const nk = newKey(), order = Object.keys(GROUPS), i = order.indexOf(key);
      cur.sections[nk] = JSON.parse(JSON.stringify(cur.sections[key]));
      GROUPS[nk] = (GROUPS[key] + ' (copy)').slice(0, 60); COLORS[nk] = COLORS[key];
      order.splice(i + 1, 0, nk); setOrder(order); cur.form_group = nk;
    });
    else if (a === 'left' || a === 'right') tabChange(() => {
      const order = Object.keys(GROUPS), i = order.indexOf(key), j = a === 'left' ? i - 1 : i + 1;
      if (j < 0 || j >= order.length) return;
      const tmp = order[i]; order[i] = order[j]; order[j] = tmp; setOrder(order);
    });
    else if (a === 'del') {
      if (!confirm('I-delete ang tab "' + GROUPS[key] + '" at lahat ng laman nito?')) return;
      tabChange(() => {
        const order = Object.keys(GROUPS), i = order.indexOf(key);
        order.splice(i, 1);
        delete GROUPS[key]; delete COLORS[key]; delete cur.sections[key];
        cur.form_group = order[Math.max(0, i - 1)];
      });
    }
  };
}
function bindTabTools() {
  const add = document.getElementById('addTab');
  if (add) add.onclick = () => {
    const name = prompt('Pangalan ng bagong tab:', 'Sheet ' + (Object.keys(GROUPS).length + 1));
    if (!name || !name.trim()) return;
    tabChange(() => {
      const k = newKey(), n = Object.keys(GROUPS).length;
      GROUPS[k] = name.trim().slice(0, 60); COLORS[k] = PALETTE[n % PALETTE.length];
      cur.sections[k] = blankSection(); cur.form_group = k;
    });
  };
  document.querySelectorAll('[data-menu]').forEach(c => c.onclick = (e) => {
    e.stopPropagation();
    if (cur.can_edit) openTabMenu(c.dataset.menu, c.closest('.tabbtn'));
  });
  document.querySelectorAll('[data-tab]').forEach(b => b.ondblclick = () => {
    if (cur.can_edit && b.dataset.tab === cur.form_group) renameTab(b.dataset.tab);
  });
}

function rowHTML(r, i) {
  const ro = cur.can_edit ? '' : 'disabled';
  return `<tr data-photo="${Number(r.photo) || 0}">${COLS.map(c => `<td><input data-k="${c[0]}" value="${esc(r[c[0]])}" ${ro} ${c[0] === 'description' ? 'autocomplete="off"' : ''}></td>`).join('')}
    <td class="ph no-print">${photoCellHTML(Number(r.photo) || 0)}</td>
    <td class="no-print" style="border:0!important;background:transparent!important"><button class="btn btn-sm text-danger rm" data-i="${i}" ${ro} title="Alisin ang row">&times;</button></td></tr>`;
}

/* ---------- pag-save ---------- */
async function save(showMsg) {
  if (saving) return false;
  saving = true;
  try {
    cur = readDom();
    const r = await api('save', Object.assign({}, cur, { meta: metaList() }));
    cur.id = r.id;
    if (showMsg) note('Na-save ang form (lahat ng tab).', true);
    return true;
  } catch (e) { note(e.message); return false; }
  finally { saving = false; }
}
async function autosave() {
  if (!cur.can_edit) return true;
  const f = readDom();
  if (!cur.id && !hasContent(f)) return true;
  const ok = await save(false);
  if (ok) note('Na-save.', true);
  return ok;
}

/* ---------- Excel (ang kasalukuyang tab) ---------- */
function exportXls() {
  const f = readDom(), g = f.form_group, sec = f.sections[g];
  const td = 'style="border:.5pt solid #000;padding:4px"';
  const th = 'style="border:1.5pt solid #000;background:#d9d9d9;font-weight:bold;text-align:center"';
  const rows = sec.rows.filter(r => COLS.map(c => r[c[0]]).join('') !== '');
  const sigRow = SIGS.map(s => `<td colspan="2" style="text-align:center;border-top:1pt solid #000">${esc(sec[s.n])}<br>${s.label}${sec[s.p] ? ': ' + esc(sec[s.p]) : ''}</td>`).join('');
  const html = `<html xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="utf-8"></head><body>
  <table>
   <colgroup><col width="60"><col width="70"><col width="420"><col width="130"><col width="130"><col width="150"></colgroup>
   <tr><td colspan="6" style="font-size:22pt;font-weight:bold;text-align:center">MATERIAL INVENTORY LIST</td></tr>
   <tr><td colspan="6" style="text-align:center;font-weight:bold">P.S Taborlupa Architectural Services</td></tr>
   <tr><td colspan="6" style="text-align:center">${esc(GROUPS[g])}</td></tr>
   <tr><td colspan="2" style="text-align:right">PROJECT:</td><td ${td}>${esc(sec.project)}</td><td style="text-align:right" colspan="2">REFERENCE NO:</td><td ${td}>${esc(sec.reference_no)}</td></tr>
   <tr><td colspan="2" style="text-align:right">SCOPE OF WORK:</td><td ${td}>${esc(sec.scope_of_work)}</td><td style="text-align:right" colspan="2">DATE:</td><td ${td}>${esc(sec.form_date)}</td></tr>
   <tr><td colspan="6"></td></tr>
   <tr>${COLS.map(c => `<td ${th}>${c[1]}</td>`).join('')}</tr>
   ${rows.map(r => `<tr>${COLS.map(c => `<td ${td}>${esc(r[c[0]])}</td>`).join('')}</tr>`).join('')}
   <tr><td colspan="6"></td></tr><tr><td colspan="6"></td></tr>
   <tr>${sigRow}</tr>
  </table></body></html>`;
  const blob = new Blob(['\ufeff' + html], { type: 'application/vnd.ms-excel' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'Material-Inventory-' + g + '-' + ((sec.reference_no || 'form').replace(/[^\w-]+/g, '_')) + '.xls';
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}

loadCat().then(refreshThumbs);
showList();
</script>
<style>
  .xl-table th { position: relative; }
  .xl-table td input, .xl-table td textarea, .xl-table td select { width: 100%; min-width: 0; box-sizing: border-box; }
  .xl-grip { position: absolute; top: 0; right: 0; width: 8px; height: 100%; cursor: col-resize; touch-action: none; }
  .xl-grip:hover { background: #0d6efd; }
</style>
<script>
(function () {
  const manual = {};
  const ctx = document.createElement('canvas').getContext('2d');

  const findTable = () => [...document.querySelectorAll('table')]
    .find(t => /QTY/i.test(t.textContent) && /DESCRIPTION/i.test(t.textContent));

  function textWidth(cell) {
    const el = cell.querySelector('input:not([type=file]):not([type=hidden]), textarea, select') || cell;
    const text = el.tagName === 'SELECT' ? (el.selectedOptions[0]?.text || '')
               : 'value' in el && el !== cell ? el.value : el.textContent.trim();
    ctx.font = getComputedStyle(el).font;
    return ctx.measureText(text).width + 36;
  }

  function fit() {
    const t = findTable();
    if (!t) return;
    t.classList.add('xl-table');
    const rows = [...t.rows];
    const heads = [...rows[0].cells];
    const count = Math.max(...rows.map(r => r.cells.length));

    let group = t.querySelector('colgroup');
    if (!group) group = t.insertBefore(document.createElement('colgroup'), t.firstChild);
    while (group.children.length < count) group.appendChild(document.createElement('col'));

    let total = 0;
    [...group.children].forEach((col, i) => {
      const name = heads[i]?.textContent.trim().toUpperCase() || '';
      let w = 40;
      if (name === 'PHOTO') w = 80;
      else if (name) {
        const longest = Math.max(...rows.map(r => r.cells[i] ? textWidth(r.cells[i]) : 0));
        w = Math.max(manual[i] || 140, longest);
        if (!heads[i].querySelector('.xl-grip')) addGrip(heads[i], i);
      }
      col.style.width = w + 'px';
      total += w;
    });

    t.style.tableLayout = 'fixed';
    t.style.width = total + 'px';
    t.style.maxWidth = 'none';
    t.parentElement.style.overflowX = 'auto';
  }

  function addGrip(th, i) {
    const grip = document.createElement('div');
    grip.className = 'xl-grip';
    grip.onpointerdown = e => {
      e.preventDefault();
      const startX = e.clientX, startW = th.offsetWidth;
      grip.setPointerCapture(e.pointerId);
      grip.onpointermove = ev => { manual[i] = Math.max(60, startW + ev.clientX - startX); fit(); };
      grip.onpointerup = () => grip.onpointermove = null;
    };
    th.appendChild(grip);
  }

  let timer;
  const later = () => { clearTimeout(timer); timer = setTimeout(fit, 100); };
  document.addEventListener('input', later);
  new MutationObserver(later).observe(document.body, { childList: true, subtree: true });
  window.addEventListener('load', later);
  later();
})();
</script>

<style>
  body{padding-bottom:60px}
  .tabs{position:fixed;left:0;right:0;bottom:0;margin:0;padding:0 8px;background:#eef1f6;border-top:1px solid #ccd;flex-wrap:nowrap;overflow-x:auto;gap:0;z-index:50;align-items:stretch}
  .tabbtn,.tabbtn.on,.addtab{border-radius:0;background:transparent;box-shadow:none;height:44px;flex:none}
  .tabbtn.on{background:#fff;color:#0d5bc6}
</style>
<script>
(function () {
  const HIDDEN = new Set();
  const baseApply = applyMeta, baseList = metaList, baseMenu = openTabMenu, baseBind = bindTabTools;

  applyMeta = meta => {
    baseApply(meta);
    HIDDEN.clear();
    (meta || []).forEach(m => { if (m.hidden) HIDDEN.add(m.key); });
  };
  metaList = () => baseList().map(m => ({ ...m, hidden: HIDDEN.has(m.key) }));

  openTabMenu = (key, anchor) => {
    baseMenu(key, anchor);
    const d = $('#ddmenu');
    const item = a => d.querySelector('[data-a="' + a + '"]');
    const hide = document.createElement('button');
    hide.textContent = 'Hide sheet';
    const next = Object.keys(GROUPS).find(k => k !== key && !HIDDEN.has(k));
    hide.disabled = !next;
    hide.onclick = e => {
      e.stopPropagation();
      closeMenu();
      tabChange(() => { HIDDEN.add(key); cur.form_group = next; });
    };
    const colorLabel = d.querySelector('div');
    d.append(item('del'), item('dup'), item('rename'), colorLabel, colorLabel.nextElementSibling, hide, item('right'), item('left'));
  };

  bindTabTools = () => {
    baseBind();
    const all = document.createElement('button');
    all.className = 'addtab';
    all.textContent = '≡';
    all.onclick = e => {
      e.stopPropagation();
      closeMenu();
      const d = document.createElement('div');
      d.id = 'ddmenu';
      d.className = 'dd no-print';
      d.style.cssText = 'left:8px;bottom:50px;max-height:60vh;overflow:auto';
      Object.keys(GROUPS).forEach(k => {
        const b = document.createElement('button');
        b.textContent = GROUPS[k] + (HIDDEN.has(k) ? ' (nakatago)' : '');
        b.onclick = () => { closeMenu(); tabChange(() => { HIDDEN.delete(k); cur.form_group = k; }); };
        d.append(b);
      });
      document.body.append(d);
    };
    $('#addTab').after(all);

    document.querySelectorAll('[data-tab]').forEach(b => {
      const k = b.dataset.tab;
      if (k === cur.form_group) {
        b.onclick = e => { e.stopPropagation(); if (cur.can_edit) openTabMenu(k, b); };
      } else if (HIDDEN.has(k)) {
        b.hidden = true;
      }
    });
  };
})();
</script>
</body></html>
