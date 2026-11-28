<?php
require __DIR__ . '/../src/bootstrap.php';

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $st = db()->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute([trim($_POST['username'] ?? '')]);
    $u = $st->fetch();
    if ($u && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role']];
        header('Location: index.php');
        exit;
    }
    $err = 'Username atau password salah.';
}
page_head('Login'); ?>
<div class="card" style="max-width:360px;margin:60px auto">
  <h2>Login</h2>
  <?php if ($err): ?><p class="msg-err"><?= e($err) ?></p><?php endif; ?>
  <form method="post">
    <p><input name="username" placeholder="Username" autofocus required style="width:100%;box-sizing:border-box"></p>
    <p><input name="password" type="password" placeholder="Password" required style="width:100%;box-sizing:border-box"></p>
    <button style="width:100%">Masuk</button>
  </form>
</div>
<?php page_foot();
