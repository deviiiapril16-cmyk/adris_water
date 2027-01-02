<?php
session_start();
require_once __DIR__ . '/config/db.php';

if (!isset($_SESSION['user'])) {
    header('Location: index.php');
    exit;
}

$currentUser = $_SESSION['user'];
$idUser = (int) ($currentUser['id_user'] ?? $currentUser['id'] ?? 0);

// Deteksi kolom opsional pada tabel `user` agar aman di berbagai skema
$userCols = [];
try {
    $colsStmt = $pdo->query('SHOW COLUMNS FROM `user`');
    foreach ($colsStmt->fetchAll() as $col) {
        if (!empty($col['Field'])) {
            $userCols[] = (string) $col['Field'];
        }
    }
} catch (Throwable $e) {
    $userCols = [];
}

$hasUsernameCol = in_array('username', $userCols, true);
$hasCreatedAtCol = in_array('created_at', $userCols, true);
$hasFotoProfilCol = in_array('foto_profil', $userCols, true);

$namaRaw = (string) ($currentUser['nama_user'] ?? $currentUser['nama'] ?? 'Nama pengguna');
$roleRaw = (string) ($currentUser['role'] ?? 'Role');
$usernameRaw = (string) ($currentUser['username'] ?? '');
$createdAtRaw = (string) ($currentUser['created_at'] ?? '');
$fotoProfilRaw = (string) ($currentUser['foto_profil'] ?? '');

if ($idUser > 0) {
    $selectCols = ['id_user', 'nama_user', 'role'];
    if ($hasUsernameCol) {
        $selectCols[] = 'username';
    }
    if ($hasCreatedAtCol) {
        $selectCols[] = 'created_at';
    }
    if ($hasFotoProfilCol) {
        $selectCols[] = 'foto_profil';
    }

    $stmtUser = $pdo->prepare(
        'SELECT ' . implode(', ', $selectCols) . ' FROM `user` WHERE id_user = :id LIMIT 1'
    );
    $stmtUser->execute(['id' => $idUser]);
    if ($dbUser = $stmtUser->fetch()) {
        $namaRaw = (string) ($dbUser['nama_user'] ?? $namaRaw);
        $roleRaw = (string) ($dbUser['role'] ?? $roleRaw);
        if ($hasUsernameCol) {
            $usernameRaw = (string) ($dbUser['username'] ?? '');
        }
        if ($hasCreatedAtCol) {
            $createdAtRaw = (string) ($dbUser['created_at'] ?? '');
        }
        if ($hasFotoProfilCol) {
            $fotoProfilRaw = (string) ($dbUser['foto_profil'] ?? '');
        }
    }
}

$namaUser = htmlspecialchars($namaRaw, ENT_QUOTES, 'UTF-8');
$roleUser = htmlspecialchars($roleRaw, ENT_QUOTES, 'UTF-8');
$tglDibuatFmt = $createdAtRaw !== '' ? date('d/m/Y', strtotime($createdAtRaw)) : date('d/m/Y');

$activeTab = ($_GET['tab'] ?? 'depot') === 'akun' ? 'akun' : 'depot';
$errorMsg = '';
$successMsg = '';

$hariList = [
    'Sen' => 'Sen',
    'Sel' => 'Sel',
    'Rab' => 'Rab',
    'Kam' => 'Kam',
    'Jum' => 'Jum',
    'Sab' => 'Sab',
    'Min' => 'Min',
];

// Ambil profil depot dari DB (fallback aman jika tabel belum dibuat)
$profilDepot = [
    'id_profil'        => 1,
    'nama_depot'       => 'Adris Water',
    'alamat_depot'     => 'Dukuh Kesongging, Desa Candi Wulan, Kec. Adimulyo, Kabupaten Kebumen, Jawa Tengah 54363',
    'no_hp_admin'      => '08580287764',
    'email'            => 'adris_water@gmail.com',
    'jam_buka'         => '08:00:00',
    'jam_tutup'        => '16:00:00',
    'hari_operasional' => 'Sen,Sel,Rab,Kam,Jum,Sab',
    'foto_depot'       => 'img/depot_adris_water.jpg',
];

$hasDepotTable = false;
try {
    $stmtDepot = $pdo->query('SELECT * FROM `profil_depot` ORDER BY id_profil ASC LIMIT 1');
    $hasDepotTable = true;
    if ($rowDepot = $stmtDepot->fetch()) {
        $profilDepot = array_merge($profilDepot, $rowDepot);
    }
} catch (Throwable $e) {
    $hasDepotTable = false;
}

