<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_role('kasir');

$user = current_user();
$client = getSupabaseClient();

$cashSession = supabase_first($client, 'cash_sessions', array(
    'select' => '*',
    'user_id' => 'eq.' . (int)$user['id'],
    'tanggal' => 'eq.' . date('Y-m-d'),
));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'tutup_kasir') {
    if (!$cashSession) {
        $error = 'Tidak ada sesi kas aktif untuk hari ini.';
    } elseif ($cashSession['status'] === 'closed') {
        $error = 'Sesi kas hari ini sudah ditutup sebelumnya.';
    } else {
        $catatan_tutup = trim($_POST['catatan_tutup'] ?? '');
        $uang_akhir    = (float) str_replace(['.', ','], '', $_POST['uang_akhir'] ?? '0');
        $catatanFull = '';
        if ($uang_akhir > 0) $catatanFull .= 'Uang fisik: Rp ' . number_format($uang_akhir, 0, ',', '.');
        if ($catatan_tutup !== '') $catatanFull .= ($catatanFull ? ' — ' : '') . $catatan_tutup;

        $existingNote = trim((string)($cashSession['catatan'] ?? ''));
        $newNote = $existingNote === ''
            ? $catatanFull
            : ($catatanFull === '' ? $existingNote : $existingNote . ' | ' . $catatanFull);
        $client->update(
            'cash_sessions',
            array('id' => 'eq.' . (int)$cashSession['id']),
            array(
                'status' => 'closed',
                'closed_at' => date('c'),
                'catatan' => $newNote,
            ),
            'return=minimal'
        );
        unset($_SESSION['cash_session']);
        header('Location: tutup-kasir.php?done=1&sid=' . $cashSession['id']);
        exit;
    }
}

$doneSesi = null;
if (isset($_GET['done'], $_GET['sid'])) {
    $doneSesi = supabase_first($client, 'cash_sessions', array(
        'select' => '*',
        'id' => 'eq.' . (int)$_GET['sid'],
        'user_id' => 'eq.' . (int)$user['id'],
    ));
}

$stats = ['total_penjualan'=>0,'jumlah_transaksi'=>0,'total_item_terjual'=>0,'total_pengeluaran'=>0];
$displaySession = $doneSesi ?? $cashSession;

function getStats($client, $sessionId, $userId, $tanggal=null) {
    $s = ['total_penjualan'=>0,'jumlah_transaksi'=>0,'total_item_terjual'=>0,'total_pengeluaran'=>0];
    $transactions = supabase_rows($client, 'transactions', array(
        'select' => 'id,total',
        'cash_session_id' => 'eq.' . (int)$sessionId,
        'status' => 'eq.completed',
    ));
    $s['total_penjualan'] = array_sum(array_map(function ($transaction) {
        return (float)$transaction['total'];
    }, $transactions));
    $s['jumlah_transaksi'] = count($transactions);
    $transactionIds = array_map(function ($transaction) {
        return (int)$transaction['id'];
    }, $transactions);
    if ($transactionIds) {
        $items = supabase_rows($client, 'transaction_items', array(
            'select' => 'qty',
            'transaction_id' => 'in.(' . implode(',', $transactionIds) . ')',
        ));
        $s['total_item_terjual'] = array_sum(array_map(function ($item) {
            return (int)$item['qty'];
        }, $items));
    }
    $tanggal = $tanggal ?? date('Y-m-d');
    $expenses = supabase_rows($client, 'expenses', array(
        'select' => 'nominal',
        'user_id' => 'eq.' . (int)$userId,
        'tanggal' => 'eq.' . $tanggal,
    ));
    $s['total_pengeluaran'] = array_sum(array_map(function ($expense) {
        return (float)$expense['nominal'];
    }, $expenses));
    return $s;
}

if ($displaySession) {
    $stats = getStats($client, $displaySession['id'], $user['id'], $displaySession['tanggal']);
}

$modal       = $displaySession ? (float)$displaySession['modal_awal'] : 0;
$penjualan   = $stats['total_penjualan'];
$pengeluaran = $stats['total_pengeluaran'];
$kas_akhir   = $modal + $penjualan - $pengeluaran;
$isClosed    = $displaySession && $displaySession['status'] === 'closed';
$isDoneView  = isset($_GET['done']);

