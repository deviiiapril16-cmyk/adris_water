<?php
session_start();
require_once __DIR__ . '/config/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');

$redirectLogin = static function (): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
    header('Location: index.php');
    exit;
};

if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
    header('Location: index.php');
    exit;
}

$currentUser = $_SESSION['user'];
$idLogin = (int) ($currentUser['id_user'] ?? $currentUser['id'] ?? 0);
if ($idLogin <= 0) {
    $redirectLogin();
}

$namaRaw = (string) ($currentUser['nama_user'] ?? $currentUser['nama'] ?? 'Nama pengguna');
$roleRaw = (string) ($currentUser['role'] ?? 'Role');
$fotoProfilRaw = (string) ($currentUser['foto_profil'] ?? '');

// Deteksi kolom foto_profil di tabel `user` agar sinkron dengan settings.php
$hasFotoProfilCol = false;
try {
    $colsStmt = $pdo->query('SHOW COLUMNS FROM `user` LIKE \'foto_profil\'');
    $hasFotoProfilCol = (bool) $colsStmt->fetch();
} catch (Throwable $e) {
    $hasFotoProfilCol = false;
}

try {
    $sqlLogin = $hasFotoProfilCol
        ? 'SELECT id_user, nama_user, role, foto_profil FROM `user` WHERE id_user = :id LIMIT 1'
        : 'SELECT id_user, nama_user, role FROM `user` WHERE id_user = :id LIMIT 1';
    $stmtLogin = $pdo->prepare($sqlLogin);
    $stmtLogin->execute(['id' => $idLogin]);
    $dbLogin = $stmtLogin->fetch();

    if (!$dbLogin) {
        $redirectLogin();
    }

    $namaRaw = (string) ($dbLogin['nama_user'] ?? $namaRaw);
    $roleRaw = (string) ($dbLogin['role'] ?? $roleRaw);
    if ($hasFotoProfilCol) {
        $fotoProfilRaw = (string) ($dbLogin['foto_profil'] ?? '');
        if ($fotoProfilRaw !== '') {
            $_SESSION['user']['foto_profil'] = $fotoProfilRaw;
        } else {
            unset($_SESSION['user']['foto_profil']);
        }
    }
} catch (Throwable $e) {
    $redirectLogin();
}

$namaUser = htmlspecialchars($namaRaw, ENT_QUOTES, 'UTF-8');
$roleUser = htmlspecialchars($roleRaw, ENT_QUOTES, 'UTF-8');
$fotoProfilSrc = trim($fotoProfilRaw);

$allowedRoles = ['admin', 'kasir'];

$addModalError = '';
$editModalError = '';
$openAddModal = false;
$openEditModal = false;

$oldAdd = [
    'nama_user' => '',
    'username'  => '',
    'role'      => 'kasir',
];