// Helper upload foto (dipakai bersama untuk depot & akun)
$uploadFoto = static function (array $fileSpec, string $prefix, string &$errOut): ?string {
    $uploadErr = (int) ($fileSpec['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadErr === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $uploadErrMap = [
        UPLOAD_ERR_INI_SIZE   => 'Ukuran foto melebihi batas upload_max_filesize di php.ini.',
        UPLOAD_ERR_FORM_SIZE  => 'Ukuran foto melebihi batas form.',
        UPLOAD_ERR_PARTIAL    => 'Foto hanya terupload sebagian, coba ulangi.',
        UPLOAD_ERR_NO_TMP_DIR => 'Folder temporary PHP tidak ditemukan.',
        UPLOAD_ERR_CANT_WRITE => 'Gagal menulis file foto ke disk.',
        UPLOAD_ERR_EXTENSION  => 'Upload foto dihentikan oleh ekstensi PHP.',
    ];

    if ($uploadErr !== UPLOAD_ERR_OK) {
        $errOut = $uploadErrMap[$uploadErr] ?? ('Upload foto gagal (kode ' . $uploadErr . ').');
        return null;
    }

    $tmpName = (string) ($fileSpec['tmp_name'] ?? '');
    $size = (int) ($fileSpec['size'] ?? 0);
    $ext = strtolower(pathinfo((string) ($fileSpec['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedExt = ['jpg', 'jpeg', 'png', 'webp'];

    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string) finfo_file($finfo, $tmpName);
            finfo_close($finfo);
        }
    }

    $allowedMime = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    if (!in_array($ext, $allowedExt, true) || ($mime !== '' && !isset($allowedMime[$mime]))) {
        $errOut = 'Format foto harus JPG, PNG, atau WEBP.';
        return null;
    }
    if ($size > 3 * 1024 * 1024) {
        $errOut = 'Ukuran foto maksimal 3 MB.';
        return null;
    }

    $uploadDir = __DIR__ . '/img';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    $saveExt = $ext === 'jpeg' ? 'jpg' : $ext;
    $fileName = $prefix . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $saveExt;
    if (move_uploaded_file($tmpName, $uploadDir . '/' . $fileName)) {
        return 'img/' . $fileName;
    }

    $errOut = 'Gagal memindahkan file foto ke folder img/. Periksa izin folder.';
    return null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formType = $_POST['form_type'] ?? 'depot';

    if ($formType === 'depot') {
        $activeTab = 'depot';
        $namaDepot = trim((string) ($_POST['nama_depot'] ?? ''));
        $alamatDepot = trim((string) ($_POST['alamat_depot'] ?? ''));
        $noHpAdmin = trim((string) ($_POST['no_hp_admin'] ?? ''));
        $emailDepot = trim((string) ($_POST['email'] ?? ''));
        $jamBuka = trim((string) ($_POST['jam_buka'] ?? '08:00'));
        $jamTutup = trim((string) ($_POST['jam_tutup'] ?? '16:00'));
        $hariDipilih = isset($_POST['hari']) && is_array($_POST['hari'])
            ? array_values(array_intersect(array_keys($hariList), $_POST['hari']))
            : [];

        if ($namaDepot === '' || $alamatDepot === '' || $noHpAdmin === '' || $emailDepot === '') {
            $errorMsg = 'Nama depot, alamat, no. HP admin, dan email wajib diisi.';
        } elseif (!filter_var($emailDepot, FILTER_VALIDATE_EMAIL)) {
            $errorMsg = 'Format email depot tidak valid.';
        } else {
            $fotoPath = (string) $profilDepot['foto_depot'];
            $uploaded = $uploadFoto($_FILES['foto_depot'] ?? [], 'depot', $errorMsg);
            if ($uploaded !== null) {
                $fotoPath = $uploaded;
            }

            if ($errorMsg === '') {
                try {
                    $hariCsv = implode(',', $hariDipilih);
                    $jamBukaDb = strlen($jamBuka) === 5 ? $jamBuka . ':00' : $jamBuka;
                    $jamTutupDb = strlen($jamTutup) === 5 ? $jamTutup . ':00' : $jamTutup;

                    if ($hasDepotTable) {
                        $cek = $pdo->query('SELECT id_profil FROM `profil_depot` LIMIT 1')->fetch();
                        if ($cek) {
                            $stmtUpd = $pdo->prepare(
                                'UPDATE `profil_depot`
                                 SET nama_depot = :nama_depot,
                                     alamat_depot = :alamat_depot,
                                     no_hp_admin = :no_hp_admin,
                                     email = :email,
                                     jam_buka = :jam_buka,
                                     jam_tutup = :jam_tutup,
                                     hari_operasional = :hari_operasional,
                                     foto_depot = :foto_depot
                                 WHERE id_profil = :id_profil'
                            );
                            $stmtUpd->execute([
                                'nama_depot'       => $namaDepot,
                                'alamat_depot'     => $alamatDepot,
                                'no_hp_admin'      => $noHpAdmin,
                                'email'            => $emailDepot,
                                'jam_buka'         => $jamBukaDb,
                                'jam_tutup'        => $jamTutupDb,
                                'hari_operasional' => $hariCsv,
                                'foto_depot'       => $fotoPath,
                                'id_profil'        => (int) $cek['id_profil'],
                            ]);
                        } else {
                            $stmtIns = $pdo->prepare(
                                'INSERT INTO `profil_depot`
                                    (nama_depot, alamat_depot, no_hp_admin, email, jam_buka, jam_tutup, hari_operasional, foto_depot)
                                 VALUES
                                    (:nama_depot, :alamat_depot, :no_hp_admin, :email, :jam_buka, :jam_tutup, :hari_operasional, :foto_depot)'
                            );
                            $stmtIns->execute([
                                'nama_depot'       => $namaDepot,
                                'alamat_depot'     => $alamatDepot,
                                'no_hp_admin'      => $noHpAdmin,
                                'email'            => $emailDepot,
                                'jam_buka'         => $jamBukaDb,
                                'jam_tutup'        => $jamTutupDb,
                                'hari_operasional' => $hariCsv,
                                'foto_depot'       => $fotoPath,
                            ]);
                        }
                        $successMsg = 'Profil depot berhasil disimpan.';
                    } else {
                        $successMsg = 'Perubahan tampil di halaman (buat tabel `profil_depot` agar tersimpan permanen).';
                    }

                    $profilDepot = array_merge($profilDepot, [
                        'nama_depot'       => $namaDepot,
                        'alamat_depot'     => $alamatDepot,
                        'no_hp_admin'      => $noHpAdmin,
                        'email'            => $emailDepot,
                        'jam_buka'         => $jamBukaDb,
                        'jam_tutup'        => $jamTutupDb,
                        'hari_operasional' => $hariCsv,
                        'foto_depot'       => $fotoPath,
                    ]);
                } catch (Throwable $e) {
                    $errorMsg = 'Gagal menyimpan profil depot: ' . $e->getMessage();
                }
            }
        }
    } elseif ($formType === 'akun') {
        $activeTab = 'akun';
        $namaBaru = trim((string) ($_POST['nama_lengkap'] ?? ''));
        $usernameBaru = trim((string) ($_POST['username'] ?? ''));
        $passLama = (string) ($_POST['password_lama'] ?? '');
        $passBaru = (string) ($_POST['password_baru'] ?? '');
        $passKonf = (string) ($_POST['konfirmasi_password'] ?? '');
        $hapusFoto = isset($_POST['hapus_foto_profil']) && $_POST['hapus_foto_profil'] === '1';

        $fotoAkunBaru = $uploadFoto($_FILES['foto_profil'] ?? [], 'user_' . max(1, $idUser), $errorMsg);

        // Ganti password HANYA jika password_baru atau konfirmasi_password diisi
        $inginGantiPassword = ($passBaru !== '' || $passKonf !== '');

        if ($errorMsg === '') {
            if ($namaBaru === '') {
                $errorMsg = 'Nama lengkap wajib diisi.';
            } elseif ($idUser <= 0) {
                $errorMsg = 'ID user pada session tidak valid.';
            } elseif ($inginGantiPassword) {
                if ($passBaru === '') {
                    $errorMsg = 'Masukkan password baru.';
                } elseif ($passBaru !== $passKonf) {
                    $errorMsg = 'Konfirmasi password baru tidak cocok.';
                } elseif ($passLama !== '') {
                    $stmtPass = $pdo->prepare('SELECT password FROM `user` WHERE id_user = :id LIMIT 1');
                    $stmtPass->execute(['id' => $idUser]);
                    $storedHash = trim((string) ($stmtPass->fetchColumn() ?? ''));
                    $inputPass = trim($passLama);

                    $isBcryptOrArgon = str_starts_with($storedHash, '$2y$')
                        || str_starts_with($storedHash, '$2a$')
                        || str_starts_with($storedHash, '$argon2');
                    $isMd5 = (bool) preg_match('/^[a-f0-9]{32}$/i', $storedHash);

                    $validLama = $storedHash !== '' && (
                        ($isBcryptOrArgon && password_verify($inputPass, $storedHash))
                        || ($isMd5 && hash_equals(strtolower($storedHash), md5($inputPass)))
                        || (!$isBcryptOrArgon && !$isMd5 && hash_equals($storedHash, $inputPass))
                    );

                    if (!$validLama) {
                        $errorMsg = 'Password lama tidak sesuai.';
                    }
                }
            }
        }

        if ($errorMsg === '') {
            try {
                $sets = ['nama_user = :nama'];
                $params = [
                    'nama' => $namaBaru,
                    'id'   => $idUser,
                ];

                if ($hasUsernameCol && $usernameBaru !== '') {
                    $sets[] = 'username = :username';
                    $params['username'] = $usernameBaru;
                }
                if ($inginGantiPassword && $passBaru !== '') {
                    $sets[] = 'password = :password';
                    $params['password'] = md5($passBaru);
                }

                $fotoFinal = $fotoProfilRaw;
                $fotoDihapus = false;

                if ($fotoAkunBaru !== null) {
                    $fotoFinal = $fotoAkunBaru;
                    if ($hasFotoProfilCol) {
                        $sets[] = 'foto_profil = :foto_profil';
                        $params['foto_profil'] = $fotoAkunBaru;
                    }
                    $_SESSION['user']['foto_profil'] = $fotoAkunBaru;
                } elseif ($hapusFoto) {
                    if ($fotoProfilRaw !== '' && preg_match('#^img/user_[a-zA-Z0-9_.-]+$#', $fotoProfilRaw)) {
                        $oldFile = __DIR__ . '/' . $fotoProfilRaw;
                        if (is_file($oldFile)) {
                            @unlink($oldFile);
                        }
                    }
                    $fotoFinal = '';
                    $fotoDihapus = true;
                    if ($hasFotoProfilCol) {
                        $sets[] = 'foto_profil = NULL';
                    }
                    unset($_SESSION['user']['foto_profil']);
                }

                $stmtUpdUser = $pdo->prepare(
                    'UPDATE `user` SET ' . implode(', ', $sets) . ' WHERE id_user = :id'
                );
                $stmtUpdUser->execute($params);

                $_SESSION['user']['nama_user'] = $namaBaru;
                $_SESSION['user']['nama'] = $namaBaru;
                if ($usernameBaru !== '') {
                    $_SESSION['user']['username'] = $usernameBaru;
                }

                $namaRaw = $namaBaru;
                if ($usernameBaru !== '') {
                    $usernameRaw = $usernameBaru;
                }
                $namaUser = htmlspecialchars($namaRaw, ENT_QUOTES, 'UTF-8');
                $fotoProfilRaw = $fotoFinal;

                if ($fotoAkunBaru !== null && !$hasFotoProfilCol) {
                    $successMsg = 'Profil diperbarui. Foto tersimpan di sesi; tambahkan kolom `foto_profil` (VARCHAR 255) di tabel `user` agar permanen di DB.';
                } elseif ($fotoDihapus) {
                    $successMsg = $inginGantiPassword
                        ? 'Foto profil dihapus, profil akun dan password berhasil diperbarui.'
                        : 'Foto profil berhasil dihapus.';
                } else {
                    $successMsg = $inginGantiPassword
                        ? 'Profil akun dan password berhasil diperbarui.'
                        : 'Profil akun berhasil diperbarui.';
                }
            } catch (Throwable $e) {
                $errorMsg = 'Gagal memperbarui akun: ' . $e->getMessage();
            }
        }
    }
}

$jamBukaFmt = substr((string) $profilDepot['jam_buka'], 0, 5);
$jamTutupFmt = substr((string) $profilDepot['jam_tutup'], 0, 5);
$jamBukaDot = str_replace(':', '.', $jamBukaFmt);
$jamTutupDot = str_replace(':', '.', $jamTutupFmt);
$hariAktif = array_filter(array_map('trim', explode(',', (string) $profilDepot['hari_operasional'])));
$fotoProfilSrc = trim($fotoProfilRaw);
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Setting - Adris Water</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; }
    body { background-color: #ffffff; color: #111111; min-height: 100vh; display: flex; }

    /* ================= SIDEBAR ================= */
    .sidebar {
      width: 245px; min-height: 100vh;
      background: linear-gradient(180deg, #f7faff 0%, #c8dcff 55%, #84afff 100%);
      padding: 28px 0 28px 20px; display: flex; flex-direction: column; flex-shrink: 0;
    }
    .brand { display: flex; align-items: center; gap: 12px; padding-right: 16px; margin-bottom: 42px; }
    .brand img { width: 44px; height: 44px; object-fit: contain; }
    .brand span { font-size: 16px; font-weight: 800; color: #000000; letter-spacing: 0.4px; }
    .menu-label { font-size: 12px; font-weight: 500; color: #5b6b82; margin: 0 0 12px 12px; }
    .nav-list { list-style: none; display: flex; flex-direction: column; gap: 6px; }
    .nav-item a {
      display: flex; align-items: center; gap: 14px; padding: 12px 16px;
      text-decoration: none; color: #4f5e75; font-size: 14px; font-weight: 500;
      border-radius: 10px 0 0 10px; transition: background-color 0.2s, color 0.2s;
    }
    .nav-item a:hover { background-color: rgba(255, 255, 255, 0.5); color: #000000; }
    .nav-item.active a { background-color: #ffffff; color: #000000; font-weight: 700; }
    .nav-item svg { width: 22px; height: 22px; flex-shrink: 0; }
    .sidebar-bottom { margin-top: auto; padding-top: 32px; }

    /* ================= MAIN CONTENT ================= */
    .main-content { flex: 1; padding: 28px 40px 40px; min-width: 0; }
    .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; }
    .header h1 { font-size: 32px; font-weight: 800; color: #000000; }
    .user-profile { display: flex; align-items: center; gap: 12px; }
    .avatar {
      width: 42px; height: 42px; background-color: #d9d9d9; border-radius: 50%;
      display: flex; align-items: center; justify-content: center; color: #000000; overflow: hidden; flex-shrink: 0;
    }
    .avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .user-info { display: flex; flex-direction: column; align-items: flex-start; gap: 3px; }
    .user-info .name { font-size: 13px; font-weight: 500; color: #111111; }
    .user-info .role-badge {
      background-color: #000000; color: #ffffff; font-size: 10px; font-weight: 500;
      padding: 2px 24px; border-radius: 12px; text-transform: capitalize;
    }

    .settings-card {
      background-color: #edf2fb;
      border-radius: 18px;
      padding: 26px 32px 34px;
      box-shadow: 0 4px 14px rgba(15, 23, 42, 0.08);
    }

    .tab-bar {
      display: grid;
      grid-template-columns: 1fr 1fr;
      background-color: #ffffff;
      border-radius: 18px;
      overflow: hidden;
      margin-bottom: 28px;
      box-shadow: 0 2px 6px rgba(0, 0, 0, 0.06);
    }
    .tab-btn {
      padding: 14px 20px;
      text-align: center;
      text-decoration: none;
      font-size: 16px;
      font-weight: 600;
      color: #64748b;
      background-color: #ffffff;
      transition: background-color 0.2s, color 0.2s;
    }
    .tab-btn.active {
      background-color: #000000;
      color: #ffffff;
      border-radius: 18px;
    }

    .alert {
      padding: 11px 14px; border-radius: 10px; font-size: 13.5px; margin-bottom: 18px;
    }
    .alert-ok { background: #ecfdf5; border: 1px solid #86efac; color: #166534; }
    .alert-err { background: #fef2f2; border: 1px solid #fca5a5; color: #b91c1c; }

    /* Depot layout: foto tampil utuh tanpa kepotong */
    .depot-grid {
      display: grid;
      grid-template-columns: 260px 1fr;
      gap: 26px;
      align-items: start;
    }
    .photo-box { display: flex; flex-direction: column; gap: 10px; }
    .photo-preview {
      width: 100%;
      height: auto;
      max-height: 260px;
      border-radius: 14px;
      overflow: hidden;
      background-color: #dbeafe;
      border: 1px solid #cbd5e1;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .photo-preview img {
      width: 100%;
      height: auto;
      max-height: 260px;
      object-fit: contain;
      display: block;
    }
    .photo-upload-label { font-size: 12.5px; color: #334155; font-weight: 500; }
    .photo-upload-input { font-size: 12px; color: #111111; }

    .form-fields { display: flex; flex-direction: column; gap: 14px; }
    .field-group label {
      display: block; font-size: 14px; font-weight: 700; color: #000000; margin-bottom: 6px;
    }
    .field-group input[type="text"],
    .field-group input[type="password"],
    .field-group textarea {
      width: 100%;
      background-color: #ffffff;
      border: 1px solid #334155;
      border-radius: 10px;
      padding: 10px 14px;
      font-size: 14px;
      color: #111111;
      outline: none;
    }
    .field-group input[readonly] {
      color: #94a3b8;
      background-color: #f8fafc;
      cursor: not-allowed;
    }
    .field-group textarea { min-height: 76px; resize: vertical; line-height: 1.45; }

    .bottom-row {
      margin-top: 22px;
      display: grid;
      grid-template-columns: 1fr auto;
      gap: 24px;
      align-items: end;
    }
    .hours-box {
      background-color: #ffffff; border: 1px solid #334155; border-radius: 16px; padding: 16px 20px;
    }
    .hours-top {
      display: flex; align-items: center; gap: 28px; flex-wrap: wrap;
      margin-bottom: 14px; font-size: 14px; font-weight: 500;
    }
    .hours-top input[type="time"] {
      border: 1px solid #cbd5e1; border-radius: 8px; padding: 4px 8px; font-size: 13.5px; color: #111111;
    }
    .hours-summary { font-size: 12.5px; color: #475569; margin-left: auto; }
    .days-row { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
    .day-check {
      display: inline-flex; align-items: center; gap: 6px; font-size: 13.5px; font-weight: 600; cursor: pointer;
    }
    .day-check input { accent-color: #2563eb; width: 16px; height: 16px; cursor: pointer; }

    .action-btns { display: flex; flex-direction: column; gap: 12px; align-items: flex-end; }
    .btn-save {
      display: inline-flex; align-items: center; gap: 8px;
      background-color: #ffffff; color: #000000; border: 1px solid #334155;
      border-radius: 10px; padding: 10px 18px; font-size: 14px; font-weight: 600; cursor: pointer; white-space: nowrap;
    }
    .btn-save:hover { background-color: #f8fafc; }
    .btn-cancel {
      background-color: #ffffff; color: #000000; border: 1px solid #334155;
      border-radius: 10px; padding: 10px 26px; font-size: 14px; font-weight: 500; text-decoration: none; text-align: center; cursor: pointer;
    }
    .btn-cancel:hover { background-color: #f8fafc; }

    /* Profil Akun layout: ukuran avatar tetap 82px */
    .account-header {
      display: flex; align-items: center; gap: 18px; margin-bottom: 24px; flex-wrap: wrap;
    }
    .account-avatar {
      width: 82px; height: 82px; border-radius: 50%; background-color: #d9d9d9;
      display: flex; align-items: center; justify-content: center; color: #000000;
      flex-shrink: 0; overflow: hidden; border: 1px solid #cbd5e1;
    }
    .account-avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .account-meta { display: flex; flex-direction: column; gap: 4px; }
    .account-title { font-size: 18px; font-weight: 800; color: #000000; }
    .account-role { font-size: 14px; color: #334155; text-transform: capitalize; }
    .account-photo-control { display: flex; flex-direction: column; gap: 6px; margin-top: 4px; }

    .account-grid {
      display: grid; grid-template-columns: 1fr 1fr; gap: 18px 34px; align-items: start;
    }
    .account-col { display: flex; flex-direction: column; gap: 14px; }
    .account-footer {
      margin-top: 22px; display: flex; flex-direction: column; align-items: flex-end; gap: 12px;
    }

    @media (max-width: 1024px) {
      .depot-grid, .account-grid { grid-template-columns: 1fr; }
      .bottom-row { grid-template-columns: 1fr; }
      .action-btns { flex-direction: row; justify-content: flex-end; }
    }
    @media (max-width: 768px) {
      body { flex-direction: column; }
      .sidebar { width: 100%; min-height: auto; padding: 16px; }
      .nav-item a { border-radius: 8px; }
      .main-content { padding: 20px; }
      .settings-card { padding: 18px; }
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
      <li class="nav-item"><a href="dashboard.php"><svg viewBox="0 0 24 24" fill="currentColor"><rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="3" width="8" height="8" rx="2"/><rect x="3" y="13" width="8" height="8" rx="2"/><rect x="13" y="13" width="8" height="8" rx="2"/></svg>Dashboard</a></li>
      <li class="nav-item"><a href="data_user.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/></svg>Data User</a></li>
      <li class="nav-item"><a href="data_pelanggan.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>Data Pelanggan</a></li>
      <li class="nav-item"><a href="data_produk.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2L4 6.5v11L12 22l8-4.5v-11L12 2zm0 2.3L17.6 7.5 12 10.7 6.4 7.5 12 4.3zM6 9.3l5 2.8v6.2l-5-2.8V9.3zm12 6.2l-5 2.8v-6.2l5-2.8v6.2z"/></svg>Data Produk</a></li>
      <li class="nav-item"><a href="transaksi.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M11 9h2V6h3V4h-3V1h-2v3H8v2h3v3zm-4 9c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2zm-9.83-3.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.86-7.01L19.42 4h-.01l-1.1 2-2.76 5H8.53l-.13-.27L6.16 6l-.95-2-.94-2H1v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.13 0-.25-.11-.25-.25z"/></svg>Transaksi</a></li>
      <li class="nav-item"><a href="laporan.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h2v8H3v-8zm4-4h2v12H7V9zm4-4h2v16h-2V5zm5.5 7A4.5 4.5 0 1 0 21 16.5H16.5V12zm1.5-1.5V15h4.5a4.5 4.5 0 0 0-4.5-4.5z"/></svg>Laporan</a></li>
    </ul>

    <div class="sidebar-bottom">
      <div class="menu-label">General</div>
      <ul class="nav-list">
        <li class="nav-item active"><a href="settings.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M19.14 12.94c.04-.31.06-.63.06-.94s-.02-.63-.06-.94l2.03-1.58a.5.5 0 0 0 .12-.64l-1.92-3.32a.5.5 0 0 0-.6-.22l-2.39.96a7.02 7.02 0 0 0-1.63-.94l-.36-2.54A.49.49 0 0 0 13.9 2h-3.84a.49.49 0 0 0-.49.41l-.36 2.54c-.59.24-1.13.56-1.62.94l-2.39-.96a.5.5 0 0 0-.6.22L2.68 8.47a.5.5 0 0 0 .12.64l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94L2.8 14.15a.5.5 0 0 0-.12.64l1.92 3.32c.13.22.39.31.6.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.25.41.49.41h3.84c.24 0 .44-.17.49-.41l.36-2.54c.59-.24 1.13-.56 1.63-.94l2.39.96c.22.08.47 0 .6-.22l1.92-3.32a.5.5 0 0 0-.12-.64l-2.01-1.58zM12 15.5A3.5 3.5 0 1 1 15.5 12 3.5 3.5 0 0 1 12 15.5z"/></svg>Settings</a></li>
        <li class="nav-item"><a href="logout.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M17 7l-1.41 1.41L18.17 11H8v2h10.17l-2.58 2.58L17 17l5-5-5-5zM4 5h8V3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h8v-2H4V5z"/></svg>Logout</a></li>
      </ul>
    </div>
  </aside>

  <!-- ================= MAIN CONTENT ================= -->
  <main class="main-content">
    <header class="header">
      <h1>Setting</h1>
      <div class="user-profile">
        <div class="avatar">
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
      </div>
    </header>

    <section class="settings-card">
      <div class="tab-bar">
        <a href="settings.php?tab=depot" class="tab-btn <?= $activeTab === 'depot' ? 'active' : '' ?>">Profil Depot</a>
        <a href="settings.php?tab=akun" class="tab-btn <?= $activeTab === 'akun' ? 'active' : '' ?>">Profil Akun</a>
      </div>

      <?php if ($successMsg !== ''): ?>
        <div class="alert alert-ok"><?= htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>
      <?php if ($errorMsg !== ''): ?>
        <div class="alert alert-err"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <?php if ($activeTab === 'depot'): ?>
        <form method="POST" action="settings.php?tab=depot" enctype="multipart/form-data">
          <input type="hidden" name="form_type" value="depot">

          <div class="depot-grid">
            <div class="photo-box">
              <div class="photo-preview">
                <img
                  id="fotoPreview"
                  src="<?= htmlspecialchars((string) $profilDepot['foto_depot'], ENT_QUOTES, 'UTF-8') ?>"
                  alt="Foto Depot Adris Water"
                  onerror="this.src='img/Logo Adris Water saja.png';"
                >
              </div>
              <label for="fotoDepotInput" class="photo-upload-label">Ganti Foto Depot (JPG/PNG/WEBP)</label>
              <input type="file" id="fotoDepotInput" name="foto_depot" accept="image/jpeg,image/png,image/webp" class="photo-upload-input">
            </div>

            <div class="form-fields">
              <div class="field-group">
                <label for="nama_depot">Nama Depot</label>
                <input type="text" id="nama_depot" name="nama_depot" value="<?= htmlspecialchars((string) $profilDepot['nama_depot'], ENT_QUOTES, 'UTF-8') ?>" required>
              </div>
              <div class="field-group">
                <label for="alamat_depot">Alamat Depot</label>
                <textarea id="alamat_depot" name="alamat_depot" required><?= htmlspecialchars((string) $profilDepot['alamat_depot'], ENT_QUOTES, 'UTF-8') ?></textarea>
              </div>
              <div class="field-group">
                <label for="no_hp_admin">No. HP Admin</label>
                <input type="text" id="no_hp_admin" name="no_hp_admin" value="<?= htmlspecialchars((string) $profilDepot['no_hp_admin'], ENT_QUOTES, 'UTF-8') ?>" required>
              </div>
              <div class="field-group">
                <label for="email">Email</label>
                <input type="text" id="email" name="email" value="<?= htmlspecialchars((string) $profilDepot['email'], ENT_QUOTES, 'UTF-8') ?>" required>
              </div>
            </div>
          </div>

          <div class="bottom-row">
            <div>
              <div class="field-group">
                <label>Jam Operasional</label>
                <div class="hours-box">
                  <div class="hours-top">
                    <span>Buka : <input type="time" name="jam_buka" value="<?= htmlspecialchars($jamBukaFmt, ENT_QUOTES, 'UTF-8') ?>" required></span>
                    <span>Tutup : <input type="time" name="jam_tutup" value="<?= htmlspecialchars($jamTutupFmt, ENT_QUOTES, 'UTF-8') ?>" required></span>
                    <span class="hours-summary"><?= htmlspecialchars($jamBukaDot . ' - ' . $jamTutupDot, ENT_QUOTES, 'UTF-8') ?></span>
                  </div>
                  <div class="days-row">
                    <?php foreach ($hariList as $kodeHari => $labelHari): ?>
                      <label class="day-check">
                        <input type="checkbox" name="hari[]" value="<?= $kodeHari ?>" <?= in_array($kodeHari, $hariAktif, true) ? 'checked' : '' ?>>
                        <?= $labelHari ?>
                      </label>
                    <?php endforeach; ?>
                  </div>
                </div>
              </div>
            </div>

            <div class="action-btns">
              <button type="submit" class="btn-save">&#128190; Simpan Perubahan</button>
              <a href="settings.php?tab=depot" class="btn-cancel">Batal</a>
            </div>
          </div>
        </form>
      <?php else: ?>
        <form method="POST" action="settings.php?tab=akun" enctype="multipart/form-data">
          <input type="hidden" name="form_type" value="akun">
          <input type="hidden" name="hapus_foto_profil" id="hapusFotoInput" value="0">

          <div class="account-header">
            <div class="account-avatar">
              <img
                id="akunFotoPreview"
                src="<?= htmlspecialchars($fotoProfilSrc !== '' ? $fotoProfilSrc : 'img/Logo Adris Water saja.png', ENT_QUOTES, 'UTF-8') ?>"
                alt="Foto Profil <?= $namaUser ?>"
                style="<?= $fotoProfilSrc === '' ? 'display:none;' : '' ?>"
                onerror="this.style.display='none';"
              >
              <svg id="akunAvatarFallback" width="44" height="44" viewBox="0 0 24 24" fill="currentColor" style="<?= $fotoProfilSrc !== '' ? 'display:none;' : '' ?>">
                <path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v2h20v-2c0-3.33-6.67-5-10-5z"/>
              </svg>
            </div>
            <div class="account-meta">
              <div class="account-title"><?= $namaUser ?></div>
              <div class="account-role"><?= $roleUser ?></div>
              <div class="account-photo-control">
                <label for="fotoProfilInput" class="photo-upload-label">Ganti Foto Profil (JPG/PNG/WEBP, maks 3 MB)</label>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                  <input type="file" id="fotoProfilInput" name="foto_profil" accept="image/jpeg,image/png,image/webp" class="photo-upload-input">
                  <?php if ($fotoProfilSrc !== ''): ?>
                    <button type="button" id="btnHapusFoto" class="btn-cancel" style="padding:6px 12px;font-size:12px;">Hapus Foto</button>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </div>

          <div class="account-grid">
            <div class="account-col">
              <div class="field-group">
                <label for="nama_lengkap">Nama Lengkap</label>
                <input type="text" id="nama_lengkap" name="nama_lengkap" value="<?= htmlspecialchars($namaRaw, ENT_QUOTES, 'UTF-8') ?>" required>
              </div>
              <div class="field-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" value="<?= htmlspecialchars($usernameRaw, ENT_QUOTES, 'UTF-8') ?>" <?= $hasUsernameCol ? '' : 'readonly' ?>>
              </div>
              <div class="field-group">
                <label for="role_view">Role</label>
                <input type="text" id="role_view" value="<?= htmlspecialchars($roleRaw, ENT_QUOTES, 'UTF-8') ?>" readonly>
              </div>
              <div class="field-group">
                <label for="tgl_dibuat">Tanggal Dibuat</label>
                <input type="text" id="tgl_dibuat" value="<?= htmlspecialchars($tglDibuatFmt, ENT_QUOTES, 'UTF-8') ?>" readonly>
              </div>
            </div>

            <div class="account-col">
              <div class="field-group">
                <label for="password_lama">Password Lama</label>
                <input type="password" id="password_lama" name="password_lama" autocomplete="off" placeholder="•••••••• (tersimpan aman, opsional)">
              </div>
              <div class="field-group">
                <label for="password_baru">Password Baru</label>
                <input type="password" id="password_baru" name="password_baru" autocomplete="new-password" placeholder="Kosongkan jika tidak ganti password">
              </div>
              <div class="field-group">
                <label for="konfirmasi_password">Konfirmasi Password Baru</label>
                <input type="password" id="konfirmasi_password" name="konfirmasi_password" autocomplete="new-password" placeholder="Ulangi password baru">
              </div>
            </div>
          </div>

          <div class="account-footer">
            <button type="submit" class="btn-save">&#128190; Simpan Perubahan</button>
            <a href="settings.php?tab=akun" class="btn-cancel">Batal</a>
          </div>
        </form>
      <?php endif; ?>
    </section>
  </main>

  <script>
    const bindPreview = (inputId, imgId, fallbackId, onAfterChange) => {
      const input = document.getElementById(inputId);
      const img = document.getElementById(imgId);
      const fallback = fallbackId ? document.getElementById(fallbackId) : null;
      if (!input || !img) return;
      input.addEventListener('change', () => {
        const file = input.files && input.files[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = (e) => {
          img.src = String(e.target?.result || '');
          img.style.display = 'block';
          if (fallback) fallback.style.display = 'none';
          if (typeof onAfterChange === 'function') onAfterChange();
        };
        reader.readAsDataURL(file);
      });
    };

    const hapusFotoInput = document.getElementById('hapusFotoInput');
    bindPreview('fotoDepotInput', 'fotoPreview', null, null);
    bindPreview('fotoProfilInput', 'akunFotoPreview', 'akunAvatarFallback', () => {
      if (hapusFotoInput) hapusFotoInput.value = '0';
    });

    const btnHapusFoto = document.getElementById('btnHapusFoto');
    const fotoProfilInput = document.getElementById('fotoProfilInput');
    const akunFotoPreview = document.getElementById('akunFotoPreview');
    const akunAvatarFallback = document.getElementById('akunAvatarFallback');

    if (btnHapusFoto && hapusFotoInput) {
      btnHapusFoto.addEventListener('click', () => {
        hapusFotoInput.value = '1';
        if (fotoProfilInput) fotoProfilInput.value = '';
        if (akunFotoPreview) {
          akunFotoPreview.src = '';
          akunFotoPreview.style.display = 'none';
        }
        if (akunAvatarFallback) akunAvatarFallback.style.display = 'block';
      });
    }
  </script>
</body>
</html>