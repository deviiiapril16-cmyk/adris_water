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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$today = date('Y-m-d');
$tglAwal = $_GET['tgl_awal'] ?? $today;
$tglAkhir = $_GET['tgl_akhir'] ?? $today;

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglAwal)) {
    $tglAwal = $today;
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglAkhir)) {
    $tglAkhir = $today;
}
if ($tglAwal > $tglAkhir) {
    [$tglAwal, $tglAkhir] = [$tglAkhir, $tglAwal];
}

$searchQ = trim((string) ($_GET['q'] ?? ''));
$export = ($_GET['export'] ?? '') === 'csv';

// Tangani aksi Edit & Hapus langsung di laporan.php (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    $action = (string) ($_POST['action'] ?? '');
    $idTrx = (int) ($_POST['id_transaksi'] ?? 0);

    $redirectUrl = 'laporan.php?tgl_awal=' . urlencode($tglAwal)
        . '&tgl_akhir=' . urlencode($tglAkhir)
        . ($searchQ !== '' ? '&q=' . urlencode($searchQ) : '');

    if (!hash_equals($csrfToken, $postedCsrf) || $idTrx <= 0) {
        $_SESSION['flash'] = 'Permintaan tidak valid atau sesi kedaluwarsa.';
        header('Location: ' . $redirectUrl);
        exit;
    }

    if (!$isAdmin) {
        $_SESSION['flash'] = 'Hanya admin yang boleh mengubah atau menghapus transaksi.';
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'delete') {
        try {
            $pdo->beginTransaction();

            // Kembalikan stok produk jika kolom stok tersedia
            $stmtDetail = $pdo->prepare('SELECT id_produk, jumlah FROM `detail_transaksi` WHERE id_transaksi = :id');
            $stmtDetail->execute(['id' => $idTrx]);
            $details = $stmtDetail->fetchAll();

            if (!empty($details)) {
                $stmtRestore = $pdo->prepare('UPDATE `produk` SET stok = COALESCE(stok, 0) + :jml WHERE id_produk = :pid');
                foreach ($details as $d) {
                    if (!empty($d['id_produk'])) {
                        $stmtRestore->execute([
                            'jml' => (int) ($d['jumlah'] ?? 0),
                            'pid' => (int) $d['id_produk'],
                        ]);
                    }
                }
            }

            $stmtDelDetail = $pdo->prepare('DELETE FROM `detail_transaksi` WHERE id_transaksi = :id');
            $stmtDelDetail->execute(['id' => $idTrx]);

            $stmtDelTrx = $pdo->prepare('DELETE FROM `transaksi` WHERE id_transaksi = :id');
            $stmtDelTrx->execute(['id' => $idTrx]);

            $pdo->commit();
            $_SESSION['flash'] = 'Transaksi #' . $idTrx . ' berhasil dihapus.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['flash'] = 'Gagal menghapus transaksi #' . $idTrx . ': ' . $e->getMessage();
        }

        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'update') {
        $tanggalInput = trim((string) ($_POST['tanggal'] ?? ''));
        $idPelangganRaw = trim((string) ($_POST['id_pelanggan'] ?? ''));
        $totalRaw = str_replace(['.', ','], ['', '.'], (string) ($_POST['total'] ?? '0'));
        $totalVal = is_numeric($totalRaw) ? (float) $totalRaw : -1.0;

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalInput) || $totalVal < 0) {
            $_SESSION['flash'] = 'Format tanggal atau total transaksi tidak valid.';
            header('Location: ' . $redirectUrl);
            exit;
        }

        $idPelanggan = ($idPelangganRaw !== '' && ctype_digit($idPelangganRaw)) ? (int) $idPelangganRaw : null;

        try {
            $stmtOld = $pdo->prepare('SELECT tanggal FROM `transaksi` WHERE id_transaksi = :id');
            $stmtOld->execute(['id' => $idTrx]);
            $oldTanggal = (string) ($stmtOld->fetchColumn() ?: '');

            if ($oldTanggal !== '' && substr($oldTanggal, 0, 10) === $tanggalInput) {
                $tanggalFinal = $oldTanggal;
            } else {
                $tanggalFinal = $tanggalInput . ' ' . date('H:i:s');
            }

            $stmtUpd = $pdo->prepare(
                'UPDATE `transaksi`
                 SET tanggal = :tanggal,
                     id_pelanggan = :id_pelanggan,
                     total = :total
                 WHERE id_transaksi = :id'
            );
            $stmtUpd->bindValue(':tanggal', $tanggalFinal, PDO::PARAM_STR);
            if ($idPelanggan === null) {
                $stmtUpd->bindValue(':id_pelanggan', null, PDO::PARAM_NULL);
            } else {
                $stmtUpd->bindValue(':id_pelanggan', $idPelanggan, PDO::PARAM_INT);
            }
            $stmtUpd->bindValue(':total', $totalVal);
            $stmtUpd->bindValue(':id', $idTrx, PDO::PARAM_INT);
            $stmtUpd->execute();

            $_SESSION['flash'] = 'Transaksi #' . $idTrx . ' berhasil diperbarui.';
        } catch (Throwable $e) {
            $_SESSION['flash'] = 'Gagal memperbarui transaksi #' . $idTrx . ': ' . $e->getMessage();
        }

        header('Location: ' . $redirectUrl);
        exit;
    }
}

