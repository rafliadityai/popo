<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

$id  = (int)($_GET['id'] ?? 0);
$svc = receiving_service();
$flash = ['ok' => '', 'err' => ''];

try {
    $rcv = $svc->find($id);
} catch (HttpError $ex) {
    http_response_code(404);
    exit('Sesi tidak ditemukan.');
}

// Aksi form (POST): ajukan approval, approve, push
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) throw new HttpError('CSRF token tidak valid.');
        switch ($_POST['do'] ?? '') {
            case 'request_approval':
                $svc->requestApproval($id);
                $flash['ok'] = 'Diajukan ke Supervisor.';
                break;
            case 'approve':
                if (!is_supervisor()) throw new HttpError('Hanya Supervisor yang boleh approve.');
                $note = trim($_POST['note'] ?? '');
                if ($note === '') throw new HttpError('Catatan approval wajib diisi.');
                $svc->approve($id, user()['id'], mb_substr($note, 0, 500));
                $flash['ok'] = 'Disetujui.';
                break;
            case 'push':
                [$ok, $msg] = $svc->pushToSap($id);
                $flash[$ok ? 'ok' : 'err'] = $msg;
                break;
        }
    } catch (Throwable $ex) {
        $flash['err'] = $ex->getMessage();
    }
    $rcv = $svc->find($id);
}

