<?php
/* =============================================================
   KASIR.FIQ — Laporan Penjualan
   Filter periode, ringkasan statistik, seluruh produk,
   penjualan per metode bayar, grafik Chart.js,
   export CSV + cetak.
   ============================================================= */
require_once __DIR__ . '/includes/auth.php';
require_login();
require_cash_session_today();

$user = current_user();
$client = getSupabaseClient();

/* ----------------------------------------------------------
   EXPORT CSV
   ---------------------------------------------------------- */
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    // params diambil dari GET juga
}

/* ----------------------------------------------------------
   PERIODE FILTER
   ---------------------------------------------------------- */
$periode = $_GET['periode'] ?? 'hari_ini';
$tglFrom = $_GET['dari']    ?? date('Y-m-d');
$tglTo   = $_GET['sampai']  ?? date('Y-m-d');

switch ($periode) {
    case 'hari_ini':
        $tglFrom = $tglTo = date('Y-m-d'); break;
    case 'kemarin':
        $tglFrom = $tglTo = date('Y-m-d', strtotime('-1 day')); break;
    case 'minggu_ini':
        $tglFrom = date('Y-m-d', strtotime('monday this week'));
        $tglTo   = date('Y-m-d'); break;
    case 'bulan_ini':
        $tglFrom = date('Y-m-01');
        $tglTo   = date('Y-m-d'); break;
    case 'custom':
        $tglFrom = $_GET['dari']    ?? date('Y-m-d');
        $tglTo   = $_GET['sampai']  ?? date('Y-m-d');
        break;
}

$reportTransactions = supabase_rows($client, 'transactions', array_merge(array(
    'select' => '*',
), supabase_timestamp_range('created_at', $tglFrom, $tglTo)));
$completedTransactions = array_values(array_filter($reportTransactions, function ($transaction) {
    return $transaction['status'] === 'completed';
}));
$totalSales = array_sum(array_map(function ($transaction) {
    return (float)$transaction['total'];
}, $completedTransactions));
$totalDiscount = array_sum(array_map(function ($transaction) {
    return (float)$transaction['discount'];
}, $completedTransactions));
$stat = array(
    'jml_trx' => count($completedTransactions),
    'total_penjualan' => $totalSales,
    'avg_trx' => count($completedTransactions) ? $totalSales / count($completedTransactions) : 0,
    'total_diskon' => $totalDiscount,
    'jml_refund' => 0,
);

$completedIds = array_map(function ($transaction) {
    return (int)$transaction['id'];
}, $completedTransactions);
$items = $completedIds
    ? supabase_rows($client, 'transaction_items', array(
        'select' => 'transaction_id,product_id,qty,subtotal',
        'transaction_id' => 'in.(' . implode(',', $completedIds) . ')',
    ))
    : array();
$itemTerjual = array_sum(array_map(function ($item) {
    return (int)$item['qty'];
}, $items));

$methodTotals = array();
$transactionsByDate = array();
foreach ($completedTransactions as $transaction) {
    $method = $transaction['payment_method'];
    $methodKey = $method === null ? '' : $method;
    if (!isset($methodTotals[$methodKey])) {
        $methodTotals[$methodKey] = array(
            'payment_method' => $method,
            'jml' => 0,
            'total' => 0,
        );
    }
    $methodTotals[$methodKey]['jml']++;
    $methodTotals[$methodKey]['total'] += (float)$transaction['total'];

    $day = date('Y-m-d', strtotime($transaction['created_at']));
    if (!isset($transactionsByDate[$day])) $transactionsByDate[$day] = 0;
    $transactionsByDate[$day] += (float)$transaction['total'];
}
$byMetode = array_values($methodTotals);
usort($byMetode, function ($a, $b) {
    return $b['total'] <=> $a['total'];
});
$grafikData = array();
foreach ($transactionsByDate as $date => $total) {
    $grafikData[] = array('tgl' => $date, 'total' => $total);
}

$products = supabase_rows($client, 'products', array('select' => 'id,name,price', 'order' => 'name.asc'));
$productTotals = array();
foreach ($items as $item) {
    $productId = $item['product_id'] === null ? null : (int)$item['product_id'];
    if ($productId === null) continue;
    if (!isset($productTotals[$productId])) $productTotals[$productId] = array('qty' => 0, 'omzet' => 0);
    $productTotals[$productId]['qty'] += (int)$item['qty'];
    $productTotals[$productId]['omzet'] += (float)$item['subtotal'];
}
$seluruhProduk = array();
foreach ($products as $product) {
    $totals = isset($productTotals[(int)$product['id']])
        ? $productTotals[(int)$product['id']]
        : array('qty' => 0, 'omzet' => 0);
    $seluruhProduk[] = array(
        'product_name' => $product['name'],
        'price' => $product['price'],
        'total_qty' => $totals['qty'],
        'total_omzet' => $totals['omzet'],
    );
}

