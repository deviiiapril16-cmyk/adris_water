<?php
session_start();
require_once __DIR__ . '/config/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');

$isAjaxAddPelanggan = ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_pelanggan_ajax');

$rejectUnauthorized = static function () use ($isAjaxAddPelanggan): void {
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

    if ($isAjaxAddPelanggan) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Sesi login tidak valid. Silakan login ulang.']);
        exit;
    }

    header('Location: index.php');
    exit;
};

if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
    if ($isAjaxAddPelanggan) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Belum login.']);
        exit;
    }
    header('Location: index.php');
    exit;
}

$currentUser = $_SESSION['user'];
$idUser = (int) ($currentUser['id_user'] ?? $currentUser['id'] ?? 0);
if ($idUser <= 0) {
    $rejectUnauthorized();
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
    $stmtLogin->execute(['id' => $idUser]);
    $dbLogin = $stmtLogin->fetch();

    if (!$dbLogin) {
        $rejectUnauthorized();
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
    $rejectUnauthorized();
}

$namaUser = htmlspecialchars($namaRaw, ENT_QUOTES, 'UTF-8');
$roleUser = htmlspecialchars($roleRaw, ENT_QUOTES, 'UTF-8');
$fotoProfilSrc = trim($fotoProfilRaw);

// Endpoint AJAX tambah pelanggan cepat dari dropdown POS
if ($isAjaxAddPelanggan) {
    header('Content-Type: application/json; charset=utf-8');

    $namaBaru = trim((string) ($_POST['nama_pelanggan'] ?? ''));
    $noHpBaru = trim((string) ($_POST['no_hp'] ?? ''));
    $alamatBaru = trim((string) ($_POST['alamat'] ?? ''));

    if ($namaBaru === '' || $noHpBaru === '' || $alamatBaru === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Nama pelanggan, no. HP, dan alamat wajib diisi.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO `pelanggan` (nama_pelanggan, no_hp, alamat)
             VALUES (:nama, :hp, :alamat)'
        );
        $stmt->execute([
            'nama'   => $namaBaru,
            'hp'     => $noHpBaru,
            'alamat' => $alamatBaru,
        ]);
        $newId = (int) $pdo->lastInsertId();

        echo json_encode([
            'ok' => true,
            'pelanggan' => [
                'id_pelanggan'   => $newId,
                'nama_pelanggan' => $namaBaru,
                'no_hp'          => $noHpBaru,
                'alamat'         => $alamatBaru,
            ],
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'Gagal menambah pelanggan: ' . $e->getMessage()]);
    }
    exit;
}

// Ambil daftar pelanggan
$pelangganList = $pdo->query(
    'SELECT id_pelanggan, nama_pelanggan, no_hp, alamat FROM `pelanggan` ORDER BY nama_pelanggan ASC'
)->fetchAll();

// Ambil daftar produk
$produkList = $pdo->query(
    'SELECT id_produk, nama_produk, harga, stok FROM `produk` ORDER BY id_produk ASC'
)->fetchAll();