$status = $rcv['status'];
page_head($rcv['receiving_no']); ?>
<style>
  .row-match{background:#bbf7d0} .row-partial{background:#fef08a} .row-over{background:#fca5a5}
  #scan{width:100%;box-sizing:border-box;font-size:26px;padding:14px;border:4px solid #2563eb;border-radius:10px}
  #flash{height:34px;font-size:18px;font-weight:600;margin:6px 0}
  #progress{font-size:34px;font-family:monospace}
  .rej{background:#fca5a5;padding:8px;border-radius:6px;margin-bottom:6px}
</style>

<div class="card" style="display:flex;justify-content:space-between;align-items:center">
  <div>
    <h2 style="margin:0"><?= e($rcv['receiving_no']) ?> · PO <?= e($rcv['po_doc_num']) ?></h2>
    <div><?= e($rcv['card_name']) ?> · Status: <b><?= e($status) ?></b>
      <?php if ($rcv['sap_doc_num']): ?> · GRPO SAP #<?= e($rcv['sap_doc_num']) ?><?php endif; ?></div>
  </div>
  <div id="progress">0 / 0</div>
</div>

<?php if ($flash['ok']): ?><div class="card msg-ok"><?= e($flash['ok']) ?></div><?php endif; ?>
<?php if ($flash['err']): ?><div class="card msg-err"><?= e($flash['err']) ?></div><?php endif; ?>
<?php if ($status === 'failed' && $rcv['push_error']): ?>
  <div class="card msg-err">Push terakhir gagal: <?= e($rcv['push_error']) ?></div>
<?php endif; ?>

<div class="card">
<?php if ($status === 'scanning'): ?>
  <input id="scan" type="text" autofocus autocomplete="off" placeholder="Scan barcode lalu Enter…">
  <div id="flash"></div>
<?php endif; ?>

  <table>
    <thead><tr><th>Item</th><th style="text-align:center">Qty PO</th><th style="text-align:center">Scan</th><th style="text-align:center">Selisih</th></tr></thead>
    <tbody id="lines"></tbody>
  </table>
  <div id="rejected" style="margin-top:10px"></div>

  <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap">
  <?php if ($status === 'scanning'): ?>
    <button type="button" id="btn-undo" class="gray">Undo scan terakhir</button>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="push">
      <button id="btn-push" class="green" disabled>Push ke SAP (GRPO)</button></form>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="request_approval">
      <button id="btn-approval" class="yellow" disabled>Ajukan Approval (ada selisih)</button></form>
  <?php elseif ($status === 'pending_approval'): ?>
    <?php if (is_supervisor()): ?>
      <form method="post" style="display:flex;gap:8px">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="approve">
        <input name="note" required maxlength="500" placeholder="Catatan approval / alasan selisih" style="width:380px">
        <button>Setujui Partial Receiving</button>
      </form>
    <?php else: ?><span>Menunggu Supervisor…</span><?php endif; ?>
  <?php elseif (in_array($status, ['approved', 'failed'], true)): ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="push">
      <button class="green"><?= $status === 'failed' ? 'Coba Push Lagi' : 'Push ke SAP' ?></button></form>
  <?php endif; ?>
  </div>
</div>

<script>
const API = (a) => 'api.php?action=' + a + '&id=<?= (int)$id ?>';
const CSRF = <?= json_encode(csrf()) ?>;
const ROW = { match: 'row-match', partial: 'row-partial', over: 'row-over' };
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

// Suara via WebAudio (tanpa file audio): ding = sesuai, tetot = salah/lebih
const AC = new (window.AudioContext || window.webkitAudioContext)();
function beep(f, d, t = 'sine', w = 0) {
  const o = AC.createOscillator(), g = AC.createGain();
  o.type = t; o.frequency.value = f; o.connect(g); g.connect(AC.destination);
  g.gain.setValueAtTime(0.3, AC.currentTime + w);
  o.start(AC.currentTime + w); o.stop(AC.currentTime + w + d);
}
const sounds = {
  ok:    () => { beep(1200, 0.12); beep(1600, 0.15, 'sine', 0.1); },
  error: () => { beep(200, 0.25, 'sawtooth'); beep(200, 0.25, 'sawtooth', 0.3); }
};

function render(s) {
  document.getElementById('lines').innerHTML = s.lines.map(l => {
    const diff = l.qty_scanned - l.qty_po;
    return `<tr id="line-${l.id}" class="${ROW[l.status]}">
      <td><b>${esc(l.item_code)}</b><br><small>${esc(l.item_name)}</small></td>
      <td style="text-align:center">${+l.qty_po}</td>
      <td style="text-align:center"><b>${+l.qty_scanned}</b></td>
      <td style="text-align:center">${diff > 0 ? '+' + diff : diff}</td></tr>`;
  }).join('');

  document.getElementById('rejected').innerHTML = s.rejected.map(r =>
    `<div class="rej">⚠ ${r.result === 'unknown_barcode' ? 'Barcode tidak terdaftar' : 'Bukan item PO: ' + esc(r.item_code)}
     — <code>${esc(r.barcode)}</code> (${r.scans}x)</div>`).join('');

  const done  = s.lines.reduce((a, l) => a + Math.min(+l.qty_scanned, +l.qty_po), 0);
  const total = s.lines.reduce((a, l) => a + +l.qty_po, 0);
  document.getElementById('progress').textContent = done + ' / ' + total;

  const push = document.getElementById('btn-push');
  if (push) push.disabled = !s.all_match;
  const ap = document.getElementById('btn-approval');
  if (ap) ap.disabled = s.all_match || !s.any_scan;
}

async function post(action, body = {}) {
  const r = await fetch(API(action), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify(body)
  });
  return r.json();
}

const input = document.getElementById('scan');
if (input) {
  let busy = false;
  input.addEventListener('keydown', async (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    const code = input.value.trim(); input.value = '';
    if (!code || busy) return;
    busy = true; AC.resume();
    try {
      const res = await post('scan', { barcode: code });
      if (res.sound && sounds[res.sound]) sounds[res.sound]();
      if (res.summary) render(res.summary);
      const f = document.getElementById('flash');
      f.textContent = res.message || '';
      f.style.color = res.sound === 'ok' ? '#15803d' : '#b91c1c';
      if (res.line_id) document.getElementById('line-' + res.line_id)?.scrollIntoView({ block: 'nearest' });
    } catch (err) {
      sounds.error();
      document.getElementById('flash').textContent = 'Gagal menghubungi server.';
    } finally { busy = false; input.focus(); }
  });
  // Fokus selalu kembali ke input (scanner USB/Bluetooth)
  document.addEventListener('click', (ev) => { if (!ev.target.closest('form,button')) input.focus(); });
  document.getElementById('btn-undo')?.addEventListener('click', async () => {
    const res = await post('undo'); if (res.summary) render(res.summary); input.focus();
  });
}

fetch(API('summary')).then(r => r.json()).then(render);
</script>
<?php page_foot();