// Daftar pelanggan untuk dropdown modal edit
$pelangganList = $pdo->query('SELECT id_pelanggan, nama_pelanggan FROM `pelanggan` ORDER BY nama_pelanggan ASC')->fetchAll();

// Ringkasan KPI dalam rentang tanggal
$stmtSummary = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_transaksi,
        COALESCE(SUM(total), 0) AS total_penghasilan,
        COUNT(DISTINCT id_pelanggan) AS total_pelanggan
     FROM `transaksi`
     WHERE DATE(tanggal) BETWEEN :tgl_awal AND :tgl_akhir'
);
$stmtSummary->execute([
    'tgl_awal'  => $tglAwal,
    'tgl_akhir' => $tglAkhir,
]);
$summary = $stmtSummary->fetch() ?: [
    'total_transaksi'   => 0,
    'total_penghasilan' => 0,
    'total_pelanggan'   => 0,
];

$stmtItems = $pdo->prepare(
    'SELECT COALESCE(SUM(d.jumlah), 0) AS produk_terjual
     FROM `detail_transaksi` d
     INNER JOIN `transaksi` t ON t.id_transaksi = d.id_transaksi
     WHERE DATE(t.tanggal) BETWEEN :tgl_awal AND :tgl_akhir'
);
$stmtItems->execute([
    'tgl_awal'  => $tglAwal,
    'tgl_akhir' => $tglAkhir,
]);
$produkTerjual = (int) ($stmtItems->fetchColumn() ?: 0);

// Daftar rincian transaksi (mendukung filter tanggal, id_transaksi, dan nama_pelanggan)
$pelangganNamaExpr = "CASE
    WHEN t.id_pelanggan IS NULL OR p.id_pelanggan IS NULL OR TRIM(COALESCE(p.nama_pelanggan, '')) = ''
    THEN 'Pelanggan Umum'
    ELSE p.nama_pelanggan
END";

$sqlList =
    "SELECT
        t.id_transaksi,
        t.tanggal,
        t.id_pelanggan,
        t.total,
        {$pelangganNamaExpr} AS nama_pelanggan
     FROM `transaksi` t
     LEFT JOIN `pelanggan` p ON p.id_pelanggan = t.id_pelanggan
     WHERE DATE(t.tanggal) BETWEEN :tgl_awal AND :tgl_akhir";

$paramsList = [
    'tgl_awal'  => $tglAwal,
    'tgl_akhir' => $tglAkhir,
];

if ($searchQ !== '') {
    $likeQ = '%' . $searchQ . '%';
    $sqlList .= " AND (
        CAST(t.id_transaksi AS CHAR) LIKE :q1
        OR ({$pelangganNamaExpr}) LIKE :q2
        OR DATE_FORMAT(t.tanggal, '%d/%m/%Y') LIKE :q3
        OR DATE(t.tanggal) LIKE :q4
    )";
    $paramsList['q1'] = $likeQ;
    $paramsList['q2'] = $likeQ;
    $paramsList['q3'] = $likeQ;
    $paramsList['q4'] = $likeQ;
}

$sqlList .= ' ORDER BY t.id_transaksi DESC';

$stmtList = $pdo->prepare($sqlList);
$stmtList->execute($paramsList);
$rows = $stmtList->fetchAll();

$totalKeseluruhan = 0.0;
foreach ($rows as $r) {
    $totalKeseluruhan += (float) ($r['total'] ?? 0);
}

