<?php
require __DIR__ . '/src/bootstrap.php';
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
                $svc->requestApproval($id, user()['id']);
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
                [$ok, $msg] = $svc->pushToSap($id, user()['id']);
                $flash[$ok ? 'ok' : 'err'] = $msg;
                break;
        }
    } catch (Throwable $ex) {
        $flash['err'] = $ex->getMessage();
    }
    $rcv = $svc->find($id);
}

$status = $rcv['status'];
$demoMode = (cfg()['sap']['mode'] ?? 'sap') === 'demo';
page_head($rcv['receiving_no']); ?>

<div class="card scan-header">
  <div>
    <h2><?= e($rcv['receiving_no']) ?> · PO <?= e($rcv['po_doc_num']) ?></h2>
    <p><?= e($rcv['card_name']) ?> · Status: <b><?= e($status) ?></b>
      <?php if ($rcv['sap_doc_num']): ?> · GRPO SAP #<?= e($rcv['sap_doc_num']) ?><?php endif; ?>
    </p>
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
  <div class="scan-controls">
    <div class="scan-input-row">
      <input id="scan-qty" type="number" min="0.001" step="0.001" value="" placeholder="Jumlah (default 1)" inputmode="decimal" title="Isi jumlah barang untuk satu kali scan">
      <input id="scan" type="text" autofocus autocomplete="off" placeholder="<?= $demoMode ? 'Scan barcode / Item Code lalu Enter…' : 'Scan barcode lalu Enter…' ?>">
      <button type="button" id="btn-camera" class="camera-button">Scan Kamera</button>
    </div>
    <div id="camera-panel" class="camera-panel" hidden>
      <video id="camera-video" playsinline muted></video>
      <div class="camera-overlay" aria-hidden="true"><span></span></div>
      <div class="camera-actions">
        <button type="button" id="btn-stop-camera" class="gray">Tutup Kamera</button>
      </div>
      <p id="camera-status" class="camera-status" role="status" aria-live="polite">Menyiapkan kamera…</p>
    </div>
  </div>
  <div id="flash"></div>
<?php endif; ?>

  <table id="receiving-lines">
    <thead><tr><th>Item</th><th style="text-align:center">Qty PO</th><th style="text-align:center">Scan</th><th style="text-align:center">Selisih</th></tr></thead>
    <tbody id="lines"></tbody>
  </table>
  <div id="rejected" class="rejected-list"></div>

  <div class="scan-actions">
  <?php if ($status === 'scanning'): ?>
    <button type="button" id="btn-undo" class="gray">Undo scan terakhir</button>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="push">
      <button id="btn-push" class="green" disabled><?= $demoMode ? 'Simulasikan GRPO' : 'Push ke SAP (GRPO)' ?></button></form>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="request_approval">
      <button id="btn-approval" class="yellow" disabled>Ajukan Approval (ada selisih)</button></form>
  <?php elseif ($status === 'pending_approval'): ?>
    <?php if (is_supervisor()): ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="approve">
        <input class="approval-note" name="note" required maxlength="500" placeholder="Catatan approval / alasan selisih">
        <button>Setujui Partial Receiving</button>
      </form>
    <?php else: ?><span>Menunggu Supervisor…</span><?php endif; ?>
  <?php elseif (in_array($status, ['approved', 'failed'], true)): ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="push">
      <button class="green"><?= $demoMode ? 'Simulasikan GRPO' : ($status === 'failed' ? 'Coba Push Lagi' : 'Push ke SAP') ?></button></form>
  <?php endif; ?>
  </div>
</div>

<script src="assets/zxing-browser.min.js"></script>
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
  if (!r.ok) {
    let message = 'Permintaan gagal.';
    try {
      const data = await r.json();
      message = data.message || data.error || message;
    } catch (_) {}
    throw new Error(message);
  }
  return r.json();
}

const input = document.getElementById('scan');
const quantityInput = document.getElementById('scan-qty');
let scannerBusy = false;

