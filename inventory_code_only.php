<?php
session_start();

/* ====== I-EDIT KUNG KAILANGAN ====== */
const DB_HOST = '127.0.0.1';
const DB_NAME = 'architrack';
const DB_USER = 'root';
const DB_PASS = '';
/* =================================== */

const SECTIONS = ['E', 'P', 'S', 'A'];

function out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}
function cut($v, $n) {
    $v = trim((string)$v);
    return function_exists('mb_substr') ? mb_substr($v, 0, $n) : substr($v, 0, $n);
}
function cleanRows($rows) {
    $items = [];
    if (!is_array($rows)) return $items;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $row = [
            'qty' => cut($r['qty'] ?? '', 30), 'unit' => cut($r['unit'] ?? '', 30),
            'description' => cut($r['description'] ?? '', 500), 'brand' => cut($r['brand'] ?? '', 150),
            'location' => cut($r['location'] ?? '', 150), 'remarks' => cut($r['remarks'] ?? '', 300),
        ];
        // Panatilihin ang blank rows para hindi mabawasan pagkatapos mag-save.
        $items[] = $row;
        if (count($items) >= 500) break;
    }
    return $items;
}
/* Gawing {E:[],P:[],S:[],A:[]} ang laman ng items (kasama ang mga lumang form na isang listahan lang) */
function toSheets($raw, $group) {
    $d = json_decode($raw, true);
    $sheets = ['E' => [], 'P' => [], 'S' => [], 'A' => []];
    if (!is_array($d)) return $sheets;
    $isMap = array_key_exists('E', $d) || array_key_exists('P', $d) || array_key_exists('S', $d) || array_key_exists('A', $d);
    if ($isMap) {
        foreach (SECTIONS as $k) { $sheets[$k] = is_array($d[$k] ?? null) ? $d[$k] : []; }
    } else {
        $g = in_array($group, SECTIONS, true) ? $group : 'A';
        $sheets[$g] = $d;
    }
    return $sheets;
}
function toMeta($raw) {
    $d = json_decode($raw, true);
    $m = is_array($d) && is_array($d['__meta'] ?? null) ? $d['__meta'] : [];
    return [
        'prepared_by_label' => cut($m['prepared_by_label'] ?? 'PREPARED BY: APPRENTICE', 150),
        'signatories' => is_array($m['signatories'] ?? null) ? array_slice($m['signatories'], 0, 20) : []
    ];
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
$isAdmin = ($role === 'admin');

/* ---------------- API ---------------- */
if (isset($_GET['api'])) {
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Exception $e) { out(['error' => 'Hindi makakonekta sa database: ' . $e->getMessage()], 500); }

    $can = fn($row) => $isAdmin || (int)$row['created_by'] === $uid;

    try {
        switch ($_GET['api']) {
        case 'list':
            $rows = $pdo->query('SELECT id, form_group, project, reference_no, form_date, prepared_by, created_by, updated_at FROM material_inventory ORDER BY updated_at DESC LIMIT 300')->fetchAll();
            foreach ($rows as &$r) { $r['can_edit'] = $can($r); }
            out(['items' => $rows]);

        case 'get':
            $st = $pdo->prepare('SELECT * FROM material_inventory WHERE id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r) out(['error' => 'Hindi nahanap ang form.'], 404);
            $r['sheets'] = toSheets($r['items'], $r['form_group']);
            $meta = toMeta($r['items']);
            $r['prepared_by_label'] = $meta['prepared_by_label'];
            $r['signatories'] = $meta['signatories'];
            unset($r['items']);
            $r['can_edit'] = $can($r);
            out($r);

        case 'save':
            $in = json_decode(file_get_contents('php://input'), true);
            if (!is_array($in)) out(['error' => 'Hindi valid ang data.'], 400);
            $sheets = [];
            foreach (SECTIONS as $k) { $sheets[$k] = cleanRows($in['sheets'][$k] ?? []); }
            $group = in_array($in['form_group'] ?? '', SECTIONS, true) ? $in['form_group'] : 'A';
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $in['form_date'] ?? '') ? $in['form_date'] : null;
            $signatories = [];
            if (is_array($in['signatories'] ?? null)) {
                foreach (array_slice($in['signatories'], 0, 20) as $sig) {
                    if (!is_array($sig)) continue;
                    $signatories[] = ['name' => cut($sig['name'] ?? '', 150), 'title' => cut($sig['title'] ?? '', 150)];
                }
            }
            $itemsPayload = $sheets;
            $itemsPayload['__meta'] = [
                'prepared_by_label' => cut($in['prepared_by_label'] ?? 'PREPARED BY: APPRENTICE', 150),
                'signatories' => $signatories
            ];
            $vals = [$group, cut($in['project'] ?? '', 255), cut($in['scope_of_work'] ?? '', 255), cut($in['reference_no'] ?? '', 100), $date, cut($in['prepared_by'] ?? '', 150), json_encode($itemsPayload)];
            $id = (int)($in['id'] ?? 0);
            if ($id) {
                $st = $pdo->prepare('SELECT created_by FROM material_inventory WHERE id = ?');
                $st->execute([$id]); $r = $st->fetch();
                if (!$r) out(['error' => 'Hindi nahanap ang form.'], 404);
                if (!$can($r)) out(['error' => 'Wala kang pahintulot na baguhin ito.'], 403);
                $pdo->prepare('UPDATE material_inventory SET form_group=?, project=?, scope_of_work=?, reference_no=?, form_date=?, prepared_by=?, items=? WHERE id=?')->execute(array_merge($vals, [$id]));
            } else {
                $pdo->prepare('INSERT INTO material_inventory (form_group, project, scope_of_work, reference_no, form_date, prepared_by, items, created_by) VALUES (?,?,?,?,?,?,?,?)')->execute(array_merge($vals, [$uid]));
                $id = (int)$pdo->lastInsertId();
            }
            out(['ok' => true, 'id' => $id]);

        case 'delete':
            $in = json_decode(file_get_contents('php://input'), true);
            $id = (int)($in['id'] ?? 0);
            $st = $pdo->prepare('SELECT created_by FROM material_inventory WHERE id = ?');
            $st->execute([$id]); $r = $st->fetch();
            if (!$r) out(['error' => 'Hindi nahanap.'], 404);
            if (!$can($r)) out(['error' => 'Wala kang pahintulot na i-delete ito.'], 403);
            $pdo->prepare('DELETE FROM material_inventory WHERE id = ?')->execute([$id]);
            out(['ok' => true]);

        default:
            out(['error' => 'Hindi kilalang action.'], 400);
        }
    } catch (Exception $e) { out(['error' => 'Error sa server: ' . $e->getMessage()], 500); }
}
?>
<!doctype html>
<html lang="fil"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Material Inventory - ArchiTrack</title>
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
  .prep{max-width:420px;margin:28px auto 0;text-align:center}
  .prep input{width:100%;border:0;border-bottom:1px solid #000;text-align:center;font-size:1.2rem;padding:4px;background:transparent;outline:none}
  .prep .label-edit{font-size:.9rem;margin-top:5px}
  .signatories{display:flex;flex-wrap:wrap;justify-content:center;gap:18px;margin:22px auto 0}
  .signatory{width:min(260px,100%);text-align:center;padding:8px}
  .signatory input{width:100%;text-align:center;border:0;border-bottom:1px solid #777;padding:5px;background:transparent}
  .signatory .sig-title{font-size:.9rem;margin-top:5px}
  .tabs{display:flex;gap:4px;flex-wrap:wrap;border-top:1px solid #d5dde8;margin-top:22px;padding-top:10px}
  .tabbtn{border:0;background:#f1f3f7;padding:8px 18px;border-radius:8px 8px 0 0;font-weight:600;color:#44546a;border-bottom:4px solid var(--c)}
  .tabbtn:hover{background:#e6eaf2}
  .tabbtn.on{background:#fff;color:#000;box-shadow:0 -2px 0 #dfe5ef inset}
  .tabbtn.on{border-bottom-width:5px}
  .secname{font-size:1.05rem;font-weight:600;text-align:center;margin-bottom:6px}
  @media print{
    body{background:#fff}.no-print{display:none!important}.sheet{padding:0;max-width:none}
    input,select{border:0!important;background:transparent!important;appearance:none}
    .inv td input{padding:4px 6px}.rm{display:none}
  }
</style></head>
<body>
<nav class="navbar navbar-dark bg-primary no-print"><div class="container-fluid">
  <a class="navbar-brand fw-bold" href="app.html">&larr; ArchiTrack</a>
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
const COLS = [['qty','QTY'],['unit','UNIT'],['description','DESCRIPTION'],['brand','BRAND'],['location','LOCATION'],['remarks','REMARKS']];
let cur = null, saving = false;

const $ = (s) => document.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const today = () => new Date().toISOString().slice(0, 10);
const blankRow = () => ({ qty:'', unit:'', description:'', brand:'', location:'', remarks:'' });
const blankRows = (n) => Array.from({ length: n }, blankRow);

function note(text, ok) {
  $('#msg').innerHTML = text ? `<div class="alert alert-${ok ? 'success' : 'danger'} py-2">${esc(text)}</div>` : '';
  if (ok) setTimeout(() => { $('#msg').innerHTML = ''; }, 2500);
}
async function api(path, body) {
  const r = await fetch('inventory.php?api=' + path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {});
  let j; try { j = await r.json(); } catch (e) { throw new Error('Hindi tama ang sagot ng server (HTTP ' + r.status + ').'); }
  if (!r.ok || j.error) throw new Error(j.error || 'May error.');
  return j;
}

/* ---------- listahan ng mga na-save ---------- */
async function showList() {
  cur = null;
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
            ${i.can_edit ? `<button class="btn btn-sm btn-outline-danger" data-del="${i.id}">Delete</button>` : ''}
          </td></tr>`).join('') : '<tr><td colspan="5" class="text-center text-secondary py-4">Wala pang naka-save. Pindutin ang + New Form.</td></tr>'}
        </tbody></table></div>
    </div>`;
  $('#newBtn').onclick = () => {
    cur = { id: null, form_group: 'E', project: '', scope_of_work: '', reference_no: '', form_date: today(), prepared_by: ME,
            prepared_by_label: 'PREPARED BY: APPRENTICE', signatories: [],
            sheets: { E: blankRows(10), P: blankRows(10), S: blankRows(10), A: blankRows(10) }, can_edit: true };
    renderEditor();
  };
  document.querySelectorAll('[data-open]').forEach(b => b.onclick = async () => {
    try {
      cur = await api('get&id=' + b.dataset.open);
      Object.keys(GROUPS).forEach(k => { if (!cur.sheets[k] || !cur.sheets[k].length) cur.sheets[k] = blankRows(10); });
      cur.prepared_by_label = cur.prepared_by_label || 'PREPARED BY: APPRENTICE';
      cur.signatories = Array.isArray(cur.signatories) ? cur.signatories : [];
      if (!GROUPS[cur.form_group]) cur.form_group = 'E';
      renderEditor();
    } catch (e) { note(e.message); }
  });
  document.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => {
    if (!confirm('I-delete ang form na ito (kasama ang E, P, S, at A)?')) return;
    try { await api('delete', { id: Number(b.dataset.del) }); note('Na-delete.', true); showList(); } catch (e) { note(e.message); }
  });
}

/* ---------- editor ng form ---------- */
function readDom() {
  const f = { ...cur, sheets: { ...cur.sheets } };
  f.project = $('#f-project').value; f.scope_of_work = $('#f-scope').value;
  f.reference_no = $('#f-ref').value; f.form_date = $('#f-date').value; f.prepared_by = $('#f-prep').value;
  f.prepared_by_label = $('#f-prep-label').value;
  f.signatories = [...document.querySelectorAll('.signatory')].map(el => ({
    name: el.querySelector('[data-sig-name]').value,
    title: el.querySelector('[data-sig-title]').value
  }));
  f.sheets[cur.form_group] = [...document.querySelectorAll('#rows tr')].map(tr => {
    const r = {}; tr.querySelectorAll('input[data-k]').forEach(i => { r[i.dataset.k] = i.value; }); return r;
  });
  return f;
}
const hasContent = (f) => !!(f.project || f.scope_of_work || f.reference_no || Object.values(f.sheets).some(rows => rows.some(r => Object.values(r).join(''))));

function renderEditor() {
  const f = cur, g = f.form_group, ro = f.can_edit ? '' : 'disabled';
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
        <label>PROJECT:</label><input class="form-control" id="f-project" value="${esc(f.project)}" ${ro}>
        <label>REFERENCE NO:</label><input class="form-control" id="f-ref" value="${esc(f.reference_no)}" ${ro}>
        <label>SCOPE OF WORK:</label><input class="form-control" id="f-scope" value="${esc(f.scope_of_work)}" ${ro}>
        <label>DATE:</label><input type="date" class="form-control" id="f-date" value="${esc(f.form_date || '')}" ${ro}>
      </div>
      <div class="secname">${esc(GROUPS[g])}</div>
      <div class="table-responsive"><table class="table inv mb-2">
        <thead><tr>${COLS.map(c => `<th>${c[1]}</th>`).join('')}<th class="no-print" style="width:40px;border:0!important;background:transparent"></th></tr></thead>
        <tbody id="rows">${f.sheets[g].map(rowHTML).join('')}</tbody>
      </table></div>
      <button class="btn btn-sm btn-outline-primary no-print" id="addRow" ${ro}>+ Add Row</button>
      <div class="prep"><input id="f-prep" value="${esc(f.prepared_by)}" ${ro}><input class="label-edit" id="f-prep-label" value="${esc(f.prepared_by_label || 'PREPARED BY: APPRENTICE')}" ${ro}></div>
      <div class="signatories" id="signatories">${(f.signatories || []).map((sig, i) => signatoryHTML(sig, i, ro)).join('')}</div>
      <div class="text-center no-print mt-2"><button class="btn btn-sm btn-outline-primary" id="addSignatory" ${ro}>+ Add Signatory</button></div>
      <div class="tabs no-print">
        ${Object.keys(GROUPS).map(k => `<button class="tabbtn ${k === g ? 'on' : ''}" data-tab="${k}" style="--c:${COLORS[k]}">${esc(GROUPS[k])}</button>`).join('')}
      </div>
    </div>`;
  $('#backBtn').onclick = async () => { if (await autosave()) showList(); };
  $('#saveBtn').onclick = () => save(true);
  $('#xlsBtn').onclick = exportXls;
  $('#printBtn').onclick = () => window.print();
  $('#addRow').onclick = () => { cur = readDom(); cur.sheets[cur.form_group].push(blankRow()); renderEditor(); };
  $('#addSignatory').onclick = () => { cur = readDom(); if (cur.signatories.length >= 20) { note('Hanggang 20 signatories lang.', false); return; } cur.signatories.push({name:'', title:''}); renderEditor(); };
  document.querySelectorAll('.remove-signatory').forEach(b => b.onclick = () => { cur = readDom(); cur.signatories.splice(Number(b.dataset.i), 1); renderEditor(); });
  document.querySelectorAll('.rm').forEach(b => b.onclick = () => {
    cur = readDom(); const rows = cur.sheets[cur.form_group]; rows.splice(Number(b.dataset.i), 1); if (!rows.length) rows.push(blankRow()); renderEditor();
  });
  document.querySelectorAll('[data-tab]').forEach(b => b.onclick = async () => {
    const k = b.dataset.tab; if (k === cur.form_group) return;
    cur = readDom();
    if (!(await autosave())) return;      // kung nabigo ang pag-save, hindi lilipat para hindi mawala ang laman
    cur.form_group = k; renderEditor();
  });
}
function signatoryHTML(sig, i, ro) {
  return `<div class="signatory">
    <input data-sig-name value="${esc(sig.name || '')}" placeholder="Name" ${ro}>
    <input class="sig-title" data-sig-title value="${esc(sig.title || '')}" placeholder="POSITION / DESCRIPTION" ${ro}>
    <button type="button" class="btn btn-sm text-danger remove-signatory no-print" data-i="${i}" ${ro}>Remove</button>
  </div>`;
}
function rowHTML(r, i) {
  const ro = cur.can_edit ? '' : 'disabled';
  return `<tr>${COLS.map(c => `<td><input data-k="${c[0]}" value="${esc(r[c[0]])}" ${ro}></td>`).join('')}
    <td class="no-print" style="border:0!important;background:transparent!important"><button class="btn btn-sm text-danger rm" data-i="${i}" ${ro} title="Alisin ang row">&times;</button></td></tr>`;
}

/* ---------- pag-save ---------- */
async function save(showMsg) {
  if (saving) return false;
  saving = true;
  try {
    cur = readDom();
    const r = await api('save', cur);
    cur.id = r.id;
    if (showMsg) note('Na-save ang form (E, P, S, at A).', true);
    return true;
  } catch (e) { note(e.message); return false; }
  finally { saving = false; }
}
/* awtomatikong save kapag lilipat ng tab o aalis; hindi gagawa ng bagong record kung wala pang laman */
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
  const f = readDom(), g = f.form_group;
  const td = 'style="border:.5pt solid #000;padding:4px"';
  const th = 'style="border:1.5pt solid #000;background:#d9d9d9;font-weight:bold;text-align:center"';
  const rows = f.sheets[g].filter(r => Object.values(r).join('') !== '');
  const html = `<html xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="utf-8"></head><body>
  <table>
   <colgroup><col width="60"><col width="70"><col width="420"><col width="130"><col width="130"><col width="150"></colgroup>
   <tr><td colspan="6" style="font-size:22pt;font-weight:bold;text-align:center">MATERIAL INVENTORY LIST</td></tr>
   <tr><td colspan="6" style="text-align:center;font-weight:bold">P.S TABORLUPA ARCHITECTURAL SERVICES</td></tr>
   <tr><td colspan="6" style="text-align:center">${esc(GROUPS[g])}</td></tr>
   <tr><td colspan="2" style="text-align:right">PROJECT:</td><td ${td}>${esc(f.project)}</td><td style="text-align:right" colspan="2">REFERENCE NO:</td><td ${td}>${esc(f.reference_no)}</td></tr>
   <tr><td colspan="2" style="text-align:right">SCOPE OF WORK:</td><td ${td}>${esc(f.scope_of_work)}</td><td style="text-align:right" colspan="2">DATE:</td><td ${td}>${esc(f.form_date)}</td></tr>
   <tr><td colspan="6"></td></tr>
   <tr>${COLS.map(c => `<td ${th}>${c[1]}</td>`).join('')}</tr>
   ${rows.map(r => `<tr>${COLS.map(c => `<td ${td}>${esc(r[c[0]])}</td>`).join('')}</tr>`).join('')}
   <tr><td colspan="6"></td></tr>
   <tr><td colspan="6" style="text-align:center;font-size:14pt">${esc(f.prepared_by)}</td></tr>
   <tr><td colspan="6" style="text-align:center">${esc(f.prepared_by_label || 'PREPARED BY: APPRENTICE')}</td></tr>
   ${(f.signatories || []).map(sig => `<tr><td colspan="6" style="height:25px"></td></tr><tr><td colspan="6" style="text-align:center;font-size:14pt">${esc(sig.name || '')}</td></tr><tr><td colspan="6" style="text-align:center">${esc(sig.title || '')}</td></tr>`).join('')}
  </table></body></html>`;
  const blob = new Blob(['\ufeff' + html], { type: 'application/vnd.ms-excel' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'Material-Inventory-' + g + '-' + ((f.reference_no || 'form').replace(/[^\w-]+/g, '_')) + '.xls';
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}

showList();
</script>
</body></html>