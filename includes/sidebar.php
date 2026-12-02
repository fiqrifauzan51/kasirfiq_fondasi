<?php
/* =============================================================
   SIDEBAR NAVIGASI
   Include setelah require_login(). Variabel $activePage harus
   di-set di halaman pemanggil, contoh: $activePage = 'dashboard';
   ============================================================= */
$user = current_user();
$activePage = $activePage ?? '';

$menuItems = [
    ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'dashboard.php', 'roles' => ['admin','kasir'],
        'icon' => '<rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/>'],
    ['key' => 'transaksi', 'label' => 'Transaksi', 'href' => 'transaksi.php', 'roles' => ['admin','kasir'],
        'icon' => '<path d="M6 3h12l-1.5 12.5a2 2 0 0 1-2 1.5H9.5a2 2 0 0 1-2-1.5L6 3Z"/><path d="M9 8h6M9 11h6"/>'],
    ['key' => 'riwayat', 'label' => 'Riwayat Transaksi', 'href' => 'riwayat.php', 'roles' => ['admin','kasir'],
        'icon' => '<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/><path d="M12 7v5l4 2"/>'],
    ['key' => 'tutup', 'label' => 'Tutup Kasir', 'href' => 'tutup-kasir.php', 'roles' => ['kasir'],
        'icon' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>'],
    ['key' => 'laporan', 'label' => 'Laporan Penjualan', 'href' => 'laporan.php', 'roles' => ['admin','kasir'],
        'icon' => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>'],
    ['key' => 'log-kasir', 'label' => 'Log Kasir', 'href' => 'log-kasir.php', 'roles' => ['admin','kasir'],
        'icon' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>'],
    ['key' => 'pengeluaran', 'label' => 'Pengeluaran', 'href' => 'pengeluaran.php', 'roles' => ['admin','kasir'],
        'icon' => '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'],
    ['key' => 'diskon', 'label' => 'Diskon Menu', 'href' => 'diskon.php', 'roles' => ['admin'],
        'icon' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>'],
    ['key' => 'pengaturan', 'label' => 'Pengaturan', 'href' => 'pengaturan.php', 'roles' => ['admin'],
        'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>'],
];
?>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
<aside class="sidebar" id="sidebar">
  <div class="sidebar-brand">
    <div class="sidebar-brand-mark">K</div>
    <div class="sidebar-brand-text">KASIR.FIQ
      <span>Point of Sale</span>
    </div>
  </div>

  <nav class="sidebar-nav">
    <div class="nav-label">Menu Utama</div>
    <?php foreach ($menuItems as $item):
        if (!in_array($user['role'], $item['roles'], true)) continue;
        $isActive = $activePage === $item['key'];
    ?>
      <a href="<?php echo $item['href']; ?>" class="<?php echo $isActive ? 'active' : ''; ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $item['icon']; ?></svg>
        <?php echo $item['label']; ?>
      </a>
    <?php endforeach; ?>
  </nav>

  <div class="sidebar-footer">
    <div class="sidebar-user">
      <div class="sidebar-user-avatar"><?php echo strtoupper(substr($user['name'], 0, 1)); ?></div>
      <div class="sidebar-user-info">
        <div class="name"><?php echo htmlspecialchars($user['name']); ?></div>
        <div class="role"><?php echo htmlspecialchars($user['role']); ?></div>
      </div>
    </div>
    <a href="logout.php" class="sidebar-logout" onclick="return confirm('Yakin ingin logout?');">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
      Logout
    </a>
  </div>
</aside>
