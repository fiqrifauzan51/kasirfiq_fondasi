<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_cash_session_today();

$user        = current_user();
$client      = getSupabaseClient();
$cashSession = get_today_cash_session($user['id']);

/* =============================================================
   DATA BERSAMA (dipakai kedua role)
   ============================================================= */
$modalAwal = (float)($cashSession['modal_awal'] ?? 0);
$todayDate = date('Y-m-d');
$sessionId = (int)($cashSession['id'] ?? 0);

$todayQuery = array('select' => 'id,user_id,cash_session_id,transaction_code,created_at,total,payment_method,status');
if ($user['role'] === 'kasir') {
    $todayQuery['cash_session_id'] = 'eq.' . $sessionId;
} else {
    $todayQuery = array_merge($todayQuery, supabase_timestamp_range('created_at', $todayDate, $todayDate));
}
$todayTransactions = supabase_rows($client, 'transactions', $todayQuery);
$completedToday = array_values(array_filter($todayTransactions, function ($transaction) {
    return $transaction['status'] === 'completed';
}));
$totalPenjualan = array_sum(array_map(function ($transaction) {
    return (float)$transaction['total'];
}, $completedToday));
$jmlTransaksi = count($completedToday);

$todayExpensesQuery = array('select' => 'nominal', 'tanggal' => 'eq.' . $todayDate);
if ($user['role'] === 'kasir') $todayExpensesQuery['user_id'] = 'eq.' . (int)$user['id'];
$todayExpenses = supabase_rows($client, 'expenses', $todayExpensesQuery);
$totalPengeluaran = array_sum(array_map(function ($expense) {
    return (float)$expense['nominal'];
}, $todayExpenses));

$recentQuery = array(
    'select' => 'transaction_code,created_at,total,payment_method,status,user_id',
    'status' => 'neq.draft',
    'order' => 'created_at.desc',
    'limit' => 8,
);
if ($user['role'] === 'kasir') $recentQuery['cash_session_id'] = 'eq.' . $sessionId;
$recentTrx = $client->select('transactions', $recentQuery);
$usersById = array();
if ($user['role'] === 'admin') {
    foreach (supabase_rows($client, 'users', array('select' => 'id,name')) as $cashier) {
        $usersById[(int)$cashier['id']] = $cashier['name'];
    }
}
foreach ($recentTrx as &$recent) {
    if ($user['role'] === 'admin') {
        $recent['kasir_name'] = isset($usersById[(int)$recent['user_id']])
            ? $usersById[(int)$recent['user_id']]
            : '';
    }
}
unset($recent);

$todayTransactionIds = array_map(function ($transaction) {
    return (int)$transaction['id'];
}, $completedToday);
$todayItems = $todayTransactionIds
    ? supabase_rows($client, 'transaction_items', array(
        'select' => 'transaction_id,product_name,qty,subtotal',
        'transaction_id' => 'in.(' . implode(',', $todayTransactionIds) . ')',
    ))
    : array();
$totalItem = 0;
$topProductTotals = array();
foreach ($todayItems as $item) {
    $qty = (int)$item['qty'];
    $totalItem += $qty;
    $name = $item['product_name'];
    if (!isset($topProductTotals[$name])) $topProductTotals[$name] = array('qty' => 0, 'omzet' => 0);
    $topProductTotals[$name]['qty'] += $qty;
    $topProductTotals[$name]['omzet'] += (float)$item['subtotal'];
}
$topProds = array();
foreach ($topProductTotals as $name => $totals) {
    $topProds[] = array('product_name' => $name, 'qty' => $totals['qty'], 'omzet' => $totals['omzet']);
}
usort($topProds, function ($a, $b) {
    return $b['qty'] <=> $a['qty'];
});
$topProds = array_slice($topProds, 0, 5);

$today = array('total_penjualan' => $totalPenjualan, 'jml_transaksi' => $jmlTransaksi);

$pendapatanBersih = $totalPenjualan - $totalPengeluaran;
$kasSekarang      = $modalAwal + $totalPenjualan - $totalPengeluaran;

// Target harian
$dailyTarget = supabase_first($client, 'sales_targets', array(
    'select' => 'target_amount',
    'target_type' => 'eq.daily',
));
$target = (float)(isset($dailyTarget['target_amount']) ? $dailyTarget['target_amount'] : 1500000);
$targetPct = $target > 0 ? min(100, round($totalPenjualan / $target * 100)) : 0;
$targetSisa = max(0, $target - $totalPenjualan);

