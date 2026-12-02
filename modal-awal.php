<?php
require_once __DIR__ . '/includes/auth.php';
require_login();

$user = current_user();

// Admin tidak perlu modal awal — langsung ke dashboard
if ($user['role'] !== 'kasir') {
    header('Location: dashboard.php');
    exit;
}

// Kalau sudah ada sesi kas hari ini, langsung lempar ke dashboard
$existingSession = get_today_cash_session($user['id']);
if ($existingSession) {
    header('Location: dashboard.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $modalAwal = str_replace(['.', ','], '', $_POST['modal_awal'] ?? '0');
    $modalAwal = (float) $modalAwal;
    $catatan   = trim($_POST['catatan'] ?? '');

    if ($modalAwal < 0) {
        $error = 'Modal awal tidak boleh negatif.';
    } else {
        $client = getSupabaseClient();
        try {
            supabase_insert_one($client, 'cash_sessions', array(
                'user_id' => (int)$user['id'],
                'tanggal' => date('Y-m-d'),
                'modal_awal' => $modalAwal,
                'catatan' => $catatan !== '' ? $catatan : null,
                'status' => 'open',
            ));
            header('Location: dashboard.php');
            exit;
        } catch (Throwable $e) {
            // Kemungkinan unique constraint (user_id, tanggal) — race condition / sudah diisi
            $error = 'Modal awal untuk hari ini sudah pernah diisi, atau terjadi kesalahan. Silakan refresh halaman.';
        }
    }
}

$todayFormatted = (new DateTime())->format('d-m-Y');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Modal Awal Kasir — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="auth-shell">
  <div class="auth-card" style="max-width:440px;">
    <div class="auth-brand">
      <div class="auth-brand-mark">Rp</div>
      <h1>Modal Awal Kasir</h1>
      <span>Wajib diisi sekali sebelum mulai transaksi hari ini</span>
    </div>

    <?php if ($error): ?>
      <div class="form-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form method="POST" novalidate>
      <div class="form-group">
        <label>Tanggal</label>
        <input type="text" class="form-control" value="<?php echo $todayFormatted; ?>" disabled>
      </div>
      <div class="form-group">
        <label>Nama Kasir</label>
        <input type="text" class="form-control" value="<?php echo htmlspecialchars($user['name']); ?>" disabled>
      </div>
      <div class="form-group">
        <label for="modal_awal">Modal Awal (Rp)</label>
        <input type="text" inputmode="numeric" id="modal_awal" name="modal_awal" class="form-control"  required autofocus>
      </div>
      <div class="form-group">
        <label for="catatan">Catatan (opsional)</label>
        <textarea id="catatan" name="catatan" class="form-control" rows="3" ></textarea>
      </div>
      <button type="submit" class="btn btn-primary btn-block">Simpan &amp; Lanjut ke Dashboard</button>
    </form>
  </div>
</div>

<script>
document.getElementById('modal_awal').addEventListener('input', function(e){
  let v = e.target.value.replace(/\D/g, '');
  e.target.value = v ? Number(v).toLocaleString('id-ID') : '';
});
</script>

</body>
</html>
