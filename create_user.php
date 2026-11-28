<?php
// Pakai dari terminal:  php create_user.php <username> <password> "<Nama>" <operator|supervisor|admin>
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Hanya bisa dijalankan dari CLI.'); }
if ($argc < 5) { exit("Pemakaian: php create_user.php <username> <password> \"<Nama>\" <operator|supervisor|admin>\n"); }

[$_, $username, $password, $name, $role] = $argv;
if (!in_array($role, ['operator', 'supervisor', 'admin'], true)) exit("Role tidak valid.\n");

$c = (require __DIR__ . '/config.php')['db'];
$pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pdo->prepare('INSERT INTO users (username, password_hash, name, role) VALUES (?,?,?,?)
               ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), name = VALUES(name), role = VALUES(role)')
    ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $name, $role]);

echo "User '{$username}' ({$role}) siap dipakai.\n";
