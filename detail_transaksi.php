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
$roleLower = strtolower($roleRaw);
$roleUser = htmlspecialchars($roleRaw, ENT_QUOTES, 'UTF-8');
$fotoProfilSrc = trim($fotoProfilRaw);
$isAdmin = ($roleLower === 'admin');

$idTrx = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$search = trim((string) ($_GET['q'] ?? ''));

$tglAwalRaw = trim((string) ($_GET['tgl_awal'] ?? ''));
$tglAkhirRaw = trim((string) ($_GET['tgl_akhir'] ?? ''));
$tglAwal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglAwalRaw) ? $tglAwalRaw : '';
$tglAkhir = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglAkhirRaw) ? $tglAkhirRaw : '';
if ($tglAwal !== '' && $tglAkhir !== '' && $tglAwal > $tglAkhir) {
    [$tglAwal, $tglAkhir] = [$tglAkhir, $tglAwal];
}

$buildListUrl = static function (string $q, string $awal, string $akhir): string {
    $params = [];
    if ($awal !== '') {
        $params['tgl_awal'] = $awal;
    }
    if ($akhir !== '') {
        $params['tgl_akhir'] = $akhir;
    }
    if ($q !== '') {
        $params['q'] = $q;
    }
    return 'detail_transaksi.php' . (!empty($params) ? ('?' . http_build_query($params)) : '');
};

$flashOk = '';
$flashErr = '';
if (!empty($_SESSION['flash'])) {
    $flashOk = (string) $_SESSION['flash'];
    unset($_SESSION['flash']);
}

// Proses Hapus Detail Transaksi (khusus admin, aman dengan transaksi SQL + balikin stok)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hapus_detail') {
    $idDetailHapus = filter_input(INPUT_POST, 'id_detail', FILTER_VALIDATE_INT);
    $redirectId = filter_input(INPUT_POST, 'redirect_id', FILTER_VALIDATE_INT);
    $redirectQ = trim((string) ($_POST['redirect_q'] ?? ''));
    $redirectAwalRaw = trim((string) ($_POST['redirect_tgl_awal'] ?? ''));
    $redirectAkhirRaw = trim((string) ($_POST['redirect_tgl_akhir'] ?? ''));
    $redirectAwal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $redirectAwalRaw) ? $redirectAwalRaw : '';
    $redirectAkhir = preg_match('/^\d{4}-\d{2}-\d{2}$/', $redirectAkhirRaw) ? $redirectAkhirRaw : '';

    $targetUrl = ($redirectId && $redirectId > 0)
        ? ('detail_transaksi.php?id=' . $redirectId)
        : $buildListUrl($redirectQ, $redirectAwal, $redirectAkhir);

    if (!$isAdmin) {
        $_SESSION['flash_err'] = 'Hanya admin yang boleh menghapus detail transaksi.';
        header('Location: ' . $targetUrl);
        exit;
    }

    if (!$idDetailHapus || $idDetailHapus <= 0) {
        $_SESSION['flash_err'] = 'ID detail transaksi tidak valid.';
        header('Location: ' . $targetUrl);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $stmtCek = $pdo->prepare(
            'SELECT id_detail, id_transaksi, id_produk, jumlah
             FROM `detail_transaksi`
             WHERE id_detail = :id
             FOR UPDATE'
        );
        $stmtCek->execute(['id' => $idDetailHapus]);
        $rowDetail = $stmtCek->fetch();

        if (!$rowDetail) {
            throw new RuntimeException('Detail transaksi tidak ditemukan.');
        }

        $trxId = (int) $rowDetail['id_transaksi'];
        $prodId = (int) $rowDetail['id_produk'];
        $jml = (int) $rowDetail['jumlah'];

        // Kembalikan stok produk
        if ($prodId > 0 && $jml > 0) {
            $stmtStok = $pdo->prepare(
                'UPDATE `produk` SET stok = stok + :jml WHERE id_produk = :pid'
            );
            $stmtStok->execute(['jml' => $jml, 'pid' => $prodId]);
        }

        // Hapus baris detail_transaksi
        $stmtDel = $pdo->prepare('DELETE FROM `detail_transaksi` WHERE id_detail = :id');
        $stmtDel->execute(['id' => $idDetailHapus]);

        // Hitung ulang total transaksi dari sisa item
        $stmtSum = $pdo->prepare(
            'SELECT COALESCE(SUM(subtotal), 0) AS sisa_total, COUNT(*) AS sisa_item
             FROM `detail_transaksi`
             WHERE id_transaksi = :tid'
        );
        $stmtSum->execute(['tid' => $trxId]);
        $sisa = $stmtSum->fetch();
        $sisaItem = (int) ($sisa['sisa_item'] ?? 0);
        $sisaTotal = (float) ($sisa['sisa_total'] ?? 0);

        if ($sisaItem === 0) {
            $stmtDelTrx = $pdo->prepare('DELETE FROM `transaksi` WHERE id_transaksi = :tid');
            $stmtDelTrx->execute(['tid' => $trxId]);
            $targetUrl = $buildListUrl($redirectQ, $redirectAwal, $redirectAkhir);
            $_SESSION['flash'] = 'Item terakhir dihapus. Stok dikembalikan dan transaksi #' . $trxId . ' ikut dihapus.';
        } else {
            $stmtUpdTrx = $pdo->prepare(
                'UPDATE `transaksi` SET total = :total WHERE id_transaksi = :tid'
            );
            $stmtUpdTrx->execute(['total' => $sisaTotal, 'tid' => $trxId]);
            $_SESSION['flash'] = 'Detail #' . $idDetailHapus . ' dihapus, stok dikembalikan, dan total transaksi #' . $trxId . ' diperbarui.';
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_err'] = 'Gagal menghapus: ' . $e->getMessage();
    }

    header('Location: ' . $targetUrl);
    exit;
}