$oldEdit = [
    'id_user'   => 0,
    'nama_user' => '',
    'username'  => '',
    'role'      => 'kasir',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $actionType = (string) ($_POST['action_type'] ?? '');

    if ($actionType === 'add_user') {
        $openAddModal = true;
        $namaBaru = trim((string) ($_POST['nama_user'] ?? ''));
        $usernameBaru = trim((string) ($_POST['username'] ?? ''));
        $passwordBaru = (string) ($_POST['password'] ?? '');
        $roleBaru = trim((string) ($_POST['role'] ?? 'kasir'));

        $oldAdd = [
            'nama_user' => $namaBaru,
            'username'  => $usernameBaru,
            'role'      => $roleBaru,
        ];

        if ($namaBaru === '' || $usernameBaru === '' || $passwordBaru === '') {
            $addModalError = 'Nama user, username, dan password wajib diisi.';
        } elseif (!in_array($roleBaru, $allowedRoles, true)) {
            $addModalError = 'Role tidak valid.';
        } else {
            try {
                $stmtCek = $pdo->prepare('SELECT id_user FROM `user` WHERE username = :username LIMIT 1');
                $stmtCek->execute(['username' => $usernameBaru]);

                if ($stmtCek->fetch()) {
                    $addModalError = 'Username sudah digunakan, pilih username lain.';
                } else {
                    $stmtIns = $pdo->prepare(
                        'INSERT INTO `user` (nama_user, username, password, role)
                         VALUES (:nama_user, :username, :password, :role)'
                    );
                    $stmtIns->execute([
                        'nama_user' => $namaBaru,
                        'username'  => $usernameBaru,
                        'password'  => md5($passwordBaru),
                        'role'      => $roleBaru,
                    ]);

                    $_SESSION['flash'] = 'User baru berhasil ditambahkan.';
                    header('Location: data_user.php');
                    exit;
                }
            } catch (Throwable $e) {
                $addModalError = 'Gagal menambah user: ' . $e->getMessage();
            }
        }
    } elseif ($actionType === 'edit_user') {
        $openEditModal = true;
        $idEdit = (int) ($_POST['id_user'] ?? 0);
        $namaEdit = trim((string) ($_POST['nama_user'] ?? ''));
        $usernameEdit = trim((string) ($_POST['username'] ?? ''));
        $passwordEdit = (string) ($_POST['password'] ?? '');
        $roleEdit = trim((string) ($_POST['role'] ?? 'kasir'));

        $oldEdit = [
            'id_user'   => $idEdit,
            'nama_user' => $namaEdit,
            'username'  => $usernameEdit,
            'role'      => $roleEdit,
        ];

        if ($idEdit <= 0 || $namaEdit === '' || $usernameEdit === '') {
            $editModalError = 'Data edit user tidak lengkap.';
        } elseif (!in_array($roleEdit, $allowedRoles, true)) {
            $editModalError = 'Role tidak valid.';
        } else {
            try {
                $stmtCek = $pdo->prepare(
                    'SELECT id_user FROM `user` WHERE username = :username AND id_user != :id LIMIT 1'
                );
                $stmtCek->execute(['username' => $usernameEdit, 'id' => $idEdit]);

                if ($stmtCek->fetch()) {
                    $editModalError = 'Username sudah dipakai user lain.';
                } else {
                    $sets = ['nama_user = :nama', 'username = :username', 'role = :role'];
                    $params = [
                        'nama'     => $namaEdit,
                        'username' => $usernameEdit,
                        'role'     => $roleEdit,
                        'id'       => $idEdit,
                    ];

                    if ($passwordEdit !== '') {
                        $sets[] = 'password = :password';
                        $params['password'] = md5($passwordEdit);
                    }

                    $stmtUpd = $pdo->prepare(
                        'UPDATE `user` SET ' . implode(', ', $sets) . ' WHERE id_user = :id'
                    );
                    $stmtUpd->execute($params);

                    if ($idLogin > 0 && $idEdit === $idLogin) {
                        $_SESSION['user']['nama_user'] = $namaEdit;
                        $_SESSION['user']['nama'] = $namaEdit;
                        $_SESSION['user']['username'] = $usernameEdit;
                        $_SESSION['user']['role'] = $roleEdit;
                    }

                    $_SESSION['flash'] = 'Data user berhasil diperbarui.';
                    header('Location: data_user.php');
                    exit;
                }
            } catch (Throwable $e) {
                $editModalError = 'Gagal memperbarui user: ' . $e->getMessage();
            }
        }
    } elseif ($actionType === 'delete_user') {
        $idHapus = (int) ($_POST['id_user'] ?? 0);

        if ($idHapus <= 0) {
            $_SESSION['flash'] = 'ID user tidak valid.';
            $_SESSION['flash_type'] = 'error';
        } elseif ($idLogin > 0 && $idHapus === $idLogin) {
            $_SESSION['flash'] = 'Akun yang sedang login tidak bisa dihapus.';
            $_SESSION['flash_type'] = 'error';
        } else {
            try {
                $stmtDel = $pdo->prepare('DELETE FROM `user` WHERE id_user = :id');
                $stmtDel->execute(['id' => $idHapus]);
                $_SESSION['flash'] = 'User berhasil dihapus.';
                $_SESSION['flash_type'] = 'ok';
            } catch (Throwable $e) {
                $_SESSION['flash'] = 'Gagal menghapus user: ' . $e->getMessage();
                $_SESSION['flash_type'] = 'error';
            }
        }

        header('Location: data_user.php');
        exit;
    }
}

