<?php
require __DIR__ . '/src/bootstrap.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$q = trim($_GET['q'] ?? '');
$status = trim($_GET['status'] ?? '');
$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
$format = strtolower(trim($_GET['format'] ?? ''));

$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(r.receiving_no LIKE ? OR r.po_doc_num LIKE ? OR r.card_code LIKE ? OR r.card_name LIKE ?)';
    foreach ([$q, $q, $q, $q] as $v) $params[] = '%' . $v . '%';
}
if ($status !== '') {
    $where[] = 'r.status = ?';
    $params[] = $status;
}
if ($from !== '') {
    $where[] = 'DATE(r.created_at) >= ?';
    $params[] = $from;
}
if ($to !== '') {
    $where[] = 'DATE(r.created_at) <= ?';
    $params[] = $to;
}
$sql = 'SELECT r.*, creator.name AS creator_name, approver.name AS approver_name
        FROM receivings r
        JOIN users creator ON creator.id = r.created_by
        LEFT JOIN users approver ON approver.id = r.approved_by';
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY r.created_at DESC, r.id DESC';
$st = db()->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();

function activityLabel(string $action): string
{
    return [
        'created' => 'Receiving dibuat',
        'approval_requested' => 'Diajukan approval',
        'approved' => 'Disetujui',
        'undo_scan' => 'Scan dibatalkan',
        'pushed' => 'Dikirim ke SAP',
        'push_failed' => 'Push SAP gagal',
    ][$action] ?? $action;
}

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="riwayat-receiving.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['No Receiving', 'PO', 'Supplier', 'Status', 'PIC Buat', 'PIC Approval', 'GRPO SAP', 'Dibuat', 'Diusulkan', 'Info']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['receiving_no'], $r['po_doc_num'], $r['card_name'], $r['status'],
            $r['creator_name'], $r['approver_name'] ?: '-', $r['sap_doc_num'] ?: '-',
            $r['created_at'], $r['pushed_at'] ?: '-', $r['approval_note'] ?: '',
        ]);
    }
    fclose($out);
    exit;
}

if ($format === 'pdf') {
    $pdfText = "RIWAYAT RECEIVING\n";
    $pdfText .= str_repeat('-', 78) . "\n";
    foreach ($rows as $r) {
        $pdfText .= e(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', "{$r['receiving_no']} | PO {$r['po_doc_num']} | {$r['card_name']} | {$r['status']} | PIC {$r['creator_name']}"));
        $pdfText .= "\n";
    }
    $pdfText = html_entity_decode(strip_tags($pdfText), ENT_QUOTES, 'UTF-8');
    $lines = explode("\n", $pdfText);

    $stream = "BT\n/F1 10 Tf\n40 800 Td\n";
    foreach ($lines as $i => $line) {
        $line = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], substr($line, 0, 100));
        if ($i > 0) $stream .= "0 -14 Td\n";
        $stream .= '(' . $line . ") Tj\n";
    }
    $stream .= "ET";

    $objects = [];
    $objects[] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objects[] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $objects[] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n";
    $objects[] = "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
    $objects[] = "5 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n";

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $i => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= $object;
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i < count($offsets); $i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="riwayat-receiving.pdf"');
    echo $pdf;
    exit;
}

$detail = null;
$lines = $scanLogs = $syncLogs = $activities = [];
if ($id) {
    $st = db()->prepare(
        'SELECT r.*, creator.name AS creator_name, approver.name AS approver_name
         FROM receivings r
         JOIN users creator ON creator.id = r.created_by
         LEFT JOIN users approver ON approver.id = r.approved_by
         WHERE r.id = ?'
    );
    $st->execute([$id]);
    $detail = $st->fetch();

    if ($detail) {
        $st = db()->prepare('SELECT * FROM receiving_lines WHERE receiving_id = ? ORDER BY po_line_num');
        $st->execute([$id]);
        $lines = $st->fetchAll();

        $st = db()->prepare(
            'SELECT sl.*, u.name AS user_name FROM scan_logs sl
             JOIN users u ON u.id = sl.user_id
             WHERE sl.receiving_id = ? ORDER BY sl.scanned_at DESC, sl.id DESC'
        );
        $st->execute([$id]);
        $scanLogs = $st->fetchAll();

        $st = db()->prepare('SELECT * FROM sap_sync_logs WHERE receiving_id = ? ORDER BY created_at DESC, id DESC');
        $st->execute([$id]);
        $syncLogs = $st->fetchAll();

        $st = db()->prepare(
            'SELECT al.*, u.name AS user_name FROM activity_logs al
             JOIN users u ON u.id = al.user_id
             WHERE al.receiving_id = ? ORDER BY al.created_at DESC, al.id DESC'
        );
        $st->execute([$id]);
        $activities = $st->fetchAll();
    }
}

page_head($detail ? 'Detail Riwayat ' . $detail['receiving_no'] : 'Riwayat Receiving'); ?>

