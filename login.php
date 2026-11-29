<?php
require __DIR__ . '/src/bootstrap.php';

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
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Login | POPO</title>
  <style>
    :root {
      color-scheme: light;
      font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      color: #173b37;
      background: #f3f8f6;
      font-synthesis: none;
      text-rendering: optimizeLegibility;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
    }
    * { box-sizing: border-box; }
    body {
      min-width: 320px;
      min-height: 100vh;
      margin: 0;
      background:
        radial-gradient(ellipse at 12% 12%, rgba(13, 148, 136, .09), transparent 34rem),
        radial-gradient(ellipse at 88% 90%, rgba(245, 158, 11, .08), transparent 30rem),
        #f7faf9;
    }
    .login-shell {
      width: min(100% - 32px, 460px);
      margin: 0 auto;
      padding: 38px 0 24px;
    }
    .brand {
      display: flex;
      justify-content: center;
      align-items: center;
      gap: 12px;
      margin-bottom: 30px;
      color: #0f766e;
    }
    .brand-mark {
      display: grid;
      width: 48px;
      height: 48px;
      place-items: center;
      border-radius: 15px;
      background: #0f766e;
      color: #fff;
      box-shadow: 0 8px 18px rgba(15, 118, 110, .2);
    }
    .brand-name { font-size: 17px; font-weight: 750; letter-spacing: -.035em; }
    .brand-caption {
      display: block;
      margin-top: 3px;
      color: #6b8580;
      font-size: 11px;
      font-weight: 650;
      letter-spacing: .12em;
      text-transform: uppercase;
    }
    .intro { margin-bottom: 20px; text-align: center; }
    .eyebrow {
      color: #b7791f;
      font-size: 11px;
      font-weight: 750;
      letter-spacing: .14em;
    }
    h1 { margin: 10px 0 8px; color: #173b37; font-size: 30px; letter-spacing: -.045em; }
    .intro p { margin: 0; color: #71817e; font-size: 15px; line-height: 1.6; }
    .login-card {
      padding: 26px;
      border: 1px solid #e1eae7;
      border-radius: 18px;
      background: rgba(255, 255, 255, .94);
      box-shadow: 0 18px 48px rgba(28, 65, 58, .08), 0 2px 6px rgba(28, 65, 58, .04);
    }
    .card-heading { margin-bottom: 20px; }
    .card-heading h2 { margin: 0 0 6px; color: #244b45; font-size: 17px; letter-spacing: -.02em; }
    .card-heading p { margin: 0; color: #80908d; font-size: 13px; }
    .error-message {
      margin: 0 0 18px;
      padding: 11px 13px;
      border: 1px solid #f3c7c3;
      border-radius: 9px;
      background: #fff5f4;
      color: #a53d35;
      font-size: 13px;
    }
    .field { margin-bottom: 14px; }
    .field label {
      display: block;
      margin-bottom: 8px;
      color: #4a625e;
      font-size: 12px;
      font-weight: 700;
      letter-spacing: .045em;
    }
    .field input {
      display: block;
      width: 100%;
      height: 48px;
      padding: 0 14px;
      border: 1px solid #d6e1de;
      border-radius: 9px;
      outline: none;
      background: #fff;
      color: #193d38;
      font: inherit;
      font-size: 14px;
      transition: border-color .15s, box-shadow .15s;
    }
    .field input::placeholder { color: #a2b0ad; }
    .field input:focus {
      border-color: #0f9388;
      box-shadow: 0 0 0 3px rgba(15, 147, 136, .13);
    }
    .password-wrap { position: relative; }
    .password-wrap input { padding-right: 48px; }
    .password-toggle {
      position: absolute;
      top: 50%;
      right: 8px;
      display: grid;
      width: 34px;
      height: 34px;
      place-items: center;
      transform: translateY(-50%);
      border: 0;
      border-radius: 7px;
      background: transparent;
      color: #81938f;
      cursor: pointer;
    }
    .password-toggle:hover { background: #edf6f3; color: #0f766e; }
    .password-toggle:focus-visible { outline: 2px solid #0f9388; outline-offset: 1px; }
    .submit-button {
      width: 100%;
      min-height: 49px;
      margin-top: 4px;
      border: 0;
      border-radius: 9px;
      background: #0f766e;
      color: #fff;
      font: inherit;
      font-size: 15px;
      font-weight: 700;
      cursor: pointer;
      transition: background .15s, transform .15s;
    }
    .submit-button:hover { background: #0b625c; }
    .submit-button:active { transform: translateY(1px); }
    .submit-button:focus-visible { outline: 3px solid rgba(15, 118, 110, .28); outline-offset: 3px; }
    .system-access {
      display: flex;
      align-items: center;
      gap: 12px;
      margin-top: 18px;
      color: #9aa9a5;
      font-size: 10px;
      font-weight: 750;
      letter-spacing: .13em;
      white-space: nowrap;
    }
    .system-access::before, .system-access::after { height: 1px; flex: 1; background: #e8efed; content: ""; }
    footer { margin-top: 18px; color: #9aa9a5; font-size: 12px; text-align: center; }
    @media (max-width: 480px) {
      .login-shell { padding-top: 30px; }
      .brand { margin-bottom: 26px; }
      .login-card { padding: 22px 20px; }
      h1 { font-size: 27px; }
    }
  </style>
</head>
<body>
  <main class="login-shell">
    <div class="brand" aria-label="POPO receiving and PO matching PT Star parts motor">
      <span class="brand-mark" aria-hidden="true">
        <svg width="27" height="27" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
          <path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
          <path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12.1V21M8 5.3l8 4.5v4.1" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
        </svg>
      </span>
      <span class="brand-name">POPO<span class="brand-caption">receiving &amp; PO matching PT Star parts motor</span></span>
    </div>

    <section class="intro">
      <span class="eyebrow">PORTAL OPERASIONAL</span>
      <h1>Selamat datang</h1>
      <p>Masuk untuk mengelola penerimaan barang dan pencocokan PO.</p>
    </section>

    <section class="login-card" aria-labelledby="login-title">
      <div class="card-heading">
        <h2 id="login-title">Masuk ke akun</h2>
        <p>Gunakan akun yang terdaftar untuk melanjutkan.</p>
      </div>
      <?php if ($err): ?><p class="error-message" role="alert"><?= e($err) ?></p><?php endif; ?>
      <form method="post">
        <div class="field">
          <label for="username">USERNAME</label>
          <input id="username" name="username" type="text" placeholder="Masukkan username Anda" autocomplete="username" autofocus required>
        </div>
        <div class="field">
          <label for="password">PASSWORD</label>
          <div class="password-wrap">
            <input id="password" name="password" type="password" placeholder="Masukkan password Anda" autocomplete="current-password" required>
            <button class="password-toggle" type="button" aria-label="Tampilkan password" aria-pressed="false">
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">
                <path d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z" stroke="currentColor" stroke-width="1.7"/>
                <circle cx="12" cy="12" r="2.7" stroke="currentColor" stroke-width="1.7"/>
              </svg>
            </button>
          </div>
        </div>
        <button class="submit-button" type="submit">Masuk</button>
      </form>
      <div class="system-access">SYSTEM ACCESS</div>
    </section>

    <footer>POPO &bull; receiving &amp; PO matching PT Star parts motor</footer>
  </main>
  <script>
    const passwordInput = document.getElementById('password');
    const passwordToggle = document.querySelector('.password-toggle');
    passwordToggle.addEventListener('click', () => {
      const visible = passwordInput.type === 'password';
      passwordInput.type = visible ? 'text' : 'password';
      passwordToggle.setAttribute('aria-pressed', String(visible));
      passwordToggle.setAttribute('aria-label', visible ? 'Sembunyikan password' : 'Tampilkan password');
    });
  </script>
</body>
</html>