$sqlList = $hasFotoProfilCol
    ? 'SELECT id_user, nama_user, username, password, role, foto_profil FROM `user` ORDER BY id_user ASC'
    : 'SELECT id_user, nama_user, username, password, role FROM `user` ORDER BY id_user ASC';
$stmt = $pdo->query($sqlList);
$users = $stmt->fetchAll();

$flash = (string) ($_SESSION['flash'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'ok');
unset($_SESSION['flash'], $_SESSION['flash_type']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Data User - Adris Water</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    * {
      margin: 0;
      padding: 0;
      box-sizing: border-box;
      font-family: 'Inter', sans-serif;
    }

    body {
      background-color: #ffffff;
      color: #111111;
      min-height: 100vh;
      display: flex;
    }

    /* ================= SIDEBAR ================= */
    .sidebar {
      width: 245px;
      min-height: 100vh;
      background: linear-gradient(180deg, #f7faff 0%, #c8dcff 55%, #84afff 100%);
      padding: 28px 0 28px 20px;
      display: flex;
      flex-direction: column;
      flex-shrink: 0;
    }

    .brand {
      display: flex;
      align-items: center;
      gap: 12px;
      padding-right: 16px;
      margin-bottom: 42px;
    }

    .brand img {
      width: 44px;
      height: 44px;
      object-fit: contain;
    }

    .brand span {
      font-size: 16px;
      font-weight: 800;
      color: #000000;
      letter-spacing: 0.4px;
    }

    .menu-label {
      font-size: 12px;
      font-weight: 500;
      color: #5b6b82;
      margin: 0 0 12px 12px;
    }

    .nav-list {
      list-style: none;
      display: flex;
      flex-direction: column;
      gap: 6px;
    }

    .nav-item a {
      display: flex;
      align-items: center;
      gap: 14px;
      padding: 12px 16px;
      text-decoration: none;
      color: #4f5e75;
      font-size: 14px;
      font-weight: 500;
      border-radius: 10px 0 0 10px;
      transition: background-color 0.2s, color 0.2s;
    }

    .nav-item a:hover {
      background-color: rgba(255, 255, 255, 0.5);
      color: #000000;
    }

    .nav-item.active a {
      background-color: #ffffff;
      color: #000000;
      font-weight: 700;
    }

    .nav-item svg {
      width: 22px;
      height: 22px;
      flex-shrink: 0;
    }

    .sidebar-bottom {
      margin-top: auto;
      padding-top: 32px;
    }

    /* ================= MAIN CONTENT ================= */
    .main-content {
      flex: 1;
      padding: 28px 40px 40px;
      background-color: #ffffff;
      overflow-x: auto;
    }

    .header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 34px;
    }

    .header h1 {
      font-size: 32px;
      font-weight: 800;
      color: #000000;
    }

.user-profile {
  display: flex;
  align-items: center;
  gap: 12px;
  text-decoration: none;
  color: inherit;
  padding: 4px 8px;
  border-radius: 12px;
  transition: background-color 0.15s ease;
}

.user-profile:hover {
  background-color: #f1f5f9;
}

    .avatar {
      width: 42px;
      height: 42px;
      background-color: #d9d9d9;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      color: #000000;
      overflow: hidden;
      flex-shrink: 0;
    }

    .avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }

    .user-info {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 3px;
    }

    .user-info .name {
      font-size: 13px;
      font-weight: 500;
      color: #111111;
    }

    .user-info .role-badge {
      background-color: #000000;
      color: #ffffff;
      font-size: 10px;
      font-weight: 500;
      padding: 2px 24px;
      border-radius: 12px;
      text-transform: capitalize;
    }

    .toolbar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 18px;
      flex-wrap: wrap;
    }

    .btn-add {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      background-color: #000000;
      color: #ffffff;
      border: none;
      cursor: pointer;
      text-decoration: none;
      font-size: 13.5px;
      font-weight: 500;
      padding: 10px 26px;
      border-radius: 8px;
      transition: opacity 0.15s ease;
    }

    .btn-add:hover {
      opacity: 0.88;
    }

    .flash {
      padding: 10px 14px;
      border-radius: 8px;
      font-size: 13px;
      margin-bottom: 16px;
    }

    .flash-ok {
      background-color: #ecfdf5;
      border: 1px solid #86efac;
      color: #166534;
    }

    .flash-error {
      background-color: #fef2f2;
      border: 1px solid #fca5a5;
      color: #b91c1c;
    }

    .table-wrap {
      width: 100%;
      overflow-x: auto;
    }

    table.data-table {
      width: 100%;
      border-collapse: collapse;
      min-width: 720px;
    }

    table.data-table thead th {
      background-color: #8ab4f8;
      color: #111827;
      font-size: 14px;
      font-weight: 500;
      text-align: left;
      padding: 14px 18px;
      border-right: 1px solid #dbeafe;
    }

    table.data-table thead th:last-child {
      border-right: none;
      text-align: center;
    }

    table.data-table tbody td {
      background-color: #edf2fb;
      color: #111111;
      font-size: 14px;
      padding: 16px 18px;
      border-bottom: 1px solid #dce5f5;
      border-right: 1px solid #ffffff;
      vertical-align: middle;
    }

    table.data-table tbody td:last-child {
      border-right: none;
      text-align: center;
      white-space: nowrap;
    }

    .pass-cell {
      font-family: monospace;
      font-size: 12.5px;
      color: #334155;
      max-width: 180px;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    .action-links {
      display: inline-flex;
      align-items: center;
      gap: 12px;
    }

    .btn-icon {
      background: transparent;
      border: none;
      padding: 4px;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      transition: transform 0.15s ease;
    }

    .btn-icon:hover {
      transform: scale(1.12);
    }

    .icon-edit { color: #111111; }
    .icon-delete { color: #e11d48; }

    .empty-row {
      text-align: center !important;
      color: #475569 !important;
      padding: 28px 18px !important;
    }

    /* ================= MODAL NGAMBANG ================= */
    .modal-backdrop {
      position: fixed;
      inset: 0;
      background-color: rgba(15, 23, 42, 0.45);
      backdrop-filter: blur(2px);
      display: none;
      align-items: center;
      justify-content: center;
      padding: 20px;
      z-index: 999;
    }

    .modal-backdrop.is-open {
      display: flex;
    }

    .modal-card {
      width: 100%;
      max-width: 460px;
      background-color: #edf2fb;
      border: 1px solid #cbd5e1;
      border-radius: 18px;
      padding: 24px 26px;
      box-shadow: 0 20px 45px rgba(15, 23, 42, 0.25);
      animation: modalPop 0.16s ease-out;
    }

    @keyframes modalPop {
      from { opacity: 0; transform: translateY(8px) scale(0.98); }
      to { opacity: 1; transform: translateY(0) scale(1); }
    }

    .modal-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 18px;
    }

    .modal-header h2 {
      font-size: 20px;
      font-weight: 800;
      color: #000000;
    }

    .modal-close {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      width: 34px;
      height: 34px;
      border-radius: 10px;
      font-size: 20px;
      line-height: 1;
      color: #111111;
      cursor: pointer;
    }

    .modal-close:hover {
      background-color: #f1f5f9;
    }

    .modal-error {
      background-color: #fef2f2;
      border: 1px solid #fca5a5;
      color: #b91c1c;
      padding: 10px 12px;
      border-radius: 10px;
      font-size: 13px;
      margin-bottom: 14px;
    }

    .modal-desc {
      font-size: 14px;
      line-height: 1.5;
      color: #334155;
      margin-bottom: 16px;
    }

    .modal-form {
      display: flex;
      flex-direction: column;
      gap: 13px;
    }

    .form-group label {
      display: block;
      font-size: 13.5px;
      font-weight: 700;
      color: #111111;
      margin-bottom: 5px;
    }

    .form-hint {
      display: block;
      font-size: 12px;
      color: #64748b;
      margin-top: 4px;
    }

    .form-group input,
    .form-group select {
      width: 100%;
      background-color: #ffffff;
      border: 1px solid #334155;
      border-radius: 10px;
      padding: 10px 13px;
      font-size: 14px;
      color: #111111;
      outline: none;
    }

    .modal-actions {
      display: flex;
      justify-content: flex-end;
      gap: 10px;
      margin-top: 8px;
    }

    .btn-cancel {
      background-color: #ffffff;
      color: #111111;
      border: 1px solid #334155;
      border-radius: 10px;
      padding: 10px 18px;
      font-size: 13.5px;
      font-weight: 500;
      cursor: pointer;
    }

    .btn-submit {
      background-color: #000000;
      color: #ffffff;
      border: none;
      border-radius: 10px;
      padding: 10px 20px;
      font-size: 13.5px;
      font-weight: 600;
      cursor: pointer;
    }

    .btn-submit:hover {
      opacity: 0.9;
    }

    .btn-danger {
      background-color: #e11d48;
      color: #ffffff;
      border: none;
      border-radius: 10px;
      padding: 10px 20px;
      font-size: 13.5px;
      font-weight: 600;
      cursor: pointer;
    }

    .btn-danger:hover {
      opacity: 0.92;
    }

    @media (max-width: 768px) {
      body { flex-direction: column; }
      .sidebar { width: 100%; min-height: auto; padding: 16px; }
      .nav-item a { border-radius: 8px; }
      .main-content { padding: 20px; }
    }
  </style>
</head>
<body>

  <!-- ================= SIDEBAR ================= -->
  <aside class="sidebar">
    <div class="brand">
      <img src="img/Logo Adris Water saja.png" alt="Adris Water">
      <span>ADRIS WATER</span>
    </div>

    <div class="menu-label">Menu</div>
    <ul class="nav-list">
      <li class="nav-item">
        <a href="dashboard.php">
          <svg viewBox="0 0 24 24" fill="currentColor">
            <rect x="3" y="3" width="8" height="8" rx="2"/>
            <rect x="13" y="3" width="8" height="8" rx="2"/>
            <rect x="3" y="13" width="8" height="8" rx="2"/>
            <rect x="13" y="13" width="8" height="8" rx="2"/>
          </svg>
          Dashboard
        </a>
      </li>
      <li class="nav-item active">
        <a href="data_user.php">
          <svg viewBox="0 0 24 24" fill="currentColor">
            <path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/>
          </svg>
          Data User
        </a>
      </li>
      <li class="nav-item">
        <a href="data_pelanggan.php">
          <svg viewBox="0 0 24 24" fill="currentColor">
            <path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/>
          </svg>
          Data Pelanggan
        </a>
      </li>
      <li class="nav-item">
        <a href="data_produk.php">
          <svg viewBox="0 0 24 24" fill="currentColor">
            <path d="M12 2L4 6.5v11L12 22l8-4.5v-11L12 2zm0 2.3L17.6 7.5 12 10.7 6.4 7.5 12 4.3zM6 9.3l5 2.8v6.2l-5-2.8V9.3zm12 6.2l-5 2.8v-6.2l5-2.8v6.2z"/>
          </svg>
          Data Produk
        </a>
      </li>
      <li class="nav-item">
        <a href="transaksi.php">
          <svg viewBox="0 0 24 24" fill="currentColor">
            <path d="M11 9h2V6h3V4h-3V1h-2v3H8v2h3v3zm-4 9c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2zm-9.83-3.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.86-7.01L19.42 4h-.01l-1.1 2-2.76 5H8.53l-.13-.27L6.16 6l-.95-2-.94-2H1v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.13 0-.25-.11-.25-.25z"/>
          </svg>
          Transaksi
        </a>
      </li>
      <li class="nav-item">
        <a href="laporan.php">
          <svg viewBox="0 0 24 24" fill="currentColor">
            <path d="M3 13h2v8H3v-8zm4-4h2v12H7V9zm4-4h2v16h-2V5zm5.5 7A4.5 4.5 0 1 0 21 16.5H16.5V12zm1.5-1.5V15h4.5a4.5 4.5 0 0 0-4.5-4.5z"/>
          </svg>
          Laporan
        </a>
      </li>
    </ul>

    <div class="sidebar-bottom">
      <div class="menu-label">General</div>
      <ul class="nav-list">
        <li class="nav-item">
          <a href="settings.php">
            <svg viewBox="0 0 24 24" fill="currentColor">
              <path d="M19.14 12.94c.04-.31.06-.63.06-.94s-.02-.63-.06-.94l2.03-1.58a.5.5 0 0 0 .12-.64l-1.92-3.32a.5.5 0 0 0-.6-.22l-2.39.96a7.02 7.02 0 0 0-1.63-.94l-.36-2.54A.49.49 0 0 0 13.9 2h-3.84a.49.49 0 0 0-.49.41l-.36 2.54c-.59.24-1.13.56-1.62.94l-2.39-.96a.5.5 0 0 0-.6.22L2.68 8.47a.5.5 0 0 0 .12.64l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94L2.8 14.15a.5.5 0 0 0-.12.64l1.92 3.32c.13.22.39.31.6.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.25.41.49.41h3.84c.24 0 .44-.17.49-.41l.36-2.54c.59-.24 1.13-.56 1.63-.94l2.39.96c.22.08.47 0 .6-.22l1.92-3.32a.5.5 0 0 0-.12-.64l-2.01-1.58zM12 15.5A3.5 3.5 0 1 1 15.5 12 3.5 3.5 0 0 1 12 15.5z"/>
            </svg>
            Settings
          </a>
        </li>
        <li class="nav-item">
          <a href="logout.php">
            <svg viewBox="0 0 24 24" fill="currentColor">
              <path d="M17 7l-1.41 1.41L18.17 11H8v2h10.17l-2.58 2.58L17 17l5-5-5-5zM4 5h8V3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h8v-2H4V5z"/>
            </svg>
            Logout
          </a>
        </li>
      </ul>
    </div>
  </aside>

  <!-- ================= MAIN CONTENT ================= -->
  <main class="main-content">
    <header class="header">
      <h1>Data User</h1>
<a href="settings.php?tab=akun" class="user-profile" title="Buka Profil Akun">
  <div class="avatar" aria-hidden="true">
    <?php if ($fotoProfilSrc !== ''): ?>
      <img src="<?= htmlspecialchars($fotoProfilSrc, ENT_QUOTES, 'UTF-8') ?>" alt="Foto <?= $namaUser ?>" onerror="this.remove();">
    <?php else: ?>
      <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v2h20v-2c0-3.33-6.67-5-10-5z"/></svg>
    <?php endif; ?>
  </div>
  <div class="user-info">
    <span class="name"><?= $namaUser ?></span>
    <span class="role-badge"><?= $roleUser ?></span>
  </div>
</a>
    </header>

    <?php if ($flash !== ''): ?>
      <div class="flash <?= $flashType === 'error' ? 'flash-error' : 'flash-ok' ?>">
        <?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <div class="toolbar">
      <button type="button" class="btn-add" id="openTambahUser">+ Tambah user</button>
    </div>

    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>id_user</th>
            <th>nama_user</th>
            <th>username</th>
            <th>password</th>
            <th>role</th>
            <th>aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($users)): ?>
            <tr>
              <td colspan="6" class="empty-row">Belum ada data user di database.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($users as $row): ?>
              <?php
                $idUser = (int) $row['id_user'];
                $namaRow = (string) $row['nama_user'];
                $usernameRow = (string) $row['username'];
                $roleRow = (string) $row['role'];
              ?>
              <tr>
                <td><?= $idUser ?></td>
                <td><?= htmlspecialchars($namaRow, ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($usernameRow, ENT_QUOTES, 'UTF-8') ?></td>
                <td class="pass-cell" title="<?= htmlspecialchars((string) $row['password'], ENT_QUOTES, 'UTF-8') ?>">
                  <?= htmlspecialchars(substr((string) $row['password'], 0, 12), ENT_QUOTES, 'UTF-8') ?>...
                </td>
                <td><?= htmlspecialchars($roleRow, ENT_QUOTES, 'UTF-8') ?></td>
                <td>
                  <div class="action-links">
                    <button
                      type="button"
                      class="btn-icon icon-edit btn-edit-user"
                      title="Edit user"
                      aria-label="Edit user"
                      data-id="<?= $idUser ?>"
                      data-nama="<?= htmlspecialchars($namaRow, ENT_QUOTES, 'UTF-8') ?>"
                      data-username="<?= htmlspecialchars($usernameRow, ENT_QUOTES, 'UTF-8') ?>"
                      data-role="<?= htmlspecialchars($roleRow, ENT_QUOTES, 'UTF-8') ?>"
                    >
                      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                      </svg>
                    </button>

                    <button
                      type="button"
                      class="btn-icon icon-delete btn-delete-user"
                      title="Hapus user"
                      aria-label="Hapus user"
                      data-id="<?= $idUser ?>"
                      data-nama="<?= htmlspecialchars($namaRow, ENT_QUOTES, 'UTF-8') ?>"
                      data-username="<?= htmlspecialchars($usernameRow, ENT_QUOTES, 'UTF-8') ?>"
                    >
                      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="3 6 5 6 21 6"/>
                        <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                        <line x1="10" y1="11" x2="10" y2="17"/>
                        <line x1="14" y1="11" x2="14" y2="17"/>
                      </svg>
                    </button>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </main>

  <!-- ================= MODAL TAMBAH USER ================= -->
  <div class="modal-backdrop <?= $openAddModal ? 'is-open' : '' ?>" id="modalTambahUser" role="dialog" aria-modal="true" aria-labelledby="modalTambahTitle">
    <div class="modal-card">
      <div class="modal-header">
        <h2 id="modalTambahTitle">Tambah User</h2>
        <button type="button" class="modal-close" data-close-modal="modalTambahUser" aria-label="Tutup">&times;</button>
      </div>

      <?php if ($addModalError !== ''): ?>
        <div class="modal-error"><?= htmlspecialchars($addModalError, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <form method="POST" action="data_user.php" class="modal-form">
        <input type="hidden" name="action_type" value="add_user">

        <div class="form-group">
          <label for="add_nama_user">Nama User</label>
          <input
            type="text"
            id="add_nama_user"
            name="nama_user"
            value="<?= htmlspecialchars($oldAdd['nama_user'], ENT_QUOTES, 'UTF-8') ?>"
            placeholder="Contoh: Budi Santoso"
            required
          >
        </div>

        <div class="form-group">
          <label for="add_username">Username</label>
          <input
            type="text"
            id="add_username"
            name="username"
            value="<?= htmlspecialchars($oldAdd['username'], ENT_QUOTES, 'UTF-8') ?>"
            placeholder="Contoh: budi_kasir"
            required
          >
        </div>

        <div class="form-group">
          <label for="add_password">Password</label>
          <input type="password" id="add_password" name="password" placeholder="Masukkan password" required>
        </div>

        <div class="form-group">
          <label for="add_role">Role</label>
          <select id="add_role" name="role" required>
            <option value="kasir" <?= $oldAdd['role'] === 'kasir' ? 'selected' : '' ?>>kasir</option>
            <option value="admin" <?= $oldAdd['role'] === 'admin' ? 'selected' : '' ?>>admin</option>
          </select>
        </div>

        <div class="modal-actions">
          <button type="button" class="btn-cancel" data-close-modal="modalTambahUser">Batal</button>
          <button type="submit" class="btn-submit">Simpan User</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ================= MODAL EDIT USER ================= -->
  <div class="modal-backdrop <?= $openEditModal ? 'is-open' : '' ?>" id="modalEditUser" role="dialog" aria-modal="true" aria-labelledby="modalEditTitle">
    <div class="modal-card">
      <div class="modal-header">
        <h2 id="modalEditTitle">Edit User</h2>
        <button type="button" class="modal-close" data-close-modal="modalEditUser" aria-label="Tutup">&times;</button>
      </div>

      <?php if ($editModalError !== ''): ?>
        <div class="modal-error"><?= htmlspecialchars($editModalError, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <form method="POST" action="data_user.php" class="modal-form">
        <input type="hidden" name="action_type" value="edit_user">
        <input type="hidden" name="id_user" id="edit_id_user" value="<?= (int) $oldEdit['id_user'] ?>">

        <div class="form-group">
          <label for="edit_nama_user">Nama User</label>
          <input
            type="text"
            id="edit_nama_user"
            name="nama_user"
            value="<?= htmlspecialchars($oldEdit['nama_user'], ENT_QUOTES, 'UTF-8') ?>"
            required
          >
        </div>

        <div class="form-group">
          <label for="edit_username">Username</label>
          <input
            type="text"
            id="edit_username"
            name="username"
            value="<?= htmlspecialchars($oldEdit['username'], ENT_QUOTES, 'UTF-8') ?>"
            required
          >
        </div>

        <div class="form-group">
          <label for="edit_password">Password Baru (Opsional)</label>
          <input type="password" id="edit_password" name="password" placeholder="Kosongkan jika tidak diubah">
          <span class="form-hint">Jika diisi, password akan diperbarui dalam format MD5.</span>
        </div>

        <div class="form-group">
          <label for="edit_role">Role</label>
          <select id="edit_role" name="role" required>
            <option value="kasir" <?= $oldEdit['role'] === 'kasir' ? 'selected' : '' ?>>kasir</option>
            <option value="admin" <?= $oldEdit['role'] === 'admin' ? 'selected' : '' ?>>admin</option>
          </select>
        </div>

        <div class="modal-actions">
          <button type="button" class="btn-cancel" data-close-modal="modalEditUser">Batal</button>
          <button type="submit" class="btn-submit">Update User</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ================= MODAL HAPUS USER ================= -->
  <div class="modal-backdrop" id="modalHapusUser" role="dialog" aria-modal="true" aria-labelledby="modalHapusTitle">
    <div class="modal-card">
      <div class="modal-header">
        <h2 id="modalHapusTitle">Hapus User</h2>
        <button type="button" class="modal-close" data-close-modal="modalHapusUser" aria-label="Tutup">&times;</button>
      </div>

      <p class="modal-desc">
        Yakin ingin menghapus user <strong id="hapusNamaLabel">-</strong> (<span id="hapusUsernameLabel">-</span>)?
      </p>

      <form method="POST" action="data_user.php" class="modal-form">
        <input type="hidden" name="action_type" value="delete_user">
        <input type="hidden" name="id_user" id="hapus_id_user">

        <div class="modal-actions">
          <button type="button" class="btn-cancel" data-close-modal="modalHapusUser">Batal</button>
          <button type="submit" class="btn-danger">Hapus</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    const modalTambah = document.getElementById('modalTambahUser');
    const modalEdit = document.getElementById('modalEditUser');
    const modalHapus = document.getElementById('modalHapusUser');

    function openModal(el) {
      if (el) el.classList.add('is-open');
    }

    function closeModal(el) {
      if (el) el.classList.remove('is-open');
    }

    document.getElementById('openTambahUser')?.addEventListener('click', () => openModal(modalTambah));

    document.querySelectorAll('[data-close-modal]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const target = document.getElementById(btn.getAttribute('data-close-modal'));
        closeModal(target);
      });
    });

    [modalTambah, modalEdit, modalHapus].forEach((backdrop) => {
      backdrop?.addEventListener('click', (e) => {
        if (e.target === backdrop) closeModal(backdrop);
      });
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        [modalTambah, modalEdit, modalHapus].forEach(closeModal);
      }
    });

    document.querySelectorAll('.btn-edit-user').forEach((btn) => {
      btn.addEventListener('click', () => {
        document.getElementById('edit_id_user').value = btn.dataset.id || '';
        document.getElementById('edit_nama_user').value = btn.dataset.nama || '';
        document.getElementById('edit_username').value = btn.dataset.username || '';
        document.getElementById('edit_password').value = '';
        document.getElementById('edit_role').value = btn.dataset.role || 'kasir';
        openModal(modalEdit);
      });
    });

    document.querySelectorAll('.btn-delete-user').forEach((btn) => {
      btn.addEventListener('click', () => {
        document.getElementById('hapus_id_user').value = btn.dataset.id || '';
        document.getElementById('hapusNamaLabel').textContent = btn.dataset.nama || '-';
        document.getElementById('hapusUsernameLabel').textContent = btn.dataset.username || '-';
        openModal(modalHapus);
      });
    });
  </script>
</body>
</html>