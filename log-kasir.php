<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_cash_session_today();

$user = current_user();
$pdo = getDbConnection();

// -------------------- FILTER --------------------
$dateFrom = $_GET['dari'] ?? date('Y-m-01');
$dateTo   = $_GET['sampai'] ?? date('Y-m-d');
$kasirId  = $_GET['kasir'] ?? '';

$where  = ['cs.tanggal BETWEEN ? AND ?'];
$params = [$dateFrom, $dateTo];

if ($user['role'] === 'kasir') {
    $where[] = 'cs.user_id = ?';
    $params[] = $user['id'];
} elseif ($kasirId !== '') {
    $where[] = 'cs.user_id = ?';
    $params[] = (int) $kasirId;
}

$whereSql = implode(' AND ', $where);

$sql = "SELECT cs.*, u.name AS kasir_name,
               COALESCE(COUNT(CASE WHEN t.status='completed' THEN 1 END), 0) AS total_transactions,
               COALESCE(SUM(CASE WHEN t.status='completed' THEN t.total ELSE 0 END), 0) AS total_sales,
               COALESCE(SUM(CASE WHEN t.status='completed' AND t.payment_method='Cash' THEN t.total ELSE 0 END), 0) AS cash_sales,
               COALESCE(SUM(CASE WHEN t.status='completed' AND t.payment_method!='Cash' THEN t.total ELSE 0 END), 0) AS non_cash_sales
        FROM cash_sessions cs
        JOIN users u ON u.id = cs.user_id
        LEFT JOIN transactions t ON t.cash_session_id = cs.id
        WHERE $whereSql
        GROUP BY cs.id
        ORDER BY cs.tanggal DESC, cs.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// Daftar kasir untuk filter (admin only)
$kasirList = [];
if ($user['role'] === 'admin') {
    $kasirList = $pdo->query("SELECT id, name FROM users WHERE role = 'kasir' ORDER BY name")->fetchAll();
}

$pageTitle = 'Log Kasir';
$pageSubtitle = 'Riwayat pembukaan dan penutupan kasir dengan rekap penjualan';
$activePage = 'log-kasir';

function rp($n){ return 'Rp ' . number_format((float)$n, 0, ',', '.'); }
function tgl_indo($dt){
    if (!$dt) return '-';
    $b = ['','Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
    $d = new DateTime($dt);
    return $d->format('d') . ' ' . $b[(int)$d->format('m')] . ' ' . $d->format('Y') . ', ' . $d->format('H:i');
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Log Kasir — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
/* ---- Filter tetap seperti sebelumnya ---- */
.filter-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);padding:18px 22px;margin-bottom:22px;box-shadow:var(--shadow-card);}

/* ---- Sesi Card ---- */
.session-card{
  background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);
  margin-bottom:22px;overflow:hidden;box-shadow:var(--shadow-card);
}
.session-header{
  padding:16px 22px;background:var(--bg);border-bottom:1px solid var(--line);
  display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;
}
.session-header .left{display:flex;align-items:center;gap:14px;flex-wrap:wrap;}
.session-header .date{font-weight:700;font-size:14px;}
.session-header .kasir{font-weight:600;color:var(--ink-soft);}
.session-header .status{
  font-size:12px;font-weight:700;padding:4px 12px;border-radius:999px;
}
.status-open{background:var(--success-tint);color:var(--success);}
.status-closed{background:var(--primary-tint);color:var(--primary-dark);}

.session-body{padding:20px 22px;}

/* 4 statistik dalam 2 kolom */
.stats-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px 20px;margin-bottom:20px;}
.stat-item{display:flex;flex-direction:column;}
.stat-item .lbl{font-size:11px;font-weight:700;color:var(--ink-faint);text-transform:uppercase;letter-spacing:.3px;}
.stat-item .val{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:14px;margin-top:2px;}

/* Rincian penjualan */
.sales-breakdown{
  background:var(--bg);border-radius:var(--radius-lg);padding:16px 20px;
  display:grid;grid-template-columns:1fr 1fr;gap:8px 20px;
}
.sales-item{display:flex;justify-content:space-between;align-items:center;padding:4px 0;}
.sales-item .lb{font-size:13px;font-weight:600;color:var(--ink-soft);}
.sales-item .vl{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:14px;}
.sales-item.total .lb{font-weight:800;color:var(--ink);}
.sales-item.total .vl{font-size:18px;color:var(--primary-dark);}
.sales-item .vl.cash{color:var(--success);}
.sales-item .vl.non-cash{color:var(--primary);}
.sales-item .vl.big{font-size:18px;}
/* Baris total penjualan (besar) mengambil 2 kolom */
.sales-item.full{grid-column:1 / -1;border-bottom:1px solid var(--line-strong);padding-bottom:8px;margin-bottom:4px;}
.sales-item.full .lb{font-size:15px;font-weight:800;color:var(--ink);}
.sales-item.full .vl{font-size:20px;}
/* Baris TOTAL PENJUALAN di bawah */
.sales-item.grand{grid-column:1 / -1;border-top:1px solid var(--line-strong);padding-top:10px;margin-top:4px;}
.sales-item.grand .lb{font-size:15px;font-weight:800;color:var(--ink);}
.sales-item.grand .vl{font-size:20px;color:var(--primary-dark);}