$errorMsg = '';
$successMsg = '';
$receiptData = null;
$autoPrintReceipt = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bayar') {
    $idPelanggan = !empty($_POST['id_pelanggan']) ? (int) $_POST['id_pelanggan'] : null;
    $metode = strtoupper(trim((string) ($_POST['metode_pembayaran'] ?? 'TUNAI')));
    $metode = in_array($metode, ['TUNAI', 'TRANSFER'], true) ? $metode : 'TUNAI';

    $uangBayarRaw = str_replace(['.', ','], ['', '.'], (string) ($_POST['uang_bayar'] ?? '0'));
    $uangBayar = is_numeric($uangBayarRaw) ? (float) $uangBayarRaw : 0.0;
    $bankTujuan = trim((string) ($_POST['bank_tujuan'] ?? ''));
    $noRef = trim((string) ($_POST['no_ref'] ?? ''));
    $cetakStruk = !empty($_POST['cetak_struk']);

    $cartJson = (string) ($_POST['cart_json'] ?? '[]');
    $cartItems = json_decode($cartJson, true);

    if (!is_array($cartItems) || empty($cartItems)) {
        $errorMsg = 'Daftar belanja masih kosong.';
    } else {
        $mergedQty = [];
        foreach ($cartItems as $item) {
            $pid = (int) ($item['id_produk'] ?? 0);
            $qty = (int) ($item['qty'] ?? 0);
            if ($pid > 0 && $qty > 0) {
                $mergedQty[$pid] = ($mergedQty[$pid] ?? 0) + $qty;
            }
        }

        if (empty($mergedQty)) {
            $errorMsg = 'Item belanja tidak valid.';
        } else {
            try {
                $pdo->beginTransaction();

                $totalHarga = 0.0;
                $validatedItems = [];

                $cekProduk = $pdo->prepare(
                    'SELECT id_produk, nama_produk, harga, stok FROM `produk` WHERE id_produk = :id FOR UPDATE'
                );

                foreach ($mergedQty as $pid => $qty) {
                    $cekProduk->execute(['id' => $pid]);
                    $prod = $cekProduk->fetch();

                    if (!$prod) {
                        throw new RuntimeException('Produk tidak ditemukan.');
                    }
                    if ((int) $prod['stok'] < $qty) {
                        throw new RuntimeException(
                            'Stok "' . $prod['nama_produk'] . '" tidak mencukupi (sisa ' . (int) $prod['stok'] . ').'
                        );
                    }

                    $harga = (float) $prod['harga'];
                    $subtotal = $harga * $qty;
                    $totalHarga += $subtotal;

                    $validatedItems[] = [
                        'id_produk'   => (int) $prod['id_produk'],
                        'nama_produk' => (string) $prod['nama_produk'],
                        'qty'         => $qty,
                        'harga'       => $harga,
                        'subtotal'    => $subtotal,
                    ];
                }

                if ($metode === 'TUNAI') {
                    if ($uangBayar < $totalHarga) {
                        throw new RuntimeException('Uang tunai kurang dari total belanja.');
                    }
                    $kembalian = $uangBayar - $totalHarga;
                    $bankFinal = null;
                    $refFinal = null;
                } else {
                    if ($bankTujuan === '') {
                        throw new RuntimeException('Pilih bank/e-wallet tujuan untuk pembayaran transfer.');
                    }
                    $uangBayar = $totalHarga;
                    $kembalian = 0.0;
                    $bankFinal = $bankTujuan;
                    $refFinal = $noRef !== '' ? $noRef : null;
                }

                // Cek nama pelanggan untuk struk
                $namaPelangganStruk = 'Pelanggan Umum';
                if ($idPelanggan !== null) {
                    $stmtPlg = $pdo->prepare('SELECT nama_pelanggan FROM `pelanggan` WHERE id_pelanggan = :id');
                    $stmtPlg->execute(['id' => $idPelanggan]);
                    $plgRow = $stmtPlg->fetch();
                    if ($plgRow) {
                        $namaPelangganStruk = (string) $plgRow['nama_pelanggan'];
                    } else {
                        $idPelanggan = null;
                    }
                }

                $insertTrx = $pdo->prepare(
                    'INSERT INTO `transaksi`
                        (id_user, id_pelanggan, tanggal, total, metode_pembayaran, uang_bayar, kembalian, bank_tujuan, no_ref)
                     VALUES
                        (:id_user, :id_pelanggan, NOW(), :total, :metode, :uang_bayar, :kembalian, :bank_tujuan, :no_ref)'
                );
                $insertTrx->execute([
                    'id_user'      => $idUser,
                    'id_pelanggan' => $idPelanggan,
                    'total'        => $totalHarga,
                    'metode'       => $metode,
                    'uang_bayar'   => $uangBayar,
                    'kembalian'    => $kembalian,
                    'bank_tujuan'  => $bankFinal,
                    'no_ref'       => $refFinal,
                ]);
                $idTransaksi = (int) $pdo->lastInsertId();

                $insertDetail = $pdo->prepare(
                    'INSERT INTO `detail_transaksi` (id_transaksi, id_produk, jumlah, harga, subtotal)
                     VALUES (:id_transaksi, :id_produk, :jumlah, :harga, :subtotal)'
                );
                $updateStok = $pdo->prepare(
                    'UPDATE `produk` SET stok = stok - :qty WHERE id_produk = :id_produk'
                );

                foreach ($validatedItems as $row) {
                    $insertDetail->execute([
                        'id_transaksi' => $idTransaksi,
                        'id_produk'    => $row['id_produk'],
                        'jumlah'       => $row['qty'],
                        'harga'        => $row['harga'],
                        'subtotal'     => $row['subtotal'],
                    ]);
                    $updateStok->execute([
                        'qty'       => $row['qty'],
                        'id_produk' => $row['id_produk'],
                    ]);
                }

                $pdo->commit();

                $successMsg = 'Transaksi #' . $idTransaksi . ' (' . $metode . ') berhasil disimpan.';
                $autoPrintReceipt = $cetakStruk;
                $receiptData = [
                    'id_transaksi' => $idTransaksi,
                    'tanggal'      => date('d/m/Y H:i'),
                    'kasir'        => $namaRaw,
                    'pelanggan'    => $namaPelangganStruk,
                    'metode'       => $metode,
                    'bank_tujuan'  => $bankFinal ?? '-',
                    'no_ref'       => $refFinal ?? '-',
                    'total'        => $totalHarga,
                    'bayar'        => $uangBayar,
                    'kembalian'    => $kembalian,
                    'items'        => $validatedItems,
                ];

                // Refresh stok produk di tampilan
                $produkList = $pdo->query(
                    'SELECT id_produk, nama_produk, harga, stok FROM `produk` ORDER BY id_produk ASC'
                )->fetchAll();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errorMsg = $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Transaksi - Adris Water</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; }
    body { background: #fff; color: #111; min-height: 100vh; display: flex; }

    /* SIDEBAR */
    .sidebar {
      width: 245px; min-height: 100vh;
      background: linear-gradient(180deg, #f7faff 0%, #c8dcff 55%, #84afff 100%);
      padding: 28px 0 28px 20px; display: flex; flex-direction: column; flex-shrink: 0;
    }
    .brand { display: flex; align-items: center; gap: 12px; padding-right: 16px; margin-bottom: 42px; }
    .brand img { width: 44px; height: 44px; object-fit: contain; }
    .brand span { font-size: 16px; font-weight: 800; color: #000; letter-spacing: 0.4px; }
    .menu-label { font-size: 12px; font-weight: 500; color: #5b6b82; margin: 0 0 12px 12px; }
    .nav-list { list-style: none; display: flex; flex-direction: column; gap: 6px; }
    .nav-item a {
      display: flex; align-items: center; gap: 14px; padding: 12px 16px; text-decoration: none;
      color: #4f5e75; font-size: 14px; font-weight: 500; border-radius: 10px 0 0 10px;
      transition: background-color 0.2s, color 0.2s;
    }
    .nav-item a:hover { background-color: rgba(255, 255, 255, 0.5); color: #000; }
    .nav-item.active a { background: #fff; color: #000; font-weight: 700; }
    .nav-item svg { width: 22px; height: 22px; flex-shrink: 0; }
    .sidebar-bottom { margin-top: auto; padding-top: 32px; }

    /* MAIN */
    .main-content { flex: 1; padding: 28px 36px 36px; min-width: 0; }
    .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 28px; }
    .header h1 { font-size: 32px; font-weight: 800; color: #000; }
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
    .avatar { width: 42px; height: 42px; background: #d9d9d9; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #000; overflow: hidden; flex-shrink: 0; border: none; box-shadow: none; }
    .avatar img { width: 100%; height: 100%; object-fit: cover; display: block; border: none; box-shadow: none; }
    .user-info { display: flex; flex-direction: column; gap: 3px; }
    .user-info .name { font-size: 13px; font-weight: 500; }
    .user-info .role-badge { background: #000; color: #fff; font-size: 10px; padding: 2px 24px; border-radius: 12px; text-transform: capitalize; }

    .top-actions { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 18px; flex-wrap: wrap; }
    .btn-primary-dark { background: #000; color: #fff; border: none; border-radius: 8px; padding: 10px 22px; font-size: 13.5px; font-weight: 500; cursor: pointer; }
    .btn-outline-light { background: #fff; color: #111; border: 1px solid #334155; border-radius: 10px; padding: 9px 18px; font-size: 13.5px; text-decoration: none; display: inline-flex; align-items: center; }

    .alert { padding: 11px 14px; border-radius: 8px; font-size: 13px; margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .alert-ok { background: #ecfdf5; border: 1px solid #86efac; color: #166534; }
    .alert-err { background: #fef2f2; border: 1px solid #fca5a5; color: #b91c1c; }

    /* POS */
    .pos-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 28px; align-items: start; }
    .panel-produk { border: 2px solid #2b82ff; border-radius: 16px; background: #edf4ff; padding: 22px; }
    .panel-belanja { border-radius: 16px; background: #eef3fb; padding: 22px; min-height: 540px; display: flex; flex-direction: column; }
    .panel-title { font-size: 20px; font-weight: 700; color: #000; margin-bottom: 16px; }
    .belanja-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; }
    .btn-clear-all { background: none; border: none; color: #ff2a2a; font-size: 14px; font-weight: 500; cursor: pointer; }

    .search-wrap { position: relative; margin-bottom: 16px; }
    .search-wrap svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #334155; pointer-events: none; }
    .search-wrap input { width: 100%; padding: 10px 14px 10px 40px; background: #fff; border: 1px solid #334155; border-radius: 10px; font-size: 13.5px; outline: none; }

    .product-list { display: flex; flex-direction: column; gap: 12px; max-height: 430px; overflow-y: auto; padding-right: 4px; }
    .product-item { background: #fff; border: 1px solid #334155; border-radius: 10px; padding: 10px 14px 10px 18px; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    .product-item.selected { background: #8ab4f8; border-color: #111; }
    .product-info { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex: 1; min-width: 0; }
    .product-name { font-size: 14.5px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .product-meta { font-size: 12px; color: #475569; }
    .product-price { font-size: 14.5px; font-weight: 600; white-space: nowrap; }
    .btn-plus { width: 34px; height: 34px; border-radius: 8px; background: #000; color: #fff; border: none; font-size: 22px; cursor: pointer; flex-shrink: 0; }

    .cart-list { display: flex; flex-direction: column; gap: 12px; max-height: 300px; overflow-y: auto; margin-bottom: 16px; }
    .cart-item { background: #fff; border: 1px solid #334155; border-radius: 10px; padding: 10px 14px 10px 18px; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    .cart-name { font-size: 14.5px; font-weight: 500; flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .cart-qty { width: 48px; padding: 5px 6px; text-align: center; border: 1px solid #334155; border-radius: 6px; font-size: 14px; background: #fff; }
    .cart-subtotal { font-size: 14.5px; font-weight: 500; min-width: 84px; text-align: right; white-space: nowrap; }
    .btn-remove { width: 30px; height: 30px; border-radius: 50%; border: none; background: #ff4d4d; color: #fff; font-size: 16px; font-weight: 700; cursor: pointer; flex-shrink: 0; }

    .cart-footer { margin-top: auto; display: flex; flex-direction: column; gap: 12px; }
    .pelanggan-row { display: flex; gap: 8px; }
    .pelanggan-select { flex: 1; padding: 9px 12px; border-radius: 10px; border: 1px solid #334155; background: #fff; font-size: 13px; }
    .btn-add-plg { padding: 9px 14px; border-radius: 10px; border: 1px solid #111; background: #fff; color: #111; font-size: 13px; font-weight: 600; cursor: pointer; white-space: nowrap; }
    .btn-add-plg:hover { background: #dbeafe; }

    .total-box { background: #fff; border: 1px solid #334155; border-radius: 10px; padding: 12px 18px; display: flex; justify-content: space-between; align-items: center; font-size: 18px; font-weight: 800; }
    .btn-bayar { width: 100%; padding: 13px; border: none; border-radius: 10px; background: #8ab4f8; color: #000; font-size: 18px; font-weight: 700; cursor: pointer; box-shadow: 0 3px 6px rgba(0,0,0,0.14); }
    .btn-bayar:hover { background: #74a6f7; }
    .empty-cart { text-align: center; color: #475569; font-size: 13.5px; padding: 36px 12px; }

    /* MODAL */
    .modal-backdrop { position: fixed; inset: 0; background: rgba(15,23,42,0.45); backdrop-filter: blur(2px); display: none; align-items: center; justify-content: center; padding: 20px; z-index: 999; }
    .modal-backdrop.is-open { display: flex; }
    .modal-card { width: 100%; max-width: 480px; background: #edf2fb; border: 1px solid #cbd5e1; border-radius: 18px; padding: 24px 26px; box-shadow: 0 20px 45px rgba(15,23,42,0.25); }
    .modal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; }
    .modal-header h2 { font-size: 20px; font-weight: 800; color: #000; }
    .modal-close { background: #fff; border: 1px solid #cbd5e1; width: 34px; height: 34px; border-radius: 10px; font-size: 20px; cursor: pointer; }
    .form-group { margin-bottom: 12px; }
    .form-group label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 5px; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; background: #fff; border: 1px solid #334155; border-radius: 10px; padding: 10px 12px; font-size: 13.5px; outline: none; }
    .form-group textarea { min-height: 70px; resize: vertical; }

    .method-tabs { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 14px; }
    .method-btn { padding: 10px; border-radius: 10px; border: 1px solid #334155; background: #fff; font-weight: 700; cursor: pointer; }
    .method-btn.active { background: #000; color: #fff; border-color: #000; }

    .quick-money { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
    .quick-money button { padding: 6px 10px; border-radius: 8px; border: 1px solid #334155; background: #fff; font-size: 12px; font-weight: 600; cursor: pointer; }
    .quick-money button:hover { background: #dbeafe; }

    .summary-row { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 6px; }
    .summary-row.strong { font-size: 16px; font-weight: 800; padding-top: 6px; border-top: 1px dashed #94a3b8; }
    .check-row { display: flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; margin: 12px 0 16px; cursor: pointer; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 10px; }
    .btn-cancel { background: #fff; border: 1px solid #334155; border-radius: 10px; padding: 10px 16px; font-weight: 600; cursor: pointer; }
    .btn-submit { background: #000; color: #fff; border: none; border-radius: 10px; padding: 10px 20px; font-weight: 700; cursor: pointer; }

    /* STRUK CETAK (THERMAL 58mm) */
    .receipt-box {
      width: 58mm; max-width: 100%; margin: 0 auto; background: #fff;
      border: 1px dashed #334155; border-radius: 8px; padding: 10px;
      font-family: 'Courier New', monospace; font-size: 11px; line-height: 1.4;
    }
    .receipt-title { text-align: center; font-weight: 800; font-size: 13px; margin-bottom: 2px; }
    .receipt-sub { text-align: center; color: #475569; font-size: 10px; margin-bottom: 8px; }
    .receipt-divider { border-top: 1px dashed #334155; margin: 6px 0; }
    .receipt-table { width: 100%; border-collapse: collapse; margin: 6px 0; }
    .receipt-table td { padding: 2px 0; vertical-align: top; font-size: 10.5px; }
    .receipt-table td:last-child { text-align: right; white-space: nowrap; }
    .receipt-box .summary-row { font-size: 10.5px; margin-bottom: 3px; font-family: 'Courier New', monospace; }
    .receipt-box .summary-row.strong { font-size: 11.5px; padding-top: 4px; }

    @page { size: 58mm auto; margin: 3mm; }

    @media print {
      html, body { width: 58mm; margin: 0 !important; padding: 0 !important; background: #fff !important; }
      body * { visibility: hidden; }
      #modalStruk, #modalStruk * { visibility: visible; }
      #modalStruk { position: fixed; inset: 0; background: #fff !important; display: block !important; padding: 0 !important; }
      .modal-card { box-shadow: none !important; border: none !important; border-radius: 0 !important; width: 58mm !important; max-width: 58mm !important; background: #fff !important; padding: 0 !important; margin: 0 !important; }
      .receipt-box { width: 100% !important; border: none !important; border-radius: 0 !important; padding: 0 !important; }
      .no-print { display: none !important; }
    }

    @media (max-width: 1024px) { .pos-grid { grid-template-columns: 1fr; } }
    @media (max-width: 768px) { body { flex-direction: column; } .sidebar { width: 100%; min-height: auto; padding: 16px; } .nav-item a { border-radius: 8px; } .main-content { padding: 20px; } }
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
      <h1>Transaksi</h1>
     <!-- Ganti <div class="user-profile"> menjadi <a> -->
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

    <?php if ($successMsg !== ''): ?>
      <div class="alert alert-ok">
        <span><?= htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8') ?></span>
        <?php if ($receiptData !== null): ?>
          <button type="button" class="btn-submit" onclick="openModalById('modalStruk')">Lihat / Cetak Struk</button>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($errorMsg !== ''): ?>
      <div class="alert alert-err"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="top-actions">
      <button type="button" class="btn-primary-dark" id="btnTransaksiBaru">+ Transaksi Baru</button>
      <a href="detail_transaksi.php" class="btn-outline-light">Lihat Detail Transaksi</a>
    </div>

    <div class="pos-grid">
      <section class="panel-produk">
        <h2 class="panel-title">Pilih Produk</h2>
        <div class="search-wrap">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
          </svg>
          <input type="search" id="searchProduk" placeholder="Cari produk..." aria-label="Cari produk">
        </div>
        <div class="product-list" id="productList">
          <?php if (empty($produkList)): ?>
            <div class="empty-cart">Belum ada produk di database.</div>
          <?php else: ?>
            <?php foreach ($produkList as $prod): ?>
              <?php
                $pid = (int) $prod['id_produk'];
                $pname = htmlspecialchars((string) $prod['nama_produk'], ENT_QUOTES, 'UTF-8');
                $price = (float) $prod['harga'];
                $stock = (int) $prod['stok'];
              ?>
              <div class="product-item" data-id="<?= $pid ?>" data-name="<?= $pname ?>" data-price="<?= $price ?>" data-stock="<?= $stock ?>">
                <div class="product-info">
                  <div>
                    <div class="product-name"><?= $pname ?></div>
                    <div class="product-meta">Stok: <?= $stock ?></div>
                  </div>
                  <span class="product-price">Rp <?= number_format($price, 0, ',', '.') ?></span>
                </div>
                <button type="button" class="btn-plus" title="Tambah ke daftar belanja">+</button>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>

      <form class="panel-belanja" method="POST" action="transaksi.php" id="checkoutForm">
        <input type="hidden" name="action" value="bayar">
        <input type="hidden" name="cart_json" id="cartJsonInput" value="[]">
        <input type="hidden" name="metode_pembayaran" id="metodeInput" value="TUNAI">
        <input type="hidden" name="uang_bayar" id="uangBayarInput" value="0">
        <input type="hidden" name="bank_tujuan" id="bankTujuanInput" value="">
        <input type="hidden" name="no_ref" id="noRefInput" value="">
        <input type="hidden" name="cetak_struk" id="cetakStrukInput" value="0">

        <div class="belanja-header">
          <h2 class="panel-title" style="margin-bottom: 0;">Daftar Belanja</h2>
          <button type="button" class="btn-clear-all" id="btnHapusSemua">Hapus Semua</button>
        </div>

        <div class="cart-list" id="cartList">
          <div class="empty-cart">Klik tombol + pada produk untuk menambahkan.</div>
        </div>

        <div class="cart-footer">
          <div class="pelanggan-row">
            <select name="id_pelanggan" id="pelangganSelect" class="pelanggan-select" aria-label="Pilih pelanggan">
              <option value="">Pelanggan Umum (Tanpa Terdaftar)</option>
              <?php foreach ($pelangganList as $plg): ?>
                <option value="<?= (int) $plg['id_pelanggan'] ?>">
                  <?= htmlspecialchars((string) $plg['nama_pelanggan'], ENT_QUOTES, 'UTF-8') ?>
                </option>
              <?php endforeach; ?>
            </select>
            <button type="button" class="btn-add-plg" id="btnOpenPelangganModal">+ Pelanggan</button>
          </div>

          <div class="total-box">
            <span>TOTAL</span>
            <span id="totalText">Rp 0</span>
          </div>

          <button type="button" class="btn-bayar" id="btnOpenBayar">Bayar</button>
        </div>
      </form>
    </div>
  </main>

  <!-- MODAL TAMBAH PELANGGAN CEPAT -->
  <div class="modal-backdrop" id="modalPelanggan" role="dialog" aria-modal="true" aria-labelledby="modalPlgTitle">
    <div class="modal-card">
      <div class="modal-header">
        <h2 id="modalPlgTitle">Tambah Pelanggan Baru</h2>
        <button type="button" class="modal-close" data-close-modal="modalPelanggan">&times;</button>
      </div>
      <div id="plgError" class="alert alert-err" style="display:none;"></div>
      <form id="formPelangganAjax">
        <div class="form-group">
          <label for="plgNama">Nama Pelanggan</label>
          <input type="text" id="plgNama" name="nama_pelanggan" required>
        </div>
        <div class="form-group">
          <label for="plgHp">No. HP</label>
          <input type="text" id="plgHp" name="no_hp" required>
        </div>
        <div class="form-group">
          <label for="plgAlamat">Alamat</label>
          <textarea id="plgAlamat" name="alamat" required></textarea>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn-cancel" data-close-modal="modalPelanggan">Batal</button>
          <button type="submit" class="btn-submit" id="btnSimpanPlg">Simpan</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL PEMBAYARAN -->
  <div class="modal-backdrop" id="modalBayar" role="dialog" aria-modal="true" aria-labelledby="modalBayarTitle">
    <div class="modal-card">
      <div class="modal-header">
        <h2 id="modalBayarTitle">Pembayaran Transaksi</h2>
        <button type="button" class="modal-close" data-close-modal="modalBayar">&times;</button>
      </div>

      <div class="method-tabs">
        <button type="button" class="method-btn active" id="tabTunai" data-method="TUNAI">Tunai</button>
        <button type="button" class="method-btn" id="tabTransfer" data-method="TRANSFER">Transfer</button>
      </div>

      <div class="summary-row strong">
        <span>Total Tagihan</span>
        <span id="bayarTotalText">Rp 0</span>
      </div>

      <div id="panelTunai" style="margin-top:12px;">
        <div class="form-group">
          <label for="inputUangTunai">Uang Diterima (Rp)</label>
          <input type="number" id="inputUangTunai" min="0" step="any" placeholder="0">
          <div class="quick-money">
            <button type="button" data-quick="exact">Uang Pas</button>
            <button type="button" data-quick="10000">Rp 10.000</button>
            <button type="button" data-quick="20000">Rp 20.000</button>
            <button type="button" data-quick="50000">Rp 50.000</button>
            <button type="button" data-quick="100000">Rp 100.000</button>
          </div>
        </div>
        <div class="summary-row">
          <span>Kembalian</span>
          <span id="kembalianText">Rp 0</span>
        </div>
      </div>

      <div id="panelTransfer" style="display:none; margin-top:12px;">
        <div class="form-group">
          <label for="selectBank">Bank / E-Wallet Tujuan</label>
          <select id="selectBank">
            <option value="">-- Pilih Bank / E-Wallet --</option>
            <option value="BCA">BCA</option>
            <option value="BRI">BRI</option>
            <option value="BNI">BNI</option>
            <option value="Mandiri">Mandiri</option>
            <option value="DANA">DANA</option>
            <option value="OVO">OVO</option>
            <option value="QRIS">QRIS</option>
          </select>
        </div>
        <div class="form-group">
          <label for="inputNoRef">No. Referensi / Berita Transfer (Opsional)</label>
          <input type="text" id="inputNoRef" placeholder="Contoh: TRF-001">
        </div>
      </div>

      <label class="check-row">
        <input type="checkbox" id="checkCetakStruk" checked>
        <span>Cetak struk 58mm setelah transaksi</span>
      </label>

      <div id="bayarError" class="alert alert-err" style="display:none;"></div>

      <div class="modal-actions">
        <button type="button" class="btn-cancel" data-close-modal="modalBayar">Batal</button>
        <button type="button" class="btn-submit" id="btnKonfirmasiBayar">Proses Bayar</button>
      </div>
    </div>
  </div>

  <!-- MODAL STRUK -->
  <?php if ($receiptData !== null): ?>
    <div class="modal-backdrop <?= $autoPrintReceipt ? 'is-open' : '' ?>" id="modalStruk" role="dialog" aria-modal="true" aria-labelledby="modalStrukTitle">
      <div class="modal-card">
        <div class="modal-header no-print">
          <h2 id="modalStrukTitle">Struk Transaksi #<?= (int) $receiptData['id_transaksi'] ?></h2>
          <button type="button" class="modal-close" data-close-modal="modalStruk">&times;</button>
        </div>

        <div class="receipt-box">
          <div class="receipt-title">ADRIS WATER</div>
          <div class="receipt-sub">Depot Air Minum Isi Ulang</div>
          <div class="receipt-divider"></div>
          <div class="summary-row"><span>No. Trx</span><span>#<?= (int) $receiptData['id_transaksi'] ?></span></div>
          <div class="summary-row"><span>Tanggal</span><span><?= htmlspecialchars((string) $receiptData['tanggal'], ENT_QUOTES, 'UTF-8') ?></span></div>
          <div class="summary-row"><span>Kasir</span><span><?= htmlspecialchars((string) $receiptData['kasir'], ENT_QUOTES, 'UTF-8') ?></span></div>
          <div class="summary-row"><span>Pelanggan</span><span><?= htmlspecialchars((string) $receiptData['pelanggan'], ENT_QUOTES, 'UTF-8') ?></span></div>
          <div class="summary-row"><span>Metode</span><span><?= htmlspecialchars((string) $receiptData['metode'], ENT_QUOTES, 'UTF-8') ?></span></div>
          <?php if ($receiptData['metode'] === 'TRANSFER'): ?>
            <div class="summary-row"><span>Tujuan</span><span><?= htmlspecialchars((string) $receiptData['bank_tujuan'], ENT_QUOTES, 'UTF-8') ?></span></div>
            <div class="summary-row"><span>No. Ref</span><span><?= htmlspecialchars((string) $receiptData['no_ref'], ENT_QUOTES, 'UTF-8') ?></span></div>
          <?php endif; ?>
          <div class="receipt-divider"></div>
          <table class="receipt-table">
            <?php foreach ($receiptData['items'] as $it): ?>
              <tr>
                <td>
                  <?= htmlspecialchars((string) $it['nama_produk'], ENT_QUOTES, 'UTF-8') ?><br>
                  <?= (int) $it['qty'] ?> x <?= number_format((float) $it['harga'], 0, ',', '.') ?>
                </td>
                <td><?= number_format((float) $it['subtotal'], 0, ',', '.') ?></td>
              </tr>
            <?php endforeach; ?>
          </table>
          <div class="receipt-divider"></div>
          <div class="summary-row strong"><span>TOTAL</span><span>Rp <?= number_format((float) $receiptData['total'], 0, ',', '.') ?></span></div>
          <div class="summary-row"><span>BAYAR</span><span>Rp <?= number_format((float) $receiptData['bayar'], 0, ',', '.') ?></span></div>
          <div class="summary-row"><span>KEMBALI</span><span>Rp <?= number_format((float) $receiptData['kembalian'], 0, ',', '.') ?></span></div>
          <div class="receipt-sub" style="margin-top:8px; margin-bottom:0;">Terima kasih telah berbelanja</div>
        </div>

        <div class="modal-actions no-print" style="margin-top:16px;">
          <button type="button" class="btn-cancel" data-close-modal="modalStruk">Tutup</button>
          <button type="button" class="btn-submit" onclick="window.print()">Cetak Struk</button>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <script>
    const cart = new Map();

    function formatRp(num) {
      return 'Rp ' + Math.round(Number(num) || 0).toLocaleString('id-ID');
    }

    function openModalById(id) {
      document.getElementById(id)?.classList.add('is-open');
    }

    function closeModalById(id) {
      document.getElementById(id)?.classList.remove('is-open');
    }

    document.querySelectorAll('[data-close-modal]').forEach((btn) => {
      btn.addEventListener('click', () => closeModalById(btn.dataset.closeModal));
    });

    document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) closeModalById(backdrop.id);
      });
    });

    function getTotal() {
      let total = 0;
      cart.forEach((item) => { total += item.price * item.qty; });
      return total;
    }

    function syncProductHighlights() {
      document.querySelectorAll('.product-item').forEach((el) => {
        const id = Number(el.dataset.id);
        el.classList.toggle('selected', cart.has(id));
      });
    }

    function renderCart() {
      const cartList = document.getElementById('cartList');
      const totalText = document.getElementById('totalText');
      const cartJsonInput = document.getElementById('cartJsonInput');

      if (cart.size === 0) {
        cartList.innerHTML = '<div class="empty-cart">Klik tombol + pada produk untuk menambahkan.</div>';
        totalText.textContent = formatRp(0);
        cartJsonInput.value = '[]';
        syncProductHighlights();
        return;
      }

      const payload = [];
      let html = '';

      cart.forEach((item) => {
        const sub = item.price * item.qty;
        payload.push({ id_produk: item.id, qty: item.qty });
        html += `
          <div class="cart-item">
            <span class="cart-name">${item.name}</span>
            <input type="number" class="cart-qty" min="1" max="${item.stock}" value="${item.qty}" data-id="${item.id}" aria-label="Jumlah ${item.name}">
            <span class="cart-subtotal">${formatRp(sub)}</span>
            <button type="button" class="btn-remove" data-remove="${item.id}" title="Hapus">&times;</button>
          </div>
        `;
      });

      cartList.innerHTML = html;
      totalText.textContent = formatRp(getTotal());
      cartJsonInput.value = JSON.stringify(payload);
      syncProductHighlights();

      cartList.querySelectorAll('.cart-qty').forEach((input) => {
        input.addEventListener('change', () => {
          const id = Number(input.dataset.id);
          const item = cart.get(id);
          if (!item) return;
          let val = parseInt(input.value, 10);
          if (isNaN(val) || val < 1) val = 1;
          if (val > item.stock) {
            val = item.stock;
            alert('Jumlah melebihi stok tersedia (' + item.stock + ').');
          }
          item.qty = val;
          renderCart();
        });
      });

      cartList.querySelectorAll('[data-remove]').forEach((btn) => {
        btn.addEventListener('click', () => {
          cart.delete(Number(btn.dataset.remove));
          renderCart();
        });
      });
    }

    document.querySelectorAll('.product-item .btn-plus').forEach((btn) => {
      btn.addEventListener('click', () => {
        const itemEl = btn.closest('.product-item');
        const id = Number(itemEl.dataset.id);
        const name = itemEl.dataset.name;
        const price = Number(itemEl.dataset.price);
        const stock = Number(itemEl.dataset.stock);

        if (stock <= 0) {
          alert('Stok produk ini habis.');
          return;
        }

        const existing = cart.get(id);
        const nextQty = existing ? existing.qty + 1 : 1;
        if (nextQty > stock) {
          alert('Stok "' + name + '" hanya tersisa ' + stock + '.');
          return;
        }

        cart.set(id, { id, name, price, stock, qty: nextQty });
        renderCart();
      });
    });

    document.getElementById('btnHapusSemua')?.addEventListener('click', () => {
      cart.clear();
      renderCart();
    });

    document.getElementById('btnTransaksiBaru')?.addEventListener('click', () => {
      cart.clear();
      renderCart();
      document.getElementById('pelangganSelect').value = '';
    });

    document.getElementById('searchProduk')?.addEventListener('input', (e) => {
      const q = e.target.value.trim().toLowerCase();
      document.querySelectorAll('.product-item').forEach((el) => {
        const name = (el.dataset.name || '').toLowerCase();
        el.style.display = name.includes(q) ? '' : 'none';
      });
    });

    // Modal tambah pelanggan AJAX
    document.getElementById('btnOpenPelangganModal')?.addEventListener('click', () => {
      document.getElementById('plgError').style.display = 'none';
      openModalById('modalPelanggan');
    });

    document.getElementById('formPelangganAjax')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const errEl = document.getElementById('plgError');
      errEl.style.display = 'none';

      const formData = new FormData(e.target);
      formData.append('action', 'add_pelanggan_ajax');

      try {
        const res = await fetch('transaksi.php', { method: 'POST', body: formData });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          errEl.textContent = data.message || 'Gagal menambah pelanggan.';
          errEl.style.display = 'block';
          return;
        }

        const select = document.getElementById('pelangganSelect');
        const opt = document.createElement('option');
        opt.value = String(data.pelanggan.id_pelanggan);
        opt.textContent = data.pelanggan.nama_pelanggan;
        select.appendChild(opt);
        select.value = String(data.pelanggan.id_pelanggan);

        e.target.reset();
        closeModalById('modalPelanggan');
      } catch (err) {
        errEl.textContent = 'Terjadi kesalahan jaringan.';
        errEl.style.display = 'block';
      }
    });

    // Modal pembayaran
    let activeMethod = 'TUNAI';

    function updateKembalian() {
      const total = getTotal();
      const bayar = Number(document.getElementById('inputUangTunai').value || 0);
      const kembali = Math.max(0, bayar - total);
      document.getElementById('kembalianText').textContent = formatRp(kembali);
    }

    document.getElementById('btnOpenBayar')?.addEventListener('click', () => {
      const total = getTotal();
      if (total <= 0 || cart.size === 0) {
        alert('Daftar belanja masih kosong.');
        return;
      }

      activeMethod = 'TUNAI';
      document.getElementById('tabTunai').classList.add('active');
      document.getElementById('tabTransfer').classList.remove('active');
      document.getElementById('panelTunai').style.display = '';
      document.getElementById('panelTransfer').style.display = 'none';
      document.getElementById('bayarError').style.display = 'none';

      document.getElementById('bayarTotalText').textContent = formatRp(total);
      document.getElementById('inputUangTunai').value = String(Math.round(total));
      updateKembalian();
      openModalById('modalBayar');
    });

    document.querySelectorAll('.method-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        activeMethod = btn.dataset.method;
        document.querySelectorAll('.method-btn').forEach((b) => b.classList.remove('active'));
        btn.classList.add('active');
        document.getElementById('panelTunai').style.display = activeMethod === 'TUNAI' ? '' : 'none';
        document.getElementById('panelTransfer').style.display = activeMethod === 'TRANSFER' ? '' : 'none';
      });
    });

    document.getElementById('inputUangTunai')?.addEventListener('input', updateKembalian);

    document.querySelectorAll('[data-quick]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const q = btn.dataset.quick;
        const total = getTotal();
        document.getElementById('inputUangTunai').value = q === 'exact' ? String(Math.round(total)) : q;
        updateKembalian();
      });
    });

    document.getElementById('btnKonfirmasiBayar')?.addEventListener('click', () => {
      const total = getTotal();
      const errEl = document.getElementById('bayarError');
      errEl.style.display = 'none';

      document.getElementById('metodeInput').value = activeMethod;
      document.getElementById('cetakStrukInput').value = document.getElementById('checkCetakStruk').checked ? '1' : '0';

      if (activeMethod === 'TUNAI') {
        const uang = Number(document.getElementById('inputUangTunai').value || 0);
        if (uang < total) {
          errEl.textContent = 'Uang tunai kurang dari total tagihan.';
          errEl.style.display = 'block';
          return;
        }
        document.getElementById('uangBayarInput').value = String(uang);
        document.getElementById('bankTujuanInput').value = '';
        document.getElementById('noRefInput').value = '';
      } else {
        const bank = document.getElementById('selectBank').value;
        if (!bank) {
          errEl.textContent = 'Pilih bank / e-wallet tujuan transfer.';
          errEl.style.display = 'block';
          return;
        }
        document.getElementById('uangBayarInput').value = String(total);
        document.getElementById('bankTujuanInput').value = bank;
        document.getElementById('noRefInput').value = document.getElementById('inputNoRef').value.trim();
      }

      document.getElementById('checkoutForm').submit();
    });

    <?php if ($autoPrintReceipt && $receiptData !== null): ?>
      window.addEventListener('load', () => {
        setTimeout(() => window.print(), 250);
      });
    <?php endif; ?>
  </script>
</body>
</html>