async function processCode(code) {
  code = String(code || '').trim();
  if (!code || scannerBusy) return;
  const scanQty = quantityInput?.value.trim()
    ? Number(quantityInput.value)
    : 1;
  if (!Number.isFinite(scanQty) || scanQty <= 0) {
    document.getElementById('flash').textContent = 'Jumlah scan harus lebih dari 0.';
    quantityInput?.focus();
    return;
  }
  quantityInput.value = '';
  scannerBusy = true;
  input.value = '';
  AC.resume();
  try {
    const res = await post('scan', { barcode: code, qty: scanQty });
    if (res.sound && sounds[res.sound]) sounds[res.sound]();
    if (res.summary) render(res.summary);
    const f = document.getElementById('flash');
    f.textContent = res.message || '';
    f.style.color = res.sound === 'ok' ? '#14705d' : '#a53d35';
    if (cameraStatus && res.message) cameraStatus.textContent = res.message;
    if (res.line_id) document.getElementById('line-' + res.line_id)?.scrollIntoView({ block: 'nearest' });
  } catch (err) {
    sounds.error();
    document.getElementById('flash').textContent = 'Gagal menghubungi server.';
  } finally {
    scannerBusy = false;
  }
}

if (input) {
  input.addEventListener('keydown', async (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    await processCode(input.value);
    input.focus();
  });
  // Fokus selalu kembali ke input (scanner USB/Bluetooth)
  document.addEventListener('click', (ev) => {
    if (!ev.target.closest('form,button,label,.camera-panel') && ev.target.id !== 'scan-qty') input.focus();
  });
  document.getElementById('btn-undo')?.addEventListener('click', async () => {
    const res = await post('undo'); if (res.summary) render(res.summary); input.focus();
  });
}

fetch(API('summary')).then(r => r.json()).then(render);

const cameraButton = document.getElementById('btn-camera');
const cameraPanel = document.getElementById('camera-panel');
const cameraVideo = document.getElementById('camera-video');
const cameraStatus = document.getElementById('camera-status');
const stopCameraButton = document.getElementById('btn-stop-camera');
let cameraReader = null;
let cameraControls = null;
let lastCameraCode = '';
let lastCameraSeen = 0;

async function startCamera() {
  cameraPanel.hidden = false;
  cameraStatus.textContent = 'Memulai kamera live…';
  const isLocalHost = ['localhost', '127.0.0.1'].includes(location.hostname);
  if (!window.isSecureContext && !isLocalHost) {
    cameraStatus.textContent = 'Kamera butuh HTTPS yang dipercaya. Buka https://192.168.1.5/popo lalu izinkan kamera.';
    return;
  }
  if (!navigator.mediaDevices?.getUserMedia) {
    cameraStatus.textContent = 'Browser tidak menyediakan akses kamera live. Coba Safari/Chrome terbaru melalui HTTPS.';
    return;
  }
  try {
    if (!window.ZXingBrowser?.BrowserMultiFormatReader) {
      throw new Error('Modul pemindai tidak termuat. Muat ulang halaman.');
    }
    cameraReader = new ZXingBrowser.BrowserMultiFormatReader();
    cameraStatus.textContent = 'Arahkan kamera belakang ke barcode';
    cameraControls = await cameraReader.decodeFromConstraints(
      { audio: false, video: { facingMode: { ideal: 'environment' } } },
      cameraVideo,
      (result) => {
        if (!result) {
          if (Date.now() - lastCameraSeen > 900) lastCameraCode = '';
          return;
        }
        const code = result.getText().trim();
        const now = Date.now();
        lastCameraSeen = now;
        if (!code || code === lastCameraCode) return;
        lastCameraCode = code;
        cameraStatus.textContent = 'Barcode terbaca: ' + code;
        processCode(code);
      }
    );
  } catch (err) {
    if (err.name === 'NotAllowedError' || err.name === 'SecurityError') {
      cameraStatus.textContent = 'Akses kamera ditolak. Izinkan kamera untuk situs ini dan pastikan sertifikat HTTPS dipercaya.';
    } else if (err.name === 'NotFoundError') {
      cameraStatus.textContent = 'Kamera tidak ditemukan di perangkat ini.';
    } else {
      cameraStatus.textContent = 'Kamera live gagal: ' + (err.message || 'coba muat ulang halaman.');
    }
  }
}

function stopCamera() {
  if (cameraControls) cameraControls.stop();
  cameraControls = null;
  cameraReader?.reset?.();
  cameraReader = null;
  cameraVideo.srcObject = null;
  cameraPanel.hidden = true;
  lastCameraCode = '';
  if (input) input.focus();
}

cameraButton?.addEventListener('click', async () => {
  if (!cameraPanel.hidden) stopCamera();
  else await startCamera();
});
stopCameraButton?.addEventListener('click', stopCamera);
</script>
<?php page_foot();