if (!empty($_SESSION['flash_err'])) {
    $flashErr = (string) $_SESSION['flash_err'];
    unset($_SESSION['flash_err']);
}

$pelangganExpr = "CASE
    WHEN t.id_pelanggan IS NULL OR p.id_pelanggan IS NULL OR TRIM(COALESCE(p.nama_pelanggan, '')) = ''
    THEN 'Pelanggan Umum'
    ELSE p.nama_pelanggan
END";

$waktuExpr = 'COALESCE(t.tanggal, d.created_at)';

$trx = null;
$details = [];
$totalTampil = 0.0;
$tglFmt = '-';

if ($idTrx && $idTrx > 0) {
    $stmtTrx = $pdo->prepare(
        "SELECT
            t.id_transaksi,
            t.id_user,
            t.id_pelanggan,
            t.tanggal,
            t.total,
            t.metode_pembayaran,
            t.bank_tujuan,
            t.no_ref,
            u.nama_user,
            {$pelangganExpr} AS nama_pelanggan,
            p.no_hp,
            p.alamat
         FROM `transaksi` t
         LEFT JOIN `user` u ON u.id_user = t.id_user
         LEFT JOIN `pelanggan` p ON p.id_pelanggan = t.id_pelanggan
         WHERE t.id_transaksi = :id
         LIMIT 1"
    );
    $stmtTrx->execute(['id' => $idTrx]);
    $trx = $stmtTrx->fetch();

    if (!$trx) {
        $_SESSION['flash'] = 'Data transaksi #' . $idTrx . ' tidak ditemukan.';
        header('Location: riwayat_transaksi.php');
        exit;
    }

    $stmtDetail = $pdo->prepare(
        "SELECT
            d.id_detail,
            d.id_transaksi,
            d.id_produk,
            d.jumlah,
            d.harga,
            d.subtotal,
            d.created_at,
            {$waktuExpr} AS waktu_transaksi,
            pr.nama_produk,
            {$pelangganExpr} AS nama_pelanggan
         FROM `detail_transaksi` d
         LEFT JOIN `transaksi` t ON t.id_transaksi = d.id_transaksi
         LEFT JOIN `pelanggan` p ON p.id_pelanggan = t.id_pelanggan
         LEFT JOIN `produk` pr ON pr.id_produk = d.id_produk
         WHERE d.id_transaksi = :id
         ORDER BY d.id_detail ASC"
    );
    $stmtDetail->execute(['id' => $idTrx]);
    $details = $stmtDetail->fetchAll();

    $hitungTotal = 0.0;
    foreach ($details as &$d) {
        $jml = (int) ($d['jumlah'] ?? 0);
        $hrg = (float) ($d['harga'] ?? 0);
        $sub = isset($d['subtotal']) && $d['subtotal'] !== null ? (float) $d['subtotal'] : ($jml * $hrg);
        $d['subtotal_hitung'] = $sub;
        $hitungTotal += $sub;
    }
    unset($d);

    $totalTampil = isset($trx['total']) && (float) $trx['total'] > 0
        ? (float) $trx['total']
        : $hitungTotal;

    $tglFmt = !empty($trx['tanggal'])
        ? date('d/m/Y H:i', strtotime((string) $trx['tanggal']))
        : '-';
} else {
    $baseSelect =
        "SELECT
            d.id_detail,
            d.id_transaksi,
            d.id_produk,
            d.jumlah,
            d.harga,
            d.subtotal,
            d.created_at,
            {$waktuExpr} AS waktu_transaksi,
            pr.nama_produk,
            {$pelangganExpr} AS nama_pelanggan
         FROM `detail_transaksi` d
         LEFT JOIN `transaksi` t ON t.id_transaksi = d.id_transaksi
         LEFT JOIN `pelanggan` p ON p.id_pelanggan = t.id_pelanggan
         LEFT JOIN `produk` pr ON pr.id_produk = d.id_produk";

    $where = [];
    $params = [];

    if ($tglAwal !== '' && $tglAkhir !== '') {
        $where[] = "DATE({$waktuExpr}) BETWEEN :tgl_awal AND :tgl_akhir";
        $params['tgl_awal'] = $tglAwal;
        $params['tgl_akhir'] = $tglAkhir;
    } elseif ($tglAwal !== '') {
        $where[] = "DATE({$waktuExpr}) >= :tgl_awal";
        $params['tgl_awal'] = $tglAwal;
    } elseif ($tglAkhir !== '') {
        $where[] = "DATE({$waktuExpr}) <= :tgl_akhir";
        $params['tgl_akhir'] = $tglAkhir;
    }

    if ($search !== '') {
        $where[] = "(CAST(d.id_detail AS CHAR) LIKE :q
            OR CAST(d.id_transaksi AS CHAR) LIKE :q
            OR pr.nama_produk LIKE :q
            OR ({$pelangganExpr}) LIKE :q)";
        $params['q'] = '%' . $search . '%';
    }

    $sqlList = $baseSelect
        . (!empty($where) ? (' WHERE ' . implode(' AND ', $where)) : '')
        . ' ORDER BY d.id_detail DESC';

    $stmt = $pdo->prepare($sqlList);
    $stmt->execute($params);
    $details = $stmt->fetchAll();

    foreach ($details as &$d) {
        $jml = (int) ($d['jumlah'] ?? 0);
        $hrg = (float) ($d['harga'] ?? 0);
        $sub = isset($d['subtotal']) && $d['subtotal'] !== null ? (float) $d['subtotal'] : ($jml * $hrg);
        $d['subtotal_hitung'] = $sub;
        $totalTampil += $sub;
    }
    unset($d);
}

