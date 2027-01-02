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
$idUser = (int) ($currentUser['id_user'] ?? $currentUser['id'] ?? 0);
if ($idUser <= 0) {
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
    $sqlUser = $hasFotoProfilCol
        ? 'SELECT id_user, nama_user, role, foto_profil FROM `user` WHERE id_user = :id LIMIT 1'
        : 'SELECT id_user, nama_user, role FROM `user` WHERE id_user = :id LIMIT 1';
    $stmtUser = $pdo->prepare($sqlUser);
    $stmtUser->execute(['id' => $idUser]);
    $dbUser = $stmtUser->fetch();

    if (!$dbUser) {
        $redirectLogin();
    }

    $namaRaw = (string) ($dbUser['nama_user'] ?? $namaRaw);
    $roleRaw = (string) ($dbUser['role'] ?? $roleRaw);
    if ($hasFotoProfilCol) {
        $fotoProfilRaw = (string) ($dbUser['foto_profil'] ?? '');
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

// Ambil daftar tanggal transaksi terbaru untuk referensi
$tglRows = $pdo->query(
    'SELECT DISTINCT DATE(tanggal) AS tgl
     FROM `transaksi`
     WHERE tanggal IS NOT NULL
     ORDER BY tgl DESC
     LIMIT 30'
)->fetchAll(PDO::FETCH_COLUMN);

$today = date('Y-m-d');
$lastTrxTgl = (string) ($pdo->query(
    'SELECT DATE(tanggal) FROM `transaksi` WHERE tanggal IS NOT NULL ORDER BY tanggal DESC LIMIT 1'
)->fetchColumn() ?: $today);

$selectedTgl = $_GET['tgl'] ?? $lastTrxTgl;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedTgl)) {
    $selectedTgl = $lastTrxTgl;
}

$daysRange = (int) ($_GET['days'] ?? 7);
if (!in_array($daysRange, [7, 30], true)) {
    $daysRange = 7;
}

// 1. Statistik kartu pada tanggal terpilih
$stmtStat = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_transaksi,
        COALESCE(SUM(total), 0) AS total_penghasilan,
        COUNT(DISTINCT id_pelanggan) AS total_pelanggan
     FROM `transaksi`
     WHERE DATE(tanggal) = :tgl'
);
$stmtStat->execute(['tgl' => $selectedTgl]);
$stat = $stmtStat->fetch() ?: [
    'total_transaksi'   => 0,
    'total_penghasilan' => 0,
    'total_pelanggan'   => 0,
];

$stmtItems = $pdo->prepare(
    'SELECT COALESCE(SUM(d.jumlah), 0)
     FROM `detail_transaksi` d
     INNER JOIN `transaksi` t ON t.id_transaksi = d.id_transaksi
     WHERE DATE(t.tanggal) = :tgl'
);
$stmtItems->execute(['tgl' => $selectedTgl]);
$produkTerjual = (int) ($stmtItems->fetchColumn() ?: 0);

// 2. Grafik garis penjualan (7 atau 30 hari berakhir di $selectedTgl)
$startDate = date('Y-m-d', strtotime($selectedTgl . ' -' . ($daysRange - 1) . ' days'));
$stmtSeries = $pdo->prepare(
    'SELECT DATE(tanggal) AS tgl, COALESCE(SUM(total), 0) AS omzet
     FROM `transaksi`
     WHERE DATE(tanggal) BETWEEN :start_tgl AND :end_tgl
     GROUP BY DATE(tanggal)
     ORDER BY tgl ASC'
);
$stmtSeries->execute([
    'start_tgl' => $startDate,
    'end_tgl'   => $selectedTgl,
]);
$seriesMap = [];
foreach ($stmtSeries->fetchAll() as $row) {
    $seriesMap[(string) $row['tgl']] = (float) $row['omzet'];
}

