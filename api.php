<?php
// Endpoint JSON untuk layar scan (AJAX).
require __DIR__ . '/src/bootstrap.php';
require_login(true);
header('Content-Type: application/json; charset=utf-8');

try {
    $in  = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
    $act = $_GET['action'] ?? '';
    $rid = (int)($_GET['id'] ?? 0);
    $svc = receiving_service();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        throw new HttpError('CSRF token tidak valid.');
    }

    switch ($act) {
        case 'summary':
            echo json_encode($svc->summary($rid));
            break;
        case 'scan':
            $barcode = trim((string)($in['barcode'] ?? ''));
            if ($barcode === '' || strlen($barcode) > 100) throw new HttpError('Barcode tidak valid.');
            $scanQty = (float)($in['qty'] ?? 1);
            if (!is_numeric($in['qty'] ?? 1) || $scanQty <= 0) throw new HttpError('Jumlah scan harus lebih dari 0.');
            $res = $svc->scan($rid, $barcode, user()['id'], $scanQty);
            echo json_encode($res + ['summary' => $svc->summary($rid)]);
            break;
        case 'undo':
            $svc->undoLast($rid, user()['id']);
            echo json_encode(['summary' => $svc->summary($rid)]);
            break;
        default:
            throw new HttpError('Aksi tidak dikenal.');
    }
} catch (HttpError $ex) {
    http_response_code(422);
    echo json_encode(['error' => $ex->getMessage(), 'sound' => 'error', 'message' => $ex->getMessage()]);
} catch (Throwable $ex) {
    http_response_code(500);
    error_log($ex);
    echo json_encode(['error' => 'Kesalahan server.', 'sound' => 'error', 'message' => 'Kesalahan server.']);
}