// Grafik 7 hari (admin) / per jam hari ini (kasir)
if ($user['role'] === 'admin') {
    $chartTransactions = supabase_rows($client, 'transactions', array_merge(array(
        'select' => 'created_at,total,status',
        'status' => 'eq.completed',
    ), supabase_timestamp_range('created_at', date('Y-m-d', strtotime('-6 days')), $todayDate)));
    $raw7 = array();
    foreach ($chartTransactions as $transaction) {
        $day = date('Y-m-d', strtotime($transaction['created_at']));
        if (!isset($raw7[$day])) $raw7[$day] = 0;
        $raw7[$day] += (float)$transaction['total'];
    }
    $chartLabels = []; $chartValues = [];
    for ($i=6;$i>=0;$i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $chartLabels[] = date('d/m', strtotime($d));
        $chartValues[] = (float)($raw7[$d] ?? 0);
    }
    $chartType = 'bar'; $chartTitle = 'Penjualan 7 Hari Terakhir';
} else {
    $rawJam = array();
    foreach ($completedToday as $transaction) {
        $hour = (int)date('H', strtotime($transaction['created_at']));
        if (!isset($rawJam[$hour])) $rawJam[$hour] = 0;
        $rawJam[$hour] += (float)$transaction['total'];
    }
    $chartLabels = []; $chartValues = [];
    $jamBuka = (int)date('H', strtotime($cashSession['created_at'] ?? 'now'));
    $jamNow  = (int)date('H');
    for ($j=$jamBuka; $j<=$jamNow; $j++) {
        $chartLabels[] = str_pad($j,2,'0',STR_PAD_LEFT).':00';
        $chartValues[] = (float)($rawJam[$j] ?? 0);
    }
    $chartType = 'bar'; $chartTitle = 'Penjualan Per Jam (Hari Ini)';
}

// Jumlah kasir aktif hari ini (admin only)
$kasirAktif = $user['role'] === 'admin'
    ? count(supabase_rows($client, 'cash_sessions', array(
        'select' => 'id',
        'tanggal' => 'eq.' . $todayDate,
        'status' => 'eq.open',
    )))
    : 0;

$store = supabase_first($client, 'store_settings', array('select' => 'store_name'));

function rp($n){ return 'Rp '.number_format((float)$n,0,',','.'); }
function tglIndo($dt){
    if (!$dt) return '-';
    $b=['','Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
    $d=new DateTime($dt); return $d->format('d').' '.$b[(int)$d->format('m')].' '.$d->format('Y').', '.$d->format('H:i');
}

$isKasir      = $user['role'] === 'kasir';
$pageTitle    = $isKasir ? 'Sesi Kasir' : 'Dashboard';
$pageSubtitle = $isKasir
    ? 'Selamat bekerja, ' . $user['name'] . ' · ' . date('d M Y')
    : 'Ringkasan operasional toko hari ini';
$activePage   = 'dashboard';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $isKasir ? 'Sesi Kasir' : 'Dashboard' ?> — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
<style>
/* ---- Shared grid ---- */
.dash-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:22px;}
@media(max-width:1100px){.dash-grid{grid-template-columns:repeat(2,1fr);}}
@media(max-width:580px){.dash-grid{grid-template-columns:1fr;}}

.stat-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-lg);
  padding:20px;display:flex;flex-direction:column;gap:10px;box-shadow:var(--shadow-card);}
.stat-card .ic{width:40px;height:40px;border-radius:12px;display:flex;align-items:center;justify-content:center;}
.stat-card .ic svg{width:20px;height:20px;}
.stat-card .lbl{font-size:12px;color:var(--ink-faint);font-weight:700;text-transform:uppercase;letter-spacing:.3px;}
.stat-card .val{font-family:'JetBrains Mono',monospace;font-size:20px;font-weight:800;line-height:1;}
.stat-card .sub{font-size:11.5px;color:var(--ink-faint);font-weight:600;}

.two-col{display:grid;grid-template-columns:2fr 1fr;gap:20px;margin-bottom:22px;}
@media(max-width:1050px){.two-col{grid-template-columns:1fr;}}

.chart-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);
  padding:22px;box-shadow:var(--shadow-card);}
