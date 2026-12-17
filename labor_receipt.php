<?php
ob_start();
ini_set('display_errors', '0');
session_start();

const DB_DSN = 'mysql:host=127.0.0.1;dbname=architrack;charset=utf8mb4';
const DB_USER = 'root';
const DB_PASS = '';

function out($d, $code = 200) {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$s = $_SESSION ?? [];
$uid = $s['user_id'] ?? $s['uid'] ?? $s['id'] ?? ($s['user']['id'] ?? null);
if (!$uid) {
    if (isset($_GET['api'])) out(['error' => 'Hindi ka naka-login.'], 401);
    header('Location: login.php'); exit;
}

if (isset($_GET['api'])) {
    try {
        $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS labor_receipts (
            id INT AUTO_INCREMENT PRIMARY KEY, recipient VARCHAR(150), receipt_date VARCHAR(10),
            data MEDIUMTEXT, created_by INT, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) DEFAULT CHARSET=utf8mb4');

        if ($_GET['api'] === 'list') {
            out(['items' => $pdo->query('SELECT id, recipient, receipt_date FROM labor_receipts ORDER BY updated_at DESC LIMIT 300')->fetchAll()]);
        }
        if ($_GET['api'] === 'get') {
            $st = $pdo->prepare('SELECT data FROM labor_receipts WHERE id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r) out(['error' => 'Hindi nahanap ang resibo.'], 404);
            out(['data' => json_decode($r['data'], true)]);
        }
        if ($_GET['api'] === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $in = json_decode(file_get_contents('php://input'), true);
            if (!is_array($in) || !is_array($in['data'] ?? null)) out(['error' => 'Hindi valid ang data.'], 400);
            $d = $in['data'];
            $vals = [substr((string)($d['recipient'] ?? ''), 0, 150), substr((string)($d['date'] ?? ''), 0, 10),
                     json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
            $id = (int)($in['id'] ?? 0);
            if ($id) {
                $pdo->prepare('UPDATE labor_receipts SET recipient=?, receipt_date=?, data=? WHERE id=?')->execute(array_merge($vals, [$id]));
            } else {
                $pdo->prepare('INSERT INTO labor_receipts (recipient, receipt_date, data, created_by) VALUES (?,?,?,?)')->execute(array_merge($vals, [(int)$uid]));
                $id = (int)$pdo->lastInsertId();
            }
            out(['ok' => true, 'id' => $id]);
        }
        out(['error' => 'Hindi kilalang action.'], 400);
    } catch (Throwable $e) { out(['error' => 'Error sa server: ' . $e->getMessage()], 500); }
}
?>
<!doctype html>
<html lang="fil"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Labor Fee Receipt</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;background:#fff;font:13px Arial,sans-serif;color:#333;padding:16px}
  .bar{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}
  .bar select{flex:1;min-width:140px}
  .bar select,.bar button{padding:6px 10px}
  h2{margin:0;font-size:17px;color:#274e13}
  .addr{color:#666;font-size:11px;line-height:1.5}
  h1{color:#38761d;font-size:23px;margin:18px 0 6px}
  input{font:inherit;border:0;background:transparent;width:100%;padding:4px 2px;outline:none;color:inherit}
  input:focus{background:#eaf3e6}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:12px 40px;margin:12px 0}
  .f{border-bottom:1px solid #000}
  .f b{display:block}
  table{width:100%;border-collapse:collapse;margin-top:14px;border-top:1px solid #999;border-bottom:1px solid #999}
  th{text-align:left;padding:8px 3px}
  td{padding:2px 3px}
  tbody tr:nth-child(odd){background:#f3f3f3}
  .r{text-align:right}
  .total{text-align:right;color:#4a9b2f;font-size:24px;font-weight:bold;margin:12px 0}
  .sigs{display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:18px}
  .sigs h3{color:#38761d;font-size:13px;margin:0 0 14px}
  .line{border-bottom:1px solid #999;min-height:26px;padding:4px 2px}
  .small{font-size:10px;color:#666}
  .x{border:0;background:none;color:#c00;cursor:pointer}
  @media print{@page{margin:12mm}body{padding:0}.no-print{display:none!important}input::placeholder{color:transparent}
    tbody tr{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style></head>
<body>
<div class="bar no-print">
  <select id="saved"></select>
  <button id="new">New</button>
  <button id="save">Save</button>
  <button id="print">Print</button>
  <span id="msg" style="width:100%"></span>
</div>

<h2>P.S Taborlupa Architectural Services</h2>
<div class="addr">Magsaysay St. Burot, Tarlac City, Tarlac<br>pstaborlupaoffice@gmail.com</div>
<h1>Labor Fee Receipt</h1>
<b>Date:</b> <input type="date" id="date" style="width:auto">

<div class="grid">
  <label class="f"><b>Recipient Name</b><input id="recipient"></label>
  <label class="f"><b>Project Name</b><input id="project"></label>
  <label class="f"><b>Foreman/Leadman</b><input id="foreman"></label>
  <label class="f"><b>Project Scope</b><input id="scope"></label>
</div>

<table>
  <thead><tr><th style="width:15%">Date</th><th>Description</th><th style="width:20%">Notes</th><th class="r" style="width:25%">Amount</th><th class="no-print"></th></tr></thead>
  <tbody id="rows"></tbody>
</table>
<button class="no-print" id="add">+ Add Row</button>
<div class="total">₱ <span id="total">0.00</span></div>

<div class="sigs">
  <div><h3>Received by:</h3><div class="line" id="received"></div></div>
  <div><h3>Approved by:</h3><div class="line">Patrick S. Taborlupa</div><div class="small">Owner of P.S Taborlupa Architectural Services</div></div>
</div>

<script>
const $ = s => document.querySelector(s);
const FIELDS = ['date', 'recipient', 'project', 'foreman', 'scope'];
const COLS = ['d', 'desc', 'note', 'amt'];
let id = null, dirty = false;

const num = v => parseFloat(String(v).replace(/[^0-9.]/g, '')) || 0;
const money = n => n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const today = () => new Date().toLocaleDateString('en-CA');

function addRow(r = {}) {
  const tr = document.createElement('tr');
  tr.innerHTML = COLS.map(k => `<td><input data-k="${k}" ${k === 'amt' ? 'class="r" inputmode="decimal"' : ''}></td>`).join('')
    + '<td class="no-print"><button class="x" title="Alisin">×</button></td>';
  COLS.forEach(k => tr.querySelector(`[data-k="${k}"]`).value = r[k] || '');
  tr.querySelector('.x').onclick = () => { tr.remove(); dirty = true; compute(); };
  $('#rows').appendChild(tr);
}
function compute() {
  let t = 0;
  document.querySelectorAll('[data-k="amt"]').forEach(i => t += num(i.value));
  $('#total').textContent = money(t);
  $('#received').textContent = $('#recipient').value;
}
function fill(d) {
  FIELDS.forEach(k => $('#' + k).value = d[k] || '');
  $('#rows').innerHTML = '';
  (d.rows && d.rows.length ? d.rows : [{}, {}, {}]).forEach(addRow);
  dirty = false; compute();
}
function read() {
  const d = {};
  FIELDS.forEach(k => d[k] = $('#' + k).value);
  d.rows = [...document.querySelectorAll('#rows tr')].map(tr =>
    Object.fromEntries(COLS.map(k => [k, tr.querySelector(`[data-k="${k}"]`).value])));
  return d;
}
async function api(q, body) {
  const r = await fetch('labor_receipt.php?api=' + q, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {});
  const j = await r.json();
  if (j.error) throw new Error(j.error);
  return j;
}
async function loadList() {
  const { items } = await api('list');
  const sel = $('#saved');
  sel.innerHTML = '';
  sel.add(new Option('— Bagong resibo —', ''));
  items.forEach(i => sel.add(new Option((i.recipient || '(walang pangalan)') + ' · ' + i.receipt_date, i.id)));
  sel.value = id || '';
}
const show = t => { $('#msg').textContent = t; };
const okToLeave = () => !dirty || confirm('May hindi pa naka-save. Ituloy?');

document.addEventListener('input', e => { if (e.target.id !== 'saved') { dirty = true; compute(); } });
document.addEventListener('focusout', e => {
  if (e.target.dataset.k === 'amt' && e.target.value) e.target.value = money(num(e.target.value));
});
$('#add').onclick = () => addRow();
$('#print').onclick = () => window.print();
$('#new').onclick = () => { if (!okToLeave()) return; id = null; $('#saved').value = ''; fill({ date: today() }); show(''); };
$('#saved').onchange = async e => {
  if (!okToLeave()) { e.target.value = id || ''; return; }
  try {
    const v = e.target.value;
    if (!v) { id = null; fill({ date: today() }); return; }
    const j = await api('get&id=' + v); id = Number(v); fill(j.data || {}); show('');
  } catch (err) { show(err.message); }
};
$('#save').onclick = async () => {
  const b = $('#save'); b.disabled = true;
  try { id = (await api('save', { id, data: read() })).id; dirty = false; await loadList(); show('Na-save.'); }
  catch (err) { show(err.message); }
  b.disabled = false;
};
window.addEventListener('beforeunload', e => { if (dirty) e.preventDefault(); });

fill({ date: today() });
loadList().catch(err => show(err.message));
</script>
</body></html>
