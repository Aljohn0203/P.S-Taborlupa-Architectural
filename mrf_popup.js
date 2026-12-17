(function () {
  if (window.__mrfPopup) return;
  window.__mrfPopup = true;

  const API = 'mrf.php?api=';
  const KEY = 'mrf_last_seen';
  const POLL_MS = 5000;
  const queue = [];
  const shown = new Set();
  let current = null, stopped = false;

  const style = document.createElement('style');
  style.textContent = `
    #mrfOv{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);align-items:center;justify-content:center;z-index:99999;padding:16px}
    #mrfBox{background:#fff;border-radius:14px;padding:22px;width:100%;max-width:480px;max-height:100%;overflow-y:auto;font-family:Arial,sans-serif;box-shadow:0 10px 30px rgba(0,0,0,.3);color:#111}
    #mrfBox h3{margin:0 0 12px;font-size:1.15rem}
    #mrfBox p{margin:6px 0;font-size:.92rem}
    #mrfBox .row{display:flex;gap:8px;margin:14px 0 0}
    #mrfBox button,#mrfBox a.mrfopen{flex:1;padding:10px;border:0;border-radius:8px;color:#fff;cursor:pointer;font-size:.9rem;text-align:center;text-decoration:none}
    #mrfBox .ap{background:#16a34a} #mrfBox .rj{background:#dc2626} #mrfBox .oh{background:#6b7280}
    #mrfBox .lt{background:#e5e7eb;color:#111} #mrfBox a.mrfopen{background:#1a73e8}
    #mrfCount{font-size:.75rem;color:#666;margin-top:10px;text-align:center}
    #mrfList{max-height:35vh;overflow-y:auto;margin-top:12px;border:1px solid #ccc;border-radius:6px}
    #mrfList table{width:100%;border-collapse:collapse;font-size:.85rem}
    #mrfList th{position:sticky;top:0;background:#d9d9d9}
    #mrfList th,#mrfList td{padding:6px 8px;border-bottom:1px solid #ddd;text-align:center;vertical-align:top}
    #mrfList th:last-child,#mrfList td:last-child{text-align:left;word-break:break-word}
  `;
  document.head.appendChild(style);

  const ov = document.createElement('div');
  ov.id = 'mrfOv';
  ov.innerHTML = `
    <div id="mrfBox">
      <h3>🔔 Bagong Material Requisition</h3>
      <p><b>Reference No:</b> <span id="mrfRef"></span></p>
      <p><b>Site:</b> <span id="mrfSite"></span></p>
      <p><b>Project:</b> <span id="mrfProj"></span></p>
      <p><b>Scope:</b> <span id="mrfScope"></span></p>
      <p><b>Total:</b> <span id="mrfTotal"></span></p>
      <p><b>Requested by:</b> <span id="mrfBy"></span></p>
      <div id="mrfList">
        <table>
          <thead><tr><th>Qty</th><th>Unit</th><th>Description</th></tr></thead>
          <tbody id="mrfItems"></tbody>
        </table>
      </div>
      <div class="row">
        <button class="ap" data-s="Approved">Approve</button>
        <button class="rj" data-s="Rejected">Reject</button>
        <button class="oh" data-s="On Hold">On Hold</button>
      </div>
      <div class="row">
        <button class="lt" id="mrfLater">Later (Pending muna)</button>
        <a class="mrfopen" href="mrf.php">Buksan ang MRF</a>
      </div>
      <div id="mrfCount"></div>
    </div>`;
  document.body.appendChild(ov);

  const $ = id => document.getElementById(id);
  const money = n => (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  async function call(path, body) {
    const opt = { credentials: 'same-origin' };
    if (body) { opt.method = 'POST'; opt.headers = { 'Content-Type': 'application/json' }; opt.body = JSON.stringify(body); }
    const r = await fetch(API + path, opt);
    if (r.status === 401 || r.status === 403) { stopped = true; throw new Error('hindi admin'); }
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'Error');
    return j;
  }

  function beep() {
    try {
      const c = new (window.AudioContext || window.webkitAudioContext)();
      const o = c.createOscillator();
      o.connect(c.destination); o.frequency.value = 880; o.start();
      setTimeout(() => { o.stop(); c.close(); }, 250);
    } catch (e) {}
  }

  function addRow(values) {
    const tr = document.createElement('tr');
    values.forEach(v => {
      const td = document.createElement('td');
      td.textContent = v;
      tr.appendChild(td);
    });
    $('mrfItems').appendChild(tr);
  }

  // Kinukuha ang mga materials ng MRF na nasa popup
  async function loadItems(mrf) {
    $('mrfItems').replaceChildren();
    addRow(['', '', 'Kinukuha ang listahan...']);
    try {
      const j = await call('get&id=' + mrf.id);
      if (current !== mrf) return;
      const rows = (j.rows || []).filter(r => r.qty > 0 || r.unit || r.description);
      $('mrfItems').replaceChildren();
      rows.forEach(r => addRow([r.qty > 0 ? r.qty : '', String(r.unit).toUpperCase(), String(r.description).toUpperCase()]));
      if (!rows.length) addRow(['', '', 'Walang item']);
    } catch (e) {
      if (current !== mrf) return;
      $('mrfItems').replaceChildren();
      addRow(['', '', 'Hindi nakuha ang listahan. Buksan ang MRF.']);
    }
  }

  function showNext() {
    if (current || !queue.length) return;
    current = queue.shift();
    $('mrfRef').textContent = current.reference_no || '-';
    $('mrfSite').textContent = current.site || '-';
    $('mrfProj').textContent = (current.project || '-').toUpperCase();
    $('mrfScope').textContent = (current.scope_of_work || '-').toUpperCase();
    $('mrfTotal').textContent = current.total_amount > 0 ? '₱ ' + money(current.total_amount) : '-';
    $('mrfBy').textContent = current.requested_by || '-';
    $('mrfCount').textContent = queue.length ? 'May ' + queue.length + ' pang naghihintay' : '';
    loadItems(current);
    ov.style.display = 'flex';
    beep();
  }

  function closeModal() {
    ov.style.display = 'none';
    current = null;
    window.dispatchEvent(new Event('mrf-updated'));
    showNext();
  }

  async function setStatus(s) {
    if (!current) return;
    try { await call('status', { id: current.id, status: s }); closeModal(); }
    catch (e) { alert('May error: ' + e.message); }
  }

  ov.querySelectorAll('[data-s]').forEach(b => b.onclick = () => setStatus(b.dataset.s));
  $('mrfLater').onclick = closeModal;

  async function poll() {
    if (stopped) return;
    try {
      const saved = localStorage.getItem(KEY);
      const since = saved === null ? -1 : parseInt(saved, 10);
      const j = await call('new&since=' + since);
      localStorage.setItem(KEY, String(j.max));
      if (j.items.length) {
        j.items.forEach(it => { if (!shown.has(it.id)) { shown.add(it.id); queue.push(it); } });
        window.dispatchEvent(new Event('mrf-updated'));
        showNext();
      }
    } catch (e) {}
    if (!stopped) setTimeout(poll, POLL_MS);
  }
  poll();
})();