<?php
require_once __DIR__ . '/includes/auth.php';
require_login();

$user = current_user();

if ($user['role'] !== 'kasir') {
    header('Location: dashboard.php');
    exit;
}

$session = get_today_cash_session_any_status($user['id']);

if (!$session || $session['status'] !== 'closed') {
    header('Location: dashboard.php');
    exit;
}

$rupiah = fn($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
$selisih = (float) $session['selisih'];
$closedAt = $session['closed_at'] ? (new DateTime($session['closed_at']))->format('d-m-Y H:i') : '-';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Kasir Ditutup — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="auth-shell">
  <div class="auth-card" style="max-width:460px;">
    <div class="auth-brand">
      <div class="auth-brand-mark" style="background:linear-gradient(135deg,var(--success),#0A9680);">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
      </div>
      <h1>Kasir Sudah Ditutup</h1>
      <span>Sesi hari ini selesai — ditutup <?php echo $closedAt; ?></span>
    </div>

    <div style="background:var(--bg);border:1px solid var(--line);border-radius:var(--radius-lg);padding:16px 18px;margin-bottom:20px;">
      <div class="summary-row"><span>Modal Awal</span><span><?php echo $rupiah($session['modal_awal']); ?></span></div>
      <div class="summary-row"><span>Total Penjualan</span><span><?php echo $rupiah($session['total_penjualan']); ?></span></div>
      <div class="summary-row"><span>Uang Aktual di Laci</span><span><?php echo $rupiah($session['uang_aktual']); ?></span></div>
      <div class="summary-row <?php echo $selisih == 0 ? '' : ($selisih > 0 ? 'positive' : 'negative'); ?> total">
        <span><?php echo $selisih == 0 ? 'Selisih' : ($selisih > 0 ? 'Selisih (Lebih)' : 'Selisih (Kurang)'); ?></span>
        <span><?php echo $rupiah(abs($selisih)); ?></span>
      </div>
    </div>

    <?php if ($session['catatan_tutup']): ?>
      <div class="form-hint" style="margin-bottom:18px;">Catatan: <?php echo htmlspecialchars($session['catatan_tutup']); ?></div>
    <?php endif; ?>

    <p style="font-size:12.5px;color:var(--ink-faint);text-align:center;margin-bottom:18px;line-height:1.6;">
      Sesi kas untuk hari ini sudah ditutup dan tidak bisa dibuka ulang.
      Silakan logout — buka kasir baru bisa dilakukan lagi besok.
    </p>

    <a href="logout.php" class="btn btn-primary btn-block" onclick="return confirm('Yakin ingin logout?');">Logout</a>
  </div>
</div>

</body>
</html>