$hariIndo = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
$pointsData = [];
$maxOmzet = 0.0;
for ($i = 0; $i < $daysRange; $i++) {
    $d = date('Y-m-d', strtotime($startDate . ' +' . $i . ' days'));
    $val = $seriesMap[$d] ?? 0.0;
    if ($val > $maxOmzet) {
        $maxOmzet = $val;
    }
    $label = $daysRange === 7
        ? $hariIndo[(int) date('w', strtotime($d))]
        : date('d/m', strtotime($d));
    $pointsData[] = [
        'date'  => $d,
        'label' => $label,
        'value' => $val,
    ];
}

// Skala Y (kelipatan 1.000.000 agar rapi)
$yMax = max(4000000.0, ceil($maxOmzet / 1000000.0) * 1000000.0);
$svgPoints = [];
$plotLeft = 55;
$plotRight = 535;
$plotTop = 30;
$plotBottom = 230;
$plotW = $plotRight - $plotLeft;
$plotH = $plotBottom - $plotTop;
$countPts = count($pointsData);

foreach ($pointsData as $idx => $pt) {
    $x = $countPts > 1
        ? $plotLeft + ($idx * ($plotW / ($countPts - 1)))
        : ($plotLeft + $plotW / 2);
    $ratio = $yMax > 0 ? ($pt['value'] / $yMax) : 0;
    $y = $plotBottom - ($ratio * $plotH);
    $svgPoints[] = [
        'x'     => round($x, 1),
        'y'     => round($y, 1),
        'label' => $pt['label'],
        'value' => $pt['value'],
        'date'  => $pt['date'],
    ];
}
$polylineStr = implode(' ', array_map(fn($p) => $p['x'] . ',' . $p['y'], $svgPoints));

