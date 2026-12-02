<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_role('admin');

$pageTitle    = 'Pengaturan Printer';
$pageSubtitle = 'Cetak struk via browser';
$activePage   = 'pengaturan';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Pengaturan Printer — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">
      <div style="max-width:580px;">
        <div class="card" style="margin-bottom:18px;">
          <h3 style="font-size:15px;font-weight:800;margin-bottom:14px;display:flex;align-items:center;gap:9px;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2" stroke-linecap="round"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>
            Cara Cetak Struk (Versi Hosting)
          </h3>
          <p style="font-size:13.5px;color:var(--ink-soft);line-height:1.8;margin-bottom:16px;">
            Karena sistem berjalan di hosting, printer RPP02N tidak bisa diakses langsung oleh server.
            Cetak struk dilakukan lewat <b>dialog print browser</b> — tetap bisa ke printer thermal RPP02N.
          </p>

          <div style="display:flex;flex-direction:column;gap:14px;">
            <div style="display:flex;gap:13px;align-items:flex-start;">
              <div style="width:28px;height:28px;border-radius:50%;background:var(--primary-tint);color:var(--primary-dark);font-size:12px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px;">1</div>
              <div>
                <div style="font-size:13.5px;font-weight:700;margin-bottom:3px;">Pair RPP02N ke Windows</div>
                <div style="font-size:12.5px;color:var(--ink-soft);">Settings → Bluetooth → Add device → pilih RPP02N. Lakukan sekali saja.</div>
              </div>
            </div>
            <div style="display:flex;gap:13px;align-items:flex-start;">
              <div style="width:28px;height:28px;border-radius:50%;background:var(--primary-tint);color:var(--primary-dark);font-size:12px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px;">2</div>
              <div>
                <div style="font-size:13.5px;font-weight:700;margin-bottom:3px;">Install driver printer RPP02N</div>
                <div style="font-size:12.5px;color:var(--ink-soft);">Download driver dari situs resmi RPP02N atau pakai <b>Generic / Text Only</b> driver Windows. Setelah install, printer muncul di daftar printer Windows.</div>
              </div>
            </div>
            <div style="display:flex;gap:13px;align-items:flex-start;">
              <div style="width:28px;height:28px;border-radius:50%;background:var(--primary-tint);color:var(--primary-dark);font-size:12px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px;">3</div>
              <div>
                <div style="font-size:13.5px;font-weight:700;margin-bottom:3px;">Saat transaksi selesai — klik "Cetak Struk"</div>
                <div style="font-size:12.5px;color:var(--ink-soft);">Dialog print browser muncul → pilih <b>RPP02N</b> dari daftar printer → klik Print. Struk keluar otomatis.</div>
              </div>
            </div>
            <div style="display:flex;gap:13px;align-items:flex-start;">
              <div style="width:28px;height:28px;border-radius:50%;background:var(--primary-tint);color:var(--primary-dark);font-size:12px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px;">4</div>
              <div>
                <div style="font-size:13.5px;font-weight:700;margin-bottom:3px;">Atur ukuran kertas di browser</div>
                <div style="font-size:12.5px;color:var(--ink-soft);">Di dialog print Chrome → <b>More settings</b> → Paper size → pilih <b>58mm</b> atau custom 58x297mm. Matikan "Headers and footers". Lakukan sekali, browser akan ingat settingnya.</div>
              </div>
            </div>
          </div>
        </div>

        <div class="card" style="background:var(--primary-tint);border-color:var(--primary-tint-strong);">
          <h4 style="font-size:13.5px;font-weight:800;color:var(--primary-dark);margin-bottom:8px;">Tips Tambahan</h4>
          <ul style="font-size:13px;color:var(--ink-soft);line-height:1.8;padding-left:18px;margin:0;">
            <li>Kalau printer tidak muncul di list browser, restart Chrome setelah pair ulang RPP02N</li>
            <li>Set Chrome sebagai default browser agar dialog print-nya konsisten</li>
            <li>Struk bisa dicetak ulang kapan saja dari <b>Riwayat Transaksi → tombol Struk</b></li>
            <li>Ukuran font struk sudah dioptimalkan untuk kertas 58mm</li>
          </ul>
        </div>
      </div>
    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>
</body>
</html>
