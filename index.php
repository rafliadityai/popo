<?php
require __DIR__ . '/src/bootstrap.php';
require_login();

$pos = []; $err = '';
$poNumber = trim($_GET['po_number'] ?? '');
$cardCode = trim($_GET['card_code'] ?? '');
$searched = isset($_GET['search']);
$demoMode = (cfg()['sap']['mode'] ?? 'sap') === 'demo';

if ($searched) {
    try {
        $sap = new Sap(cfg()['sap']);
        $pos = $sap->getOpenPurchaseOrders($poNumber !== '' ? (int)$poNumber : null, $cardCode !== '' ? $cardCode : null);
    } catch (Throwable $ex) {
        $err = $ex->getMessage();
    }
}

// Sesi yang masih berjalan
$active = db()->query(
    "SELECT id, receiving_no, po_doc_num, card_name, status FROM receivings
     WHERE status IN ('scanning','pending_approval','approved','failed') ORDER BY id DESC LIMIT 20"
)->fetchAll();

page_head('Cari PO'); ?>
<div class="card">
  <h3><?= $demoMode ? 'Pilih Open PO Demo' : 'Tarik Open PO dari SAP' ?></h3>
  <form method="get">
    <input name="po_number" value="<?= e($poNumber) ?>" placeholder="No. PO (DocNum)" inputmode="numeric">
    <input name="card_code" value="<?= e($cardCode) ?>" placeholder="Kode supplier (CardCode)">
    <button name="search" value="1">Cari</button>
  </form>
  <?php if ($err): ?><p class="msg-err"><?= e($err) ?></p><?php endif; ?>
  <?php if ($searched && !$err): ?>
    <table style="margin-top:12px">
      <tr><th>No. PO</th><th>Supplier</th><th>Tanggal</th><th>No. Surat Jalan</th><th></th></tr>
      <?php foreach ($pos as $p): ?>
      <?php $formId = 'start-po-' . (int)$p['DocEntry']; ?>
      <tr>
        <td><?= e($p['DocNum']) ?></td><td><?= e($p['CardName']) ?></td><td><?= e(substr($p['DocDate'], 0, 10)) ?></td>
        <td><input form="<?= e($formId) ?>" name="num_at_card" placeholder="opsional" maxlength="100"></td>
        <td>
          <form id="<?= e($formId) ?>" method="post" action="start.php">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="doc_entry" value="<?= (int)$p['DocEntry'] ?>">
            <button>Mulai Receiving</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$pos): ?><tr><td colspan="5">Tidak ada Open PO yang cocok.</td></tr><?php endif; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h3>Sesi Berjalan</h3>
  <table>
    <tr><th>No. Receiving</th><th>PO</th><th>Supplier</th><th>Status</th><th></th></tr>
    <?php foreach ($active as $a): ?>
    <tr><td><?= e($a['receiving_no']) ?></td><td><?= e($a['po_doc_num']) ?></td><td><?= e($a['card_name']) ?></td>
        <td><?= e($a['status']) ?></td><td><a href="scan.php?id=<?= (int)$a['id'] ?>">Buka</a></td></tr>
    <?php endforeach; ?>
    <?php if (!$active): ?><tr><td colspan="5">Tidak ada.</td></tr><?php endif; ?>
  </table>
</div>
<?php page_foot();
