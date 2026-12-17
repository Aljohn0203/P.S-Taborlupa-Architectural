<?php
session_start();
$s = $_SESSION ?? [];
$uid = (int)($s['user_id'] ?? $s['uid'] ?? $s['id'] ?? ($s['user']['id'] ?? 0));
$role = $s['role'] ?? $s['user_role'] ?? ($s['user']['role'] ?? 'staff');
$uname = $s['name'] ?? $s['user_name'] ?? $s['full_name'] ?? ($s['user']['name'] ?? '');
$isAdmin = strtolower(trim((string)$role)) === 'admin';

function out($d, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (!$uid) {
    if (isset($_GET['api'])) out(['error' => 'Hindi ka naka-login.'], 401);
    header('Location: login.php'); exit;
}

if (isset($_GET['api'])) {
    try {
        $pdo = new PDO('mysql:host=127.0.0.1;dbname=architrack;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS tracking_forms (
            id INT AUTO_INCREMENT PRIMARY KEY,
            reference_no VARCHAR(40) NOT NULL,
            data MEDIUMTEXT,
            created_by INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) DEFAULT CHARSET=utf8mb4');
        $in = json_decode(file_get_contents('php://input'), true);
        $api = $_GET['api'];

        if ($api === 'list') {
            $q = mb_strtolower(trim((string)($_GET['q'] ?? '')));
            $br = trim((string)($_GET['branch'] ?? ''));
            $items = [];
            foreach ($pdo->query('SELECT id, data FROM tracking_forms ORDER BY updated_at DESC LIMIT 300') as $r) {
                $d = json_decode($r['data'], true) ?: [];
                if ($br !== '' && ($d['branch'] ?? 'Poblacion') !== $br) continue; // lumang forms = Poblacion
                $item = ['id' => (int)$r['id'], 'reference_no' => $d['reference_no'] ?? '', 'project' => $d['project'] ?? '', 'date' => $d['date_prepared'] ?? ''];
                if ($q !== '') {
                    $hits = [];
                    foreach (($d['rows'] ?? []) as $row) {
                        $line = implode(' ', [$row['qty'] ?? '', $row['unit'] ?? '', $row['description'] ?? '', $row['remarks'] ?? '', $row['status'] ?? '']);
                        if (mb_strpos(mb_strtolower($line), $q) !== false) {
                            $hits[] = ['qty' => $row['qty'] ?? '', 'unit' => $row['unit'] ?? '', 'description' => $row['description'] ?? '', 'remarks' => $row['remarks'] ?? '', 'status' => $row['status'] ?? ''];
                        }
                    }
                    $head = mb_strtolower(implode(' ', [$item['reference_no'], $item['project'], $d['from'] ?? '', $d['to'] ?? '']));
                    if (!$hits && mb_strpos($head, $q) === false) continue;
                    $item['hit_count'] = count($hits);
                    $item['hits'] = array_slice($hits, 0, 5);
                }
                $items[] = $item;
            }
            out(['items' => $items]);
        }
        if ($api === 'get') {
            $st = $pdo->prepare('SELECT data FROM tracking_forms WHERE id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $d = json_decode((string)$st->fetchColumn(), true);
            if (!$d) out(['error' => 'Hindi nahanap.'], 404);
            out($d);
        }
        if ($api === 'save' && is_array($in)) {
            $ref = substr(trim((string)($in['reference_no'] ?? '')), 0, 40);
            if ($ref === '') out(['error' => 'Lagyan ng Reference No.'], 400);
            $id = (int)($in['id'] ?? 0);
            $st = $pdo->prepare('SELECT id FROM tracking_forms WHERE reference_no = ? AND id <> ?');
            $st->execute([$ref, $id]);
            if ($st->fetch()) out(['error' => 'May form na na may Reference No. ' . $ref], 400);
            unset($in['id']);
            $data = json_encode($in, JSON_UNESCAPED_UNICODE);
            if ($id) {
                $pdo->prepare('UPDATE tracking_forms SET reference_no=?, data=? WHERE id=?')->execute([$ref, $data, $id]);
            } else {
                $pdo->prepare('INSERT INTO tracking_forms (reference_no, data, created_by) VALUES (?,?,?)')->execute([$ref, $data, $uid]);
                $id = (int)$pdo->lastInsertId();
            }
            out(['id' => $id]);
        }
        if ($api === 'delete') {
            if (!$isAdmin) out(['error' => 'Admin lang ang puwedeng mag-delete.'], 403);
            $pdo->prepare('DELETE FROM tracking_forms WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
            out(['ok' => true]);
        }
        out(['error' => 'Maling request.'], 400);
    } catch (Throwable $e) { out(['error' => 'Error sa server: ' . $e->getMessage()], 500); }
}
?>
<!doctype html>
<html lang="fil"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Tracking and Delivery Form</title>
<style>
  body{margin:0;background:#f3f6fb;font-family:Arial,sans-serif;color:#111}
  .bar{background:#0d5bc6;color:#fff;padding:14px 18px}.bar a{color:#fff;font-weight:700;text-decoration:none}
  .sheet{background:#fff;max-width:900px;margin:14px auto;padding:24px;overflow-x:auto}
  button{padding:8px 14px;border:1px solid #0d5bc6;border-radius:8px;background:#fff;cursor:pointer}
  .head{display:flex;align-items:center;gap:20px}.head img{height:100px;max-width:45%;object-fit:contain}
  h1{flex:1;text-align:center;font-size:2rem}
  .info{display:grid;grid-template-columns:80px 1fr 120px 160px;gap:4px 8px;align-items:center;margin:16px 0;font-size:.75rem;text-align:right}
  input{box-sizing:border-box;width:100%;border:0;outline:0;background:transparent;text-align:center;font-size:.85rem;padding:4px}
  .info input{border:1px solid #000}
  table{width:100%;border-collapse:collapse;font-size:.8rem}
  th,td{border:1px solid #000;text-align:center}th{background:#d9d9d9;padding:5px}
  tbody tr:nth-child(even){background:#f3f3f3}
  .sig{width:60%;margin:28px auto 0;text-align:center;font-size:.7rem}
  .sig input{border-bottom:1px solid #000;font-size:.85rem}
  .list td{padding:8px}
  .search{width:min(380px,100%);border:1px solid #0d5bc6!important;border-radius:8px;text-align:left!important;padding:8px 12px!important;background:#fff}
  .search.small{width:220px}
  .tabs{display:flex;gap:8px;margin:14px 0 18px;flex-wrap:wrap}
  .tab{padding:10px 18px;border:0;border-bottom:3px solid #0d5bc6;border-radius:10px 10px 0 0;background:#e8ecf8;color:#555;font-size:.95rem}
  .tab.on{background:#fff;color:#000;font-weight:700;box-shadow:0 -1px 4px rgba(0,0,0,.15)}
  @media print{@page{size:A4;margin:8mm}.no-print{display:none!important}body{background:#fff}.sheet{margin:0;padding:0}td input{padding:2px}.sig{margin-top:18px}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style></head>
<body>
<div class="bar no-print"><a href="app.html">&larr; P.S Taborlupa Architectural Services</a></div>
<div class="sheet" id="view"></div>
<script>
const ME = <?= json_encode($uname, JSON_HEX_TAG) ?>, ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
const COLS = ['qty', 'unit', 'description', 'remarks', 'status'];
const FIELDS = ['project', 'from', 'to', 'reference_no', 'page', 'date_prepared', 'received_by', 'date_received', 'prepared_by', 'approved_by', 'delivery_by'];
const $ = id => document.getElementById(id);
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');
let curId = 0;
const BRANCHES = ['Poblacion', 'Amanoaoac', 'Sta. Barbara', 'Jimenez'];
let branch = BRANCHES[0];

async function api(path, body) {
  const r = await fetch('tracking.php?api=' + path, body ? { method: 'POST', body: JSON.stringify(body) } : {});
  const j = await r.json();
  if (j.error) throw new Error(j.error);
  return j;
}
const fail = e => alert(e.message);

/* ===== LISTAHAN + SEARCH SA LAHAT NG FORMS ===== */
async function list() {
  $('view').innerHTML = `<h2>Tracking and Delivery Forms</h2>
    <div class="tabs">${BRANCHES.map(b => `<button class="tab${b === branch ? ' on' : ''}" data-branch="${esc(b)}">${esc(b)}</button>`).join('')}</div>
    <button id="new">+ New Form</button>
    <input id="q" class="search" type="search" autocomplete="off" placeholder="🔍 Hanapin ang material, project, o reference no..." style="margin-left:8px">
    <table class="list" style="margin-top:12px"><thead><tr><th>Reference No.</th><th>Project</th><th>Date</th><th>Nahanap na materyales</th><th></th></tr></thead>
      <tbody id="listBody"></tbody></table>`;
  document.querySelectorAll('[data-branch]').forEach(t => t.onclick = () => { branch = t.dataset.branch; list(); });
  $('new').onclick = () => edit(0, { branch, page: '1 OF 1', date_prepared: new Date().toLocaleDateString('en-CA'), prepared_by: ME, approved_by: 'PATRICK S. TABORLUPA' });

  let token = 0, timer;
  const load = async () => {
    const q = $('q').value.trim(), my = ++token;
    try {
      const { items } = await api('list&branch=' + encodeURIComponent(branch) + '&q=' + encodeURIComponent(q));
      if (my !== token) return;
      $('listBody').innerHTML = items.map(i => {
        const hits = (i.hits || []).map(h =>
          `<div>• ${esc([h.qty, h.unit, h.description].filter(Boolean).join(' '))}${h.remarks ? ' — ' + esc(h.remarks) : ''}${h.status ? ' [' + esc(h.status) + ']' : ''}</div>`).join('');
        const more = i.hit_count > 5 ? `<div><i>+${i.hit_count - 5} pa...</i></div>` : '';
        return `<tr><td>${esc(i.reference_no)}</td><td>${esc(i.project)}</td><td>${esc(i.date)}</td>
          <td style="text-align:left;font-size:.75rem">${hits}${more}</td>
          <td><button data-open="${i.id}">Open</button> ${ADMIN ? `<button data-del="${i.id}">Delete</button>` : ''}</td></tr>`;
      }).join('') || `<tr><td colspan="5">${q ? 'Walang nahanap.' : 'Wala pang form.'}</td></tr>`;
      document.querySelectorAll('[data-open]').forEach(b => b.onclick = () => api('get&id=' + b.dataset.open).then(d => edit(+b.dataset.open, d)).catch(fail));
      document.querySelectorAll('[data-del]').forEach(b => b.onclick = () => { if (confirm('I-delete ang form na ito?')) api('delete', { id: +b.dataset.del }).then(load).catch(fail); });
    } catch (e) { fail(e); }
  };
  $('q').oninput = () => { clearTimeout(timer); timer = setTimeout(load, 300); };
  load();
}

/* ===== FORM + SEARCH SA LOOB NG ROWS ===== */
function edit(id, d) {
  curId = id;
  branch = d.branch || BRANCHES[0]; // lumang forms na walang branch = Poblacion
  const inp = (k, type = 'text') => `<input id="${k}" type="${type}" value="${esc(d[k])}">`;
  const sig = (k, label) => `<div class="sig">${inp(k)}${label}</div>`;
  const rows = d.rows || [];
  const tr = (r = {}) => `<tr>${COLS.map(c => `<td><input data-k="${c}" value="${esc(r[c])}"></td>`).join('')}</tr>`;
  $('view').innerHTML = `
    <div class="no-print"><button id="back">&larr; Listahan</button> <button id="save">Save</button> <button id="print">Print</button> <button id="add">+ Add Row</button>
      <input id="rowSearch" class="search small" type="search" autocomplete="off" placeholder="🔍 Hanapin sa rows..." style="margin-left:8px"></div>
    <div class="head"><img src="assets/icons/pstlogo.png" alt=""><h1>TRACKING AND<br>DELIVERY FORM</h1></div>
    <div class="info">
      <span>PROJECT:</span>${inp('project')}<span>REFERENCE NO:</span>${inp('reference_no')}
      <span>FROM:</span>${inp('from')}<span></span>${inp('page')}
      <span>TO:</span>${inp('to')}<span>DATE PREPARED:</span>${inp('date_prepared', 'date')}
    </div>
    <table><colgroup><col width="8%"><col width="9%"><col><col width="18%"><col width="15%"></colgroup>
      <thead><tr><th>QTY</th><th>UNIT</th><th>DESCRIPTION</th><th>REMARKS</th><th>STATUS</th></tr></thead>
      <tbody id="body">${Array.from({ length: Math.max(25, rows.length) }, (_, i) => tr(rows[i])).join('')}</tbody></table>
    <div class="info"><span>RECEIVED BY:</span>${inp('received_by')}<span>DATE RECEIVED:</span>${inp('date_received', 'date')}</div>
    ${sig('prepared_by', 'PREPARED BY: APPRENTICE')}
    ${sig('approved_by', 'APPROVED BY: GENERAL MANAGER / ARCHITECT')}
    ${sig('delivery_by', 'DELIVERY PERSONNEL')}`;
  $('back').onclick = list;
  $('print').onclick = () => window.print();
  $('add').onclick = () => $('body').insertAdjacentHTML('beforeend', tr());
  $('rowSearch').oninput = () => {
    const t = $('rowSearch').value.trim().toLowerCase();
    [...$('body').rows].forEach(r => {
      const text = [...r.querySelectorAll('input:not([type=hidden])')].map(i => i.value).join(' ').toLowerCase();
      r.style.display = text.includes(t) ? '' : 'none';
    });
  };
  $('save').onclick = async () => {
    const data = { id: curId, branch };
    FIELDS.forEach(k => data[k] = $(k).value.trim());
    data.rows = [...$('body').rows].map(r => Object.fromEntries([...r.querySelectorAll('input')].map(i => [i.dataset.k, i.value.trim()])));
    while (data.rows.length && !Object.values(data.rows.at(-1)).some(Boolean)) data.rows.pop();
    try { curId = (await api('save', data)).id; alert('Na-save.'); } catch (e) { fail(e); }
  };
}

// ipakita lahat ng row kapag magpi-print
window.onbeforeprint = () => document.querySelectorAll('#body tr').forEach(r => r.style.display = '');
window.onafterprint = () => { const s = $('rowSearch'); if (s && s.oninput) s.oninput(); };

list();
</script>
<?php if ($isAdmin): ?><script src="mrf_popup.js"></script><?php endif; ?>

<!-- PHOTO FEATURE -->
<script>
COLS.push('photo');
const oldEdit = edit;

edit = function (id, d) {
  oldEdit(id, d);
  const table = $('body').closest('table');
  table.querySelector('colgroup').insertAdjacentHTML('beforeend', '<col width="12%">');
  table.querySelector('thead tr').insertAdjacentHTML('beforeend', '<th>PHOTO</th>');
  [...$('body').rows].forEach(addPhotoCell);

  const oldAdd = $('add').onclick;
  $('add').onclick = () => { oldAdd(); addPhotoCell($('body').lastElementChild); };
};

function addPhotoCell(row) {
  const data = row.querySelector('[data-k=photo]');
  data.type = 'hidden';

  const img = document.createElement('img');
  img.style.cssText = 'max-width:80px;max-height:60px;display:block;margin:2px auto';

  const add = document.createElement('button');
  add.className = 'no-print';
  const del = document.createElement('button');
  del.className = 'no-print';
  del.textContent = '×';

  const show = () => {
    img.hidden = del.hidden = !data.value;
    if (data.value) img.src = data.value;
    add.textContent = data.value ? 'Palit' : '📷 Add';
  };

  add.onclick = () => {
    const pick = document.createElement('input');
    pick.type = 'file';
    pick.accept = 'image/*';
    pick.onchange = async () => {
      const used = [...document.querySelectorAll('[data-k=photo]')].filter(i => i.value).length;
      if (!data.value && used >= 15) return alert('Hanggang 15 photos lang bawat form.');
      try { data.value = await shrink(pick.files[0]); show(); }
      catch (e) { alert('Hindi mabasa ang picture.'); }
    };
    pick.click();
  };
  del.onclick = () => { data.value = ''; show(); };

  data.parentElement.append(img, add, del);
  show();
}

// pinapaliit ang picture para kayang i-save sa database
async function shrink(file) {
  const img = await createImageBitmap(file);
  const k = Math.min(1, 500 / Math.max(img.width, img.height));
  const c = document.createElement('canvas');
  c.width = img.width * k;
  c.height = img.height * k;
  c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
  return c.toDataURL('image/jpeg', 0.5);
}
</script>
</body></html>