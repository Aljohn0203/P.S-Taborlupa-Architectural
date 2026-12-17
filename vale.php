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

const SIGNERS = ['prepared', 'reviewed', 'approved', 'received'];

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
function money($v) {
    if (is_string($v)) $v = str_replace(',', '', $v);
    $n = is_numeric($v) ? (float)$v : 0.0;
    if ($n < 0) $n = 0.0;
    if ($n > 9999999.99) $n = 9999999.99;
    return round($n, 2);
}
function isBlankRow($r) {
    return $r['designation'] === '' && $r['name'] === '' && $r['amount'] <= 0;
}
function cleanRows($rows) {
    $items = [];
    if (!is_array($rows)) return $items;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $items[] = [
            'designation' => cut($r['designation'] ?? '', 60),
            'name' => cut($r['name'] ?? '', 150),
            'amount' => money($r['amount'] ?? 0),
        ];
        if (count($items) >= 200) break;
    }
    while ($items && isBlankRow($items[count($items) - 1])) { array_pop($items); }
    return $items;
}
function cleanSigners($s) {
    $out = [];
    foreach (SIGNERS as $k) {
        $x = (is_array($s) && is_array($s[$k] ?? null)) ? $s[$k] : [];
        $out[$k] = ['name' => cut($x['name'] ?? '', 150), 'pos' => cut($x['pos'] ?? '', 100)];
    }
    return $out;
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

    try {
        switch ($_GET['api']) {

        case 'list':
            $rows = $pdo->query('SELECT id, project, scope_of_work, form_date, week_no, prepared_by, total_amount, updated_at FROM vale_forms ORDER BY updated_at DESC LIMIT 300')->fetchAll();
            foreach ($rows as &$r) { $r['can_delete'] = $isAdmin; }
            unset($r);
            out(['items' => $rows]);

        case 'get':
            $st = $pdo->prepare('SELECT * FROM vale_forms WHERE id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r) out(['error' => 'Hindi nahanap ang form.'], 404);
            $d = json_decode($r['data'], true);
            if (!is_array($d)) $d = [];
            out([
                'id' => (int)$r['id'],
                'project' => (string)$r['project'],
                'scope_of_work' => (string)$r['scope_of_work'],
                'form_date' => $r['form_date'],
                'week_no' => (string)$r['week_no'],
                'rows' => cleanRows($d['rows'] ?? []),
                'signers' => cleanSigners($d['signers'] ?? []),
                'can_edit' => true,
            ]);

        case 'save':
            $in = json_decode(file_get_contents('php://input'), true);
            if (!is_array($in)) out(['error' => 'Hindi valid ang data.'], 400);
            $rows = cleanRows($in['rows'] ?? []);
            $total = 0.0;
            foreach ($rows as $r) { $total += $r['amount']; }
            $total = round($total, 2);
            $signers = cleanSigners($in['signers'] ?? []);
            $d = $in['form_date'] ?? '';
            $date = (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null;
            $data = json_encode(['rows' => $rows, 'signers' => $signers], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $vals = [
                cut($in['project'] ?? '', 255),
                cut($in['scope_of_work'] ?? '', 255),
                $date,
                cut($in['week_no'] ?? '', 50),
                $signers['prepared']['name'],
                $total,
                $data,
            ];
            $id = (int)($in['id'] ?? 0);
            if ($id) {
                $st = $pdo->prepare('SELECT id FROM vale_forms WHERE id = ?');
                $st->execute([$id]);
                if (!$st->fetch()) out(['error' => 'Hindi nahanap ang form.'], 404);
                $pdo->prepare('UPDATE vale_forms SET project=?, scope_of_work=?, form_date=?, week_no=?, prepared_by=?, total_amount=?, data=? WHERE id=?')
                    ->execute(array_merge($vals, [$id]));
            } else {
                $pdo->prepare('INSERT INTO vale_forms (project, scope_of_work, form_date, week_no, prepared_by, total_amount, data, created_by) VALUES (?,?,?,?,?,?,?,?)')
                    ->execute(array_merge($vals, [$uid]));
                $id = (int)$pdo->lastInsertId();
            }
            out(['ok' => true, 'id' => $id, 'total' => $total]);

        case 'delete':
            $in = json_decode(file_get_contents('php://input'), true);
            $id = (int)($in['id'] ?? 0);
            if (!$isAdmin) out(['error' => 'Admin lang ang puwedeng mag-delete ng form.'], 403);
            $st = $pdo->prepare('SELECT id FROM vale_forms WHERE id = ?');
            $st->execute([$id]);
            if (!$st->fetch()) out(['error' => 'Hindi nahanap.'], 404);
            $pdo->prepare('DELETE FROM vale_forms WHERE id = ?')->execute([$id]);
            out(['ok' => true]);

        default:
            out(['error' => 'Hindi kilalang action.'], 400);
        }
    } catch (Throwable $e) { out(['error' => 'Error sa server: ' . $e->getMessage()], 500); }
}
?>
<!doctype html>
<html lang="fil"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Vale Forms - P.S Taborlupa Architectural Services</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  body{background:#f3f6fb}
  .sheet{background:#fff;border-radius:14px;padding:24px;max-width:1200px;margin:0 auto}
  .up{text-transform:uppercase}
  .vform{display:block}
  #form-req{margin-bottom:30px;padding-bottom:30px;border-bottom:2px dashed #cfd8e6}
  .vhead{display:flex;align-items:center;gap:16px}
  .vtitle{flex:1;text-align:center;font-size:2rem;font-weight:700;letter-spacing:.5px}
  .vinfo{display:grid;grid-template-columns:90px minmax(0,1fr) 110px 270px;gap:6px 10px;align-items:center;margin:16px 0}
  .vinfo label{text-align:right;font-weight:500;margin:0}
  .vinfo .box{border:1px solid #000;min-height:36px;display:flex;align-items:center;justify-content:center;text-align:center;padding:0 6px}
  .vinfo .box input{border:0;background:transparent;outline:none;width:100%;text-align:center;padding:6px}
  .vinfo .box input:focus{background:#eef4ff}
  .vlayout{display:grid;grid-template-columns:minmax(0,1fr) 250px;gap:22px;align-items:start}
  .vt{width:100%;border-collapse:collapse;table-layout:fixed}
  .vt th{background:#d9d9d9;text-align:center;border:2px solid #000;font-weight:600;padding:6px 4px;font-size:.9rem}
  .vt td{border:1px solid #000;padding:0;height:34px;text-align:center}
  .vt tbody tr:nth-child(odd) td{background:#f1f1f1}
  .vt td input{width:100%;border:0;padding:6px 8px;background:transparent;outline:none;text-align:center}
  .vt td input:focus{background:#eef4ff}
  .vt td.rmc{border:0!important;background:transparent!important}
  .vt tfoot td{font-weight:700;background:#d9d9d9;border:2px solid #000;height:38px}
  .vt tfoot td.rmc{border:0;background:transparent}
  .sigcol{display:flex;flex-direction:column;gap:34px;padding-top:46px}
  .sig{text-align:center}
  .sig .nm{width:100%;border:0;border-bottom:1px solid #000;text-align:center;font-size:1rem;padding:4px 2px;background:transparent;outline:none}
  .sig .nmt{border-bottom:1px solid #000;padding:4px 2px;min-height:32px;font-size:1rem}
  .sig .cap{display:flex;justify-content:center;align-items:baseline;gap:6px;font-size:.72rem;margin-top:4px}
  .sig .pos{border:0;border-bottom:1px dotted #999;font-size:.72rem;background:transparent;outline:none;text-align:left;padding:0}
  .print-only{display:none}
  @media screen and (max-width:900px){
    .vlayout{grid-template-columns:1fr}.sigcol{padding-top:0}
    .vinfo{grid-template-columns:80px 1fr}
  }
    @media print{
    @page{margin:8mm}
    body{background:#fff}
    .no-print{display:none!important}
    .sheet{padding:0;max-width:none;border-radius:0}
    .vform{display:block;break-inside:avoid;page-break-inside:avoid}
    #form-req{page-break-after:avoid;margin:0 0 5mm 0;padding:0 0 4mm 0;border:0;border-bottom:1px dashed #999}
    #form-rel{margin:0;padding:0}
    .print-only{display:inline}
    .vhead{gap:10px}
    .vhead img{height:46px!important}
    .vtitle{font-size:1.15rem}
    .vinfo{grid-template-columns:60px minmax(0,1fr) 80px 190px;font-size:10px;gap:3px 8px;margin:6px 0}
    .vinfo .box{min-height:20px}
    .vlayout{grid-template-columns:minmax(0,1fr) 170px;gap:10px}
    .vt th,.vt tbody td,.vt tfoot td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .vt td{height:19px;font-size:10px}
    .vt th{font-size:9px;padding:2px}
    .vt tfoot td{height:22px}
    .vt td input,.vinfo .box input{padding:1px 3px;font-size:10px;border:0!important;background:transparent!important}
    .sig .nm,.sig .nmt{font-size:.75rem;min-height:0;padding:2px}
    .sig .nm{border-bottom:1px solid #000!important}
    .sig .cap{font-size:.55rem}
    .sig .pos{border:0!important;font-size:.55rem}
    .sigcol{gap:12px;padding-top:24px}
  }
</style></head>
<body>
<nav class="navbar navbar-dark bg-primary no-print"><div class="container-fluid">
  <a class="navbar-brand fw-bold" href="app.html">&larr; P.S Taborlupa Architectural Services</a>
  <span class="text-white small">Vale Forms</span>
</div></nav>

<div class="container-fluid py-3">
  <div id="msg" class="no-print"></div>
  <div id="view"></div>
</div>

<script>
const ME = <?= json_encode($uname) ?>;
const SIGN = [
  { k: 'prepared', label: 'PREPARED BY', defName: ME, defPos: 'APPRENTICE' },
  { k: 'reviewed', label: 'REVIEWED BY', defName: 'MARIBEL RUANDO', defPos: 'HR MANAGER' },
  { k: 'approved', label: 'APPROVED BY', defName: 'PATRICK S. TABORLUPA', defPos: 'GENERAL MANAGER/ ARCHITECT' },
  { k: 'received', label: 'RECEIVED BY', defName: '', defPos: 'FOREMAN/ LEADMAN' }
];
const DESIGNATIONS = ['LABOR', 'FOREMAN', 'LEADMAN', 'CARPENTER', 'MASON', 'PAINTER', 'WELDER', 'ELECTRICIAN', 'PLUMBER', 'HELPER'];
const MIN_ROWS = 15;
let cur = null, saving = false;

const $ = (s) => document.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const up = (s) => String(s ?? '').toUpperCase();
const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const parseAmt = (s) => { const n = parseFloat(String(s ?? '').replace(/[^0-9.]/g, '')); return isFinite(n) ? Math.round(n * 100) / 100 : 0; };
const money = (n) => (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtLong = (d) => { if (!d) return ''; const t = new Date(d + 'T00:00:00'); return isNaN(t) ? '' : t.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' }); };
const blankRow = () => ({ designation: '', name: '', amount: 0 });

function note(text, ok) {
  $('#msg').innerHTML = text ? '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' py-2">' + esc(text) + '</div>' : '';
  if (ok) setTimeout(() => { $('#msg').innerHTML = ''; }, 2500);
}
async function api(path, body) {
  const r = await fetch('vale.php?api=' + path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {});
  let j; try { j = await r.json(); } catch (e) { throw new Error('Hindi tama ang sagot ng server (HTTP ' + r.status + ').'); }
  if (!r.ok || j.error) throw new Error(j.error || 'May error.');
  return j;
}
function blankForm() {
  const signers = {};
  SIGN.forEach(g => { signers[g.k] = { name: g.defName, pos: g.defPos }; });
  return { id: null, project: '', scope_of_work: '', form_date: today(), week_no: '',
           rows: Array.from({ length: MIN_ROWS }, blankRow), signers: signers, can_edit: true };
}

/* ---------- listahan ng mga na-save ---------- */
async function showList() {
  cur = null;
   $('#view').oninput = (e) => {
    const t = e.target;
    if (t.classList && t.classList.contains('pos')) fitPos(t);
    if (t.classList && t.classList.contains('amt')) liveAmt(t);
    refreshComputed();
  };
  $('#view').onfocusout = (e) => {
    if (e.target.classList && e.target.classList.contains('amt')) {
      finalAmt(e.target);
      refreshComputed();
    }
  };
  $('#view').onkeydown = (e) => {
    if (e.key !== 'Enter' || !e.target.matches('#rq-body input')) return;
    e.preventDefault();
    if (e.target.classList.contains('amt')) { finalAmt(e.target); refreshComputed(); }
    const tr = e.target.closest('tr').nextElementSibling;
    if (tr) { const nx = tr.querySelector('[data-k="' + e.target.dataset.k + '"]'); if (nx) nx.focus(); }
  };
  let items = [];
  try { items = (await api('list')).items; } catch (e) { note(e.message); }
  $('#view').innerHTML = `
    <div class="sheet">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h3 class="m-0">Vale Forms</h3>
        <div class="d-flex gap-2"><a class="btn btn-outline-success" href="labor_fee.php">Labor Fee Receipt</a><button class="btn btn-primary" id="newBtn">+ New Form</button></div>
      </div>
           <div class="table-responsive"><table class="table align-middle" style="table-layout:fixed;min-width:650px">
        <colgroup><col style="width:28%"><col style="width:26%"><col style="width:12%"><col style="width:16%"><col style="width:18%"></colgroup>
        <thead><tr><th>Project</th><th>Scope</th><th>Week</th><th>Date</th><th></th></tr></thead>
        <tbody>${items.length ? items.map(i => `<tr>
          <td>${esc(up(i.project)) || '—'}</td><td>${esc(up(i.scope_of_work)) || '—'}</td><td>${esc(up(i.week_no)) || '—'}</td>
          <td>${esc(i.form_date) || '—'}</td>
          <td class="text-end">
            <button class="btn btn-sm btn-outline-primary" data-open="${i.id}">Open</button>
            ${i.can_delete ? `<button class="btn btn-sm btn-outline-danger" data-del="${i.id}">Delete</button>` : ''}
          </td></tr>`).join('') : '<tr><td colspan="5" class="text-center text-secondary py-4">Wala pang naka-save. Pindutin ang + New Form.</td></tr>'}
        </tbody></table></div>
    </div>`;
  $('#newBtn').onclick = () => { cur = blankForm(); renderEditor(); };
  document.querySelectorAll('[data-open]').forEach(b => b.onclick = async () => {
    try {
      cur = await api('get&id=' + b.dataset.open);
      cur.rows = (cur.rows || []).map(r => ({ designation: r.designation || '', name: r.name || '', amount: Number(r.amount) || 0 }));
      while (cur.rows.length < MIN_ROWS) cur.rows.push(blankRow());
      const sg = (cur.signers && !Array.isArray(cur.signers)) ? cur.signers : {};
      cur.signers = {};
      SIGN.forEach(g => { cur.signers[g.k] = sg[g.k] ? { name: sg[g.k].name || '', pos: sg[g.k].pos || '' } : { name: g.defName, pos: g.defPos }; });
      if (!cur.form_date) cur.form_date = '';
      renderEditor();
    } catch (e) { note(e.message); }
  });
  document.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => {
    if (!confirm('I-delete ang Vale form na ito (Request at Release)?')) return;
    try { await api('delete', { id: Number(b.dataset.del) }); note('Na-delete.', true); showList(); } catch (e) { note(e.message); }
  });
}

/* ---------- editor ---------- */
function readRows() {
  return [...document.querySelectorAll('#rq-body tr')].map(tr => ({
    designation: tr.querySelector('[data-k="designation"]').value,
    name: tr.querySelector('[data-k="name"]').value,
    amount: parseAmt(tr.querySelector('[data-k="amount"]').value)
  }));
}
function readState() {
  const s = Object.assign({}, cur);
  s.project = $('#f-project').value;
  s.scope_of_work = $('#f-scope').value;
  s.week_no = $('#f-week').value;
  s.form_date = $('#f-date').value;
  s.rows = readRows();
  s.signers = {};
  SIGN.forEach(g => { s.signers[g.k] = { name: $('#sg-' + g.k + '-n').value, pos: $('#sg-' + g.k + '-p').value }; });
  return s;
}
const isFilled = (r) => r.designation.trim() || r.name.trim() || r.amount > 0;
function hasContent(f) {
  return f.project.trim() || f.scope_of_work.trim() || f.week_no.trim() || f.rows.some(isFilled);
}
function fitPos(el) { el.style.width = Math.max(8, (el.value || el.placeholder || '').length * 1.2 + 2) + 'ch'; }
/* Kusang kuwit habang nagta-type, at .00 pag-alis sa kahon */
function fmtInt(s) { return s.replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
function liveAmt(el) {
  const raw = el.value;
  const caret = el.selectionStart == null ? raw.length : el.selectionStart;
  const before = raw.slice(0, caret).replace(/[^0-9.]/g, '').length;
  const c = raw.replace(/[^0-9.]/g, '');
  const i = c.indexOf('.');
  let ip = i < 0 ? c : c.slice(0, i);
  const dp = i < 0 ? '' : c.slice(i + 1).replace(/\./g, '').slice(0, 2);
  ip = ip.replace(/^0+(?=\d)/, '');
  const out = fmtInt(ip) + (i >= 0 ? '.' + dp : '');
  el.value = out;
  let n = 0, pos = out.length;
  if (before === 0) pos = 0;
  else for (let k = 0; k < out.length; k++) {
    if (/[0-9.]/.test(out[k])) n++;
    if (n === before) { pos = k + 1; break; }
  }
  try { el.setSelectionRange(pos, pos); } catch (e) {}
}
function finalAmt(el) {
  const v = parseAmt(el.value);
  el.value = v > 0 ? money(v) : '';
}

function reqRowHTML(r) {
  const ro = cur.can_edit ? '' : 'disabled';
  return `<tr>
    <td class="no"></td>
    <td><input class="up" data-k="designation" list="dl-des" value="${esc(r.designation)}" ${ro}></td>
    <td><input class="up" data-k="name" value="${esc(r.name)}" ${ro}></td>
    <td><input class="amt" data-k="amount" inputmode="decimal" value="${r.amount > 0 ? money(r.amount) : ''}" ${ro}></td>
    <td></td>
    <td class="sub"></td>
    <td class="rmc no-print"><button class="btn btn-sm text-danger rm" ${ro} title="Alisin ang row">&times;</button></td></tr>`;
}
function sigReqHTML(g, ro) {
  const s = cur.signers[g.k];
  return `<div class="sig">
    <input class="nm up" id="sg-${g.k}-n" value="${esc(s.name)}" ${ro}>
    <div class="cap">${g.label}: <input class="pos up" id="sg-${g.k}-p" value="${esc(s.pos)}" placeholder="posisyon" ${ro}></div>
  </div>`;
}
function sigRelHTML(g) {
  return `<div class="sig"><div class="nmt up" id="rs-${g.k}-n"></div><div class="cap"><span id="rs-${g.k}-c"></span></div></div>`;
}

/* Editor ng Vale Request at Vale Release */
function renderEditor() {
  const f = cur, ro = f.can_edit ? '' : 'disabled';
  const logo = `<img src="assets/icons/pstlogo.png" alt="" style="height:90px" onerror="this.style.display='none'">`;
  $('#view').innerHTML = `
    <div class="sheet">
      <div class="no-print d-flex flex-wrap gap-2 mb-3">
        <button class="btn btn-outline-secondary" id="backBtn">&larr; Mga Form</button>
        <span class="flex-grow-1"></span>
        <button class="btn btn-primary" id="saveBtn" ${ro}>Save</button>
        <button class="btn btn-success" id="xlsBtn">Download Excel</button>
        <button class="btn btn-outline-dark" id="printBtn">Print</button>
      </div>
      <datalist id="dl-des">${DESIGNATIONS.map(d => `<option value="${d}">`).join('')}</datalist>

      <div class="vform" id="form-req">
        <div class="vhead">${logo}<div class="vtitle">VALE REQUEST FORM</div></div>
        <div class="vinfo">
          <label>PROJECT:</label><div class="box"><input class="up" id="f-project" value="${esc(f.project)}" ${ro}></div>
          <label>DATE:</label><div class="box"><input type="date" class="no-print" id="f-date" value="${esc(f.form_date || '')}" ${ro}><span class="print-only" id="f-date-long"></span></div>
          <label>SCOPE:</label><div class="box"><input class="up" id="f-scope" value="${esc(f.scope_of_work)}" ${ro}></div>
          <label>WEEK NO.:</label><div class="box"><input class="up" id="f-week" value="${esc(f.week_no)}" ${ro}></div>
        </div>
        <div class="vlayout">
          <div>
            <table class="vt">
              <colgroup><col style="width:6%"><col style="width:16%"><col><col style="width:16%"><col style="width:17%"><col style="width:15%"><col class="no-print" style="width:34px"></colgroup>
              <thead>
                <tr><th rowspan="2">NO.</th><th colspan="2">WORKERS</th><th rowspan="2">REQUESTED VALE</th><th rowspan="2">SIGNATURE</th><th rowspan="2">SUBTOTAL</th><th rowspan="2" class="no-print" style="border:0;background:transparent"></th></tr>
                <tr><th>DESIGNATION</th><th>NAME</th></tr>
              </thead>
              <tbody id="rq-body">${f.rows.map(reqRowHTML).join('')}</tbody>
              <tfoot><tr><td colspan="5">TOTAL</td><td id="rq-total"></td><td class="rmc no-print"></td></tr></tfoot>
            </table>
            <button class="btn btn-sm btn-outline-primary no-print mt-2" id="addRow" ${ro}>+ Add Row</button>
          </div>
          <div class="sigcol">${SIGN.map(g => sigReqHTML(g, ro)).join('')}</div>
        </div>
      </div>

      <div class="vform" id="form-rel">
        <div class="no-print small text-secondary mb-2">Awtomatikong kinukuha ito mula sa VALE REQUEST FORM. Doon i-edit ang mga detalye.</div>
        <div class="vhead">${logo}<div class="vtitle">VALE RELEASE FORM</div></div>
        <div class="vinfo">
          <label>PROJECT:</label><div class="box up" id="rl-project"></div>
          <label>DATE:</label><div class="box" id="rl-date"></div>
          <label>SCOPE:</label><div class="box up" id="rl-scope"></div>
          <label>WEEK NO.:</label><div class="box up" id="rl-week"></div>
        </div>
        <div class="vlayout">
          <div>
            <table class="vt">
              <colgroup><col style="width:7%"><col style="width:18%"><col><col style="width:18%"><col style="width:26%"></colgroup>
              <thead>
                <tr><th rowspan="2">NO.</th><th colspan="2">WORKERS</th><th rowspan="2">REQUESTED VALE</th><th rowspan="2">SIGNATURE</th></tr>
                <tr><th>DESIGNATION</th><th>NAME</th></tr>
              </thead>
              <tbody id="rl-body"></tbody>
              <tfoot><tr><td colspan="3">TOTAL</td><td id="rl-total"></td><td></td></tr></tfoot>
            </table>
          </div>
          <div class="sigcol">${SIGN.map(sigRelHTML).join('')}</div>
        </div>
      </div>
    </div>`;

  $('#backBtn').onclick = async () => { if (await autosave()) showList(); };
  $('#saveBtn').onclick = () => save(true);
  $('#xlsBtn').onclick = exportXls;
  $('#printBtn').onclick = () => printNow('');
  $('#addRow').onclick = () => { cur = readState(); cur.rows.push(blankRow()); renderEditor(); };
  document.querySelectorAll('.rm').forEach(b => b.onclick = () => {
    const i = [...document.querySelectorAll('#rq-body tr')].indexOf(b.closest('tr'));
    cur = readState(); cur.rows.splice(i, 1);
    if (!cur.rows.length) cur.rows.push(blankRow());
    renderEditor();
  });
  document.querySelectorAll('.pos').forEach(fitPos);

  // Automatic input handling
$('#view').oninput = (e) => {
  const t = e.target;

  if (t.classList.contains('pos')) fitPos(t);
  if (t.classList.contains('amt')) liveAmt(t);

  refreshComputed();
};

// Format amount kapag umalis sa input
$('#view').onfocusout = (e) => {
  if (e.target.classList.contains('amt')) {
    finalAmt(e.target);
    refreshComputed();
  }
};

// Enter para lumipat sa susunod na row
$('#view').onkeydown = (e) => {
  if (e.key !== 'Enter' || !e.target.matches('#rq-body input')) return;

  e.preventDefault();

  if (e.target.classList.contains('amt')) {
    finalAmt(e.target);
    refreshComputed();
  }

  const tr = e.target.closest('tr').nextElementSibling;

  if (tr) {
    const nx = tr.querySelector('[data-k="' + e.target.dataset.k + '"]');
    if (nx) nx.focus();
  }
};
  $('#view').onfocusout = (e) => {
    if (e.target.classList && e.target.classList.contains('amt')) {
      const v = parseAmt(e.target.value);
      e.target.value = v > 0 ? money(v) : '';
      refreshComputed();
    }
  };
  $('#view').onkeydown = (e) => {
    if (e.key !== 'Enter' || !e.target.matches('#rq-body input')) return;
    e.preventDefault();
    const tr = e.target.closest('tr').nextElementSibling;
    if (tr) { const nx = tr.querySelector('[data-k="' + e.target.dataset.k + '"]'); if (nx) nx.focus(); }
  };
  refreshComputed();
}

/* Kinukuwenta ang NO., SUBTOTAL, at TOTAL, at kinokopya sa Release Form */
function refreshComputed() {
  if (!cur || !document.getElementById('rq-body')) return;
  let n = 0, total = 0, rel = '';
  [...document.querySelectorAll('#rq-body tr')].forEach(tr => {
    const d = tr.querySelector('[data-k="designation"]').value;
    const nm = tr.querySelector('[data-k="name"]').value;
    const a = parseAmt(tr.querySelector('[data-k="amount"]').value);
    const filled = d.trim() || nm.trim() || a > 0;
    if (filled) n++;
    tr.querySelector('.no').textContent = filled ? n : '';
    tr.querySelector('.sub').textContent = a > 0 ? money(a) : '';
    total += a;
    rel += `<tr><td>${filled ? n : ''}</td><td class="up">${esc(d)}</td><td class="up">${esc(nm)}</td><td>${a > 0 ? money(a) : ''}</td><td></td></tr>`;
  });
  total = Math.round(total * 100) / 100;
  $('#rq-total').textContent = money(total);
  $('#rl-body').innerHTML = rel;
  $('#rl-total').textContent = money(total);

  const long = fmtLong($('#f-date').value);
  $('#f-date-long').textContent = long;
  $('#rl-date').textContent = long;
  $('#rl-project').textContent = $('#f-project').value;
  $('#rl-scope').textContent = $('#f-scope').value;
  $('#rl-week').textContent = $('#f-week').value;
  SIGN.forEach(g => {
    const nm = $('#sg-' + g.k + '-n').value, ps = $('#sg-' + g.k + '-p').value;
    $('#rs-' + g.k + '-n').textContent = nm;
    $('#rs-' + g.k + '-c').textContent = g.label + (ps.trim() ? ': ' + up(ps) : '');
  });
}

/* ---------- save ---------- */
async function save(showMsg) {
  if (saving) return false;
  saving = true;
  try {
    cur = readState();
    const r = await api('save', { id: cur.id, project: cur.project, scope_of_work: cur.scope_of_work, form_date: cur.form_date,
                                  week_no: cur.week_no, rows: cur.rows, signers: cur.signers });
    cur.id = r.id;
    if (showMsg) note('Na-save ang Vale form.', true);
    return true;
  } catch (e) { note(e.message); return false; }
  finally { saving = false; }
}
async function autosave() {
  if (!cur.can_edit) return true;
  const f = readState();
  if (!cur.id && !hasContent(f)) return true;
  const ok = await save(false);
  if (ok) note('Na-save.', true);
  return ok;
}

/* ---------- print (Request sa unang pahina, Release sa ikalawa) ---------- */
function printNow() { window.print(); }

/* Kapag marami ang row, awtomatikong lumiliit para kumasya ang dalawang form sa isang papel */
function fitPrint(on) {
  const forms = document.querySelectorAll('.vform');
  forms.forEach(f => { f.style.zoom = ''; });
  if (!on) return;
  const target = 118 * 96 / 25.4;               // taas ng kalahating papel (px)
  forms.forEach(f => {
    const rows = f.querySelectorAll('tbody tr').length;
    const est = Math.max(230, 170 + rows * 19);
    f.style.zoom = Math.min(1, target / est).toFixed(3);
  });
}
window.addEventListener('beforeprint', () => fitPrint(true));
window.addEventListener('afterprint', () => fitPrint(false));

/* ---------- Excel (Request at Release sa iisang sheet) ---------- */
function exportXls() {
  const f = readState(), rows = f.rows;
  const total = Math.round(rows.reduce((a, r) => a + (r.amount || 0), 0) * 100) / 100;
  const nf = "mso-number-format:'#,##0.00'";
  const B = 'border:.5pt solid #000;padding:3px;text-align:center';
  const H = 'border:1.5pt solid #000;background:#d9d9d9;font-weight:bold;text-align:center';
  const numCell = (v, bg) => v > 0 ? `<td x:num="${v}" style="${B};${bg}${nf}">${money(v)}</td>` : `<td style="${B};${bg}"></td>`;

  const form = (release) => {
    const right = {};
    SIGN.forEach((g, j) => {
      const s = f.signers[g.k];
      right[2 + 4 * j] = `<td style="text-align:center;font-weight:bold;border-bottom:1pt solid #000">${esc(up(s.name))}</td>`;
      right[3 + 4 * j] = `<td style="text-align:center;font-size:8pt">${g.label}${s.pos.trim() ? ': ' + esc(up(s.pos)) : ''}</td>`;
    });
    const R = (i) => right[i] || '<td></td>';
    let h = '';
    h += `<tr><td colspan="8" style="font-size:22pt;font-weight:bold;text-align:center">${release ? 'VALE RELEASE FORM' : 'VALE REQUEST FORM'}</td></tr>`;
    h += `<tr><td colspan="8" style="text-align:center;font-weight:bold">P.S Taborlupa Architectural Services</td></tr><tr><td colspan="8"></td></tr>`;
    h += `<tr><td colspan="2" style="text-align:right">PROJECT:</td><td style="${B}">${esc(up(f.project))}</td><td style="text-align:right">DATE:</td><td colspan="2" style="${B}">${esc(fmtLong(f.form_date))}</td><td></td><td></td></tr>`;
    h += `<tr><td colspan="2" style="text-align:right">SCOPE:</td><td style="${B}">${esc(up(f.scope_of_work))}</td><td style="text-align:right">WEEK NO.:</td><td colspan="2" style="${B}">${esc(up(f.week_no))}</td><td></td><td></td></tr><tr><td colspan="8"></td></tr>`;
    h += `<tr><td rowspan="2" style="${H}">NO.</td><td colspan="2" style="${H}">WORKERS</td><td rowspan="2" style="${H}">REQUESTED VALE</td><td rowspan="2" style="${H}">SIGNATURE</td>${release ? '<td rowspan="2"></td>' : `<td rowspan="2" style="${H}">SUBTOTAL</td>`}<td></td>${R(0)}</tr>`;
    h += `<tr><td style="${H}">DESIGNATION</td><td style="${H}">NAME</td><td></td>${R(1)}</tr>`;
    let n = 0;
    rows.forEach((r, i) => {
      const filled = r.designation.trim() || r.name.trim() || r.amount > 0;
      if (filled) n++;
      const bg = i % 2 === 0 ? 'background:#f1f1f1;' : '';
      const S = B + ';' + bg;
      h += `<tr><td style="${S}">${filled ? n : ''}</td><td style="${S}">${esc(up(r.designation))}</td><td style="${S}">${esc(up(r.name))}</td>${numCell(r.amount, bg)}<td style="${S}"></td>${release ? '<td></td>' : numCell(r.amount, bg)}<td></td>${R(2 + i)}</tr>`;
    });
    h += release
      ? `<tr><td colspan="3" style="${H}">TOTAL</td><td x:num="${total}" style="${H};${nf}">${money(total)}</td><td style="${H}"></td><td></td><td></td>${R(2 + rows.length)}</tr>`
      : `<tr><td colspan="5" style="${H}">TOTAL</td><td x:num="${total}" style="${H};${nf}">${money(total)}</td><td></td>${R(2 + rows.length)}</tr>`;
    return h;
  };

  const html = `<html xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="utf-8"></head><body><table>
   <colgroup><col width="45"><col width="120"><col width="230"><col width="120"><col width="150"><col width="110"><col width="30"><col width="250"></colgroup>
   ${form(false)}
   <tr><td colspan="8"></td></tr><tr><td colspan="8"></td></tr>
   ${form(true)}
  </table></body></html>`;
  const blob = new Blob(['\ufeff' + html], { type: 'application/vnd.ms-excel' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'Vale-Form-' + ((f.week_no || f.form_date || 'form').replace(/[^\w-]+/g, '_')) + '.xls';
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}

showList();
</script>
<style>
  #tabs{display:flex;gap:4px;max-width:1200px;margin:0 auto 8px}
  #tabs[hidden],#side,a[href="labor_fee.php"]{display:none!important}
  #tabs button{border:0;border-bottom:3px solid var(--c);background:#e9eef8;border-radius:8px 8px 0 0;padding:9px 18px;color:#555}
  #tabs button.on{background:#fff;font-weight:700;color:#000}
  #view{min-width:0!important}
  #lb-frame{display:block;width:100%;max-width:850px;height:85vh;margin:0 auto;border:0;background:#fff;border-radius:14px}
  #lb-frame[hidden]{display:none}
  @media print{#tabs,#lb-frame{display:none!important}}
</style>
<script>
(() => {
  const view = document.getElementById('view');
  const tabs = document.createElement('div');
  tabs.id = 'tabs';
  tabs.innerHTML = '<button style="--c:#34a853">Vale Request at Release</button><button style="--c:#1a73e8">Labor Receipt</button>';
  const frame = document.createElement('iframe');
  frame.id = 'lb-frame';
  view.before(tabs);
  view.after(frame);
  frame.src = 'labor_receipt.php';
  const [valeBtn, laborBtn] = tabs.children;
  const show = (labor) => {
    view.hidden = labor;
    frame.hidden = !labor;
    valeBtn.classList.toggle('on', !labor);
    laborBtn.classList.toggle('on', labor);
   
  };
  valeBtn.onclick = () => show(false);
  laborBtn.onclick = () => show(true);
  let wasOpen = false;
  const check = () => {
    const open = !!document.getElementById('form-req');
    tabs.hidden = !open;
    if (!open || !wasOpen) show(false);
    wasOpen = open;
  };
  new MutationObserver(check).observe(view, { childList: true });
  check();
})();
</script>
</body></html>
