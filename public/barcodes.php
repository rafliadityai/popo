<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) throw new RuntimeException('CSRF token tidak valid.');
        if (!is_supervisor()) throw new RuntimeException('Hanya Supervisor/Admin yang boleh mengubah kamus barcode.');

        if (($_POST['do'] ?? '') === 'add') {
            $barcode = trim($_POST['barcode'] ?? '');
            $item    = trim($_POST['item_code'] ?? '');
            $pack    = max(1, (int)($_POST['pack_qty'] ?? 1));
            if ($barcode === '' || $item === '') throw new RuntimeException('Barcode dan ItemCode wajib diisi.');
            db()->prepare(
                'INSERT INTO item_barcodes (barcode, item_code, pack_qty) VALUES (?,?,?)
                 ON DUPLICATE KEY UPDATE item_code = VALUES(item_code), pack_qty = VALUES(pack_qty)'
            )->execute([$barcode, $item, $pack]);
            $msg = 'Barcode disimpan.';
        } elseif (($_POST['do'] ?? '') === 'delete') {
            db()->prepare('DELETE FROM item_barcodes WHERE id = ?')->execute([(int)$_POST['id']]);
            $msg = 'Barcode dihapus.';
        }
    } catch (Throwable $ex) {
        $err = $ex->getMessage();
    }
}

$q = trim($_GET['q'] ?? '');
$st = db()->prepare('SELECT * FROM item_barcodes WHERE barcode LIKE ? OR item_code LIKE ? ORDER BY id DESC LIMIT 200');
$st->execute(["%$q%", "%$q%"]);
$rows = $st->fetchAll();

// Barcode tak dikenal yang sering discan (untuk dipetakan)
$unknown = db()->query(
    "SELECT barcode, COUNT(*) AS n FROM scan_logs WHERE result='unknown_barcode' AND undone_at IS NULL
     GROUP BY barcode ORDER BY n DESC LIMIT 20"
)->fetchAll();

page_head('Kamus Barcode'); ?>
<?php if ($msg): ?><div class="card msg-ok"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="card msg-err"><?= e($err) ?></div><?php endif; ?>

<?php if (is_supervisor()): ?>
<div class="card">
  <h3>Tambah / Ubah Barcode</h3>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="add">
    <input name="barcode" placeholder="Barcode" required>
    <input name="item_code" placeholder="ItemCode SAP" required>
    <input name="pack_qty" type="number" min="1" value="1" style="width:90px" title="1 scan = berapa pcs">
    <button>Simpan</button>
  </form>
</div>

<?php if ($unknown): ?>
<div class="card">
  <h3>Barcode belum terdaftar (dari hasil scan)</h3>
  <?php foreach ($unknown as $u): ?>
    <form method="post" style="margin-bottom:6px">
      <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="add">
      <input name="barcode" value="<?= e($u['barcode']) ?>" readonly> (<?= (int)$u['n'] ?>x)
      <input name="item_code" placeholder="ItemCode SAP" required>
      <input name="pack_qty" type="number" min="1" value="1" style="width:90px">
      <button>Petakan</button>
    </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="card">
  <form method="get"><input name="q" value="<?= e($q) ?>" placeholder="Cari barcode / ItemCode"> <button>Cari</button></form>
  <table style="margin-top:10px">
    <tr><th>Barcode</th><th>ItemCode</th><th>Qty/scan</th><th></th></tr>
    <?php foreach ($rows as $r): ?>
    <tr><td><?= e($r['barcode']) ?></td><td><?= e($r['item_code']) ?></td><td><?= (int)$r['pack_qty'] ?></td>
      <td><?php if (is_supervisor()): ?>
        <form method="post" onsubmit="return confirm('Hapus barcode ini?')">
          <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="do" value="delete">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="gray">Hapus</button></form>
      <?php endif; ?></td></tr>
    <?php endforeach; ?>
  </table>
</div>
<?php page_foot();