$hasActiveFilter = ($search !== '' || $tglAwal !== '' || $tglAkhir !== '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $trx ? 'Detail Transaksi #' . (int) $trx['id_transaksi'] : 'Detail Transaksi' ?> - Adris Water</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; }
    body { background: #ffffff; color: #111111; min-height: 100vh; display: flex; }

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
    .nav-item.active a { background: #ffffff; color: #000000; font-weight: 700; }
    .nav-item svg { width: 22px; height: 22px; flex-shrink: 0; }
    .sidebar-bottom { margin-top: auto; padding-top: 32px; }

    .main-content { flex: 1; padding: 28px 40px 40px; min-width: 0; display: flex; flex-direction: column; }
    .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; }
    .header h1 { font-size: 32px; font-weight: 800; color: #000000; }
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
      width: 42px; height: 42px; background-color: #d9d9d9; border-radius: 50%;
      display: flex; align-items: center; justify-content: center; color: #000000;
      overflow: hidden; flex-shrink: 0; border: none; box-shadow: none;
    }
    .avatar img {
      width: 100%; height: 100%; object-fit: cover; display: block;
      border: none; box-shadow: none;
    }
    .user-info { display: flex; flex-direction: column; align-items: flex-start; gap: 3px; }
    .user-info .name { font-size: 13px; font-weight: 500; color: #111111; }
    .user-info .role-badge {
      background-color: #000000; color: #ffffff; font-size: 10px; font-weight: 500;
      padding: 2px 24px; border-radius: 12px; text-transform: capitalize;
    }

    .alert { padding: 11px 14px; border-radius: 8px; font-size: 13px; margin-bottom: 16px; }
    .alert-ok { background: #ecfdf5; border: 1px solid #86efac; color: #166534; }
    .alert-err { background: #fef2f2; border: 1px solid #fca5a5; color: #b91c1c; }

    .toolbar {
      display: flex; align-items: center; justify-content: space-between;
      gap: 12px; margin-bottom: 18px; flex-wrap: wrap;
    }
    .toolbar-left { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .btn-back {
      width: 36px; height: 36px; border-radius: 50%; background-color: #000000; color: #ffffff;
      text-decoration: none; display: inline-flex; align-items: center; justify-content: center;
    }
    .btn-outline {
      background: #ffffff; color: #111111; border: 1px solid #334155; border-radius: 10px;
      padding: 8px 16px; font-size: 13px; font-weight: 500; text-decoration: none;
    }
    .btn-print {
      background-color: #000000; color: #ffffff; border: none; border-radius: 8px;
      padding: 9px 18px; font-size: 13px; font-weight: 600; cursor: pointer;
    }

    .filter-form { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .date-range-box {
      display: inline-flex; align-items: center; gap: 6px;
      border: 1px solid #334155; border-radius: 10px; padding: 6px 10px; background: #ffffff;
    }
    .date-range-box input[type="date"] {
      border: none; font-size: 12.5px; color: #111111; background: transparent; outline: none;
    }
    .btn-filter {
      background: #0f172a; color: #ffffff; border: none; border-radius: 10px;
      padding: 9px 14px; font-size: 12.5px; font-weight: 600; cursor: pointer;
    }
    .search-box { position: relative; display: flex; align-items: center; gap: 8px; }
    .search-box svg { position: absolute; left: 14px; color: #334155; pointer-events: none; }
    .search-box input {
      width: 240px; padding: 9.5px 14px 9.5px 40px; border: 1px solid #334155;
      border-radius: 10px; font-size: 13.5px; outline: none; background: #ffffff;
    }
    .btn-reset {
      background: #edf2fb; color: #111111; border: 1px solid #94a3b8; border-radius: 10px;
      padding: 9px 12px; font-size: 12.5px; font-weight: 600; text-decoration: none;
    }

    .meta-card {
      background-color: #edf2fb; border: 1px solid #dce5f5; border-radius: 12px;
      padding: 18px 22px; margin-bottom: 20px;
      display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 16px;
    }
    .meta-label { font-size: 12px; color: #475569; margin-bottom: 4px; }
    .meta-val { font-size: 15px; font-weight: 700; color: #000000; }
    .meta-sub { font-size: 12.5px; color: #334155; margin-top: 2px; }

    /* Tabel melebar penuh hingga bawah halaman */
    .table-wrap { width: 100%; flex: 1; overflow-x: auto; background: #edf2fb; border-radius: 6px; }
    table.data-table { width: 100%; border-collapse: collapse; min-width: 820px; }
    table.data-table thead th {
      position: sticky; top: 0; z-index: 2;
      background-color: #8ab4f8; color: #111827; font-size: 13.5px; font-weight: 600;
      text-align: left; padding: 13px 14px; border-right: 1px solid #dbeafe; white-space: nowrap;
    }
    table.data-table thead th:last-child { border-right: none; text-align: center; }
    table.data-table tbody td {
      background-color: #edf2fb; color: #111111; font-size: 13.5px; padding: 14px 14px;
      border-bottom: 1px solid #dce5f5; border-right: 1px solid #ffffff; vertical-align: middle;
    }
    table.data-table tbody td.nowrap { white-space: nowrap; }
    table.data-table tbody td.num { text-align: right; white-space: nowrap; font-weight: 600; }
    table.data-table tbody td.col-aksi { text-align: center; border-right: none; white-space: nowrap; }
    .btn-del {
      background: #dc2626; color: #ffffff; border: none; border-radius: 7px;
      padding: 6px 12px; font-size: 12.5px; font-weight: 600; cursor: pointer;
    }
    .btn-del:hover { background: #b91c1c; }
    .total-row td { background-color: #dbeafe !important; font-weight: 800 !important; border-bottom: none; }
    .empty-row { text-align: center !important; color: #475569 !important; padding: 26px 18px !important; }

    @media print {
      .sidebar, .toolbar, .user-profile, .col-aksi, .btn-del { display: none !important; }
      .main-content { padding: 0; }
      .table-wrap { overflow: visible; }
    }
    @media (max-width: 768px) {
      body { flex-direction: column; }
      .sidebar { width: 100%; min-height: auto; padding: 16px; }
      .nav-item a { border-radius: 8px; }
      .main-content { padding: 20px; }
      .filter-form, .search-box, .search-box input { width: 100%; }
    }
  </style>
</head>
<body>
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
      <li class="nav-item active"><a href="transaksi.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M11 9h2V6h3V4h-3V1h-2v3H8v2h3v3zm-4 9c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2zm-9.83-3.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.86-7.01L19.42 4h-.01l-1.1 2-2.76 5H8.53l-.13-.27L6.16 6l-.95-2-.94-2H1v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.13 0-.25-.11-.25-.25z"/></svg>Transaksi</a></li>
      <li class="nav-item"><a href="laporan.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h2v8H3v-8zm4-4h2v12H7V9zm4-4h2v16h-2V5zm5.5 7A4.5 4.5 0 1 0 21 16.5H16.5V12zm1.5-1.5V15h4.5a4.5 4.5 0 0 0-4.5-4.5z"/></svg>Laporan</a></li>
    </ul>
    <div class="sidebar-bottom">
      <div class="menu-label">General</div>
      <ul class="nav-list">
        <li class="nav-item"><a href="settings.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M19.14 12.94c.04-.31.06-.63.06-.94s-.02-.63-.06-.94l2.03-1.58a.5.5 0 0 0 .12-.64l-1.92-3.32a.5.5 0 0 0-.6-.22l-2.39.96a7.02 7.02 0 0 0-1.63-.94l-.36-2.54A.49.49 0 0 0 13.9 2h-3.84a.49.49 0 0 0-.49.41l-.36 2.54c-.59.24-1.13.56-1.62.94l-2.39-.96a.5.5 0 0 0-.6.22L2.68 8.47a.5.5 0 0 0 .12.64l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94L2.8 14.15a.5.5 0 0 0-.12.64l1.92 3.32c.13.22.39.31.6.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.25.41.49.41h3.84c.24 0 .44-.17.49-.41l.36-2.54c.59-.24 1.13-.56 1.63-.94l2.39.96c.22.08.47 0 .6-.22l1.92-3.32a.5.5 0 0 0-.12-.64l-2.01-1.58zM12 15.5A3.5 3.5 0 1 1 15.5 12 3.5 3.5 0 0 1 12 15.5z"/></svg>Settings</a></li>
        <li class="nav-item"><a href="logout.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M17 7l-1.41 1.41L18.17 11H8v2h10.17l-2.58 2.58L17 17l5-5-5-5zM4 5h8V3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h8v-2H4V5z"/></svg>Logout</a></li>
      </ul>
    </div>
  </aside>

  <main class="main-content">
    <header class="header">
      <h1><?= $trx ? 'Detail Transaksi #' . (int) $trx['id_transaksi'] : 'Detail Transaksi' ?></h1>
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

    <?php if ($flashOk !== ''): ?><div class="alert alert-ok"><?= htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($flashErr !== ''): ?><div class="alert alert-err"><?= htmlspecialchars($flashErr, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <div class="toolbar">
      <div class="toolbar-left">
        <a href="transaksi.php" class="btn-back" title="Kembali" aria-label="Kembali">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
        </a>
        <?php if (!$trx): ?>
          <a href="transaksi.php" class="btn-outline">Transaksi</a>
        <?php else: ?>
          <button type="button" class="btn-print" onclick="window.print();">Cetak Rincian</button>
        <?php endif; ?>
      </div>

      <?php if (!$trx): ?>
        <form class="filter-form" id="searchForm" action="detail_transaksi.php" method="GET">
          <div class="date-range-box" title="Filter rentang tanggal transaksi">
            <input type="date" id="tglAwalInput" name="tgl_awal" value="<?= htmlspecialchars($tglAwal, ENT_QUOTES, 'UTF-8') ?>" aria-label="Tanggal awal">
            <span>-</span>
            <input type="date" id="tglAkhirInput" name="tgl_akhir" value="<?= htmlspecialchars($tglAkhir, ENT_QUOTES, 'UTF-8') ?>" aria-label="Tanggal akhir">
          </div>
          <div class="search-box">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input type="search" id="searchInput" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Cari detail / pelanggan / produk..." aria-label="Cari detail transaksi">
          </div>
          <button type="submit" class="btn-filter">Filter</button>
          <?php if ($hasActiveFilter): ?><a href="detail_transaksi.php" class="btn-reset">Reset</a><?php endif; ?>
        </form>
      <?php endif; ?>
    </div>

    <?php if ($trx): ?>
      <section class="meta-card">
        <div><div class="meta-label">Tanggal Transaksi</div><div class="meta-val"><?= htmlspecialchars($tglFmt, ENT_QUOTES, 'UTF-8') ?></div></div>
        <div><div class="meta-label">Kasir / User</div><div class="meta-val"><?= htmlspecialchars((string) ($trx['nama_user'] ?? ('ID ' . $trx['id_user'])), ENT_QUOTES, 'UTF-8') ?></div></div>
        <div>
          <div class="meta-label">Pelanggan</div>
          <div class="meta-val"><?= htmlspecialchars((string) ($trx['nama_pelanggan'] ?? 'Pelanggan Umum'), ENT_QUOTES, 'UTF-8') ?></div>
          <?php if (!empty($trx['no_hp']) || !empty($trx['alamat'])): ?>
            <div class="meta-sub"><?= htmlspecialchars((string) ($trx['no_hp'] ?? ''), ENT_QUOTES, 'UTF-8') ?><?= (!empty($trx['no_hp']) && !empty($trx['alamat'])) ? ' • ' : '' ?><?= htmlspecialchars((string) ($trx['alamat'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>
        </div>
        <div>
          <div class="meta-label">Metode Pembayaran</div>
          <div class="meta-val"><?= htmlspecialchars((string) ($trx['metode_pembayaran'] ?? 'TUNAI'), ENT_QUOTES, 'UTF-8') ?></div>
          <?php if (!empty($trx['bank_tujuan']) || !empty($trx['no_ref'])): ?>
            <div class="meta-sub"><?= htmlspecialchars((string) ($trx['bank_tujuan'] ?? ''), ENT_QUOTES, 'UTF-8') ?><?= (!empty($trx['bank_tujuan']) && !empty($trx['no_ref'])) ? ' • ' : '' ?><?= htmlspecialchars((string) ($trx['no_ref'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>

    <div class="table-wrap">
      <table class="data-table" id="detailTable">
        <thead>
          <tr>
            <?php if (!$trx): ?><th>id_detail</th><th>id_transaksi</th><?php endif; ?>
            <th>nama_pelanggan</th>
            <th>nama_produk</th>
            <th>jumlah</th>
            <th>harga</th>
            <?php if (!$trx): ?><th>waktu</th><?php endif; ?>
            <th>subtotal</th>
            <?php if ($isAdmin): ?><th class="col-aksi">aksi</th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($details)): ?>
            <tr class="empty-data-row">
              <td colspan="<?= ($trx ? 4 : 7) + ($isAdmin ? 1 : 0) ?>" class="empty-row">
                <?= $hasActiveFilter ? 'Detail transaksi tidak ditemukan pada filter ini.' : 'Belum ada data detail transaksi.' ?>
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($details as $d): ?>
              <?php
                $waktuRaw = (string) ($d['waktu_transaksi'] ?? '');
                $tglYmdRow = $waktuRaw !== '' ? date('Y-m-d', strtotime($waktuRaw)) : '';
              ?>
              <tr class="detail-row" data-subtotal="<?= (float) $d['subtotal_hitung'] ?>" data-date="<?= htmlspecialchars($tglYmdRow, ENT_QUOTES, 'UTF-8') ?>">
                <?php if (!$trx): ?>
                  <td class="nowrap"><?= (int) $d['id_detail'] ?></td>
                  <td class="nowrap"><a href="detail_transaksi.php?id=<?= (int) $d['id_transaksi'] ?>" style="color:#1d4ed8;font-weight:600;text-decoration:none;">#<?= (int) $d['id_transaksi'] ?></a></td>
                <?php endif; ?>
                <td><?= htmlspecialchars((string) ($d['nama_pelanggan'] ?? 'Pelanggan Umum'), ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars((string) ($d['nama_produk'] ?? 'Produk terhapus'), ENT_QUOTES, 'UTF-8') ?></td>
                <td class="nowrap"><?= (int) $d['jumlah'] ?></td>
                <td class="nowrap">Rp <?= number_format((float) $d['harga'], 0, ',', '.') ?></td>
                <?php if (!$trx): ?>
                  <td class="nowrap"><?= $waktuRaw !== '' ? htmlspecialchars(date('d/m/Y H:i', strtotime($waktuRaw)), ENT_QUOTES, 'UTF-8') : '-' ?></td>
                <?php endif; ?>
                <td class="num">Rp <?= number_format((float) $d['subtotal_hitung'], 0, ',', '.') ?></td>
                <?php if ($isAdmin): ?>
                  <td class="col-aksi">
                    <form method="POST" action="detail_transaksi.php" onsubmit="return confirm('Hapus item detail #<?= (int) $d['id_detail'] ?> dan kembalikan stok produk?');">
                      <input type="hidden" name="action" value="hapus_detail">
                      <input type="hidden" name="id_detail" value="<?= (int) $d['id_detail'] ?>">
                      <?php if ($trx): ?><input type="hidden" name="redirect_id" value="<?= (int) $trx['id_transaksi'] ?>"><?php endif; ?>
                      <?php if ($search !== ''): ?><input type="hidden" name="redirect_q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
                      <?php if ($tglAwal !== ''): ?><input type="hidden" name="redirect_tgl_awal" value="<?= htmlspecialchars($tglAwal, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
                      <?php if ($tglAkhir !== ''): ?><input type="hidden" name="redirect_tgl_akhir" value="<?= htmlspecialchars($tglAkhir, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
                      <button type="submit" class="btn-del">Hapus</button>
                    </form>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
            <tr class="total-row" id="totalRow">
              <td colspan="<?= $trx ? 3 : 6 ?>" style="text-align:right;"><?= $trx ? 'Total Transaksi' : 'Total Subtotal' ?></td>
              <td class="num" id="totalCell">Rp <?= number_format($totalTampil, 0, ',', '.') ?></td>
              <?php if ($isAdmin): ?><td class="col-aksi"></td><?php endif; ?>
            </tr>
          <?php endif; ?>
          <tr id="liveEmptyRow" style="display:none;">
            <td colspan="<?= ($trx ? 4 : 7) + ($isAdmin ? 1 : 0) ?>" class="empty-row">Detail transaksi tidak ditemukan pada filter ini.</td>
          </tr>
        </tbody>
      </table>
    </div>
  </main>

  <script>
    const searchInput = document.getElementById('searchInput');
    const tglAwalInput = document.getElementById('tglAwalInput');
    const tglAkhirInput = document.getElementById('tglAkhirInput');
    const detailRows = Array.from(document.querySelectorAll('.detail-row'));
    const totalCell = document.getElementById('totalCell');
    const totalRow = document.getElementById('totalRow');
    const liveEmptyRow = document.getElementById('liveEmptyRow');

    if (detailRows.length > 0) {
      const applyLiveFilter = () => {
        const q = (searchInput ? searchInput.value : '').trim().toLowerCase();
        const awal = tglAwalInput ? tglAwalInput.value : '';
        const akhir = tglAkhirInput ? tglAkhirInput.value : '';

        let visible = 0;
        let sum = 0;

        detailRows.forEach((row) => {
          const textMatch = q === '' || row.textContent.toLowerCase().includes(q);
          const rowDate = row.dataset.date || '';
          const dateMatch =
            (!awal || (rowDate !== '' && rowDate >= awal)) &&
            (!akhir || (rowDate !== '' && rowDate <= akhir));

          const show = textMatch && dateMatch;
          row.style.display = show ? '' : 'none';
          if (show) {
            visible += 1;
            sum += Number(row.dataset.subtotal || 0);
          }
        });

        if (totalCell) {
          totalCell.textContent = 'Rp ' + Math.round(sum).toLocaleString('id-ID');
        }
        if (totalRow) {
          totalRow.style.display = visible === 0 ? 'none' : '';
        }
        if (liveEmptyRow) {
          liveEmptyRow.style.display = visible === 0 ? '' : 'none';
        }
      };

      searchInput?.addEventListener('input', applyLiveFilter);
      tglAwalInput?.addEventListener('change', applyLiveFilter);
      tglAkhirInput?.addEventListener('change', applyLiveFilter);
    }
  </script>
</body>
</html>