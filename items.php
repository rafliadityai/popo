<?php
require __DIR__ . '/src/bootstrap.php';
require_login();

$items = require __DIR__ . '/src/demo_items.php';
$query = trim($_GET['q'] ?? '');
$filteredItems = array_values(array_filter($items, static function (array $item) use ($query): bool {
    return $query === ''
        || mb_stripos($item['code'], $query) !== false
        || mb_stripos($item['description'], $query) !== false;
}));

page_head('Daftar Barang'); ?>
<div class="card">
  <h3>Data Contoh Barang</h3>
  <p><?= count($filteredItems) ?> dari <?= count($items) ?> item dummy · hanya untuk preview, tidak terhubung ke SAP.</p>
  <form method="get">
    <input name="q" value="<?= e($query) ?>" placeholder="Cari kode atau deskripsi barang">
    <button type="submit">Cari</button>
    <?php if ($query !== ''): ?><a href="items.php">Reset</a><?php endif; ?>
  </form>
  <table style="margin-top:14px">
    <thead><tr><th>Item Code</th><th>Item Description</th></tr></thead>
    <tbody>
      <?php foreach ($filteredItems as $item): ?>
        <tr><td><?= e($item['code']) ?></td><td><?= e($item['description']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$filteredItems): ?><tr><td colspan="2">Tidak ada barang yang cocok.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php page_foot();
