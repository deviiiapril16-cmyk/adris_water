<?php
session_start();
require_once __DIR__ . '/config/db.php';

if (isset($_SESSION['user'])) {
    header('Location: dashboard.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $stmt = $pdo->prepare(
            'SELECT id_user, nama_user, username, password, role FROM `user` WHERE username = :username LIMIT 1'
        );
        $stmt->execute(['username' => $username]);
        $user = $stmt->fetch();

        if ($user && hash_equals(md5($password), (string) $user['password'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id'   => $user['id_user'],
                'nama' => $user['nama_user'],
                'role' => $user['role'],
            ];
            header('Location: dashboard.php');
            exit;
        }

        $error = 'Username atau password salah.';
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login - Adris Water</title>
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800&display=swap" rel="stylesheet">
  <style>
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Montserrat', sans-serif; }
    body { background-color: #ffffff; min-height: 100vh; display: flex; justify-content: center; align-items: center; padding: 24px; }
    .container { display: flex; align-items: center; justify-content: center; gap: 90px; max-width: 960px; width: 100%; }
    .login-card { width: 390px; padding: 58px 42px 54px; border-radius: 16px; background: linear-gradient(180deg, #86b3ff 0%, #b8d3ff 42%, #e8f1ff 78%, #ffffff 100%); box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14); text-align: center; }
    .login-card h1 { font-size: 25px; font-weight: 800; color: #000000; letter-spacing: 0.4px; text-shadow: 0 2px 4px rgba(0, 0, 0, 0.18); margin-bottom: 12px; }
    .login-card .subtitle { font-size: 13px; font-weight: 500; color: #111111; margin-bottom: 28px; }
    .error-msg { color: #b91c1c; background: rgba(254, 226, 226, 0.9); border: 1px solid #fca5a5; border-radius: 6px; padding: 9px 12px; font-size: 12px; font-weight: 600; margin-bottom: 18px; }
    .form-group { text-align: left; margin-bottom: 20px; }
    .form-group label { display: block; font-size: 12px; font-weight: 600; color: #1a1a1a; margin-bottom: 6px; }
    .input-wrapper { position: relative; display: flex; align-items: center; }
    .input-wrapper .icon-left { position: absolute; left: 12px; width: 18px; height: 18px; color: #000000; pointer-events: none; }
    .input-wrapper .icon-right { position: absolute; right: 12px; width: 18px; height: 18px; color: #111111; cursor: pointer; background: none; border: none; padding: 0; display: flex; align-items: center; justify-content: center; }
    .input-wrapper input { width: 100%; padding: 11px 38px 11px 40px; font-size: 12.5px; color: #111111; background-color: transparent; border: 1px solid #3c4858; border-radius: 6px; outline: none; transition: border-color 0.2s, box-shadow 0.2s; }
    .input-wrapper input::placeholder { color: #5d6775; }
    .input-wrapper input:focus { border-color: #1a56db; box-shadow: 0 0 0 2px rgba(26, 86, 219, 0.15); }
    .btn-submit { width: 100%; margin-top: 28px; padding: 12px; background-color: #ffffff; color: #000000; font-size: 13px; font-weight: 700; border: none; border-radius: 6px; box-shadow: 0 3px 6px rgba(0, 0, 0, 0.14); cursor: pointer; }
    .logo-section { display: flex; justify-content: center; align-items: center; }
    .logo-section img { width: 75%; max-width: 300px; height: auto; display: block; }
    @media (max-width: 768px) {
      .container { flex-direction: column-reverse; gap: 36px; }
      .login-card { width: 100%; max-width: 390px; padding: 44px 28px; }
      .logo-section img { max-width: 220px; }
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="login-card">
      <h1>SELAMAT DATANG!</h1>
      <p class="subtitle">Silahkan masuk untuk melanjutkan</p>

      <?php if ($error !== ''): ?>
        <div class="error-msg"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <form action="index.php" method="POST">
        <div class="form-group">
          <label for="username">Username</label>
          <div class="input-wrapper">
            <svg class="icon-left" viewBox="0 0 24 24" fill="currentColor">
              <path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/>
            </svg>
            <input type="text" id="username" name="username" value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="Masukkan username anda" required>
          </div>
        </div>

        <div class="form-group">
          <label for="password">Password</label>
          <div class="input-wrapper">
            <svg class="icon-left" viewBox="0 0 24 24" fill="currentColor">
              <path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1s3.1 1.39 3.1 3.1v2z"/>
            </svg>
            <input type="password" id="password" name="password" placeholder="Masukkan password anda" required>
            <button type="button" class="icon-right" id="togglePassword" aria-label="Tampilkan atau sembunyikan password">
              <svg id="eyeIcon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="18" height="18">
                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/>
                <line x1="1" y1="1" x2="23" y2="23"/>
              </svg>
            </button>
          </div>
        </div>

        <button type="submit" class="btn-submit">Masuk</button>
      </form>
    </div>

    <div class="logo-section">
      <img src="img/Logo Adris Water.png" alt="Logo Adris Water">
    </div>
  </div>

  <script>
    const togglePassword = document.getElementById('togglePassword');
    const passwordInput = document.getElementById('password');
    const eyeIcon = document.getElementById('eyeIcon');

    togglePassword.addEventListener('click', () => {
      const isPassword = passwordInput.type === 'password';
      passwordInput.type = isPassword ? 'text' : 'password';
      eyeIcon.innerHTML = isPassword
        ? '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>'
        : '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/>';
    });
  </script>
</body>
</html>