// 3. Proporsi donut produk & target mingguan (7 hari terakhir)
$weekStart = date('Y-m-d', strtotime($selectedTgl . ' -6 days'));
$stmtDonut = $pdo->prepare(
    'SELECT
        COALESCE(pr.nama_produk, \'Produk Lain\') AS nama_produk,
        COALESCE(SUM(COALESCE(d.subtotal, d.jumlah * d.harga)), 0) AS total_produk
     FROM `detail_transaksi` d
     INNER JOIN `transaksi` t ON t.id_transaksi = d.id_transaksi
     LEFT JOIN `produk` pr ON pr.id_produk = d.id_produk
     WHERE DATE(t.tanggal) BETWEEN :week_start AND :end_tgl
     GROUP BY d.id_produk, pr.nama_produk
     ORDER BY total_produk DESC
     LIMIT 5'
);
$stmtDonut->execute([
    'week_start' => $weekStart,
    'end_tgl'    => $selectedTgl,
]);
$donutRows = $stmtDonut->fetchAll();

$donutTotal = 0.0;
foreach ($donutRows as $dr) {
    $donutTotal += (float) $dr['total_produk'];
}

$targetMingguan = 16500000.0;
$targetPct = $targetMingguan > 0 ? min(100, round(($donutTotal / $targetMingguan) * 100)) : 0;

$formatJt = static function (float $val): string {
    if ($val >= 1000000) {
        return 'Rp ' . number_format($val / 1000000, 1, ',', '.') . ' jt';
    }
    return 'Rp ' . number_format($val, 0, ',', '.');
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Dashboard - Adris Water</title>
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
      padding: 28px 36px 36px;
      background-color: #ffffff;
      overflow-x: auto;
    }

    .header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 22px;
    }

    .header h1 {
      font-size: 28px;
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
      width: 42px; height: 42px; background-color: #d9d9d9; border-radius: 50%;
      display: flex; align-items: center; justify-content: center; color: #000000;
      overflow: hidden; flex-shrink: 0; border: none; box-shadow: none;
    }
    .avatar img {
      width: 100%; height: 100%; object-fit: cover; display: block;
      border: none; box-shadow: none;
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
      padding: 2px 20px;
      border-radius: 12px;
      text-transform: capitalize;
    }

    .filter-select {
      appearance: none;
      -webkit-appearance: none;
      background-color: #000000;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      padding: 8px 38px 8px 16px;
      font-size: 13px;
      font-weight: 500;
      cursor: pointer;
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");
      background-repeat: no-repeat;
      background-position: right 14px center;
      outline: none;
    }

    .date-filter {
      margin-bottom: 18px;
      display: flex;
      gap: 10px;
      align-items: center;
      flex-wrap: wrap;
    }

    .date-picker-dark {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      background-color: #000000;
      color: #ffffff;
      border-radius: 8px;
      padding: 6px 10px 6px 14px;
    }

    .date-input-dark {
      background: transparent;
      color: #ffffff;
      border: none;
      border-radius: 0;
      padding: 2px 0;
      font-size: 13px;
      font-weight: 500;
      color-scheme: dark;
      cursor: pointer;
      outline: none;
    }

    .date-input-dark::-webkit-calendar-picker-indicator {
      display: none;
    }

    .date-picker-btn {
      background: transparent;
      border: none;
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      padding: 2px;
    }

    .btn-today {
      font-size: 12.5px;
      color: #1d4ed8;
      text-decoration: none;
      font-weight: 600;
    }

    .btn-today:hover {
      text-decoration: underline;
    }

    /* ================= STAT CARDS ================= */
    .stats-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 18px;
      margin-bottom: 30px;
    }

    .stat-card {
      background-color: #ffffff;
      border-radius: 10px;
      padding: 28px 16px 24px;
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      border: 1.5px solid #e5e7eb;
      transition: transform 0.15s ease, box-shadow 0.15s ease;
      text-decoration: none;
      color: inherit;
    }

    .stat-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 6px 14px rgba(0, 0, 0, 0.06);
    }

    .stat-card.purple { border-color: #7c67ff; }
    .stat-card.red    { border-color: #ff6b6b; }
    .stat-card.green  { border-color: #5ee672; }
    .stat-card.yellow { border-color: #ffdf5d; }

    .stat-card svg {
      width: 48px;
      height: 48px;
      color: #000000;
      margin-bottom: 14px;
    }

    .stat-card .stat-title {
      font-size: 13.5px;
      color: #222222;
      margin-bottom: 6px;
    }

    .stat-card .stat-value {
      font-size: 15px;
      font-weight: 700;
      color: #000000;
    }

    /* ================= CHARTS SECTION ================= */
    .section-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 14px;
    }

    .section-header h2 {
      font-size: 19px;
      font-weight: 700;
      color: #000000;
    }

    .charts-grid {
      display: grid;
      grid-template-columns: 1.65fr 1fr;
      gap: 20px;
      align-items: stretch;
    }

    .chart-card {
      border: 1px solid #555555;
      border-radius: 10px;
      padding: 18px 20px;
      background-color: #ffffff;
    }

    .chart-card.donut-card {
      border: 1.5px solid #2b82ff;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 14px 16px;
      gap: 8px;
    }

    .donut-legend {
      width: 100%;
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: 8px 14px;
      font-size: 11px;
      color: #333333;
    }

    .donut-legend span {
      display: inline-flex;
      align-items: center;
      gap: 5px;
    }

    .donut-dot {
      width: 9px;
      height: 9px;
      border-radius: 50%;
      display: inline-block;
    }

    .right-charts {
      display: flex;
      flex-direction: column;
      gap: 14px;
    }

    .target-card {
      border: 1px solid #555555;
      border-radius: 10px;
      padding: 12px 16px;
      background-color: #ffffff;
    }

    .target-label {
      font-size: 11px;
      color: #333333;
      margin-bottom: 2px;
    }

    .target-row {
      display: flex;
      justify-content: space-between;
      align-items: baseline;
      margin-bottom: 8px;
      gap: 8px;
    }

    .target-percent {
      font-size: 14px;
      font-weight: 700;
      color: #000000;
    }

    .target-detail {
      font-size: 10px;
      color: #444444;
    }

    .progress-bar {
      width: 100%;
      height: 7px;
      background-color: #e5e5e5;
      border-radius: 4px;
      overflow: hidden;
    }

    .progress-fill {
      height: 100%;
      background-color: #888888;
      border-radius: 4px;
    }

    @media (max-width: 1024px) {
      .stats-grid { grid-template-columns: repeat(2, 1fr); }
      .charts-grid { grid-template-columns: 1fr; }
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
      <li class="nav-item active"><a href="dashboard.php"><svg viewBox="0 0 24 24" fill="currentColor"><rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="3" width="8" height="8" rx="2"/><rect x="3" y="13" width="8" height="8" rx="2"/><rect x="13" y="13" width="8" height="8" rx="2"/></svg>Dashboard</a></li>
      <li class="nav-item"><a href="data_user.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/></svg>Data User</a></li>
      <li class="nav-item"><a href="data_pelanggan.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>Data Pelanggan</a></li>
      <li class="nav-item"><a href="data_produk.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2L4 6.5v11L12 22l8-4.5v-11L12 2zm0 2.3L17.6 7.5 12 10.7 6.4 7.5 12 4.3zM6 9.3l5 2.8v6.2l-5-2.8V9.3zm12 6.2l-5 2.8v-6.2l5-2.8v6.2z"/></svg>Data Produk</a></li>
      <li class="nav-item"><a href="transaksi.php"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M11 9h2V6h3V4h-3V1h-2v3H8v2h3v3zm-4 9c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2zm-9.83-3.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.86-7.01L19.42 4h-.01l-1.1 2-2.76 5H8.53l-.13-.27L6.16 6l-.95-2-.94-2H1v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.13 0-.25-.11-.25-.25z"/></svg>Transaksi</a></li>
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

  <!-- ================= MAIN CONTENT ================= -->
  <main class="main-content">
    <header class="header">
      <h1>Dashboard</h1>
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

    <form class="date-filter" method="GET" action="dashboard.php" id="dashboardFilterForm">
      <input type="hidden" name="days" value="<?= $daysRange ?>">
      <div class="date-picker-dark">
        <input
          type="date"
          id="tglInput"
          name="tgl"
          class="date-input-dark"
          value="<?= htmlspecialchars($selectedTgl, ENT_QUOTES, 'UTF-8') ?>"
          aria-label="Pilih tanggal"
          onchange="this.form.submit()"
        >
        <button type="button" class="date-picker-btn" aria-label="Buka kalender" onclick="openDatePicker()">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <rect x="3" y="4" width="18" height="18" rx="2"/>
            <line x1="16" y1="2" x2="16" y2="6"/>
            <line x1="8" y1="2" x2="8" y2="6"/>
            <line x1="3" y1="10" x2="21" y2="10"/>
          </svg>
        </button>
      </div>
      <?php if ($selectedTgl !== $today): ?>
        <a href="dashboard.php?tgl=<?= urlencode($today) ?>&days=<?= $daysRange ?>" class="btn-today">Hari ini</a>
      <?php endif; ?>
    </form>

    <!-- 4 Kartu Statistik -->
    <section class="stats-grid">
      <a href="detail_transaksi.php" class="stat-card purple">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M11 9h2V6h3V4h-3V1h-2v3H8v2h3v3zm-4 9c-1.1 0-1.99.9-1.99 2S5.9 22 7 22s2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-1.99.9-1.99 2s.89 2 1.99 2 2-.9 2-2-.9-2-2-2zm-9.83-3.25l.03-.12.9-1.63h7.45c.75 0 1.41-.41 1.75-1.03l3.86-7.01L19.42 4h-.01l-1.1 2-2.76 5H8.53l-.13-.27L6.16 6l-.95-2-.94-2H1v2h2l3.6 7.59-1.35 2.45c-.16.28-.25.61-.25.96 0 1.1.9 2 2 2h12v-2H7.42c-.13 0-.25-.11-.25-.25z"/></svg>
        <div class="stat-title">Total Transaksi</div>
        <div class="stat-value"><?= (int) $stat['total_transaksi'] ?></div>
      </a>

      <a href="data_produk.php" class="stat-card red">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2L4 6.5v11L12 22l8-4.5v-11L12 2zm0 2.3L17.6 7.5 12 10.7 6.4 7.5 12 4.3zM6 9.3l5 2.8v6.2l-5-2.8V9.3zm12 6.2l-5 2.8v-6.2l5-2.8v6.2z"/></svg>
        <div class="stat-title">Produk Terjual</div>
        <div class="stat-value"><?= $produkTerjual ?> items</div>
      </a>

      <a href="data_pelanggan.php" class="stat-card green">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
        <div class="stat-title">Pelanggan</div>
        <div class="stat-value"><?= (int) $stat['total_pelanggan'] ?> orang</div>
      </a>

      <a href="laporan.php?tgl_awal=<?= urlencode($selectedTgl) ?>&tgl_akhir=<?= urlencode($selectedTgl) ?>" class="stat-card yellow">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M3 13h2v8H3v-8zm4-4h2v12H7V9zm4-4h2v16h-2V5zm5.5 7A4.5 4.5 0 1 0 21 16.5H16.5V12zm1.5-1.5V15h4.5a4.5 4.5 0 0 0-4.5-4.5z"/></svg>
        <div class="stat-title">Laporan</div>
        <div class="stat-value">Rp <?= number_format((float) $stat['total_penghasilan'], 0, ',', '.') ?></div>
      </a>
    </section>

    <div class="section-header">
      <h2>Grafik Penjualan</h2>
      <form method="GET" action="dashboard.php">
        <input type="hidden" name="tgl" value="<?= htmlspecialchars($selectedTgl, ENT_QUOTES, 'UTF-8') ?>">
        <select class="filter-select" name="days" aria-label="Rentang waktu" onchange="this.form.submit()">
          <option value="7" <?= $daysRange === 7 ? 'selected' : '' ?>>7 Hari Terakhir</option>
          <option value="30" <?= $daysRange === 30 ? 'selected' : '' ?>>30 Hari Terakhir</option>
        </select>
      </form>
    </div>

    <section class="charts-grid">
      <div class="chart-card">
        <svg viewBox="0 0 560 270" width="100%" height="100%" aria-label="Grafik Garis Penjualan">
          <g stroke="#e6e6e6" stroke-width="1">
            <?php for ($k = 0; $k <= 4; $k++): ?>
              <?php $gy = $plotTop + ($k * ($plotH / 4)); ?>
              <line x1="<?= $plotLeft ?>" y1="<?= $gy ?>" x2="<?= $plotRight ?>" y2="<?= $gy ?>" <?= $k === 4 ? 'stroke="#bdbdbd"' : '' ?>/>
            <?php endfor; ?>
          </g>
          <g font-size="11" fill="#555555" text-anchor="end">
            <?php for ($k = 0; $k <= 4; $k++): ?>
              <?php
                $gy = $plotTop + ($k * ($plotH / 4)) + 4;
                $yVal = $yMax * (1 - ($k / 4));
                $yLbl = $yVal <= 0 ? '0' : (number_format($yVal / 1000000, (fmod($yVal, 1000000.0) == 0.0 ? 0 : 1), ',', '.') . ' jt');
              ?>
              <text x="45" y="<?= $gy ?>"><?= $yLbl ?></text>
            <?php endfor; ?>
          </g>
          <?php if ($countPts > 1): ?>
            <polyline fill="none" stroke="#111111" stroke-width="1.8" points="<?= htmlspecialchars($polylineStr, ENT_QUOTES, 'UTF-8') ?>"/>
          <?php endif; ?>
          <g fill="#ffffff" stroke="#111111" stroke-width="1.8">
            <?php foreach ($svgPoints as $pt): ?>
              <circle cx="<?= $pt['x'] ?>" cy="<?= $pt['y'] ?>" r="4">
                <title><?= htmlspecialchars(date('d/m/Y', strtotime($pt['date'])) . ': Rp ' . number_format($pt['value'], 0, ',', '.'), ENT_QUOTES, 'UTF-8') ?></title>
              </circle>
            <?php endforeach; ?>
          </g>
          <g font-size="11" fill="#555555" text-anchor="middle">
            <?php
              $step = $daysRange === 30 ? 5 : 1;
              foreach ($svgPoints as $idx => $pt):
                if ($idx % $step !== 0 && $idx !== $countPts - 1) continue;
            ?>
              <text x="<?= $pt['x'] ?>" y="250"><?= htmlspecialchars($pt['label'], ENT_QUOTES, 'UTF-8') ?></text>
            <?php endforeach; ?>
          </g>
        </svg>
      </div>

      <div class="right-charts">
        <div class="chart-card donut-card">
          <?php
            $palette = ['#3b3b3b', '#7d7d7d', '#9e9e9e', '#b3b3b3', '#d9d9d9'];
            $circ = 2 * M_PI * 54;
            $offset = 0.0;
          ?>
          <svg viewBox="0 0 240 165" width="100%" height="155" aria-label="Proporsi Penjualan Produk">
            <g transform="translate(120, 84)">
              <?php if ($donutTotal <= 0): ?>
                <circle r="54" fill="none" stroke="#e5e7eb" stroke-width="24"/>
              <?php else: ?>
                <?php foreach ($donutRows as $idx => $dr): ?>
                  <?php
                    $val = (float) $dr['total_produk'];
                    $seg = ($val / $donutTotal) * $circ;
                    $color = $palette[$idx % count($palette)];
                  ?>
                  <circle
                    r="54"
                    fill="none"
                    stroke="<?= $color ?>"
                    stroke-width="24"
                    stroke-dasharray="<?= round($seg, 2) ?> <?= round($circ, 2) ?>"
                    stroke-dashoffset="<?= round(-$offset, 2) ?>"
                    transform="rotate(-90)"
                  >
                    <title><?= htmlspecialchars((string) $dr['nama_produk'] . ': Rp ' . number_format($val, 0, ',', '.'), ENT_QUOTES, 'UTF-8') ?></title>
                  </circle>
                  <?php $offset += $seg; ?>
                <?php endforeach; ?>
              <?php endif; ?>
              <text x="0" y="-2" font-size="13" font-weight="800" fill="#000000" text-anchor="middle"><?= htmlspecialchars($formatJt($donutTotal), ENT_QUOTES, 'UTF-8') ?></text>
              <text x="0" y="13" font-size="10" fill="#555555" text-anchor="middle">7 Hari</text>
            </g>
          </svg>
          <?php if (!empty($donutRows)): ?>
            <div class="donut-legend">
              <?php foreach ($donutRows as $idx => $dr): ?>
                <?php
                  $val = (float) $dr['total_produk'];
                  $pct = $donutTotal > 0 ? round(($val / $donutTotal) * 100) : 0;
                ?>
                <span>
                  <i class="donut-dot" style="background:<?= $palette[$idx % count($palette)] ?>"></i>
                  <?= htmlspecialchars((string) $dr['nama_produk'], ENT_QUOTES, 'UTF-8') ?> (<?= $pct ?>%)
                </span>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>

        <div class="target-card">
          <div class="target-label">Target Mingguan</div>
          <div class="target-row">
            <span class="target-percent"><?= $targetPct ?>% Tercapai</span>
            <span class="target-detail"><?= htmlspecialchars($formatJt($donutTotal), ENT_QUOTES, 'UTF-8') ?> dari target <?= htmlspecialchars($formatJt($targetMingguan), ENT_QUOTES, 'UTF-8') ?></span>
          </div>
          <div class="progress-bar">
            <div class="progress-fill" style="width: <?= $targetPct ?>%;"></div>
          </div>
        </div>
      </div>
    </section>
  </main>

  <script>
    function openDatePicker() {
      const el = document.getElementById('tglInput');
      if (!el) return;
      if (typeof el.showPicker === 'function') {
        el.showPicker();
      } else {
        el.focus();
      }
    }
  </script>
</body>
</html>