.chart-card h3{font-size:14px;font-weight:800;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;}
.chart-canvas-wrap{position:relative;height:200px;}

/* ---- Kasir-only: sesi banner ---- */
.sesi-banner{
  background:linear-gradient(135deg,var(--primary),var(--primary-dark));
  border-radius:var(--radius-xl);padding:22px 26px;color:#fff;
  display:flex;align-items:center;justify-content:space-between;
  gap:20px;flex-wrap:wrap;margin-bottom:22px;
  box-shadow:0 8px 24px -12px rgba(91,79,232,.4);
}
.sesi-banner-left h2{font-size:17px;font-weight:800;margin-bottom:4px;}
.sesi-banner-left p{font-size:13px;opacity:.8;}
.sesi-banner-stats{display:flex;gap:24px;flex-wrap:wrap;}
.sesi-stat{text-align:center;}
.sesi-stat .sv{font-family:'JetBrains Mono',monospace;font-size:20px;font-weight:800;}
.sesi-stat .sl{font-size:11px;opacity:.75;font-weight:700;text-transform:uppercase;margin-top:2px;}
.sesi-actions{display:flex;gap:10px;flex-wrap:wrap;}
.btn-white{background:rgba(255,255,255,.18);border:1.5px solid rgba(255,255,255,.35);
  color:#fff;padding:10px 18px;border-radius:var(--radius-md);font-weight:700;
  font-size:13.5px;cursor:pointer;display:inline-flex;align-items:center;gap:7px;
  transition:background .15s;text-decoration:none;}
.btn-white:hover{background:rgba(255,255,255,.28);}
.btn-white-solid{background:#fff;color:var(--primary-dark);border:1.5px solid #fff;}
.btn-white-solid:hover{background:rgba(255,255,255,.9);}

/* ---- Target ---- */
.target-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);
  padding:22px;box-shadow:var(--shadow-card);}
.target-pct{font-family:'JetBrains Mono',monospace;font-size:36px;font-weight:800;
  color:var(--primary-dark);line-height:1;margin-bottom:4px;}
.target-desc{font-size:12.5px;color:var(--ink-faint);margin-bottom:12px;}
.progress-track{height:12px;background:var(--line);border-radius:999px;overflow:hidden;margin-bottom:10px;}
.progress-fill{height:100%;background:linear-gradient(90deg,var(--primary),var(--primary-dark));
  border-radius:999px;transition:width .5s ease;}
.target-row{display:flex;justify-content:space-between;font-size:12.5px;color:var(--ink-faint);}
.target-row b{color:var(--ink);font-family:'JetBrains Mono',monospace;}