/* ----------------------------------------------------------
   EXPORT CSV
   ---------------------------------------------------------- */
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="laporan_'.$tglFrom.'_'.$tglTo.'.csv"');
    $out = fopen('php://output','w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8
    fputcsv($out, ['ID','Kode Transaksi','Waktu','Kasir','Pelanggan','Metode','Subtotal','Diskon','Total','Status']);

    $cashierNames = array();
    foreach (supabase_rows($client, 'users', array('select' => 'id,name')) as $cashier) {
        $cashierNames[(int)$cashier['id']] = $cashier['name'];
    }
    usort($reportTransactions, function ($a, $b) {
        return strcmp($a['created_at'], $b['created_at']);
    });
    foreach ($reportTransactions as $r) {
        if ($r['status'] === 'draft') continue;
        $r['kasir'] = isset($cashierNames[(int)$r['user_id']])
            ? $cashierNames[(int)$r['user_id']]
            : '';
        fputcsv($out, [$r['id'],$r['transaction_code'],$r['created_at'],$r['kasir'],
            $r['customer_name']??'-',$r['payment_method'],$r['subtotal'],$r['discount'],$r['total'],$r['status']]);
    }
    fclose($out); exit;
}

/* ----------------------------------------------------------
   DATA GRAFIK UNTUK JS
   ---------------------------------------------------------- */
$grafikLabels = [];
$grafikValues = [];
// Isi semua hari dalam range (termasuk hari tanpa transaksi = 0)
$cur = new DateTime($tglFrom);
$end = new DateTime($tglTo);
$trxByDate = array_column($grafikData, 'total', 'tgl');
while ($cur <= $end) {
    $k = $cur->format('Y-m-d');
    $grafikLabels[] = $cur->format('d/m');
    $grafikValues[] = (float)($trxByDate[$k] ?? 0);
    $cur->modify('+1 day');
}

$periodeLabel = [
    'hari_ini'   => 'Hari Ini',
    'kemarin'    => 'Kemarin',
    'minggu_ini' => 'Minggu Ini',
    'bulan_ini'  => 'Bulan Ini',
    'custom'     => 'Custom',
][$periode];

$pageTitle    = 'Laporan Penjualan';
$pageSubtitle = $periodeLabel.' · '.date('d M Y', strtotime($tglFrom)).($tglFrom!==$tglTo ? ' – '.date('d M Y',strtotime($tglTo)) : '');
$activePage   = 'laporan';

function rp($n){ return 'Rp '.number_format((float)$n,0,',','.'); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Laporan Penjualan — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
<style>
.periode-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:20px;}
.ptab{
  padding:9px 18px;border-radius:999px;border:1.5px solid var(--line-strong);font-size:13px;
  font-weight:700;background:var(--surface);color:var(--ink-soft);cursor:pointer;transition:all .12s;text-decoration:none;
}
.ptab:hover{border-color:var(--primary);color:var(--primary);}
.ptab.active{background:var(--primary);color:#fff;border-color:var(--primary);}

.custom-range{
  display:none;background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-lg);
  padding:14px 18px;margin-bottom:20px;display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;
}
.custom-range.hidden{display:none!important;}
.custom-range label{font-size:11.5px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:var(--ink-faint);display:block;margin-bottom:6px;}
.custom-range input[type=date]{padding:9px 12px;border:1.5px solid var(--line-strong);border-radius:var(--radius-md);font-family:inherit;font-size:13.5px;color:var(--ink);}
.custom-range input:focus{outline:none;border-color:var(--primary);}

.laporan-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;margin-bottom:22px;}

.chart-wrap{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);padding:22px;margin-bottom:22px;box-shadow:var(--shadow-card);}
.chart-wrap h3{font-size:14px;font-weight:800;margin-bottom:16px;}
.chart-canvas-wrap{position:relative;height:220px;}

.two-col{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:22px;}
@media(max-width:800px){.two-col{grid-template-columns:1fr;}}

