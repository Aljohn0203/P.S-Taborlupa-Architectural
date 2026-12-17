<?php
session_start();
$s = $_SESSION;
$uid = (int)($s['user_id'] ?? $s['uid'] ?? $s['id'] ?? $s['user']['id'] ?? 0);
$admin = strtolower($s['role'] ?? $s['user_role'] ?? $s['user']['role'] ?? '') === 'admin';
if (!$uid) { header('Location: login.php'); exit; }

if (isset($_GET['api'])) {
    ini_set('display_errors', '0');
    header('Content-Type: application/json');
    try {
        $db = new PDO('mysql:host=127.0.0.1;dbname=architrack;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE IF NOT EXISTS labor_receipts (id INT AUTO_INCREMENT PRIMARY KEY, recipient VARCHAR(150), receipt_date VARCHAR(10), data MEDIUMTEXT, created_by INT, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) DEFAULT CHARSET=utf8mb4');
        $run = function ($sql, $p = []) use ($db) { $q = $db->prepare($sql); $q->execute($p); return $q; };
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
        $a = $_GET['api'];
        $res = ['ok' => true];
        if ($a === 'list') {
                       $res = $run("SELECT id, recipient, receipt_date, JSON_UNQUOTE(JSON_EXTRACT(data,'$.site')) AS site FROM labor_receipts ORDER BY updated_at DESC")->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($a === 'get') {
            $res = json_decode((string)$run('SELECT data FROM labor_receipts WHERE id=?', [$id])->fetchColumn(), true);
        } elseif ($a === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $d = $in['data'];
            $v = [substr($d['receipts'][0]['recipient'] ?? '', 0, 150), substr($d['receipts'][0]['date'] ?? '', 0, 10), json_encode($d)];
            if ($id) $run('UPDATE labor_receipts SET recipient=?, receipt_date=?, data=? WHERE id=?', array_merge($v, [$id]));
            else { $run('INSERT INTO labor_receipts (recipient, receipt_date, data, created_by) VALUES (?,?,?,?)', array_merge($v, [$uid])); $id = (int)$db->lastInsertId(); }
            $res = ['id' => $id];
        } elseif ($a === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $q = $admin ? $run('DELETE FROM labor_receipts WHERE id=?', [$id]) : $run('DELETE FROM labor_receipts WHERE id=? AND created_by=?', [$id, $uid]);
            if (!$q->rowCount()) $res = ['error' => 'Admin o gumawa lang ang puwedeng mag-delete.'];
        }
        echo json_encode($res);
    } catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }
    exit;
}
?>
<!doctype html>
<html><head><meta charset="utf-8"><title>Labor Fee Receipt</title>
<style>
 *{box-sizing:border-box} body{font:13px Arial;margin:0;padding:16px;background:#fff;color:#333}
 .bar{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px} button,select{padding:6px 10px}
 .rc{max-width:700px;margin:0 auto 30px;padding-bottom:20px;border-bottom:2px dashed #ccc;break-inside:avoid}
 input{font:inherit;border:0;background:transparent;width:100%;padding:3px;color:inherit;outline:none} input:focus{background:#eaf3e6}
 h1{color:#38761d;font-size:22px;margin:14px 0 4px} .g{display:grid;grid-template-columns:1fr 1fr;gap:10px 40px;margin:10px 0}
 .g>div{border-bottom:1px solid #000} .b,.b input{font-weight:bold}
 table{width:100%;border-collapse:collapse;border-block:1px solid #999} th{text-align:left;padding:6px 3px}
 tbody tr:nth-child(odd){background:#f3f3f3} .r{text-align:right} .x{color:#c00;border:0;background:none;cursor:pointer}
 .tot{text-align:right;font-size:23px;font-weight:bold;color:#4a9b2f;margin:10px 0} .line{border-bottom:1px solid #999}
 @media print{.no{display:none!important} body{padding:0} .rc{margin-bottom:8mm} tr{print-color-adjust:exact;-webkit-print-color-adjust:exact}}
</style></head><body>
<div class="bar no">
 <select id="saved"></select><button id="new">New</button><button id="save">Save</button><button id="del">Delete</button>
 <button id="add">+ Receipt</button><button onclick="print()">Print</button><b id="msg"></b>
</div>
<div id="list"></div>

<template id="tpl"><div class="rc">
 <button class="x no delRc">× Alisin ang resibong ito</button>
 <div><b style="color:#274e13;font-size:16px">P.S Taborlupa Architectural Services</b><br><small>Magsaysay St. Burot, Tarlac City, Tarlac<br>pstaborlupaoffice@gmail.com</small></div>
 <h1>Labor Fee Receipt</h1>
 <b>Date:</b> <input type="date" data-f="date" style="width:auto">
 <div class="g">
  <div><b>Recipient Name</b><input data-f="recipient"></div>
  <div><b>Project Name</b><input data-f="project"></div>
  <div class="b"><input data-f="label"><input data-f="foreman" style="font-weight:normal"></div>
  <div><b>Project Scope</b><input data-f="scope"></div>
 </div>
 <table><thead><tr><th width="14%">Date</th><th>Description</th><th width="18%">Notes</th><th width="22%" class="r">Amount</th><th class="no"></th></tr></thead><tbody></tbody></table>
 <button class="no addRow">+ Row</button>
 <div class="tot">₱ <span></span></div>
 <div class="g" style="border:0">
  <div style="border:0"><b>Received by:</b><input class="line" data-f="received"></div>
  <div style="border:0"><b>Approved by:</b><input class="line" data-f="approved"><input data-f="title" style="font-size:10px"></div>
 </div>
</div></template>

<script>
const $ = s => document.querySelector(s), list = $('#list');
let id = 0;
const num = v => parseFloat(String(v).replace(/[^0-9.]/g, '')) || 0;
const money = n => n.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const defaults = () => ({date: new Date().toLocaleDateString('en-CA'), label: 'Foreman/Leadman', approved: 'Patrick S. Taborlupa', title: 'Owner of P.S Taborlupa Architectural Services', rows: [{}, {}, {}]});

function total(rc) {
  let t = 0;
  rc.querySelectorAll('[data-k=amt]').forEach(i => t += num(i.value));
  rc.querySelector('.tot span').textContent = money(t);
}
function addRow(rc, r = {}) {
  const tr = document.createElement('tr');
  tr.innerHTML = ['d','desc','note','amt'].map(k => `<td><input data-k="${k}" class="${k === 'amt' ? 'r' : ''}"></td>`).join('') + '<td class="no"><button class="x">×</button></td>';
  tr.querySelectorAll('input').forEach(i => i.value = r[i.dataset.k] || '');
  tr.querySelector('.x').onclick = () => { tr.remove(); total(rc); };
  rc.querySelector('tbody').appendChild(tr);
}
function addReceipt(d = defaults()) {
  const rc = $('#tpl').content.firstElementChild.cloneNode(true);
  rc.querySelectorAll('[data-f]').forEach(i => i.value = d[i.dataset.f] || '');
  (d.rows || []).forEach(r => addRow(rc, r));
  const name = rc.querySelector('[data-f=recipient]'), got = rc.querySelector('[data-f=received]');
  let prev = name.value;
  name.oninput = () => { if (got.value === prev) got.value = name.value; prev = name.value; };
  rc.querySelector('.addRow').onclick = () => addRow(rc);
  rc.querySelector('.delRc').onclick = () => { if (confirm('Alisin ang resibong ito?')) rc.remove(); };
  list.appendChild(rc);
  total(rc);
}
function fill(d) {
  list.innerHTML = '';
    (d ? d.receipts || [d] : [defaults(), defaults()]).forEach(addReceipt);
}
const read = () => ({receipts: [...list.children].map(rc => {
  const d = {};
  rc.querySelectorAll('[data-f]').forEach(i => d[i.dataset.f] = i.value);
  d.rows = [...rc.querySelectorAll('tbody tr')].map(tr => Object.fromEntries([...tr.querySelectorAll('input')].map(i => [i.dataset.k, i.value])));
  return d;
})});
async function api(q, body) {
  const r = await fetch('labor_receipt.php?api=' + q, body ? {method: 'POST', body: JSON.stringify(body)} : {});
  const j = await r.json();
  if (j && j.error) throw new Error(j.error);
  return j;
}
async function refresh() {
  const items = await api('list'), sel = $('#saved');
  sel.innerHTML = '';
  sel.add(new Option('— Bago —', 0));
  items.forEach(i => sel.add(new Option(`${i.recipient || '(walang pangalan)'} · ${i.receipt_date}`, i.id)));
  sel.value = id;
}
const run = fn => async () => { try { $('#msg').textContent = ''; await fn(); } catch (e) { $('#msg').textContent = e.message; } };

list.addEventListener('input', e => total(e.target.closest('.rc')));
list.addEventListener('focusout', e => { if (e.target.dataset.k === 'amt' && e.target.value) e.target.value = money(num(e.target.value)); });
list.addEventListener('keydown', e => {
  if (e.key !== 'Enter' || !e.target.dataset.k) return;
  const next = e.target.closest('tr').nextElementSibling;
  if (next) next.querySelector(`[data-k=${e.target.dataset.k}]`).focus();
});
$('#new').onclick = () => { id = 0; $('#saved').value = 0; fill(); };
$('#add').onclick = () => addReceipt();
$('#saved').onchange = run(async () => { id = +$('#saved').value; fill(id ? await api('get&id=' + id) : null); });
$('#save').onclick = run(async () => { id = (await api('save', {id, data: read()})).id; await refresh(); $('#msg').textContent = 'Na-save.'; });
$('#del').onclick = run(async () => {
  if (!id || !confirm('I-delete ang naka-save na ito?')) return;
  await api('delete', {id}); id = 0; fill(); await refresh(); $('#msg').textContent = 'Na-delete.';
});
fill();
run(refresh)();
</script>
<style>
  #sites{display:flex;gap:4px;flex-wrap:wrap;margin-bottom:10px}
  #sites button{border:0;border-bottom:3px solid #38761d;background:#eee;border-radius:8px 8px 0 0;cursor:pointer}
  #sites button.on{background:#d9ead3;font-weight:bold}
</style>
<script>
const SITES = ['Amanoaoac', 'Sta. Barbara', 'Jimenez', 'Poblacion']; // dito magdagdag ng site
const drafts = {};
let site = SITES[0];
const nav = document.createElement('div');
nav.id = 'sites';
nav.className = 'no';
document.body.prepend(nav);

const setProject = () => list.querySelectorAll('[data-f=project]').forEach(i => i.value = site);

refresh = async function () {
  const current = site;
  const items = await api('list');
  if (current !== site) return;
  const sel = $('#saved');
  sel.innerHTML = '';
  sel.add(new Option('— Bago —', 0));
  items.filter(i => (i.site || SITES[0]) === site)
       .forEach(i => sel.add(new Option(`${i.recipient || '(walang pangalan)'} · ${i.receipt_date}`, i.id)));
  sel.value = id;
};

SITES.forEach((name, n) => {
  const b = document.createElement('button');
  b.textContent = name;
  if (!n) b.className = 'on';
  b.onclick = run(async () => {
    drafts[site] = { id, data: read() };
    site = name;
    [...nav.children].forEach(x => x.classList.toggle('on', x === b));
    id = drafts[site]?.id || 0;
    fill(drafts[site]?.data);
    if (!drafts[site]) setProject();
    await refresh();
  });
  nav.appendChild(b);
});

$('#new').addEventListener('click', setProject);
$('#save').onclick = run(async () => {
  id = (await api('save', { id, data: { ...read(), site } })).id;
  await refresh();
  $('#msg').textContent = 'Na-save sa ' + site + '.';
});

setProject();
run(refresh)();
</script>
<script>
/* Kusang pagpasok mula sa Vale Request papunta sa Labor Receipt */
(() => {
  const info = document.createElement('div');
  info.className = 'no';
  info.style.cssText = 'background:#fff3cd;padding:10px;margin-bottom:10px;font-weight:bold';
  list.before(info);
  const say = t => { if (info.textContent !== t) info.textContent = t; };
  const key = s => String(s).toLowerCase().replace(/[^a-z0-9]/g, '');
  let lastSite = '';

  /* kapag napalitan ang laman ng listahan (New, ibang site, ibang naka-save), ulitin ang pagpasok */
  const _fill = fill;
  fill = function (d) { delete list.dataset.sig; return _fill(d); };

  function sync() {
    if (window.parent === window) return say('Buksan ito sa loob ng vale.php.');
    const vale = window.parent.document;
    const project = vale.querySelector('#f-project');
    if (!project) return say('Walang nakabukas na Vale form.');

    /* site: kung may pangalan ng site sa Project, doon; kung wala, sa kasalukuyang tab */
    const pv = project.value.trim(), p = key(pv);
    const match = p && [...nav.children].find(b => p.includes(key(b.textContent)));
    if (match && match.textContent !== site) {
      if (p !== lastSite) { lastSite = p; return match.click(); }
      return say('Ang Vale form ay para sa ' + match.textContent + '. Pindutin ang tab na iyon.');
    }
    lastSite = p;

    const rows = [...vale.querySelectorAll('#rq-body tr')].map(tr => ({
      name: tr.querySelector('[data-k=name]').value.trim().toUpperCase(),
      amt: num(tr.querySelector('[data-k=amount]').value)
    })).filter(r => r.amt > 0);
    const workers = rows.filter(r => r.name);
    const sum = rows.reduce((a, r) => a + r.amt, 0);
    say('Vale ng ' + site + ': ' + rows.length + ' may halaga, ' + workers.length + ' may pangalan, kabuuan ₱ ' + money(sum)
      + (rows.length > workers.length ? '. Lagyan ng pangalan ang may halaga para magkaroon sila ng resibo.' : '')
      + (match ? '' : ' (Walang site tab na tumutugma sa Project, kaya sa tab na ito inilagay.)'));

    const [, m, d] = vale.querySelector('#f-date').value.split('-');
    const date = m ? Number(m) + '/' + Number(d) : '';
    const scope = vale.querySelector('#f-scope').value.trim();
    const rcv = vale.querySelector('#sg-received-n');
    const foreman = rcv ? rcv.value.trim() : '';

    const sig = JSON.stringify([site, pv, date, scope, foreman, workers]);
    if (list.dataset.sig === sig) return;
    list.dataset.sig = sig;

    workers.forEach(w => {
      const f = (rc, n) => rc.querySelector('[data-f=' + n + ']');
      const all = [...list.children];
      let rc = all.find(r => key(f(r, 'recipient').value) === key(w.name))
            || all.find(r => !f(r, 'recipient').value.trim());
      if (!rc) { addReceipt(); rc = list.lastElementChild; }
      f(rc, 'recipient').value = f(rc, 'received').value = w.name;
      f(rc, 'project').value = match ? site : (pv || site);
      if (scope && !f(rc, 'scope').value.trim()) f(rc, 'scope').value = scope;
      if (foreman && !f(rc, 'foreman').value.trim()) f(rc, 'foreman').value = foreman;

      const get = (tr, k) => tr.querySelector('[data-k=' + k + ']');
      const lines = [...rc.querySelectorAll('tbody tr')];
      let tr = lines.find(r => get(r, 'd').value === date && get(r, 'desc').value === 'CASH ADVANCE')
            || lines.find(r => [...r.querySelectorAll('input')].every(i => !i.value));
      if (!tr) { addRow(rc); tr = rc.querySelector('tbody tr:last-child'); }
      get(tr, 'd').value = date;
      get(tr, 'desc').value = 'CASH ADVANCE';
      get(tr, 'amt').value = money(w.amt);
    });
    [...list.children].forEach(total);
  }
  setInterval(() => { try { sync(); } catch (e) { say('Error: ' + e.message); } }, 400);
})();
</script>
</body></html>