/* ---- Kas card ---- */
.kas-card{background:var(--ink);border-radius:var(--radius-xl);padding:20px 22px;
  color:#fff;box-shadow:0 8px 24px -12px rgba(26,26,46,.4);}
.kas-card h3{font-size:12px;font-weight:700;opacity:.6;margin-bottom:6px;text-transform:uppercase;letter-spacing:.4px;}
.kas-card .kas-val{font-family:'JetBrains Mono',monospace;font-size:24px;font-weight:800;margin-bottom:14px;}
.kas-row{display:flex;justify-content:space-between;font-size:12.5px;opacity:.65;padding:3px 0;}
.kas-row b{font-family:'JetBrains Mono',monospace;opacity:1;}

/* ---- Top produk ---- */
.top-prod-item{display:flex;align-items:center;gap:11px;padding:10px 0;
  border-bottom:1px solid var(--line);}
.top-prod-item:last-child{border-bottom:none;}
.rank-num{width:24px;height:24px;border-radius:7px;font-size:11px;font-weight:800;
  display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.rank-1{background:var(--warning-tint);color:var(--warning);}
.rank-2{background:var(--line);color:var(--ink-soft);}
.rank-3{background:var(--danger-tint);color:var(--danger);}
.rank-n{background:var(--primary-tint);color:var(--primary-dark);}
.top-prod-info{flex:1;min-width:0;}
.top-prod-name{font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.top-prod-qty{font-size:11.5px;color:var(--ink-faint);}
.top-prod-omzet{font-family:'JetBrains Mono',monospace;font-size:12.5px;font-weight:700;color:var(--primary-dark);}

/* ---- Tabel ---- */
.recent-table{width:100%;border-collapse:collapse;}
.recent-table th{font-size:11px;text-transform:uppercase;letter-spacing:.4px;color:var(--ink-faint);
  font-weight:800;padding:0 12px 10px;text-align:left;}
.recent-table td{padding:11px 12px;font-size:13px;border-top:1px solid var(--line);}
.badge{display:inline-flex;align-items:center;gap:4px;font-size:11px;font-weight:700;padding:3px 9px;border-radius:999px;}
.badge-green{background:var(--success-tint);color:var(--success);}
.badge-red{background:var(--danger-tint);color:var(--danger);}
.badge-violet{background:var(--primary-tint);color:var(--primary-dark);}

.empty-state{text-align:center;padding:30px;color:var(--ink-faint);font-size:13px;font-weight:600;}

/* ---- Admin only: kasir aktif ---- */
.kasir-aktif-card{background:var(--success-tint);border:1.5px solid rgba(15,169,104,.3);
  border-radius:var(--radius-lg);padding:14px 18px;display:flex;align-items:center;
  justify-content:space-between;margin-bottom:18px;}
.kasir-aktif-card .ka-left{display:flex;align-items:center;gap:11px;}
.kasir-aktif-card .ka-num{font-family:'JetBrains Mono',monospace;font-size:26px;font-weight:800;color:var(--success);}
.kasir-aktif-card .ka-lbl{font-size:13px;font-weight:700;color:var(--success);}

/* ---- Clock (kasir) ---- */
.live-clock{font-family:'JetBrains Mono',monospace;font-size:13px;font-weight:700;
  color:rgba(255,255,255,.7);background:rgba(0,0,0,.15);padding:5px 12px;border-radius:999px;}
</style>
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">

<?php if ($isKasir): ?>
<!-- ============================================================
     TAMPILAN KASIR
     ============================================================ -->

      <!-- Sesi banner -->
      <div class="sesi-banner">
        <div class="sesi-banner-left">
          <h2>Sesi Kasir Aktif <span class="live-clock" id="liveClock"></span></h2>
          <p>Modal awal Rp <?= number_format($modalAwal,0,',','.') ?>
            <?php if($cashSession['catatan']??''): ?> · "<?= htmlspecialchars($cashSession['catatan']) ?>"<?php endif; ?>
          </p>
        </div>
        <div class="sesi-banner-stats">
          <div class="sesi-stat">
            <div class="sv"><?= $jmlTransaksi ?></div>
            <div class="sl">Transaksi</div>
          </div>
          <div class="sesi-stat">
            <div class="sv"><?= $totalItem ?></div>
            <div class="sl">Item Terjual</div>
          </div>
          <div class="sesi-stat">
            <div class="sv"><?= rp($totalPenjualan) ?></div>
            <div class="sl">Total Penjualan</div>
          </div>
        </div>
        <div class="sesi-actions">
          <a href="transaksi.php" class="btn-white btn-white-solid">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 3h12l-1.5 12.5a2 2 0 0 1-2 1.5H9.5a2 2 0 0 1-2-1.5L6 3Z"/><path d="M9 8h6"/></svg>
            Transaksi Baru
          </a>
          <a href="tutup-kasir.php" class="btn-white">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            Tutup Kasir
          </a>
        </div>
      </div>

      <!-- 4 Stat cards kasir -->
      <div class="dash-grid">
        <div class="stat-card">
          <div class="ic icon-violet">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3h12l-1.5 12.5a2 2 0 0 1-2 1.5H9.5a2 2 0 0 1-2-1.5L6 3Z"/></svg>
          </div>
          <div class="lbl">Total Penjualan</div>
          <div class="val"><?= rp($totalPenjualan) ?></div>
          <div class="sub"><?= $jmlTransaksi ?> transaksi selesai</div>
        </div>
        <div class="stat-card">
          <div class="ic icon-green">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
          </div>
          <div class="lbl">Estimasi Kas di Tangan</div>
          <div class="val"><?= rp($kasSekarang) ?></div>
          <div class="sub">Modal + Penjualan</div>
        </div>
        <div class="stat-card">
          <div class="ic icon-amber">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 3H8L4 7h16l-4-4Z"/></svg>
          </div>
          <div class="lbl">Item Terjual</div>
          <div class="val"><?= $totalItem ?></div>
          <div class="sub">dalam sesi ini</div>
        </div>
        <div class="stat-card">
          <div class="ic" style="background:<?= $targetPct>=100?'var(--success-tint)':'var(--primary-tint)' ?>;">
            <svg viewBox="0 0 24 24" fill="none" stroke="<?= $targetPct>=100?'var(--success)':'var(--primary-dark)' ?>" stroke-width="2" stroke-linecap="round"><path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/></svg>
          </div>
          <div class="lbl">Pencapaian Target</div>
          <div class="val" style="color:<?= $targetPct>=100?'var(--success)':'var(--primary-dark)' ?>"><?= $targetPct ?>%</div>
          <div class="sub"><?= $targetPct>=100 ? '🎉 Target tercapai!' : 'Sisa '.rp($targetSisa) ?></div>
        </div>
      </div>

      <!-- Grafik per jam + Top produk -->
      <div class="two-col">
        <div class="chart-card">
          <h3><?= $chartTitle ?>
            <span style="font-size:11.5px;font-weight:600;color:var(--ink-faint);">Total: <?= rp(array_sum($chartValues)) ?></span>
          </h3>
          <?php if(empty($chartValues) || array_sum($chartValues) === 0.0): ?>
            <div class="empty-state">Belum ada transaksi dalam sesi ini.</div>
          <?php else: ?>
          <div class="chart-canvas-wrap"><canvas id="chartUtama"></canvas></div>
          <?php endif; ?>
        </div>

        <div style="display:flex;flex-direction:column;gap:16px;">
          <!-- Progress target -->
          <div class="target-card">
            <div style="font-size:12px;font-weight:800;color:var(--ink-faint);text-transform:uppercase;letter-spacing:.3px;margin-bottom:10px;">Target Harian</div>
            <div class="target-pct"><?= $targetPct ?>%</div>
            <div class="target-desc"><?= $targetPct>=100 ? '🎉 Target hari ini tercapai!' : 'Perlu tambah '.rp($targetSisa).' lagi' ?></div>
            <div class="progress-track"><div class="progress-fill" style="width:<?= $targetPct ?>%"></div></div>
            <div class="target-row">
              <span>Dicapai <b><?= rp($totalPenjualan) ?></b></span>
              <span>Target <b><?= rp($target) ?></b></span>
            </div>
          </div>
          <!-- Kas -->
          <div class="kas-card">
            <h3>Estimasi Uang Kas</h3>
            <div class="kas-val"><?= rp($kasSekarang) ?></div>
            <div class="kas-row"><span>Modal Awal</span><b><?= rp($modalAwal) ?></b></div>
            <div class="kas-row"><span>+ Penjualan</span><b><?= rp($totalPenjualan) ?></b></div>
          </div>
        </div>
      </div>

      <!-- Transaksi terbaru kasir ini -->
      <div class="chart-card" style="margin-bottom:22px;">
        <h3>Transaksi Terbaru — Sesi Ini
          <a href="riwayat.php" style="font-size:12px;font-weight:700;color:var(--primary-dark);">Lihat semua →</a>
        </h3>
        <?php if(empty($recentTrx)): ?>
          <div class="empty-state">Belum ada transaksi. Ayo mulai! →<a href="transaksi.php" style="color:var(--primary-dark);font-weight:700;"> Buka Kasir</a></div>
        <?php else: ?>
        <table class="recent-table">
          <thead><tr>
            <th>ID</th><th>Waktu</th><th>Total</th><th>Metode</th><th>Status</th>
          </tr></thead>
          <tbody>
          <?php foreach($recentTrx as $r): ?>
          <tr>
            <td class="font-mono" style="font-weight:700;color:var(--primary-dark);font-size:12px;">#<?= htmlspecialchars($r['transaction_code']) ?></td>
            <td style="color:var(--ink-faint);font-size:12.5px;"><?= date('H:i', strtotime($r['created_at'])) ?></td>
            <td class="font-mono" style="font-weight:700;"><?= rp($r['total']) ?></td>
            <td><span class="badge badge-violet"><?= htmlspecialchars($r['payment_method']) ?></span></td>
            <td><span class="badge <?= $r['status']==='completed'?'badge-green':'badge-red' ?>"><?= $r['status']==='completed'?'Selesai':'Refund' ?></span></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>

      <!-- Top produk kasir -->
      <?php if(!empty($topProds)): ?>
      <div class="chart-card">
        <h3>Produk Terlaris — Sesi Ini</h3>
        <?php foreach($topProds as $i=>$p): ?>
        <div class="top-prod-item">
          <div class="rank-num <?= ['rank-1','rank-2','rank-3','rank-n','rank-n'][$i] ?>"><?= $i+1 ?></div>
          <div class="top-prod-info">
            <div class="top-prod-name"><?= htmlspecialchars($p['product_name']) ?></div>
            <div class="top-prod-qty"><?= (int)$p['qty'] ?> terjual</div>
          </div>
          <div class="top-prod-omzet"><?= rp($p['omzet']) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

<?php else: ?>
<!-- ============================================================
     TAMPILAN ADMIN
     ============================================================ -->

      <!-- Kasir aktif hari ini -->
      <div class="kasir-aktif-card">
        <div class="ka-left">
          <div class="ka-num"><?= $kasirAktif ?></div>
          <div class="ka-lbl">Kasir aktif hari ini</div>
        </div>
        <a href="riwayat.php" style="font-size:12.5px;font-weight:700;color:var(--success);">Lihat semua transaksi →</a>
      </div>

      <!-- 4 Stat cards admin -->
      <div class="dash-grid">
        <div class="stat-card">
          <div class="ic icon-violet">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3h12l-1.5 12.5a2 2 0 0 1-2 1.5H9.5a2 2 0 0 1-2-1.5L6 3Z"/></svg>
          </div>
          <div class="lbl">Total Penjualan Hari Ini</div>
          <div class="val"><?= rp($totalPenjualan) ?></div>
          <div class="sub"><?= $jmlTransaksi ?> transaksi · <?= $totalItem ?> item</div>
        </div>
        <div class="stat-card">
          <div class="ic icon-green">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
          </div>
          <div class="lbl">Pendapatan Bersih</div>
          <div class="val" style="<?= $pendapatanBersih<0?'color:var(--danger)':'' ?>"><?= rp($pendapatanBersih) ?></div>
          <div class="sub">Penjualan − Pengeluaran</div>
        </div>
        <div class="stat-card">
          <div class="ic icon-red">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 7 17l-4-4M22 4l-10 10"/></svg>
          </div>
          <div class="lbl">Total Pengeluaran</div>
          <div class="val" style="color:var(--danger);"><?= rp($totalPengeluaran) ?></div>
          <div class="sub">Seluruh pengeluaran hari ini</div>
        </div>
        <div class="stat-card">
          <div class="ic icon-amber">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="2" y="6" width="20" height="12" rx="3"/><path d="M12 12h.01"/></svg>
          </div>
          <div class="lbl">Estimasi Kas Toko</div>
          <div class="val"><?= rp($kasSekarang) ?></div>
          <div class="sub">Modal + Penjualan − Pengeluaran</div>
        </div>
      </div>

      <!-- Grafik + Target + Kas -->
      <div class="two-col">
        <div class="chart-card">
          <h3><?= $chartTitle ?>
            <span style="font-size:11.5px;font-weight:600;color:var(--ink-faint);">Total: <?= rp(array_sum($chartValues)) ?></span>
          </h3>
          <div class="chart-canvas-wrap"><canvas id="chartUtama"></canvas></div>
        </div>
        <div style="display:flex;flex-direction:column;gap:16px;">
          <div class="target-card">
            <div style="font-size:12px;font-weight:800;color:var(--ink-faint);text-transform:uppercase;letter-spacing:.3px;margin-bottom:10px;">Target Harian</div>
            <div class="target-pct"><?= $targetPct ?>%</div>
            <div class="target-desc"><?= $targetPct>=100 ? '🎉 Target hari ini tercapai!' : 'Perlu '.rp($targetSisa).' lagi' ?></div>
            <div class="progress-track"><div class="progress-fill" style="width:<?= $targetPct ?>%"></div></div>
            <div class="target-row">
              <span>Dicapai <b><?= rp($totalPenjualan) ?></b></span>
              <span>Target <b><?= rp($target) ?></b></span>
            </div>
          </div>
          <div class="kas-card">
            <h3>Estimasi Kas Toko</h3>
            <div class="kas-val"><?= rp($kasSekarang) ?></div>
            <div class="kas-row"><span>Modal Awal Kasir</span><b><?= rp($modalAwal) ?></b></div>
            <div class="kas-row"><span>+ Penjualan</span><b><?= rp($totalPenjualan) ?></b></div>
            <div class="kas-row"><span>− Pengeluaran</span><b><?= rp($totalPengeluaran) ?></b></div>
          </div>
        </div>
      </div>

      <!-- Tabel terbaru + Top produk -->
      <div class="two-col">
        <div class="chart-card">
          <h3>Transaksi Terbaru
            <a href="riwayat.php" style="font-size:12px;font-weight:700;color:var(--primary-dark);">Lihat semua →</a>
          </h3>
          <?php if(empty($recentTrx)): ?>
            <div class="empty-state">Belum ada transaksi hari ini.</div>
          <?php else: ?>
          <table class="recent-table">
            <thead><tr><th>ID</th><th>Waktu</th><th>Kasir</th><th>Total</th><th>Metode</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach($recentTrx as $r): ?>
            <tr>
              <td class="font-mono" style="font-weight:700;color:var(--primary-dark);font-size:12px;">#<?= htmlspecialchars($r['transaction_code']) ?></td>
              <td style="color:var(--ink-faint);font-size:12px;"><?= date('H:i', strtotime($r['created_at'])) ?></td>
              <td style="font-size:12.5px;"><?= htmlspecialchars($r['kasir_name'] ?? '-') ?></td>
              <td class="font-mono" style="font-weight:700;"><?= rp($r['total']) ?></td>
              <td><span class="badge badge-violet"><?= htmlspecialchars($r['payment_method']) ?></span></td>
              <td><span class="badge <?= $r['status']==='completed'?'badge-green':'badge-red' ?>"><?= $r['status']==='completed'?'Selesai':'Refund' ?></span></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <?php endif; ?>
        </div>
        <div class="chart-card">
          <h3>Produk Terlaris Hari Ini</h3>
          <?php if(empty($topProds)): ?>
            <div class="empty-state">Belum ada penjualan hari ini.</div>
          <?php else: ?>
          <?php foreach($topProds as $i=>$p): ?>
          <div class="top-prod-item">
            <div class="rank-num <?= ['rank-1','rank-2','rank-3','rank-n','rank-n'][$i] ?>"><?= $i+1 ?></div>
            <div class="top-prod-info">
              <div class="top-prod-name"><?= htmlspecialchars($p['product_name']) ?></div>
              <div class="top-prod-qty"><?= (int)$p['qty'] ?> terjual</div>
            </div>
            <div class="top-prod-omzet"><?= rp($p['omzet']) ?></div>
          </div>
          <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

<?php endif; ?>

    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<script>
<?php if(!empty($chartValues) && array_sum($chartValues) > 0): ?>
const ctx = document.getElementById('chartUtama');
if (ctx) {
  const grad = ctx.getContext('2d').createLinearGradient(0,0,0,200);
  grad.addColorStop(0,'rgba(91,79,232,0.85)');
  grad.addColorStop(1,'rgba(91,79,232,0.4)');
  new Chart(ctx, {
    type: 'bar',
    data: {
      labels: <?= json_encode($chartLabels) ?>,
      datasets:[{
        label: 'Penjualan',
        data: <?= json_encode($chartValues) ?>,
        backgroundColor: <?= json_encode(array_map(function($v){ return $v>0 ? 'rgba(91,79,232,0.85)' : 'rgba(91,79,232,0.15)'; }, $chartValues)) ?>,
        borderRadius: 8, borderSkipped: false,
        hoverBackgroundColor: 'rgba(91,79,232,1)',
      }]
    },
    options:{
      responsive:true, maintainAspectRatio:false,
      plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>'Rp '+Number(c.parsed.y).toLocaleString('id-ID')}}},
      scales:{
        x:{grid:{display:false},ticks:{font:{size:11}}},
        y:{grid:{color:'#EBEBF2'},ticks:{font:{size:11},callback:v=>'Rp '+(v>=1000000?(v/1000000).toFixed(1)+'jt':v>=1000?(v/1000).toFixed(0)+'rb':v)}}
      }
    }
  });
}
<?php endif; ?>

<?php if($isKasir): ?>
// Jam digital live
function updateClock(){
  const now = new Date();
  document.getElementById('liveClock').textContent =
    String(now.getHours()).padStart(2,'0') + ':' +
    String(now.getMinutes()).padStart(2,'0') + ':' +
    String(now.getSeconds()).padStart(2,'0');
}
updateClock(); setInterval(updateClock, 1000);
<?php endif; ?>
</script>
</body>
</html>