@media(max-width:600px){
  .stats-grid{grid-template-columns:1fr;gap:8px;}
  .sales-breakdown{grid-template-columns:1fr;}
  .sales-item.full,.sales-item.grand{grid-column:1;}
}
</style>
</head>
<body>

<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>

  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>

    <div class="page-body">

      <!-- Filter -->
      <div class="filter-card">
        <form method="GET" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end;">
          <div class="form-group" style="margin:0;">
            <label>Dari Tanggal</label>
            <input type="date" name="dari" class="form-control" value="<?php echo htmlspecialchars($dateFrom); ?>">
          </div>
          <div class="form-group" style="margin:0;">
            <label>Sampai Tanggal</label>
            <input type="date" name="sampai" class="form-control" value="<?php echo htmlspecialchars($dateTo); ?>">
          </div>
          <?php if ($user['role'] === 'admin'): ?>
          <div class="form-group" style="margin:0;min-width:180px;">
            <label>Kasir</label>
            <select name="kasir" class="form-control">
              <option value="">Semua Kasir</option>
              <?php foreach ($kasirList as $k): ?>
                <option value="<?php echo $k['id']; ?>" <?php echo ($kasirId == $k['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($k['name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>
          <button type="submit" class="btn btn-primary">Terapkan Filter</button>
          <a href="log-kasir.php" class="btn btn-secondary">Reset</a>
        </form>
      </div>

      <!-- Daftar Sesi (Card) -->
      <?php if (empty($logs)): ?>
        <div style="text-align:center;padding:40px;color:var(--ink-faint);font-weight:600;">Belum ada data pada periode ini.</div>
      <?php else: foreach ($logs as $log): ?>
        <?php
          $isOpen = $log['status'] === 'open';
          $statusClass = $isOpen ? 'status-open' : 'status-closed';
          $statusLabel = $isOpen ? 'Masih Aktif' : 'Ditutup';
          $closedAt = $log['closed_at'] ? tgl_indo($log['closed_at']) : '-';
          $transCount = (int)$log['total_transactions'];
          $totalSales = (float)$log['total_sales'];
          $cashSales  = (float)$log['cash_sales'];
          $nonCashSales = (float)$log['non_cash_sales'];
        ?>
        <div class="session-card">
          <div class="session-header">
            <div class="left">
              <span class="date"><?php echo tgl_indo($log['created_at']); ?></span>
              <span class="kasir">· <?php echo htmlspecialchars($log['kasir_name']); ?></span>
              <span class="status <?php echo $statusClass; ?>"><?php echo $statusLabel; ?></span>
            </div>
            <?php if ($isOpen): ?>
              <span class="badge badge-green">● Aktif</span>
            <?php else: ?>
              <span class="badge badge-violet">Ditutup</span>
            <?php endif; ?>
          </div>
          <div class="session-body">
            <!-- 4 statistik -->
            <div class="stats-grid">
              <div class="stat-item">
                <span class="lbl">Waktu Buka</span>
                <span class="val"><?php echo tgl_indo($log['created_at']); ?></span>
              </div>
              <div class="stat-item">
                <span class="lbl">Waktu Tutup</span>
                <span class="val"><?php echo $isOpen ? 'Masih Aktif' : $closedAt; ?></span>
              </div>
              <div class="stat-item">
                <span class="lbl">Modal Awal</span>
                <span class="val"><?php echo rp($log['modal_awal']); ?></span>
              </div>
              <div class="stat-item">
                <span class="lbl">Jumlah Transaksi</span>
                <span class="val"><?php echo $transCount; ?> transaksi</span>
              </div>
            </div>

            <!-- Rincian Penjualan -->
            <div class="sales-breakdown">
              <!-- Total Penjualan (baris besar) -->
              <div class="sales-item full">
                <span class="lb">Total Penjualan</span>
                <span class="vl big"><?php echo rp($totalSales); ?></span>
              </div>
              <!-- TUNAI -->
              <div class="sales-item">
                <span class="lb">TUNAI</span>
                <span class="vl cash"><?php echo rp($cashSales); ?></span>
              </div>
              <!-- NON TUNAI -->
              <div class="sales-item">
                <span class="lb">NON TUNAI</span>
                <span class="vl non-cash"><?php echo rp($nonCashSales); ?></span>
              </div>
              <!-- TOTAL PENJUALAN (ulang) -->
              <div class="sales-item grand">
                <span class="lb">TOTAL PENJUALAN</span>
                <span class="vl"><?php echo rp($totalSales); ?></span>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; endif; ?>

    </div>

    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

</body>
</html>