.metode-list{display:flex;flex-direction:column;gap:10px;}
.metode-item{display:flex;align-items:center;gap:12px;}
.metode-bar-wrap{flex:1;}
.metode-name{font-size:13px;font-weight:700;margin-bottom:4px;display:flex;justify-content:space-between;}
.metode-name span:last-child{font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--primary-dark);}
.metode-track{height:8px;background:var(--line);border-radius:999px;overflow:hidden;}
.metode-fill{height:100%;background:linear-gradient(90deg,var(--primary),var(--primary-dark));border-radius:999px;}

/* --- STYLE UNTUK SELURUH PRODUK --- */
.top-prod-list{display:flex;flex-direction:column;gap:8px; max-height: 400px; overflow-y: auto; padding-right: 4px;}
.top-prod-item{display:flex;align-items:center;gap:12px;padding:10px 12px;background:var(--bg);border-radius:var(--radius-md);}
.prod-rank{width:24px;height:24px;border-radius:7px;background:var(--primary-tint);color:var(--primary-dark);font-size:11px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.prod-info{flex:1;min-width:0;}
.prod-info .nm{font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.prod-info .qty{font-size:11.5px;color:var(--ink-faint);}
.prod-omzet{font-family:'JetBrains Mono',monospace;font-size:12.5px;font-weight:700;color:var(--primary-dark);}

.export-bar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px;}

@media print{
  .sidebar,.topbar,.periode-tabs,.custom-range,.export-bar,.export-bar+*{display:none!important;}
  .main-content{margin-left:0!important;}
  body{background:#fff!important;}
  .top-prod-list{max-height: none; overflow: visible;}
}
</style>
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">

      <!-- Periode tabs -->
      <div class="periode-tabs">
        <?php
        $tabs = [
          'hari_ini'=>'Hari Ini','kemarin'=>'Kemarin',
          'minggu_ini'=>'Minggu Ini','bulan_ini'=>'Bulan Ini','custom'=>'Custom'
        ];
        foreach ($tabs as $k=>$v):
          $url = '?periode='.$k.($k==='custom'?'&dari='.$tglFrom.'&sampai='.$tglTo:'');
        ?>
        <a href="<?= $url ?>" class="ptab <?= $periode===$k?'active':'' ?>"><?= $v ?></a>
        <?php endforeach; ?>
      </div>

      <!-- Custom range -->
      <form method="GET" class="custom-range <?= $periode!=='custom'?'hidden':'' ?>" id="customForm">
        <input type="hidden" name="periode" value="custom">
        <div>
          <label>Dari</label>
          <input type="date" name="dari" value="<?= htmlspecialchars($tglFrom) ?>">
        </div>
        <div>
          <label>Sampai</label>
          <input type="date" name="sampai" value="<?= htmlspecialchars($tglTo) ?>">
        </div>
        <button type="submit" class="btn btn-primary" style="height:40px;align-self:flex-end;">Tampilkan</button>
      </form>

      <!-- Export -->
      <div class="export-bar">
        <a href="?periode=<?= $periode ?>&dari=<?= $tglFrom ?>&sampai=<?= $tglTo ?>&export=csv"
           class="btn btn-secondary">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/></svg>
          Export CSV
        </a>
        <button class="btn btn-secondary" onclick="window.print()">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>
          Cetak Laporan
        </button>
      </div>

      <!-- Statistik utama -->
      <div class="laporan-grid">
        <div class="stat-card">
          <div class="icon icon-violet">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3h12l-1.5 12.5a2 2 0 0 1-2 1.5H9.5a2 2 0 0 1-2-1.5L6 3Z"/></svg>
          </div>
          <div class="label">Total Penjualan</div>
          <div class="value" style="font-size:19px;"><?= rp($stat['total_penjualan']) ?></div>
        </div>
        <div class="stat-card">
          <div class="icon icon-green">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
          </div>
          <div class="label">Jumlah Transaksi</div>
          <div class="value"><?= (int)$stat['jml_trx'] ?></div>
        </div>
        <div class="stat-card">
          <div class="icon icon-amber">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 3H8L4 7h16l-4-4Z"/></svg>
          </div>
          <div class="label">Item Terjual</div>
          <div class="value"><?= $itemTerjual ?></div>
        </div>
        <div class="stat-card">
          <div class="icon icon-violet">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/></svg>
          </div>
          <div class="label">Rata-rata / Transaksi</div>
          <div class="value" style="font-size:17px;"><?= rp($stat['avg_trx']) ?></div>
        </div>
        <div class="stat-card">
          <div class="icon icon-red">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
          </div>
          <div class="label">Total Diskon Diberikan</div>
          <div class="value" style="font-size:17px;"><?= rp($stat['total_diskon']) ?></div>
        </div>
      </div>

      <!-- Grafik penjualan harian -->
      <?php if(count($grafikLabels)>1): ?>
      <div class="chart-wrap">
        <h3>Grafik Penjualan Harian</h3>
        <div class="chart-canvas-wrap">
          <canvas id="chartPenjualan"></canvas>
        </div>
      </div>
      <?php endif; ?>

      <!-- Dua kolom: Metode bayar + Seluruh Produk -->
      <div class="two-col">

        <!-- Penjualan per metode -->
        <div class="card">
          <h3 style="font-size:14px;font-weight:800;margin-bottom:16px;">Penjualan per Metode Bayar</h3>
          <?php if(empty($byMetode)): ?>
            <div style="color:var(--ink-faint);font-size:13px;text-align:center;padding:20px;">Belum ada data.</div>
          <?php else:
            $maxMetode = max(array_column($byMetode,'total')) ?: 1;
          ?>
          <div class="metode-list">
            <?php foreach($byMetode as $m): ?>
            <div class="metode-item">
              <div class="metode-bar-wrap">
                <div class="metode-name">
                  <span><?= htmlspecialchars($m['payment_method']) ?> <span style="font-size:11px;color:var(--ink-faint);font-family:sans-serif;">(<?= $m['jml'] ?> trx)</span></span>
                  <span><?= rp($m['total']) ?></span>
                </div>
                <div class="metode-track">
                  <div class="metode-fill" style="width:<?= round($m['total']/$maxMetode*100) ?>%"></div>
                </div>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>

        <!-- SELURUH PRODUK -->
        <div class="card">
          <h3 style="font-size:14px;font-weight:800;margin-bottom:16px;">Seluruh Produk</h3>
          <?php if(empty($seluruhProduk)): ?>
            <div style="color:var(--ink-faint);font-size:13px;text-align:center;padding:20px;">Belum ada data produk.</div>
          <?php else: ?>
          <div class="top-prod-list">
            <?php foreach($seluruhProduk as $i=>$p): ?>
            <div class="top-prod-item">
              <!-- Nomor urut -->
              <div class="prod-rank"><?= $i+1 ?></div>
              <div class="prod-info">
                <div class="nm"><?= htmlspecialchars($p['product_name']) ?></div>
                <div class="qty"><?= (int)$p['total_qty'] ?> terjual</div>
              </div>
              <!-- Menampilkan Total Omzet (dari periode terpilih) -->
              <div class="prod-omzet"><?= rp($p['total_omzet']) ?></div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>

      </div><!-- /.two-col -->

    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<script>
<?php if(count($grafikLabels)>1): ?>
const ctx = document.getElementById('chartPenjualan').getContext('2d');
const grad = ctx.createLinearGradient(0,0,0,220);
grad.addColorStop(0,'rgba(91,79,232,0.25)');
grad.addColorStop(1,'rgba(91,79,232,0)');
new Chart(ctx, {
  type: 'line',
  data: {
    labels: <?= json_encode($grafikLabels) ?>,
    datasets: [{
      label: 'Penjualan',
      data: <?= json_encode($grafikValues) ?>,
      borderColor: '#5B4FE8',
      backgroundColor: grad,
      borderWidth: 2.5,
      fill: true,
      tension: 0.4,
      pointRadius: 4,
      pointBackgroundColor: '#5B4FE8',
      pointHoverRadius: 6,
    }]
  },
  options: {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
      legend: { display: false },
      tooltip: {
        callbacks: {
          label: ctx => 'Rp ' + Number(ctx.parsed.y).toLocaleString('id-ID')
        }
      }
    },
    scales: {
      x: { grid: { display: false }, ticks: { font: { size: 11 } } },
      y: {
        grid: { color: '#EBEBF2' },
        ticks: {
          font: { size: 11 },
          callback: v => 'Rp ' + (v>=1000000 ? (v/1000000).toFixed(1)+'jt' : v>=1000 ? (v/1000).toFixed(0)+'rb' : v)
        }
      }
    }
  }
});
<?php endif; ?>
</script>
</body>
</html>