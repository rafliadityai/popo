<?php
require __DIR__ . '/../src/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf(), $_POST['csrf'] ?? '')) {
    http_response_code(400);
    exit('Request tidak valid.');
}

try {
    $id = receiving_service()->startFromPo((int)($_POST['doc_entry'] ?? 0), user()['id'], trim($_POST['num_at_card'] ?? ''));
    header('Location: scan.php?id=' . $id);
} catch (Throwable $ex) {
    page_head('Error');
    echo '<div class="card msg-err">' . e($ex->getMessage()) . '</div><a href="index.php">Kembali</a>';
    page_foot();
}
