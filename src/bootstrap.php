<?php
declare(strict_types=1);

session_start();
date_default_timezone_set('Asia/Jakarta');

$GLOBALS['config'] = require __DIR__ . '/../config.php';
require_once __DIR__ . '/Sap.php';
require_once __DIR__ . '/Receiving.php';

function cfg(): array { return $GLOBALS['config']; }

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = cfg()['db'];
        $pdo = new PDO(
            "mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4",
            $c['user'], $c['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo;
}

function user(): ?array { return $_SESSION['user'] ?? null; }

function is_supervisor(): bool { return in_array(user()['role'] ?? '', ['supervisor', 'admin'], true); }

function require_login(bool $json = false): void
{
    if (user()) return;
    if ($json) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Belum login']);
    } else {
        header('Location: login.php');
    }
    exit;
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function receiving_service(): Receiving { return new Receiving(db(), new Sap(cfg()['sap'])); }

function page_head(string $title): void
{ ?>
<!doctype html>
<html lang="id"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<style>
  body{font-family:system-ui,Arial,sans-serif;margin:0;background:#f4f5f7;color:#222}
  header{background:#1e3a5f;color:#fff;padding:10px 20px;display:flex;justify-content:space-between;align-items:center}
  header a{color:#cfe3ff;margin-left:14px;text-decoration:none}
  main{max-width:1100px;margin:18px auto;padding:0 16px}
  .card{background:#fff;border-radius:8px;padding:16px;margin-bottom:14px;box-shadow:0 1px 3px #0002}
  input,select,button{font-size:16px;padding:8px 10px;border:1px solid #bbb;border-radius:6px}
  button{cursor:pointer;background:#2563eb;color:#fff;border:0}
  button.gray{background:#6b7280} button.green{background:#16a34a} button.yellow{background:#d97706}
  button:disabled{opacity:.4;cursor:not-allowed}
  table{width:100%;border-collapse:collapse} th,td{padding:8px;border-bottom:1px solid #ddd;text-align:left}
  .msg-ok{color:#15803d} .msg-err{color:#b91c1c}
</style></head><body>
<header><b>Receiving &amp; PO Matching</b>
<span><?php if (user()): ?>
  <?= e(user()['name']) ?> (<?= e(user()['role']) ?>)
  <a href="index.php">PO</a><a href="barcodes.php">Barcode</a><a href="logout.php">Keluar</a>
<?php endif; ?></span></header><main>
<?php }

function page_foot(): void { echo '</main></body></html>'; }