// Ekspor CSV jika tombol Ekspor diklik
if ($export) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="laporan_penjualan_' . $tglAwal . '_' . $tglAkhir . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['no', 'tanggal', 'id_transaksi', 'nama_pelanggan', 'total']);
    foreach ($rows as $idx => $r) {
        fputcsv($out, [
            $idx + 1,
            !empty($r['tanggal']) ? date('d/m/Y', strtotime((string) $r['tanggal'])) : '-',
            (int) $r['id_transaksi'],
            (string) ($r['nama_pelanggan'] ?? 'Pelanggan Umum'),
            (float) $r['total'],
        ]);
    }
    fputcsv($out, ['', '', '', 'Total Keseluruhan', $totalKeseluruhan]);
    fclose($out);
    exit;
}

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

$rangeLabel = date('d/m/Y', strtotime($tglAwal)) . ' - ' . date('d/m/Y', strtotime($tglAkhir));
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Laporan Penjualan - Adris Water</title>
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
    .main-content { flex: 1; padding: 28px 40px 40px; min-width: 0; display: flex; flex-direction: column; }
    .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px; }
    .header h1 { font-size: 32px; font-weight: 800; color: #000000; line-height: 1.15; }
    .print-brand-sub { display: none; }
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
      overflow: hidden; flex-shrink: 0;
    }
    .avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .user-info { display: flex; flex-direction: column; align-items: flex-start; gap: 3px; }
    .user-info .name { font-size: 13px; font-weight: 500; color: #111111; }
    .user-info .role-badge {
      background-color: #000000; color: #ffffff; font-size: 10px; font-weight: 500;
      padding: 2px 24px; border-radius: 12px; text-transform: capitalize;
    }

    .section-top {
      display: flex; justify-content: space-between; align-items: center;
      gap: 14px; margin-bottom: 20px; flex-wrap: wrap;
    }
    .section-top h2 { font-size: 20px; font-weight: 700; color: #000000; }

    .filter-form { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .date-range-box {
      display: inline-flex; align-items: center; gap: 8px;
      border: 1px solid #334155; border-radius: 10px; padding: 6px 12px; background: #fff;
    }
    .date-range-box input[type="date"] {
      border: none; font-size: 12.5px; color: #111111; background: transparent; outline: none;
    }
    .btn-pill {
      display: inline-flex; align-items: center; gap: 8px;
      background-color: #ffffff; color: #111111; border: 1px solid #334155;
      border-radius: 10px; padding: 9px 16px; font-size: 13px; font-weight: 600;
      text-decoration: none; cursor: pointer;
    }
    .btn-pill:hover { background-color: #f1f5f9; }

    .stats-grid {
      display: grid; grid-template-columns: repeat(4, 1fr); gap: 18px; margin-bottom: 30px;
    }
    .stat-card {
      background-color: #ffffff; border-radius: 16px; padding: 24px 16px;
      display: flex; flex-direction: column; align-items: center; text-align: center;
      border: 1.5px solid #e5e7eb;
    }
    .stat-card.purple { border-color: #7c67ff; }
    .stat-card.red    { border-color: #ff5c5c; }
    .stat-card.green  { border-color: #4ee466; }
    .stat-card.yellow { border-color: #ffe047; }
    .stat-card svg { width: 46px; height: 46px; color: #000000; margin-bottom: 12px; }
    .stat-title { font-size: 13.5px; color: #111111; margin-bottom: 6px; }
    .stat-value { font-size: 16px; font-weight: 800; color: #000000; }

    .print-summary { display: none; }

    .flash {
      background-color: #ecfdf5; border: 1px solid #86efac; color: #166534;
      padding: 10px 14px; border-radius: 8px; font-size: 13px; margin-bottom: 16px;
    }

    .table-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .search-box { position: relative; display: flex; align-items: center; }
    .search-box svg { position: absolute; left: 12px; color: #334155; pointer-events: none; }
    .search-box input {
      width: 260px; padding: 9px 12px 9px 36px; border: 1px solid #334155;
      border-radius: 10px; font-size: 13px; outline: none;
    }

    .table-wrap { width: 100%; overflow-x: auto; background: #edf2fb; border-radius: 6px; }
    table.data-table { width: 100%; border-collapse: collapse; min-width: 680px; }
    table.data-table thead th {
      position: sticky; top: 0; z-index: 2;
      background-color: #8ab4f8; color: #111827; font-size: 14px; font-weight: 500;
      text-align: left; padding: 13px 16px; border-right: 1px solid #dbeafe; white-space: nowrap;
    }
    table.data-table thead th:last-child { border-right: none; text-align: center; }
    table.data-table tbody td {
      background-color: #edf2fb; color: #111111; font-size: 14px; padding: 14px 16px;
      border-bottom: 1px solid #dce5f5; border-right: 1px solid #ffffff;
    }
    table.data-table tbody td.num { text-align: right; font-weight: 600; white-space: nowrap; }
    table.data-table tbody td:last-child { border-right: none; text-align: center; white-space: nowrap; }
    table.data-table tbody tr.total-row td {
      background-color: #dbeafe; font-weight: 800; border-bottom: none;
    }
    .action-links { display: inline-flex; align-items: center; gap: 10px; }
    .btn-icon {
      background: transparent; border: none; padding: 2px; cursor: pointer;
      display: inline-flex; align-items: center; text-decoration: none;
    }
    .icon-edit { color: #111111; }
    .icon-delete { color: #e11d48; }
    .empty-row { text-align: center !important; color: #475569 !important; padding: 26px 16px !important; }

    /* ================= MODAL EDIT ================= */
    .modal-backdrop {
      display: none; position: fixed; inset: 0; z-index: 50;
      background: rgba(15, 23, 42, 0.45); align-items: center; justify-content: center; padding: 16px;
    }
    .modal-backdrop.open { display: flex; }
    .modal-card {
      width: 100%; max-width: 420px; background: #ffffff; border-radius: 14px;
      padding: 22px 24px; border: 1px solid #cbd5e1; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.18);
    }
    .modal-card h3 { font-size: 18px; font-weight: 800; margin-bottom: 14px; color: #0f172a; }
    .form-group { display: flex; flex-direction: column; gap: 6px; margin-bottom: 12px; }
    .form-group label { font-size: 12.5px; font-weight: 600; color: #334155; }
    .form-group input, .form-group select {
      border: 1px solid #64748b; border-radius: 8px; padding: 9px 12px; font-size: 13.5px; outline: none;
    }
    .modal-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 16px; }
    .btn-primary {
      background: #0f172a; color: #ffffff; border: none; border-radius: 8px;
      padding: 9px 16px; font-size: 13px; font-weight: 600; cursor: pointer;
    }

    @media print {
      @page { margin: 12mm; }
      .sidebar, .filter-form, .table-actions, .user-profile, .stats-grid, .col-aksi, .modal-backdrop { display: none !important; }
      .main-content { padding: 0; }
      .header { margin-bottom: 12px; }
      .header h1 { font-size: 24px; }
      .print-brand-sub { display: block; font-size: 13px; font-weight: 700; color: #334155; margin-top: 2px; }
      .print-summary {
        display: block; font-size: 13px; line-height: 1.75;
        margin: 8px 0 18px; padding-bottom: 10px; border-bottom: 1px solid #334155;
      }
      .table-wrap { overflow: visible; background: transparent; }
      table.data-table thead th { background-color: #e2e8f0 !important; color: #000 !important; }
      table.data-table tbody td { background-color: #fff !important; }
      table.data-table tbody tr.total-row td { background-color: #f1f5f9 !important; }
    }
    @media (max-width: 1024px) { .stats-grid { grid-template-columns: repeat(2, 1fr); } }
    @media (max-width: 768px) {
      body { flex-direction: column; }
      .sidebar { width: 100%; min-height: auto; padding: 16px; }
      .nav-item a { border-radius: 8px; }
      .main-content { padding: 20px; }
      .stats-grid { grid-template-columns: 1fr; }
      .search-box, .search-box input { width: 100%; }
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
      <li class="nav-item active"><a href="laporan.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h2v8H3v-8zm4-4h2v12H7V9zm4-4h2v16h-2V5zm5.5 7A4.5 4.5 0 1 0 21 16.5H16.5V12zm1.5-1.5V15h4.5a4.5 4.5 0 0 0-4.5-4.5z"/></svg>Laporan</a></li>
    </ul>
    <div class="sidebar-bottom">
      <div class="menu-label">General</div>
      <ul class="nav-list">
        <li class="nav-item"><a href="settings.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M19.14 12.94c.04-.31.06-.63.06-.94s-.02-.63-.06-.94l2.03-1.58a.5.5 0 0 0 .12-.64l-1.92-3.32a.5.5 0 0 0-.6-.22l-2.39.96a7.02 7.02 0 0 0-1.63-.94l-.36-2.54A.49.49 0 0 0 13.9 2h-3.84a.49.49 0 0 0-.49.41l-.36 2.54c-.59.24-1.13.56-1.62.94l-2.39-.96a.5.5 0 0 0-.6.22L2.68 8.47a.5.5 0 0 0 .12.64l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94L2.8 14.15a.5.5 0 0 0-.12.64l1.92 3.32c.13.22.39.31.6.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.25.41.49.41h3.84c.24 0 .44-.17.49-.41l.36-2.54c.59-.24 1.13-.56 1.63-.94l2.39.96c.22.08.47 0 .6-.22l1.92-3.32a.5.5 0 0 0-.12-.64l-2.01-1.58zM12 15.5A3.5 3.5 0 1 1 15.5 12 3.5 3.5 0 0 1 12 15.5z"/></svg>Settings</a></li>
        <li class="nav-item"><a href="logout.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M17 7l-1.41 1.41L18.17 11H8v2h10.17l-2.58 2.58L17 17l5-5-5-5zM4 5h8V3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h8v-2H4V5z"/></svg>Logout</a></li>
      </ul>
    </div>
  </aside>

  <!-- ================= MAIN CONTENT ================= -->
  <main class="main-content">
    <header class="header">
      <div>
        <h1>Laporan Penjualan</h1>
        <div class="print-brand-sub">Adris Water</div>
      </div>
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

    <?php if ($flash !== ''): ?><div class="flash"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <div class="section-top">
      <h2>Rincian Penjualan</h2>
      <form class="filter-form" method="GET" action="laporan.php">
        <?php if ($searchQ !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
        <div class="date-range-box" title="Periode: <?= htmlspecialchars($rangeLabel, ENT_QUOTES, 'UTF-8') ?>">
          <input type="date" name="tgl_awal" value="<?= htmlspecialchars($tglAwal, ENT_QUOTES, 'UTF-8') ?>" aria-label="Tanggal awal">
          <span>-</span>
          <input type="date" name="tgl_akhir" value="<?= htmlspecialchars($tglAkhir, ENT_QUOTES, 'UTF-8') ?>" aria-label="Tanggal akhir">
        </div>
        <button type="submit" class="btn-pill">&#8635; Tampilkan</button>
      </form>
    </div>

    <section class="stats-grid">
      <div class="stat-card purple">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M11 9h2V6h3V4h-3V1h-2v3H8v2h3v3zm-4 9c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2zm-9.83-3.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.86-7.01L19.42 4h-.01l-1.1 2-2.76 5H8.53l-.13-.27L6.16 6l-.95-2-.94-2H1v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.13 0-.25-.11-.25-.25z"/></svg>
        <div class="stat-title">Total Transaksi</div>
        <div class="stat-value"><?= (int) $summary['total_transaksi'] ?></div>
      </div>
      <div class="stat-card red">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2L4 6.5v11L12 22l8-4.5v-11L12 2zm0 2.3L17.6 7.5 12 10.7 6.4 7.5 12 4.3zM6 9.3l5 2.8v6.2l-5-2.8V9.3zm12 6.2l-5 2.8v-6.2l5-2.8v6.2z"/></svg>
        <div class="stat-title">Produk Terjual</div>
        <div class="stat-value"><?= $produkTerjual ?> items</div>
      </div>
      <div class="stat-card green">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
        <div class="stat-title">Pelanggan</div>
        <div class="stat-value"><?= (int) $summary['total_pelanggan'] ?> orang</div>
      </div>
      <div class="stat-card yellow">
        <svg viewBox="0 0 24 24" fill="currentColor"><ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 10c0 1.66 3.13 3 7 3s7-1.34 7-3v3c0 1.66-3.13 3-7 3s-7-1.34-7-3v-3zm0 6c0 1.66 3.13 3 7 3s7-1.34 7-3v3c0 1.66-3.13 3-7 3s-7-1.34-7-3v-3z"/></svg>
        <div class="stat-title">Penghasilan</div>
        <div class="stat-value"><?= number_format((float) $summary['total_penghasilan'], 0, ',', '.') ?></div>
      </div>
    </section>

    <div class="print-summary">
      <div>Periode: <strong><?= htmlspecialchars($rangeLabel, ENT_QUOTES, 'UTF-8') ?></strong></div>
      <div>Total transaksi: <strong><?= (int) $summary['total_transaksi'] ?></strong></div>
      <div>Produk terjual: <strong><?= $produkTerjual ?> items</strong></div>
      <div>Pelanggan: <strong><?= (int) $summary['total_pelanggan'] ?> orang</strong></div>
      <div>Total penghasilan: <strong>Rp <?= number_format((float) $summary['total_penghasilan'], 0, ',', '.') ?></strong></div>
    </div>

    <div class="section-top">
      <h2>Rincian Transaksi</h2>
      <div class="table-actions">
        <form class="search-box" id="liveSearchForm" method="GET" action="laporan.php">
          <input type="hidden" name="tgl_awal" value="<?= htmlspecialchars($tglAwal, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="tgl_akhir" value="<?= htmlspecialchars($tglAkhir, ENT_QUOTES, 'UTF-8') ?>">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="search" id="liveSearchInput" name="q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>" placeholder="Cari tanggal / id / pelanggan..." aria-label="Cari tanggal, id_transaksi, atau nama pelanggan">
        </form>
        <a id="exportCsvLink" href="laporan.php?tgl_awal=<?= urlencode($tglAwal) ?>&tgl_akhir=<?= urlencode($tglAkhir) ?>&q=<?= urlencode($searchQ) ?>&export=csv" class="btn-pill">&#8681; Ekspor</a>
        <button type="button" class="btn-pill" onclick="window.print();">&#128424; Cetak</button>
      </div>
    </div>

    <div class="table-wrap">
      <table class="data-table" id="laporanTable">
        <thead>
          <tr>
            <th>no</th>
            <th>tanggal</th>
            <th>id_transaksi</th>
            <th>nama_pelanggan</th>
            <th>total</th>
            <th class="col-aksi">aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($rows)): ?>
            <tr class="empty-server-row"><td colspan="6" class="empty-row">Tidak ada transaksi pada kriteria ini.</td></tr>
          <?php else: ?>
            <?php foreach ($rows as $i => $r): ?>
              <?php
                $idTrx = (int) $r['id_transaksi'];
                $tglYmd = !empty($r['tanggal']) ? date('Y-m-d', strtotime((string) $r['tanggal'])) : $today;
                $idPlg = $r['id_pelanggan'] !== null ? (string) (int) $r['id_pelanggan'] : '';
                $totalNum = (float) ($r['total'] ?? 0);
              ?>
              <tr class="report-row" data-total="<?= $totalNum ?>">
                <td class="row-no"><?= $i + 1 ?></td>
                <td><?= !empty($r['tanggal']) ? htmlspecialchars(date('d/m/Y', strtotime((string) $r['tanggal'])), ENT_QUOTES, 'UTF-8') : '-' ?></td>
                <td><a href="detail_transaksi.php?id=<?= $idTrx ?>" style="color:#0f172a;font-weight:600;text-decoration:none;"><?= $idTrx ?></a></td>
                <td><?= htmlspecialchars((string) ($r['nama_pelanggan'] ?? 'Pelanggan Umum'), ENT_QUOTES, 'UTF-8') ?></td>
                <td class="num">Rp <?= number_format($totalNum, 0, ',', '.') ?></td>
                <td class="col-aksi">
                  <div class="action-links">
                    <?php if ($isAdmin): ?>
                      <button
                        type="button"
                        class="btn-icon icon-edit"
                        title="Edit transaksi"
                        onclick="openEditModal(<?= $idTrx ?>, '<?= htmlspecialchars($tglYmd, ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($idPlg, ENT_QUOTES, 'UTF-8') ?>', <?= $totalNum ?>)"
                      >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                      </button>
                      <form method="POST" action="laporan.php?tgl_awal=<?= urlencode($tglAwal) ?>&tgl_akhir=<?= urlencode($tglAkhir) ?>&q=<?= urlencode($searchQ) ?>" style="display:inline;" onsubmit="return confirm('Yakin ingin menghapus transaksi #<?= $idTrx ?>? Stok produk akan dikembalikan.');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id_transaksi" value="<?= $idTrx ?>">
                        <button type="submit" class="btn-icon icon-delete" title="Hapus transaksi">
                          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        </button>
                      </form>
                    <?php else: ?>
                      <span style="color:#64748b;font-size:12px;">-</span>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr class="total-row" id="totalRow">
              <td colspan="4" style="text-align:right;">Total Keseluruhan</td>
              <td class="num" id="totalCell">Rp <?= number_format($totalKeseluruhan, 0, ',', '.') ?></td>
              <td class="col-aksi"></td>
            </tr>
          <?php endif; ?>
          <tr id="liveEmptyRow" style="display:none;">
            <td colspan="6" class="empty-row">Tidak ada transaksi pada kriteria ini.</td>
          </tr>
        </tbody>
      </table>
    </div>
  </main>

  <!-- ================= MODAL EDIT TRANSAKSI ================= -->
  <div class="modal-backdrop" id="editModal" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
    <div class="modal-card">
      <h3 id="editModalTitle">Edit Transaksi</h3>
      <form method="POST" action="laporan.php?tgl_awal=<?= urlencode($tglAwal) ?>&tgl_akhir=<?= urlencode($tglAkhir) ?>&q=<?= urlencode($searchQ) ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="id_transaksi" id="editIdTrx" value="">

        <div class="form-group">
          <label for="editTanggal">Tanggal</label>
          <input type="date" name="tanggal" id="editTanggal" required>
        </div>

        <div class="form-group">
          <label for="editPelanggan">Pelanggan</label>
          <select name="id_pelanggan" id="editPelanggan">
            <option value="">Pelanggan Umum</option>
            <?php foreach ($pelangganList as $plg): ?>
              <option value="<?= (int) $plg['id_pelanggan'] ?>">
                <?= htmlspecialchars((string) $plg['nama_pelanggan'], ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label for="editTotal">Total (Rp)</label>
          <input type="number" name="total" id="editTotal" min="0" step="any" required>
        </div>

        <div class="modal-actions">
          <button type="button" class="btn-pill" onclick="closeEditModal()">Batal</button>
          <button type="submit" class="btn-primary">Simpan</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    const editModal = document.getElementById('editModal');

    function openEditModal(idTrx, tglYmd, idPlg, totalNum) {
      document.getElementById('editModalTitle').textContent = 'Edit Transaksi #' + idTrx;
      document.getElementById('editIdTrx').value = String(idTrx);
      document.getElementById('editTanggal').value = tglYmd;
      document.getElementById('editPelanggan').value = idPlg || '';
      document.getElementById('editTotal').value = String(totalNum);
      editModal?.classList.add('open');
    }

    function closeEditModal() {
      editModal?.classList.remove('open');
    }

    editModal?.addEventListener('click', (e) => {
      if (e.target === editModal) closeEditModal();
    });

    const liveSearchInput = document.getElementById('liveSearchInput');
    const reportRows = Array.from(document.querySelectorAll('.report-row'));
    const totalCell = document.getElementById('totalCell');
    const totalRow = document.getElementById('totalRow');
    const liveEmptyRow = document.getElementById('liveEmptyRow');
    const exportCsvLink = document.getElementById('exportCsvLink');

    if (reportRows.length > 0 && liveSearchInput) {
      liveSearchInput.addEventListener('input', () => {
        const q = liveSearchInput.value.trim().toLowerCase();
        let visible = 0;
        let sum = 0;

        reportRows.forEach((row, idx) => {
          const match = q === '' || row.textContent.toLowerCase().includes(q);
          row.style.display = match ? '' : 'none';
          if (match) {
            visible += 1;
            const noCell = row.querySelector('.row-no');
            if (noCell) noCell.textContent = String(visible);
            sum += Number(row.dataset.total || 0);
          } else {
            const noCell = row.querySelector('.row-no');
            if (noCell) noCell.textContent = String(idx + 1);
          }
        });

        if (totalCell) totalCell.textContent = 'Rp ' + Math.round(sum).toLocaleString('id-ID');
        if (totalRow) totalRow.style.display = visible === 0 ? 'none' : '';
        if (liveEmptyRow) liveEmptyRow.style.display = visible === 0 ? '' : 'none';

        if (exportCsvLink) {
          const url = new URL(exportCsvLink.href, window.location.origin);
          if (liveSearchInput.value.trim() !== '') {
            url.searchParams.set('q', liveSearchInput.value.trim());
          } else {
            url.searchParams.delete('q');
          }
          exportCsvLink.href = url.toString();
        }
      });
    }
  </script>
</body>
</html>