$pendingDrafts = count(supabase_rows($client, 'transactions', array(
    'select' => 'id',
    'user_id' => 'eq.' . (int)$user['id'],
    'status' => 'eq.draft',
)));

$pageTitle    = 'Tutup Kasir';
$pageSubtitle = 'Ringkasan sesi kas hari ini';
$activePage   = 'tutup';

function rp($n){ return 'Rp ' . number_format((float)$n, 0, ',', '.'); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Tutup Kasir — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
.close-shell{max-width:640px;margin:0 auto;}
.summary-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);overflow:hidden;box-shadow:var(--shadow-card);}
.summary-header{padding:20px 24px;background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;}
.summary-header h2{font-size:16px;font-weight:800;margin:0;}
.summary-header .ts{font-size:12px;opacity:.8;margin-top:2px;}
.summary-header .badge-white{background:rgba(255,255,255,0.22);color:#fff;font-size:11px;font-weight:800;padding:5px 12px;border-radius:999px;border:1px solid rgba(255,255,255,0.3);}
.summary-rows{padding:0 24px;}
.summary-row{display:flex;align-items:center;justify-content:space-between;padding:15px 0;border-bottom:1px solid var(--line);gap:12px;}
.summary-row:last-child{border-bottom:none;}
.summary-row .lbl{font-size:13px;color:var(--ink-soft);font-weight:600;display:flex;align-items:center;gap:9px;}
.summary-row .lbl svg{width:16px;height:16px;flex-shrink:0;}
.summary-row .val{font-family:'JetBrains Mono',monospace;font-weight:700;font-size:14.5px;}
.summary-row.highlight .lbl{font-weight:800;color:var(--ink);}
.summary-row.highlight .val{font-size:17px;color:var(--primary-dark);}
.summary-row.danger-row .val{color:var(--danger);}
.summary-row.success-row .val{color:var(--success);}
.konfirmasi-box{background:var(--warning-tint);border:1.5px solid rgba(226,164,0,0.35);border-radius:var(--radius-lg);padding:18px 20px;margin-bottom:20px;}
.konfirmasi-box p{font-size:13px;font-weight:600;color:var(--ink-soft);line-height:1.7;}
.done-banner{background:var(--success-tint);border:1.5px solid rgba(15,169,104,0.3);border-radius:var(--radius-lg);padding:20px 24px;margin-bottom:20px;display:flex;align-items:flex-start;gap:14px;}
.done-banner svg{width:22px;height:22px;color:var(--success);flex-shrink:0;margin-top:1px;}
.done-banner .ttl{font-weight:800;font-size:14.5px;margin-bottom:3px;}
.done-banner p{font-size:13px;color:var(--ink-soft);}
.no-session-box{background:var(--warning-tint);border:1px solid rgba(226,164,0,0.3);border-radius:var(--radius-lg);padding:22px 24px;text-align:center;}
.no-session-box svg{width:38px;height:38px;color:var(--warning);margin-bottom:10px;}
.no-session-box h3{font-size:15px;font-weight:800;margin-bottom:6px;}
.no-session-box p{font-size:13px;color:var(--ink-soft);}
.field-row{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:16px;}
@media(max-width:580px){.field-row{grid-template-columns:1fr;}}
@media print{.sidebar,.topbar,form,.konfirmasi-box,a.btn,button.btn{display:none!important;}.main-content{margin-left:0!important;}}
</style>
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">
      <div class="close-shell">

        <?php if (isset($error)): ?>
          <div class="form-error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if (!$displaySession && !$isDoneView): ?>
        <div class="no-session-box">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
          <h3>Belum Ada Sesi Kas Hari Ini</h3>
          <p>Silakan isi modal awal terlebih dahulu sebelum menutup kasir.</p>
          <a href="modal-awal.php" class="btn btn-primary" style="margin-top:16px;display:inline-flex;">Isi Modal Awal</a>
        </div>

        <?php elseif ($isDoneView && $doneSesi): ?>
        <div class="done-banner">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="M22 4 12 14.01l-3-3"/></svg>
          <div>
            <div class="ttl">Sesi Kasir Berhasil Ditutup</div>
            <p>Sesi kas ditutup pada <?php echo date('d M Y, H:i', strtotime($doneSesi['closed_at'])); ?>. Selamat beristirahat!</p>
          </div>
        </div>
        <div class="summary-card">
          <div class="summary-header">
            <div><h2>Laporan Tutup Kasir</h2><div class="ts"><?php echo date('d M Y', strtotime($doneSesi['tanggal'])); ?> — <?php echo htmlspecialchars($user['name']); ?></div></div>
            <span class="badge-white">Sesi Ditutup</span>
          </div>
          <div class="summary-rows">
            <div class="summary-row"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>Modal Awal</span><span class="val"><?php echo rp($modal); ?></span></div>
            <div class="summary-row success-row"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3h12l-1.5 12.5a2 2 0 0 1-2 1.5H9.5a2 2 0 0 1-2-1.5L6 3Z"/></svg>Total Penjualan (<?php echo $stats['jumlah_transaksi']; ?> transaksi)</span><span class="val"><?php echo rp($penjualan); ?></span></div>
            <div class="summary-row danger-row"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>Total Pengeluaran</span><span class="val">– <?php echo rp($pengeluaran); ?></span></div>
            <div class="summary-row highlight"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="6" width="20" height="12" rx="3"/><path d="M12 12h.01"/></svg>Estimasi Kas Akhir</span><span class="val"><?php echo rp($kas_akhir); ?></span></div>
          </div>
        </div>
        <div style="display:flex;gap:12px;margin-top:20px;flex-wrap:wrap;">
          <button class="btn btn-secondary" onclick="window.print()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>Cetak Laporan</button>
          <a href="logout.php" class="btn btn-primary" onclick="return confirm('Yakin logout?');"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>Logout</a>
        </div>

        <?php elseif ($isClosed && !$isDoneView): ?>
        <div class="done-banner">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="M22 4 12 14.01l-3-3"/></svg>
          <div><div class="ttl">Sesi Kas Sudah Ditutup</div><p>Ditutup pada <?php echo date('d M Y, H:i', strtotime($displaySession['closed_at'])); ?>.</p></div>
        </div>
        <a href="logout.php" class="btn btn-primary" onclick="return confirm('Yakin logout?');"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>Logout</a>

        <?php else: ?>
        <?php if ($pendingDrafts > 0): ?>
        <div style="background:#FFF8E6;border:1.5px solid #F59E0B;border-radius:var(--radius-lg);padding:14px 18px;display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;gap:12px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:11px;">
            <svg viewBox="0 0 24 24" fill="none" stroke="#D97706" stroke-width="2" width="22" height="22"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
            <div>
              <strong style="color:#B45309;font-size:13.5px;">Perhatian: Masih ada <?= $pendingDrafts ?> pesanan tersimpan!</strong>
              <div style="font-size:12px;color:var(--ink-soft);margin-top:2px;">Selesaikan atau batalkan pesanan yang masih tertahan sebelum menutup kasir.</div>
            </div>
          </div>
          <a href="transaksi.php" style="background:#D97706;color:#fff;padding:8px 14px;border-radius:var(--radius-md);font-size:12.5px;font-weight:700;text-decoration:none;">Buka Kasir →</a>
        </div>
        <?php endif; ?>

        <!-- ===== Form konfirmasi tutup kasir ===== -->
        <div class="summary-card" style="margin-bottom:20px;">
          <div class="summary-header">
            <div><h2>Ringkasan Sesi Kas Hari Ini</h2><div class="ts"><?php echo date('d M Y'); ?> — <?php echo htmlspecialchars($user['name']); ?></div></div>
            <span class="badge-white">Sesi Aktif</span>
          </div>
          <div class="summary-rows">
            <div class="summary-row"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>Modal Awal</span><span class="val"><?php echo rp($modal); ?></span></div>
            <div class="summary-row success-row"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3h12l-1.5 12.5a2 2 0 0 1-2 1.5H9.5a2 2 0 0 1-2-1.5L6 3Z"/></svg>Total Penjualan</span><span class="val"><?php echo rp($penjualan); ?></span></div>
            <div class="summary-row"><span class="lbl" style="color:var(--ink-faint);"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/></svg>Jumlah Transaksi</span><span class="val" style="font-size:13.5px;color:var(--ink-soft);"><?php echo $stats['jumlah_transaksi']; ?> transaksi</span></div>
            <div class="summary-row"><span class="lbl" style="color:var(--ink-faint);"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 7H4a2 2 0 0 0-2 2v6c0 1.1.9 2 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2Z"/><path d="M16 3H8L4 7h16l-4-4Z"/></svg>Item Terjual</span><span class="val" style="font-size:13.5px;color:var(--ink-soft);"><?php echo $stats['total_item_terjual']; ?> item</span></div>
            <div class="summary-row danger-row"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>Total Pengeluaran</span><span class="val">– <?php echo rp($pengeluaran); ?></span></div>
            <div class="summary-row highlight"><span class="lbl"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="6" width="20" height="12" rx="3"/><path d="M12 12h.01"/></svg>Estimasi Kas Akhir</span><span class="val"><?php echo rp($kas_akhir); ?></span></div>
          </div>
        </div>

        <div class="card">
          <h3 style="font-size:15px;font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:9px;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2.2" stroke-linecap="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            Konfirmasi Tutup Kasir
          </h3>
          <div class="konfirmasi-box">
            <p>⚠️ Setelah sesi ditutup, kamu <b>tidak bisa melakukan transaksi baru</b> hingga login ulang esok hari dan mengisi modal awal kembali. Pastikan semua transaksi hari ini sudah selesai.</p>
          </div>
          <form method="POST" id="formTutup" novalidate>
            <input type="hidden" name="action" value="tutup_kasir">
            <div class="field-row">
              <div class="form-group" style="margin-bottom:0;">
                <label for="uang_akhir">Uang Fisik di Tangan (Rp)</label>
                <input type="text" inputmode="numeric" id="uang_akhir" name="uang_akhir" class="form-control" placeholder="<?php echo number_format($kas_akhir, 0, ',', '.'); ?>">
                <div class="form-hint">Estimasi: <?php echo rp($kas_akhir); ?></div>
              </div>
              <div class="form-group" style="margin-bottom:0;">
                <label>Selisih Kas</label>
                <div class="form-control" id="selisihDisplay" style="background:var(--bg);font-family:'JetBrains Mono',monospace;font-weight:700;color:var(--ink-faint);">—</div>
                <div class="form-hint" id="selisihHint"></div>
              </div>
            </div>
            <div class="form-group">
              <label for="catatan_tutup">Catatan Penutupan (opsional)</label>
              <textarea id="catatan_tutup" name="catatan_tutup" class="form-control" rows="3" ></textarea>
            </div>
            <div style="display:flex;gap:12px;flex-wrap:wrap;">
              <a href="dashboard.php" class="btn btn-secondary"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>Batal</a>
              <button type="button" class="btn btn-primary" id="btnTutupKasir"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>Tutup Kasir Sekarang</button>
            </div>
          </form>
        </div>

        <?php endif; ?>
      </div>
    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<script>
const estimasi = <?php echo $kas_akhir ?? 0; ?>;
const inputUang = document.getElementById('uang_akhir');
const selisihDisplay = document.getElementById('selisihDisplay');
const selisihHint = document.getElementById('selisihHint');

function formatRp(n){ return 'Rp ' + Number(n).toLocaleString('id-ID'); }

if (inputUang) {
  inputUang.addEventListener('input', function(){
    let raw = this.value.replace(/\D/g,'');
    this.value = raw ? Number(raw).toLocaleString('id-ID') : '';
    let uangFisik = Number(raw) || 0;
    let selisih = uangFisik - estimasi;
    selisihDisplay.textContent = selisih === 0 ? 'Rp 0' : formatRp(Math.abs(selisih));
    if (selisih > 0) {
      selisihDisplay.style.color = 'var(--success)';
      selisihHint.textContent = 'Lebih ' + formatRp(Math.abs(selisih));
      selisihHint.style.color = 'var(--success)';
    } else if (selisih < 0) {
      selisihDisplay.style.color = 'var(--danger)';
      selisihHint.textContent = 'Kurang ' + formatRp(Math.abs(selisih));
      selisihHint.style.color = 'var(--danger)';
    } else {
      selisihDisplay.style.color = 'var(--ink-faint)';
      selisihHint.textContent = 'Sesuai estimasi ✓';
      selisihHint.style.color = 'var(--success)';
    }
  });
}

const btnTutup = document.getElementById('btnTutupKasir');
if (btnTutup) {
  btnTutup.addEventListener('click', function(){
    if (!confirm('Yakin ingin menutup sesi kasir hari ini?\n\nSetelah ditutup, transaksi baru tidak bisa dilakukan hingga login ulang esok hari.')) return;
    document.getElementById('formTutup').submit();
  });
}
</script>
</body>
</html>
