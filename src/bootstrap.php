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
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS activity_logs (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              receiving_id INT UNSIGNED NOT NULL,
              user_id INT UNSIGNED NOT NULL,
              action VARCHAR(40) NOT NULL,
              note VARCHAR(255) NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX (receiving_id, created_at),
              FOREIGN KEY (receiving_id) REFERENCES receivings(id) ON DELETE CASCADE,
              FOREIGN KEY (user_id) REFERENCES users(id)
            ) ENGINE=InnoDB"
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
{
    $currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $receivingActive = in_array($currentPage, ['index.php', 'start.php', 'scan.php'], true);
    $itemsActive = $currentPage === 'items.php';
    $historyActive = $currentPage === 'history.php';
    $demoMode = (cfg()['sap']['mode'] ?? 'sap') === 'demo';
    $backHref = 'index.php';
    if ($currentPage === 'history.php' && isset($_GET['id'])) $backHref = 'history.php';
    ?>
<!doctype html>
<html lang="id"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<style>
  :root{font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#173b37;background:#f3f8f6;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased}
  *{box-sizing:border-box}
  body{min-width:320px;min-height:100vh;margin:0;background:#f3f8f6;color:#173b37}
  a{color:#0f766e;text-decoration:none}
  a:hover{color:#0b625c}
  .app-header{position:fixed;z-index:20;inset:0 0 auto;height:68px;display:flex;align-items:center;justify-content:space-between;padding:0 26px;background:#fff;border-bottom:1px solid #e1eae7}
  .app-brand{display:flex;align-items:center;gap:11px;color:#0f766e}
  .app-brand:hover{color:#0f766e}
  .brand-mark{display:grid;width:38px;height:38px;place-items:center;border-radius:11px;background:#0f766e;color:#fff}
  .brand-name{font-size:15px;font-weight:750;letter-spacing:-.03em}
  .brand-caption{display:block;margin-top:2px;color:#82948f;font-size:9px;font-weight:700;letter-spacing:.13em;text-transform:uppercase}
  .header-user{display:flex;align-items:center;gap:13px;color:#526c66;font-size:13px}
  .header-user strong{color:#244b45;font-weight:700}
  .user-role{display:block;margin-top:2px;color:#8a9b97;font-size:11px;text-align:right}
  .mode-badge{padding:7px 10px;border:1px solid #f1d8a8;border-radius:999px;background:#fff8e9;color:#9b6418;font-size:10px;font-weight:750;letter-spacing:.04em;white-space:nowrap}
  .mode-badge-short{display:none}
  .logout-link{padding:8px 12px;border:1px solid #dce8e4;border-radius:8px;color:#49645f;font-size:12px;font-weight:650}
  .logout-link:hover{border-color:#b8d5cc;background:#f2f8f5;color:#0f766e}
  .back-link{display:inline-flex;align-items:center;gap:6px;min-height:36px;padding:7px 10px;border:1px solid #dce8e4;border-radius:8px;color:#49645f;font-size:12px;font-weight:700}
  .back-link:hover{border-color:#b8d5cc;background:#f2f8f5;color:#0f766e}
  .app-sidebar{position:fixed;z-index:10;top:68px;bottom:0;left:0;width:236px;padding:24px 14px;background:#124f49;color:#e8f4f1}
  .sidebar-label{padding:0 12px 12px;color:#a6c5bd;font-size:10px;font-weight:750;letter-spacing:.14em}
  .nav-list{display:grid;gap:6px}
  .nav-link{display:flex;align-items:center;gap:12px;min-height:44px;padding:0 12px;border-radius:9px;color:#d7e9e5;font-size:13px;font-weight:600;transition:background .15s,color .15s}
  .nav-link:hover{background:rgba(255,255,255,.09);color:#fff}
  .nav-link.active{background:#0f766e;color:#fff;box-shadow:0 4px 12px rgba(5,42,38,.16)}
  .nav-icon{display:grid;width:20px;height:20px;place-items:center;flex:none;color:#b5d4ce}
  .nav-link.active .nav-icon{color:#fff}
  .app-main{max-width:none;margin:68px 0 0 236px;padding:26px clamp(18px,3vw,40px);min-height:calc(100vh - 68px)}
  .page-heading{margin:0 0 18px}
  .page-heading h1{margin:0;color:#173b37;font-size:22px;font-weight:750;letter-spacing:-.035em}
  .card{overflow-x:auto;margin:0 0 16px;padding:20px;border:1px solid #e1eae7;border-radius:13px;background:#fff;box-shadow:0 3px 12px rgba(28,65,58,.045),0 1px 2px rgba(28,65,58,.04)}
  .card h2,.card h3{margin:0 0 14px;color:#244b45;font-size:16px;font-weight:700;letter-spacing:-.02em}
  .card p{line-height:1.55}
  .card form{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
  input,select,textarea{max-width:100%;min-height:40px;padding:9px 12px;border:1px solid #d6e1de;border-radius:8px;outline:none;background:#fff;color:#193d38;font:inherit;font-size:14px;transition:border-color .15s,box-shadow .15s}
  input::placeholder,textarea::placeholder{color:#9aa9a5}
  input:focus,select:focus,textarea:focus{border-color:#0f9388;box-shadow:0 0 0 3px rgba(15,147,136,.12)}
  input[readonly]{background:#f5f8f7}
  button{min-height:40px;padding:9px 14px;border:1px solid transparent;border-radius:8px;background:#0f766e;color:#fff;font:inherit;font-size:13px;font-weight:700;cursor:pointer;transition:background .15s,transform .15s}
  button:hover{background:#0b625c}
  button:active{transform:translateY(1px)}
  button:focus-visible{outline:3px solid rgba(15,118,110,.25);outline-offset:2px}
  button.gray{background:#edf3f1;color:#45615b} button.gray:hover{background:#dfeae6}
  button.green{background:#16836f} button.green:hover{background:#116b5a}
  button.yellow{background:#b7791f} button.yellow:hover{background:#9b6418}
  button:disabled{opacity:.45;cursor:not-allowed}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{padding:11px 12px;border-bottom:1px solid #e8efed;text-align:left;vertical-align:middle}
  th{background:#f5f9f7;color:#617771;font-size:11px;font-weight:750;letter-spacing:.045em}
  tbody tr:hover{background:#f8fbfa}
  td small{color:#718782}
  .msg-ok{color:#14705d}.msg-err{color:#a53d35}
  .msg-ok.card{border-color:#cfe9dd;background:#f4fbf7}
  .msg-err.card{border-color:#f3d7d3;background:#fff7f6}
  .row-match{background:#e7f6ef}.row-partial{background:#fff6e5}.row-over{background:#fff0ef}
  #scan{width:100%;min-height:58px;padding:12px 16px;border:2px solid #0f9388;border-radius:10px;font-size:24px}
  #flash{min-height:34px;margin:7px 0;font-size:16px;font-weight:650}
  #progress{padding:7px 12px;border-radius:9px;background:#e8f5f1;color:#0f766e;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:23px;font-weight:750;white-space:nowrap}
  .scan-header{display:flex;justify-content:space-between;align-items:center;gap:18px}
  .scan-header h2{margin:0 0 5px}
  .scan-header p{margin:0;color:#718782;font-size:13px}
  .scan-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap;margin-top:14px}
  .rejected-list{margin-top:10px}
  .approval-note{width:min(380px,100%)}
  .rej{margin-bottom:6px;padding:9px 11px;border:1px solid #f3d7d3;border-radius:8px;background:#fff5f4;color:#9e4139;font-size:13px}
  .scan-controls{margin-bottom:12px}
  .scan-input-row{display:flex;gap:10px}
  .scan-input-row #scan{flex:1;min-width:0}
  .camera-button{min-width:150px;min-height:58px;background:#16836f}
  #scan-qty{width:150px;flex:none}
  .camera-panel{position:relative;overflow:hidden;max-height:420px;margin-top:10px;border-radius:12px;background:#102f2b}
  .camera-panel video{display:block;width:100%;max-height:420px;object-fit:cover}
  .camera-overlay{position:absolute;inset:0;display:grid;place-items:center;pointer-events:none}
  .camera-overlay span{width:min(72%,320px);height:120px;border:3px solid #fff;border-radius:12px;box-shadow:0 0 0 999px rgba(16,47,43,.42)}
  .camera-actions{position:absolute;z-index:2;right:12px;bottom:12px;left:12px;display:flex;justify-content:center;gap:8px}
  .camera-actions button{min-height:42px;padding:9px 12px;border-radius:8px;font-size:13px;font-weight:700;line-height:24px;cursor:pointer}
  .camera-status{position:absolute;z-index:3;top:10px;left:50%;margin:0;padding:7px 10px;border-radius:999px;transform:translateX(-50%);background:rgba(16,47,43,.88);color:#fff;font-size:12px;white-space:nowrap}
  @media(max-width:760px){
    .app-header{height:60px;padding:0 14px}
    .brand-mark{width:34px;height:34px}
    .brand-name{font-size:13px}
    .app-sidebar{position:fixed;top:60px;right:0;bottom:auto;width:100%;padding:7px 10px;background:#124f49}
    .sidebar-label{display:none}
    .nav-list{display:flex;gap:7px;overflow-x:auto}
    .nav-link{flex:none;min-height:38px;padding:0 12px;font-size:12px;white-space:nowrap}
    .app-main{margin:108px 0 0;padding:18px 14px}
    .page-heading h1{font-size:20px}
    .card{padding:16px}
    table{min-width:540px}
    #receiving-lines{min-width:0}
    #receiving-lines thead{display:none}
    #receiving-lines tbody{display:grid;gap:8px}
    #receiving-lines tbody tr{display:grid;grid-template-columns:minmax(0,1fr) 60px 60px 60px;border:1px solid #e1eae7;border-radius:10px;overflow:hidden}
    #receiving-lines tbody td{display:flex;align-items:center;justify-content:center;padding:10px 6px;border-bottom:0;text-align:center!important}
    #receiving-lines tbody td:first-child{display:block;justify-content:flex-start;min-width:0;text-align:left!important}
    #receiving-lines tbody td:first-child b,#receiving-lines tbody td:first-child small{display:block;overflow:hidden;text-overflow:ellipsis}
    .scan-input-row{align-items:stretch}
    .camera-button{min-width:116px}
    .scan-actions button{min-height:44px}
    .scan-actions form{flex:1}
    .scan-actions form button{width:100%}
    .camera-panel{max-height:360px}
    .camera-panel video{max-height:360px}
  }
  @media(max-width:460px){
    .brand-caption{display:none}
    .header-user{gap:8px;font-size:12px}
    .user-role{display:none}
    .logout-link{padding:7px 9px}
    .scan-header{align-items:flex-start;flex-direction:column}
    #progress{font-size:19px}
    #scan{font-size:20px}
    .scan-input-row{display:grid;grid-template-columns:1fr}
    #scan-qty{width:100%}
    .camera-button{width:100%;min-height:48px}
    .camera-actions{right:8px;bottom:8px;left:8px}
    .camera-actions button{flex:1;text-align:center}
  }
  @media(max-width:520px){
    .mode-badge{padding:6px 7px;font-size:9px}
    .mode-badge-full{display:none}
    .mode-badge-short{display:inline}
  }
</style></head><body>
<header class="app-header">
  <a class="app-brand" href="index.php">
    <span class="brand-mark" aria-hidden="true">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
        <path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
        <path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12.1V21" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
      </svg>
    </span>
    <span class="brand-name">POPO<span class="brand-caption">receiving &amp; PO matching PT Star parts motor</span></span>
  </a>
  <div class="header-user">
    <?php if ($currentPage !== 'index.php' && $currentPage !== 'login.php'): ?>
      <a class="back-link" href="<?= e($backHref) ?>" aria-label="Kembali">← Kembali</a>
    <?php endif; ?>
    <?php if (user()): ?>
      <?php if ($demoMode): ?>
        <span class="mode-badge" role="status" aria-label="Mode demo. SAP nonaktif.">
          <span class="mode-badge-full">MODE DEMO · SAP NONAKTIF</span>
          <span class="mode-badge-short">DEMO</span>
        </span>
      <?php endif; ?>
      <span><strong><?= e(user()['name']) ?></strong><span class="user-role"><?= e(user()['role']) ?></span></span>
      <a class="logout-link" href="logout.php">Keluar</a>
    <?php endif; ?>
  </div>
</header>
<aside class="app-sidebar">
  <div class="sidebar-label">MENU UTAMA</div>
  <nav class="nav-list" aria-label="Navigasi utama">
    <a class="nav-link<?= $receivingActive ? ' active' : '' ?>" href="index.php">
      <span class="nav-icon" aria-hidden="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
          <path d="M4 5.5h16v13H4zM8 9h8M8 13h5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </span>
      <span>PO &amp; Receiving</span>
    </a>
    <a class="nav-link<?= $itemsActive ? ' active' : '' ?>" href="items.php">
      <span class="nav-icon" aria-hidden="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
          <path d="m12 3 8 4-8 4-8-4 8-4ZM4 12l8 4 8-4M4 17l8 4 8-4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </span>
      <span>Daftar Barang</span>
    </a>
    <a class="nav-link<?= $historyActive ? ' active' : '' ?>" href="history.php">
      <span class="nav-icon" aria-hidden="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
          <path d="M3 12a9 9 0 1 0 3-6.7L3 8m0-5v5h5M12 7v5l3 2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </span>
      <span>Riwayat</span>
    </a>
    <a class="nav-link<?= $currentPage === 'barcodes.php' ? ' active' : '' ?>" href="barcodes.php">
      <span class="nav-icon" aria-hidden="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
          <path d="M4 5v14M7 5v14M10 5v14M14 5v14M17 5v14M20 5v14" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
        </svg>
      </span>
      <span>Kamus Barcode</span>
    </a>
  </nav>
</aside>
<main class="app-main">
  <div class="page-heading"><h1><?= e($title) ?></h1></div>
<?php }

function page_foot(): void { echo '</main></body></html>'; }