<div class="card">
  <form method="get">
    <input name="q" value="<?= e($q) ?>" placeholder="No receiving, PO, supplier">
    <select name="status">
      <option value="">Semua status</option>
      <?php foreach (['scanning','pending_approval','approved','pushing','pushed','failed','cancelled'] as $s): ?>
        <option value="<?= e($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= e($s) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="date" name="from" value="<?= e($from) ?>" title="Dari tanggal">
    <input type="date" name="to" value="<?= e($to) ?>" title="Sampai tanggal">
    <button>Cari</button>
    <?php if ($q !== '' || $status !== '' || $from !== '' || $to !== ''): ?><a href="history.php">Reset</a><?php endif; ?>
  </form>
  <div style="display:flex;gap:8px;margin-top:12px">
    <a href="?<?= e(http_build_query(array_filter(['q'=>$q,'status'=>$status,'from'=>$from,'to'=>$to,'format'=>'csv']))) ?>"><button type="button">Export Excel/CSV</button></a>
    <a href="?<?= e(http_build_query(array_filter(['q'=>$q,'status'=>$status,'from'=>$from,'to'=>$to,'format'=>'pdf']))) ?>"><button type="button" class="gray">Export PDF</button></a>
  </div>
  <table style="margin-top:14px">
    <thead><tr><th>No Receiving</th><th>PO</th><th>Supplier</th><th>Status</th><th>PIC Buat</th><th>GRPO SAP</th><th>Tanggal</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= e($r['receiving_no']) ?></td><td><?= e($r['po_doc_num']) ?></td><td><?= e($r['card_name']) ?></td>
        <td><?= e($r['status']) ?></td><td><?= e($r['creator_name']) ?></td>
        <td><?= e($r['sap_doc_num'] ?: '-') ?></td><td><?= e($r['created_at']) ?></td>
        <td><a href="history.php?id=<?= (int)$r['id'] ?>">Detail</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="8">Tidak ada riwayat yang cocok.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>

<?php if ($id): ?>
<div class="card">
  <?php if (!$detail): ?>
    <p>Data riwayat tidak ditemukan.</p>
  <?php else: ?>
    <h3>Ringkasan</h3>
    <p>
      PO <b><?= e($detail['po_doc_num']) ?></b> · Supplier <b><?= e($detail['card_name']) ?></b><br>
      Dibuat oleh <b><?= e($detail['creator_name']) ?></b> pada <?= e($detail['created_at']) ?><br>
      Status <b><?= e($detail['status']) ?></b>
      <?php if ($detail['approved_by']): ?> · Disetujui oleh <b><?= e($detail['approver_name']) ?></b> pada <?= e($detail['approved_at']) ?><?php endif; ?>
      <?php if ($detail['sap_doc_num']): ?> · GRPO SAP <b><?= e($detail['sap_doc_num']) ?></b> pada <?= e($detail['pushed_at']) ?><?php endif; ?>
    </p>

    <h3>Baris Barang</h3>
    <table>
      <thead><tr><th>Item</th><th>Nama</th><th>Qty PO</th><th>Qty Scan</th><th>Gudang</th></tr></thead>
      <tbody>
      <?php foreach ($lines as $line): ?>
        <tr><td><?= e($line['item_code']) ?></td><td><?= e($line['item_name']) ?></td><td><?= e($line['qty_po']) ?></td><td><?= e($line['qty_scanned']) ?></td><td><?= e($line['whs_code']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <h3 style="margin-top:18px">Log Aktivitas</h3>
    <table>
      <thead><tr><th>Waktu</th><th>PIC/Akun</th><th>Aksi</th><th>Keterangan</th></tr></thead>
      <tbody>
      <?php foreach ($activities as $a): ?>
        <tr><td><?= e($a['created_at']) ?></td><td><?= e($a['user_name']) ?></td><td><?= e(activityLabel($a['action'])) ?></td><td><?= e($a['note'] ?: '-') ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$activities): ?><tr><td colspan="4">Belum ada aktivitas.</td></tr><?php endif; ?>
      </tbody>
    </table>

    <h3 style="margin-top:18px">Log Scan</h3>
    <table>
      <thead><tr><th>Waktu</th><th>Akun</th><th>Barcode</th><th>Item</th><th>Qty</th><th>Hasil</th><th>Batal</th></tr></thead>
      <tbody>
      <?php foreach ($scanLogs as $s): ?>
        <tr><td><?= e($s['scanned_at']) ?></td><td><?= e($s['user_name']) ?></td><td><?= e($s['barcode']) ?></td><td><?= e($s['item_code'] ?: '-') ?></td><td><?= e($s['qty']) ?></td><td><?= e($s['result']) ?></td><td><?= $s['undone_at'] ? e($s['undone_at']) : '-' ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$scanLogs): ?><tr><td colspan="7">Belum ada scan.</td></tr><?php endif; ?>
      </tbody>
    </table>

    <h3 style="margin-top:18px">Log Sinkronisasi SAP</h3>
    <table>
      <thead><tr><th>Waktu</th><th>Aksi</th><th>HTTP</th><th>Respons</th></tr></thead>
      <tbody>
      <?php foreach ($syncLogs as $s): ?>
        <tr><td><?= e($s['created_at']) ?></td><td><?= e($s['action']) ?></td><td><?= e($s['http_status'] ?: '-') ?></td><td><code><?= e(mb_substr($s['response_body'] ?: '-', 0, 500)) ?></code></td></tr>
      <?php endforeach; ?>
      <?php if (!$syncLogs): ?><tr><td colspan="4">Belum ada sinkronisasi SAP.</td></tr><?php endif; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php page_foot();
