<?php
ob_start();
ini_set('display_errors', '0');
session_start();

const DB_HOST = '127.0.0.1';
const DB_NAME = 'architrack';
const DB_USER = 'root';
const DB_PASS = '';

function out($data, $code = 200) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function cut($v, $max) {
    if (!is_scalar($v)) return '';
    $v = trim((string)$v);
    return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
}
function num($v, $max = 99999999.99) {
    if (is_string($v)) $v = str_replace(',', '', $v);
    $n = is_numeric($v) ? (float)$v : 0.0;
    if ($n < 0) $n = 0.0;
    if ($n > $max) $n = $max;
    return round($n, 2);
}
function cleanRows($rows) {
    $items = [];
    if (!is_array($rows)) return $items;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $items[] = [
            'qty' => num($r['qty'] ?? 0, 9999999),
            'unit' => cut($r['unit'] ?? '', 30),
            'description' => cut($r['description'] ?? '', 200),
            'remarks' => cut($r['remarks'] ?? '', 150),
            'price' => num($r['price'] ?? 0),
        ];
        if (count($items) >= 200) break;
    }
    while ($items) {
        $l = $items[count($items) - 1];
        if ($l['qty'] <= 0 && $l['unit'] === '' && $l['description'] === '' && $l['remarks'] === '' && $l['price'] <= 0) array_pop($items); else break;
    }
    return $items;
}
function cleanSigners($s) {
    $o = [];
    foreach (['prepared', 'requested', 'checked'] as $k) {
        $x = (is_array($s) && is_array($s[$k] ?? null)) ? $s[$k] : [];
        $o[$k] = ['name' => cut($x['name'] ?? '', 150), 'pos' => cut($x['pos'] ?? '', 100)];
    }
    return $o;
}
function dateOrNull($d) { return (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null; }

$s = $_SESSION ?? [];
$uid = (int)($s['user_id'] ?? $s['uid'] ?? $s['id'] ?? ($s['user']['id'] ?? 0));
$role = $s['role'] ?? $s['user_role'] ?? ($s['user']['role'] ?? 'staff');
$uname = $s['name'] ?? $s['user_name'] ?? $s['full_name'] ?? ($s['user']['name'] ?? '');
if (!$uid) {
    if (isset($_GET['api'])) out(['error' => 'Hindi ka naka-login.'], 401);
    header('Location: login.php'); exit;
}
$isAdmin = strtolower(trim((string)$role)) === 'admin';

if (isset($_GET['api'])) {
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS mrf_forms (
            id INT AUTO_INCREMENT PRIMARY KEY,
            site VARCHAR(60) NOT NULL DEFAULT "",
            reference_no VARCHAR(40) NOT NULL DEFAULT "",
            po_no VARCHAR(60) NOT NULL DEFAULT "",
            project VARCHAR(255) NOT NULL DEFAULT "",
            scope_of_work VARCHAR(255) NOT NULL DEFAULT "",
            date_from DATE NULL,
            date_to DATE NULL,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            data MEDIUMTEXT,
            created_by INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (site), INDEX (reference_no)
        ) DEFAULT CHARSET=utf8mb4');
                if (!$pdo->query("SHOW COLUMNS FROM mrf_forms LIKE 'status'")->fetch()) {
            $pdo->exec("ALTER TABLE mrf_forms ADD COLUMN status ENUM('Pending','Approved','Rejected','On Hold') NOT NULL DEFAULT 'Pending'");
        }
    } catch (Exception $e) { out(['error' => 'Hindi makakonekta sa database: ' . $e->getMessage()], 500); }

    try {
        $in = json_decode(file_get_contents('php://input'), true);
        if (!is_array($in)) $in = [];
        switch ($_GET['api']) {

        case 'list':
            $rows = $pdo->query('SELECT id, site, reference_no, project, scope_of_work, date_from, total_amount, status FROM mrf_forms ORDER BY updated_at DESC LIMIT 500')->fetchAll();
            foreach ($rows as &$r) { $r['can_delete'] = $isAdmin; $r['total_amount'] = (float)$r['total_amount']; }
            unset($r);
            out(['items' => $rows]);

        case 'next':
            $prefix = cut($_GET['prefix'] ?? '', 10);
            $st = $pdo->prepare('SELECT reference_no FROM mrf_forms WHERE reference_no LIKE ?');
            $st->execute([$prefix . '-%']);
            $max = 0;
            foreach ($st->fetchAll() as $r) {
                if (preg_match('/-(\d+)$/', $r['reference_no'], $m)) $max = max($max, (int)$m[1]);
            }
            out(['reference_no' => $prefix . '-' . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT)]);

        case 'get':
            $st = $pdo->prepare('SELECT * FROM mrf_forms WHERE id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r) out(['error' => 'Hindi nahanap ang form.'], 404);
            $d = json_decode((string)$r['data'], true);
            if (!is_array($d)) $d = [];
            out([
                'id' => (int)$r['id'], 'site' => $r['site'], 'reference_no' => $r['reference_no'], 'po_no' => $r['po_no'],
                'project' => $r['project'], 'scope_of_work' => $r['scope_of_work'],
                'date_from' => $r['date_from'], 'date_to' => $r['date_to'],
                'rows' => cleanRows($d['rows'] ?? []), 'signers' => cleanSigners($d['signers'] ?? []),
            ]);

        case 'save':
            $rows = cleanRows($in['rows'] ?? []);
            $total = 0.0;
            foreach ($rows as $r) { $total += round($r['qty'] * $r['price'], 2); }
            $total = round($total, 2);
            $ref = cut($in['reference_no'] ?? '', 40);
            $site = cut($in['site'] ?? '', 60);
            if ($ref === '') out(['error' => 'Lagyan ng Reference No.'], 400);
            $id = (int)($in['id'] ?? 0);
            $dup = $pdo->prepare('SELECT id FROM mrf_forms WHERE reference_no = ? AND id <> ? LIMIT 1');
            $dup->execute([$ref, $id]);
            if ($dup->fetch()) out(['error' => 'May form na may Reference No. na ' . $ref . '.'], 400);
            $data = json_encode(['rows' => $rows, 'signers' => cleanSigners($in['signers'] ?? [])], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $vals = [$site, $ref, cut($in['po_no'] ?? '', 60), cut($in['project'] ?? '', 255), cut($in['scope_of_work'] ?? '', 255),
                     dateOrNull($in['date_from'] ?? ''), dateOrNull($in['date_to'] ?? ''), $total, $data];
            if ($id) {
                $pdo->prepare('UPDATE mrf_forms SET site=?, reference_no=?, po_no=?, project=?, scope_of_work=?, date_from=?, date_to=?, total_amount=?, data=? WHERE id=?')
                    ->execute(array_merge($vals, [$id]));
            } else {
                $pdo->prepare('INSERT INTO mrf_forms (site, reference_no, po_no, project, scope_of_work, date_from, date_to, total_amount, data, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute(array_merge($vals, [$uid]));
                $id = (int)$pdo->lastInsertId();
            }
            out(['ok' => true, 'id' => $id, 'total' => $total]);

        case 'delete':
            if (!$isAdmin) out(['error' => 'Admin lang ang puwedeng mag-delete ng form.'], 403);
            $pdo->prepare('DELETE FROM mrf_forms WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
            out(['ok' => true]);

                case 'new':
            if (!$isAdmin) out(['error' => 'Admin lang.'], 403);
            $max = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM mrf_forms')->fetchColumn();
            $since = isset($_GET['since']) ? (int)$_GET['since'] : -1;
            $items = [];
            if ($since >= 0) {
                $st = $pdo->prepare("SELECT f.id, f.site, f.reference_no, f.project, f.scope_of_work, f.total_amount, f.status, u.name AS requested_by
                    FROM mrf_forms f LEFT JOIN users u ON u.id = f.created_by
                    WHERE f.id > ? AND f.id <= ? AND f.status = 'Pending' ORDER BY f.id ASC LIMIT 50");
                $st->execute([$since, $max]);
                $items = $st->fetchAll();
                foreach ($items as &$it) { $it['total_amount'] = (float)$it['total_amount']; }
                unset($it);
            }
            out(['max' => $max, 'items' => $items]);

        case 'status':
            if (!$isAdmin) out(['error' => 'Admin lang ang puwedeng mag-approve o mag-reject.'], 403);
            $allowed = ['Pending', 'Approved', 'Rejected', 'On Hold'];
            $status = cut($in['status'] ?? '', 20);
            $id = (int)($in['id'] ?? 0);
            if (!$id || !in_array($status, $allowed, true)) out(['error' => 'Maling status.'], 400);
            $pdo->prepare('UPDATE mrf_forms SET status = ? WHERE id = ?')->execute([$status, $id]);
            out(['ok' => true]);
            default:
            out(['error' => 'Hindi kilalang action.'], 400);
        }
    } catch (Throwable $e) { out(['error' => 'Error sa server: ' . $e->getMessage()], 500); }
}
?>
<!doctype html>
<html lang="fil"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Material Requisition Form - P.S Taborlupa Architectural Services</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  body{background:#f3f6fb}
  .sheet{background:#fff;border-radius:14px;padding:24px;max-width:1000px;margin:0 auto}
  .up{text-transform:uppercase}
  .mhead{display:flex;align-items:center;gap:16px}
  .mtitle{flex:1;text-align:center;font-size:2.2rem;font-weight:700;line-height:1.1;letter-spacing:1px}
  .minfo{display:flex;justify-content:space-between;align-items:flex-end;gap:20px;margin:14px 0}
  .ig{display:grid;gap:6px 8px;align-items:center}
  .ig.l{grid-template-columns:100px minmax(260px,1fr);flex:1}
  .ig.r{grid-template-columns:100px 170px}
  .ig label{text-align:right;font-size:.8rem;margin:0}
  .box{border:1px solid #000;min-height:30px;display:flex;align-items:center;justify-content:center;text-align:center}
  .box input{border:0;background:transparent;outline:none;width:100%;text-align:center;padding:4px;font-size:.85rem}
  .box input:focus{background:#eef4ff}
  .mt{width:100%;border-collapse:collapse;table-layout:fixed}
  .mt th{background:#d9d9d9;border:1px solid #000;font-size:.75rem;font-weight:600;padding:5px 3px;text-align:center}
  .mt td{border:1px solid #000;padding:0;height:30px;text-align:center}
  .mt tbody tr:nth-child(even) td{background:#f3f3f3}
  .mt td input{width:100%;border:0;background:transparent;outline:none;text-align:center;padding:4px;font-size:.85rem}
  .mt td input:focus{background:#eef4ff}
  .mt td.amt{font-size:.85rem}
  .mt td.rmc{border:0!important;background:transparent!important}
  .mt tfoot td{background:#f3f3f3;font-weight:700;height:32px;font-size:.85rem}
  .mt tfoot td.rmc{background:transparent}
  .msigs{display:flex;flex-direction:column;align-items:center;gap:30px;margin:46px 0 10px}
  .ms{width:330px;text-align:center}
  .ms input{width:100%;text-align:center;border:0;border-bottom:1px solid #000;font-weight:600;padding:3px;background:transparent;outline:none}
  .ms .cap{font-size:.65rem;display:flex;justify-content:center;gap:4px;margin-top:3px}
  .ms .cap input{width:auto;min-width:6ch;border:0;border-bottom:1px dotted #999;font-weight:400;font-size:.65rem;text-align:left}
  .print-only{display:none}
  .tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}
  .tabs button{border:0;border-bottom:3px solid #1a73e8;background:#e9eef8;border-radius:8px 8px 0 0;padding:8px 16px;color:#555}
  .tabs button.on{background:#fff;font-weight:700;color:#000;box-shadow:0 0 0 1px #dde4f0}
  @media screen and (max-width:760px){
    .minfo{flex-direction:column;align-items:stretch}
    .ig.l,.ig.r{grid-template-columns:90px 1fr}
    .mtitle{font-size:1.4rem}
  }
  @media print{
    @page{size:A4 portrait;margin:10mm}
    body{background:#fff}
    .no-print{display:none!important}
    .sheet{padding:0;max-width:none;border-radius:0}
    .print-only{display:inline}
    .box input,.mt td input,.ms input{border:0!important;background:transparent!important}
    .ms input{border-bottom:1px solid #000!important}
    .ms .cap input{border:0!important}
    .mt th,.mt tbody td,.mt tfoot td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .mt td{height:22px}
    .mtitle{font-size:1.9rem}
  }
</style></head>
<body>
<nav class="navbar navbar-dark bg-primary no-print"><div class="container-fluid">
  <a class="navbar-brand fw-bold" href="app.html">&larr; P.S Taborlupa Architectural Services</a>
  <span class="text-white small">Material Requisition Form</span>
</div></nav>
<div class="container-fluid py-3">
  <div id="msg" class="no-print"></div>
  <div id="view"></div>
</div>

<script>
const ME = <?= json_encode($uname) ?>;
/* Idagdag dito ang mga site at ang prefix ng Reference No. (halimbawa POB-0200) */
const SITES = [
  { name: 'Poblacion', prefix: 'POB' },
  { name: 'Amanoaoac', prefix: 'AMA' },
  { name: 'Sta. Barbara', prefix: 'STB' },
  { name: 'Jimenez', prefix: 'JIM' }
];
const SIGN = [
  { k: 'prepared', label: 'PREPARED BY', defName: ME, defPos: 'APPRENTICE' },
  { k: 'requested', label: 'REQUESTED BY', defName: '', defPos: 'PROJECT FOREMAN' },
  { k: 'checked', label: 'CHECKED BY', defName: 'ANGELICA NAJERA', defPos: 'ADMIN SECRETARY' }
];
const UNITS = ['PCS', 'GAL', 'PAIL', 'BOX', 'BAGS', 'KG', 'ROLL', 'SET', 'LENGTH', 'METER', 'SHEET', 'CAN', 'PACK'];
const MIN_ROWS = 20;
let cur = null, saving = false, listSite = SITES[0].name, listQ = '';

const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const up = s => String(s ?? '').toUpperCase();
const today = () => new Date().toLocaleDateString('en-CA');
const parseNum = s => { const n = parseFloat(String(s ?? '').replace(/[^0-9.]/g, '')); return isFinite(n) ? n : 0; };
const money = n => (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtQty = n => (Number(n) || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
const fmtLong = d => { if (!d) return ''; const t = new Date(d + 'T00:00:00'); return isNaN(t) ? '' : t.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' }); };
const prefixOf = site => (SITES.find(s => s.name === site) || SITES[0]).prefix;
const blankRow = () => ({ qty: 0, unit: '', description: '', remarks: '', price: 0 });
const ST = ['Pending', 'Approved', 'Rejected', 'On Hold'];
const ST_CLR = { 'Pending': 'warning text-dark', 'Approved': 'success', 'Rejected': 'danger', 'On Hold': 'secondary' };
const stBadge = s => `<span class="badge bg-${ST_CLR[s] || 'secondary'}">${esc(s || 'Pending')}</span>`;
const stSelect = i => `<select class="form-select form-select-sm w-auto" data-st="${i.id}">${ST.map(s => `<option ${s === (i.status || 'Pending') ? 'selected' : ''}>${s}</option>`).join('')}</select>`;

function note(text, ok) {
  $('#msg').innerHTML = text ? '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' py-2">' + esc(text) + '</div>' : '';
  if (ok) setTimeout(() => { $('#msg').innerHTML = ''; }, 2500);
}
async function api(path, body) {
  const r = await fetch('mrf.php?api=' + path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {});
  let j; try { j = await r.json(); } catch (e) { throw new Error('Hindi tama ang sagot ng server (HTTP ' + r.status + ').'); }
  if (!r.ok || j.error) throw new Error(j.error || 'May error.');
  return j;
}
function defSigners() {
  const o = {}; SIGN.forEach(g => { o[g.k] = { name: g.defName, pos: g.defPos }; }); return o;
}
async function blankForm(site) {
  let ref = '';
  try { ref = (await api('next&prefix=' + prefixOf(site))).reference_no; } catch (e) { note(e.message); }
  return { id: null, site, reference_no: ref, po_no: '', project: '', scope_of_work: '', date_from: today(), date_to: '',
           rows: Array.from({ length: MIN_ROWS }, blankRow), signers: defSigners() };
}

/* ---------- listahan ---------- */
async function showList() {
  cur = null;
  let items = [];
  try { items = (await api('list')).items; } catch (e) { note(e.message); }
  const q = listQ.trim().toLowerCase();
  const shown = items.filter(i => i.site === listSite && (!q || (i.reference_no + ' ' + i.project + ' ' + i.scope_of_work).toLowerCase().includes(q)));
  $('#view').innerHTML = `
    <div class="sheet">
      <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <h3 class="m-0">Material Requisition Form</h3>
        <button class="btn btn-primary" id="newBtn">+ New MRF</button>
      </div>
      <div class="tabs">${SITES.map(s => `<button data-site="${esc(s.name)}" class="${s.name === listSite ? 'on' : ''}">${esc(s.name)}</button>`).join('')}</div>
      <input class="form-control mb-3" id="listQ" placeholder="Hanapin ang reference no., project, scope..." value="${esc(listQ)}">
      <div class="table-responsive"><table class="table align-middle" style="min-width:640px">
        <thead><tr><th>Reference No.</th><th>Project</th><th>Scope</th><th>Date</th><th class="text-end">Total</th><th>Status</th><th></th></tr></thead>
        <tbody>${shown.length ? shown.map(i => `<tr>
          <td class="fw-semibold">${esc(i.reference_no)}</td><td>${esc(up(i.project)) || '—'}</td><td>${esc(up(i.scope_of_work)) || '—'}</td>
          <td>${esc(fmtLong(i.date_from)) || '—'}</td><td class="text-end">${i.total_amount > 0 ? '₱ ' + money(i.total_amount) : '—'}</td>
         <td>${i.can_delete ? stSelect(i) : stBadge(i.status)}</td>
          <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-primary" data-open="${i.id}">Open</button>
          ${i.can_delete ? `<button class="btn btn-sm btn-outline-danger" data-del="${i.id}">Delete</button>` : ''}</td></tr>`).join('')
          : '<tr><td colspan="6" class="text-center text-secondary py-4">Wala pang MRF sa ' + esc(listSite) + '. Pindutin ang + New MRF.</td></tr>'}
        </tbody></table></div>
    </div>`;
  document.querySelectorAll('[data-site]').forEach(b => b.onclick = () => { listSite = b.dataset.site; showList(); });
  $('#listQ').oninput = e => { listQ = e.target.value; clearTimeout(showList.t); showList.t = setTimeout(() => { showList(); const el = $('#listQ'); el.focus(); el.setSelectionRange(el.value.length, el.value.length); }, 350); };
  $('#newBtn').onclick = async () => { cur = await blankForm(listSite); renderEditor(); };
  document.querySelectorAll('[data-open]').forEach(b => b.onclick = async () => {
    try {
      cur = await api('get&id=' + b.dataset.open);
      cur.rows = (cur.rows || []).map(r => ({ qty: Number(r.qty) || 0, unit: r.unit || '', description: r.description || '', remarks: r.remarks || '', price: Number(r.price) || 0 }));
      while (cur.rows.length < MIN_ROWS) cur.rows.push(blankRow());
      const sg = cur.signers || {}, d = defSigners();
      cur.signers = {};
      SIGN.forEach(g => { cur.signers[g.k] = sg[g.k] ? { name: sg[g.k].name || '', pos: sg[g.k].pos || '' } : d[g.k]; });
      renderEditor();
    } catch (e) { note(e.message); }
  });
    document.querySelectorAll('[data-st]').forEach(s => s.onchange = async () => {
    try { await api('status', { id: Number(s.dataset.st), status: s.value }); note('Na-update ang status.', true); showList(); }
    catch (e) { note(e.message); }
  });
  document.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => {
    if (!confirm('I-delete ang MRF na ito?')) return;
    try { await api('delete', { id: Number(b.dataset.del) }); note('Na-delete.', true); showList(); } catch (e) { note(e.message); }
  });
}

/* ---------- editor ---------- */
function rowHTML(r) {
  return `<tr>
    <td><input data-k="qty" inputmode="decimal" value="${r.qty > 0 ? fmtQty(r.qty) : ''}"></td>
    <td><input class="up" data-k="unit" list="dl-unit" value="${esc(r.unit)}"></td>
    <td><input class="up" data-k="description" value="${esc(r.description)}"></td>
    <td><input class="up" data-k="remarks" value="${esc(r.remarks)}"></td>
    <td><input data-k="price" inputmode="decimal" value="${r.price > 0 ? money(r.price) : ''}"></td>
    <td class="amt"></td>
    <td class="rmc no-print"><button class="btn btn-sm text-danger rm" title="Alisin ang row">&times;</button></td></tr>`;
}
function sigHTML(g) {
  const s = cur.signers[g.k];
  return `<div class="ms"><input class="up" id="sg-${g.k}-n" value="${esc(s.name)}">
    <div class="cap">${g.label}: <input class="up" id="sg-${g.k}-p" value="${esc(s.pos)}" placeholder="posisyon"></div></div>`;
}
function renderEditor() {
  const f = cur;
  const logo = `<img src="assets/icons/pstlogo.png" alt="" style="height:100px" onerror="this.style.display='none'">`;
  $('#view').innerHTML = `
    <div class="sheet">
      <div class="no-print d-flex flex-wrap gap-2 mb-3 align-items-center">
        <button class="btn btn-outline-secondary" id="backBtn">&larr; Mga MRF</button>
        <select class="form-select w-auto" id="f-site">${SITES.map(s => `<option ${s.name === f.site ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>
        <span class="flex-grow-1"></span>
        <button class="btn btn-primary" id="saveBtn">Save</button>
        <button class="btn btn-success" id="xlsBtn">Download Excel</button>
        <button class="btn btn-outline-dark" id="printBtn">Print</button>
      </div>
      <datalist id="dl-unit">${UNITS.map(u => `<option value="${u}">`).join('')}</datalist>

      <div class="mhead">${logo}<div class="mtitle">MATERIAL REQUISITION<br>FORM</div></div>
      <div class="minfo">
        <div class="ig l" style="align-self:flex-end">
          <label>PROJECT:</label><div class="box"><input class="up" id="f-project" value="${esc(f.project)}"></div>
          <label>SCOPE OF WORK:</label><div class="box"><input class="up" id="f-scope" value="${esc(f.scope_of_work)}"></div>
        </div>
        <div class="ig r">
          <label>REFERENCE NO:</label><div class="box"><input class="up" id="f-ref" value="${esc(f.reference_no)}"></div>
          <label>PO NO:</label><div class="box"><input class="up" id="f-po" value="${esc(f.po_no)}"></div>
          <label>DATE FROM:</label><div class="box"><input type="date" class="no-print" id="f-from" value="${esc(f.date_from || '')}"><span class="print-only" id="f-from-l"></span></div>
          <label>DATE TO:</label><div class="box"><input type="date" class="no-print" id="f-to" value="${esc(f.date_to || '')}"><span class="print-only" id="f-to-l"></span></div>
        </div>
      </div>

      <table class="mt">
        <colgroup><col style="width:8%"><col style="width:9%"><col><col style="width:15%"><col style="width:13%"><col style="width:14%"><col class="no-print" style="width:34px"></colgroup>
        <thead><tr><th>QTY</th><th>UNIT</th><th>DESCRIPTION</th><th>REMARKS</th><th>PRICE PER UNIT</th><th>AMOUNT</th><th class="no-print" style="border:0;background:transparent"></th></tr></thead>
        <tbody id="m-body">${f.rows.map(rowHTML).join('')}</tbody>
        <tfoot><tr><td colspan="5" style="text-align:right;padding-right:10px">TOTAL</td><td id="m-total"></td><td class="rmc no-print"></td></tr></tfoot>
      </table>
      <button class="btn btn-sm btn-outline-primary no-print mt-2" id="addRow">+ Add Row</button>

      <div class="msigs">${SIGN.map(sigHTML).join('')}</div>
    </div>`;

  $('#backBtn').onclick = async () => { if (await autosave()) showList(); };
  $('#saveBtn').onclick = () => save(true);
  $('#xlsBtn').onclick = exportXls;
  $('#printBtn').onclick = () => window.print();
  $('#addRow').onclick = () => { cur = readState(); cur.rows.push(blankRow()); renderEditor(); };
  $('#f-site').onchange = async e => {
    cur = readState();
    const old = prefixOf(cur.site); cur.site = e.target.value;
    // palitan lang ang Reference No. kung kusang gawa pa o bago pa ang form
    if (!cur.id || cur.reference_no.startsWith(old + '-')) {
      try { cur.reference_no = (await api('next&prefix=' + prefixOf(cur.site))).reference_no; } catch (er) { note(er.message); }
    }
    renderEditor();
  };
  document.querySelectorAll('.rm').forEach(b => b.onclick = () => {
    const i = [...document.querySelectorAll('#m-body tr')].indexOf(b.closest('tr'));
    cur = readState(); cur.rows.splice(i, 1);
    if (!cur.rows.length) cur.rows.push(blankRow());
    renderEditor();
  });

  const v = $('#view');
  v.oninput = e => {
    const t = e.target;
    if (t.matches('[data-k=qty],[data-k=price]')) {
      const c = t.value.replace(/[^0-9.]/g, '');
      const i = c.indexOf('.');
      t.value = i < 0 ? c : c.slice(0, i + 1) + c.slice(i + 1).replace(/\./g, '').slice(0, 2);
    }
    refreshComputed();
  };
  v.onfocusout = e => {
    const t = e.target;
    if (t.matches('[data-k=price]')) { const n = parseNum(t.value); t.value = n > 0 ? money(n) : ''; }
    if (t.matches('[data-k=qty]')) { const n = parseNum(t.value); t.value = n > 0 ? fmtQty(n) : ''; }
    refreshComputed();
  };
  v.onkeydown = e => {
    if (e.key !== 'Enter' || !e.target.matches('#m-body input')) return;
    e.preventDefault();
    const tr = e.target.closest('tr').nextElementSibling;
    if (tr) { const nx = tr.querySelector('[data-k="' + e.target.dataset.k + '"]'); if (nx) nx.focus(); }
  };
  refreshComputed();
}

function readRows() {
  return [...document.querySelectorAll('#m-body tr')].map(tr => ({
    qty: parseNum(tr.querySelector('[data-k=qty]').value),
    unit: tr.querySelector('[data-k=unit]').value,
    description: tr.querySelector('[data-k=description]').value,
    remarks: tr.querySelector('[data-k=remarks]').value,
    price: parseNum(tr.querySelector('[data-k=price]').value)
  }));
}
function readState() {
  const s = Object.assign({}, cur);
  s.site = $('#f-site').value;
  s.reference_no = $('#f-ref').value;
  s.po_no = $('#f-po').value;
  s.project = $('#f-project').value;
  s.scope_of_work = $('#f-scope').value;
  s.date_from = $('#f-from').value;
  s.date_to = $('#f-to').value;
  s.rows = readRows();
  s.signers = {};
  SIGN.forEach(g => { s.signers[g.k] = { name: $('#sg-' + g.k + '-n').value, pos: $('#sg-' + g.k + '-p').value }; });
  return s;
}
const lineAmt = r => Math.round(r.qty * r.price * 100) / 100;
const isFilled = r => r.qty > 0 || r.unit.trim() || r.description.trim() || r.remarks.trim() || r.price > 0;

/* Kusang kinukuwenta ang AMOUNT (QTY x PRICE) at ang TOTAL */
function refreshComputed() {
  if (!cur || !$('#m-body')) return;
  let total = 0;
  document.querySelectorAll('#m-body tr').forEach(tr => {
    const q = parseNum(tr.querySelector('[data-k=qty]').value);
    const p = parseNum(tr.querySelector('[data-k=price]').value);
    const a = Math.round(q * p * 100) / 100;
    tr.querySelector('.amt').textContent = a > 0 ? money(a) : '';
    total += a;
  });
  $('#m-total').textContent = total > 0 ? money(Math.round(total * 100) / 100) : '';
  $('#f-from-l').textContent = fmtLong($('#f-from').value);
  $('#f-to-l').textContent = fmtLong($('#f-to').value);
}

/* ---------- save ---------- */
async function save(showMsg) {
  if (saving) return false;
  saving = true;
  try {
    cur = readState();
    const r = await api('save', { id: cur.id, site: cur.site, reference_no: cur.reference_no, po_no: cur.po_no, project: cur.project,
      scope_of_work: cur.scope_of_work, date_from: cur.date_from, date_to: cur.date_to, rows: cur.rows, signers: cur.signers });
    cur.id = r.id;
    if (showMsg) note('Na-save ang MRF.', true);
    return true;
  } catch (e) { note(e.message); return false; }
  finally { saving = false; }
}
async function autosave() {
  const f = readState();
  if (!cur.id && !(f.project.trim() || f.scope_of_work.trim() || f.rows.some(isFilled))) return true;
  const ok = await save(false);
  if (ok) note('Na-save.', true);
  return ok;
}

/* ---------- Excel ---------- */
function exportXls() {
  const f = readState(), rows = f.rows;
  const total = Math.round(rows.reduce((a, r) => a + lineAmt(r), 0) * 100) / 100;
  const nf = "mso-number-format:'#,##0.00'";
  const B = 'border:.5pt solid #000;padding:3px;text-align:center';
  const H = 'border:.5pt solid #000;background:#d9d9d9;font-weight:bold;text-align:center';
  let h = '';
  h += `<tr><td colspan="6" style="font-size:24pt;font-weight:bold;text-align:center">MATERIAL REQUISITION FORM</td></tr>`;
  h += `<tr><td colspan="6" style="text-align:center;font-weight:bold">P.S Taborlupa Architectural Services</td></tr><tr><td colspan="6"></td></tr>`;
  h += `<tr><td style="text-align:right">PROJECT:</td><td colspan="3" style="${B}">${esc(up(f.project))}</td><td style="text-align:right">REFERENCE NO:</td><td style="${B}">${esc(up(f.reference_no))}</td></tr>`;
  h += `<tr><td style="text-align:right">SCOPE OF WORK:</td><td colspan="3" style="${B}">${esc(up(f.scope_of_work))}</td><td style="text-align:right">PO NO:</td><td style="${B}">${esc(up(f.po_no))}</td></tr>`;
  h += `<tr><td colspan="4"></td><td style="text-align:right">DATE FROM:</td><td style="${B}">${esc(fmtLong(f.date_from))}</td></tr>`;
  h += `<tr><td colspan="4"></td><td style="text-align:right">DATE TO:</td><td style="${B}">${esc(fmtLong(f.date_to))}</td></tr><tr><td colspan="6"></td></tr>`;
  h += `<tr><td style="${H}">QTY</td><td style="${H}">UNIT</td><td style="${H}">DESCRIPTION</td><td style="${H}">REMARKS</td><td style="${H}">PRICE PER UNIT</td><td style="${H}">AMOUNT</td></tr>`;
  rows.forEach((r, i) => {
    const bg = i % 2 === 1 ? 'background:#f3f3f3;' : '';
    const S = B + ';' + bg, a = lineAmt(r);
    h += `<tr><td style="${S}">${r.qty > 0 ? fmtQty(r.qty) : ''}</td><td style="${S}">${esc(up(r.unit))}</td><td style="${S}">${esc(up(r.description))}</td><td style="${S}">${esc(up(r.remarks))}</td>` +
         (r.price > 0 ? `<td x:num="${r.price}" style="${S};${nf}">${money(r.price)}</td>` : `<td style="${S}"></td>`) +
         (a > 0 ? `<td x:num="${a}" style="${S};${nf}">${money(a)}</td>` : `<td style="${S}"></td>`) + '</tr>';
  });
  h += `<tr><td colspan="5" style="${H};text-align:right">TOTAL</td><td x:num="${total}" style="${H};${nf}">${money(total)}</td></tr><tr><td colspan="6"></td></tr><tr><td colspan="6"></td></tr>`;
  SIGN.forEach(g => {
    const s = f.signers[g.k];
    h += `<tr><td colspan="2"></td><td colspan="2" style="text-align:center;font-weight:bold;border-bottom:1pt solid #000">${esc(up(s.name))}</td><td colspan="2"></td></tr>`;
    h += `<tr><td colspan="2"></td><td colspan="2" style="text-align:center;font-size:8pt">${g.label}${s.pos.trim() ? ': ' + esc(up(s.pos)) : ''}</td><td colspan="2"></td></tr><tr><td colspan="6"></td></tr>`;
  });
  const html = `<html xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="utf-8"></head><body><table>
    <colgroup><col width="70"><col width="70"><col width="300"><col width="120"><col width="120"><col width="120"></colgroup>${h}</table></body></html>`;
  const blob = new Blob(['\ufeff' + html], { type: 'application/vnd.ms-excel' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'MRF-' + ((f.reference_no || 'form').replace(/[^\w-]+/g, '_')) + '.xls';
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}

window.addEventListener('mrf-updated', () => { if (!cur) showList(); });

showList();
</script>

<?php if ($isAdmin): ?><script src="mrf_popup.js"></script><?php endif; ?>

</body></html>
