<?php
declare(strict_types=1);

class HttpError extends RuntimeException {}

class Receiving
{
    public function __construct(private PDO $pdo, private Sap $sap) {}

    public function find(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM receivings WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        if (!$r) throw new HttpError('Sesi tidak ditemukan');
        return $r;
    }

    /** Mulai sesi dari PO: snapshot header + baris open. Lanjutkan sesi aktif jika ada. */
    public function startFromPo(int $docEntry, int $userId, ?string $numAtCard): int
    {
        $st = $this->pdo->prepare(
            "SELECT id FROM receivings WHERE po_doc_entry = ?
             AND status IN ('scanning','pending_approval','approved','pushing','failed') LIMIT 1"
        );
        $st->execute([$docEntry]);
        if ($id = $st->fetchColumn()) return (int)$id;

        $po = $this->sap->getPurchaseOrder($docEntry);

        $this->pdo->beginTransaction();
        try {
            $no = $this->nextNumber();
            $this->pdo->prepare(
                'INSERT INTO receivings (receiving_no, po_doc_entry, po_doc_num, card_code, card_name, num_at_card, created_by)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([$no, $po['DocEntry'], $po['DocNum'], $po['CardCode'], $po['CardName'], $numAtCard ?: null, $userId]);
            $rid = (int)$this->pdo->lastInsertId();

            $ins = $this->pdo->prepare(
                'INSERT INTO receiving_lines (receiving_id, po_line_num, item_code, item_name, qty_po, whs_code)
                 VALUES (?,?,?,?,?,?)'
            );
            foreach ($po['DocumentLines'] as $l) {
                if (($l['LineStatus'] ?? '') !== 'bost_Open') continue;
                $open = (float)($l['RemainingOpenQuantity'] ?? $l['Quantity']);
                if ($open <= 0) continue;
                $ins->execute([$rid, $l['LineNum'], $l['ItemCode'], $l['ItemDescription'] ?? $l['ItemCode'],
                               $open, $l['WarehouseCode'] ?? null]);
            }
            $this->logActivity($rid, $userId, 'created', 'Sesi receiving dibuat dari PO.');
            $this->pdo->commit();
            return $rid;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Proses 1x scan. */
    public function scan(int $rid, string $barcode, int $userId, float $scanQty = 1): array
    {
        $barcode = trim($barcode);
        $scanQty = max(0.001, $scanQty);
        $this->pdo->beginTransaction();
        try {
            $r = $this->lockReceiving($rid);
            if ($r['status'] !== 'scanning') throw new HttpError('Sesi sudah tidak dalam mode scan.');

            $st = $this->pdo->prepare('SELECT item_code, pack_qty FROM item_barcodes WHERE barcode = ?');
            $st->execute([$barcode]);
            $map = $st->fetch();

            if (!$map && $this->sap->isDemoMode()) {
                $st = $this->pdo->prepare(
                    'SELECT item_code FROM receiving_lines WHERE receiving_id = ? AND item_code = ? LIMIT 1'
                );
                $st->execute([$rid, $barcode]);
                if ($itemCode = $st->fetchColumn()) {
                    $map = ['item_code' => $itemCode, 'pack_qty' => 1];
                }
            }

            if (!$map) {
                $this->log($rid, null, $barcode, null, 0, 'unknown_barcode', $userId);
                $this->pdo->commit();
                return ['result' => 'unknown_barcode', 'sound' => 'error',
                        'message' => "Barcode {$barcode} belum terdaftar."];
            }

            $st = $this->pdo->prepare('SELECT * FROM receiving_lines WHERE receiving_id = ? AND item_code = ? LIMIT 1 FOR UPDATE');
            $st->execute([$rid, $map['item_code']]);
            $line = $st->fetch();

            if (!$line) {
                $this->log($rid, null, $barcode, $map['item_code'], $scanQty, 'not_in_po', $userId);
                $this->pdo->commit();
                return ['result' => 'not_in_po', 'sound' => 'error', 'item_code' => $map['item_code'],
                        'message' => "{$map['item_code']} tidak ada di PO ini."];
            }

            $new = (float)$line['qty_scanned'] + $scanQty;
            $this->pdo->prepare('UPDATE receiving_lines SET qty_scanned = ? WHERE id = ?')->execute([$new, $line['id']]);

            $over = $new > (float)$line['qty_po'];
            $this->log($rid, (int)$line['id'], $barcode, $line['item_code'], $scanQty, $over ? 'over' : 'ok', $userId);
            $this->pdo->commit();

            return ['result' => $over ? 'over' : 'ok', 'sound' => $over ? 'error' : 'ok',
                    'line_id' => (int)$line['id'],
                    'message' => $over ? "Qty lebih dari PO: {$line['item_code']}" : null];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function undoLast(int $rid, int $userId): void
    {
        $this->pdo->beginTransaction();
        try {
            $r = $this->lockReceiving($rid);
            if ($r['status'] !== 'scanning') throw new HttpError('Sesi sudah tidak dalam mode scan.');

            $st = $this->pdo->prepare('SELECT * FROM scan_logs WHERE receiving_id = ? AND undone_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $st->execute([$rid]);
            $log = $st->fetch();
            if ($log) {
                if ($log['receiving_line_id'] && in_array($log['result'], ['ok', 'over'], true)) {
                    $this->pdo->prepare('UPDATE receiving_lines SET qty_scanned = GREATEST(qty_scanned - ?, 0) WHERE id = ?')
                        ->execute([$log['qty'], $log['receiving_line_id']]);
                }
                $this->pdo->prepare('UPDATE scan_logs SET undone_at = NOW() WHERE id = ?')->execute([$log['id']]);
                $this->logActivity($rid, $userId, 'undo_scan', 'Scan terakhir dibatalkan.');
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Ringkasan baris + status warna + scan ditolak. */
    public function summary(int $rid): array
    {
        $st = $this->pdo->prepare('SELECT * FROM receiving_lines WHERE receiving_id = ? ORDER BY po_line_num');
        $st->execute([$rid]);
        $lines = $st->fetchAll();

        $allMatch = true; $any = false;
        foreach ($lines as &$l) {
            $po = (float)$l['qty_po']; $sc = (float)$l['qty_scanned'];
            $l['status'] = $sc > $po ? 'over' : ($sc == $po ? 'match' : 'partial');
            if ($l['status'] !== 'match') $allMatch = false;
            if ($sc > 0) $any = true;
        }
        unset($l);

        $st = $this->pdo->prepare(
            "SELECT barcode, item_code, result, COUNT(*) AS scans FROM scan_logs
             WHERE receiving_id = ? AND undone_at IS NULL AND result IN ('unknown_barcode','not_in_po')
             GROUP BY barcode, item_code, result"
        );
        $st->execute([$rid]);
        $rejected = $st->fetchAll();
        if ($rejected) $allMatch = false;

        return ['lines' => $lines, 'rejected' => $rejected, 'all_match' => $allMatch && $lines, 'any_scan' => $any];
    }

    public function requestApproval(int $rid, int $userId): void
    {
        $r = $this->find($rid);
        if ($r['status'] !== 'scanning') throw new HttpError('Status tidak valid.');
        $s = $this->summary($rid);
        if ($s['all_match']) throw new HttpError('Tidak ada selisih, langsung push saja.');
        if (!$s['any_scan']) throw new HttpError('Belum ada barang yang discan.');
        $this->pdo->prepare("UPDATE receivings SET status = 'pending_approval' WHERE id = ?")->execute([$rid]);
        $this->logActivity($rid, $userId, 'approval_requested', 'Selisih diajukan untuk approval.');
    }

    public function approve(int $rid, int $supervisorId, string $note): void
    {
        $r = $this->find($rid);
        if ($r['status'] !== 'pending_approval') throw new HttpError('Sesi tidak menunggu approval.');
        $this->pdo->prepare(
            "UPDATE receivings SET status='approved', approved_by=?, approved_at=NOW(), approval_note=? WHERE id=?"
        )->execute([$supervisorId, $note, $rid]);
        $this->logActivity($rid, $supervisorId, 'approved', $note);
    }

    /** Push GRPO. Return [bool sukses, pesan]. */
    public function pushToSap(int $rid, int $userId): array
    {
        // Kunci status 'pushing' agar tidak double push (klik ganda)
        $this->pdo->beginTransaction();
        try {
            $r = $this->lockReceiving($rid);
            $s = $this->summary($rid);
            $ready = ($r['status'] === 'scanning' && $s['all_match']) || in_array($r['status'], ['approved', 'failed'], true);
            if (!$ready) throw new HttpError('Belum memenuhi syarat push (selisih butuh approval).');
            $this->pdo->prepare("UPDATE receivings SET status='pushing', push_error=NULL WHERE id=?")->execute([$rid]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }

        $lines = [];
        foreach ($this->summary($rid)['lines'] as $l) {
            $qty = min((float)$l['qty_scanned'], (float)$l['qty_po']); // qty over tidak ikut
            if ($qty <= 0) continue;
            $lines[] = ['BaseType' => 22, 'BaseEntry' => (int)$r['po_doc_entry'], 'BaseLine' => (int)$l['po_line_num'],
                        'Quantity' => $qty, 'WarehouseCode' => $l['whs_code']];
        }
        $payload = [
            'CardCode'      => $r['card_code'],
            'DocDate'       => date('Y-m-d'),
            'NumAtCard'     => $r['num_at_card'],
            'Comments'      => 'Receiving ' . $r['receiving_no'] . ($r['approval_note'] ? ' | Approval: ' . $r['approval_note'] : ''),
            'DocumentLines' => $lines,
        ];

        $logSt = $this->pdo->prepare('INSERT INTO sap_sync_logs (receiving_id, action, http_status, request_body, response_body) VALUES (?,?,?,?,?)');
        try {
            $res = $this->sap->createGoodsReceiptPO($payload);
            $httpStatus = $this->sap->isDemoMode() ? 200 : 201;
            $logSt->execute([$rid, 'push_grpo', $httpStatus, json_encode($payload), json_encode($res)]);
            $this->pdo->prepare("UPDATE receivings SET status='pushed', sap_doc_entry=?, sap_doc_num=?, pushed_at=NOW() WHERE id=?")
                ->execute([$res['DocEntry'], $res['DocNum'], $rid]);
            $this->logActivity($rid, $userId, 'pushed', "SAP GRPO #{$res['DocNum']} dibuat.");
            if ($this->sap->isDemoMode()) {
                return [true, "Simulasi GRPO #{$res['DocNum']} selesai. Tidak ada data yang dikirim ke SAP."];
            }
            return [true, "GRPO #{$res['DocNum']} terbentuk di SAP."];
        } catch (SapException $e) {
            $logSt->execute([$rid, 'push_grpo', $e->httpStatus, $e->requestBody ?: json_encode($payload), $e->responseBody ?: $e->getMessage()]);
            $this->pdo->prepare("UPDATE receivings SET status='failed', push_error=? WHERE id=?")->execute([$e->getMessage(), $rid]);
            $this->logActivity($rid, $userId, 'push_failed', $e->getMessage());
            return [false, 'Gagal push: ' . $e->getMessage()];
        }
    }

    private function lockReceiving(int $rid): array
    {
        $st = $this->pdo->prepare('SELECT * FROM receivings WHERE id = ? FOR UPDATE');
        $st->execute([$rid]);
        $r = $st->fetch();
        if (!$r) throw new HttpError('Sesi tidak ditemukan');
        return $r;
    }

    private function log(int $rid, ?int $lineId, string $barcode, ?string $item, float $qty, string $result, int $userId): void
    {
        $this->pdo->prepare('INSERT INTO scan_logs (receiving_id, receiving_line_id, barcode, item_code, qty, result, user_id) VALUES (?,?,?,?,?,?,?)')
            ->execute([$rid, $lineId, $barcode, $item, $qty, $result, $userId]);
    }

    private function logActivity(int $rid, int $userId, string $action, ?string $note = null): void
    {
        $this->pdo->prepare('INSERT INTO activity_logs (receiving_id, user_id, action, note) VALUES (?,?,?,?)')
            ->execute([$rid, $userId, $action, $note]);
    }

    private function nextNumber(): string
    {
        $prefix = 'RCV-' . date('Ymd') . '-';
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM receivings WHERE receiving_no LIKE ?');
        $st->execute([$prefix . '%']);
        return $prefix . str_pad((string)((int)$st->fetchColumn() + 1), 4, '0', STR_PAD_LEFT);
    }
}
