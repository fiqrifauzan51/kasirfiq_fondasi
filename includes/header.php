<?php
/* =============================================================
   TOPBAR / HEADER
   Variabel $pageTitle dan $pageSubtitle bisa di-set di halaman
   pemanggil sebelum include ini.
   ============================================================= */
$pageTitle = $pageTitle ?? 'Dashboard';
$pageSubtitle = $pageSubtitle ?? '';
?>
<header class="topbar">
  <div style="display:flex;align-items:center;gap:14px;">
    <button class="sidebar-toggle" id="sidebarToggle" type="button" aria-label="Buka menu">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
    </button>
    <div>
      <h1><?php echo htmlspecialchars($pageTitle); ?></h1>
      <?php if ($pageSubtitle): ?><div class="subtitle"><?php echo htmlspecialchars($pageSubtitle); ?></div><?php endif; ?>
    </div>
  </div>
  <div class="topbar-right">
    <div class="topbar-date" id="topbarDate"></div>
  </div>
</header>
<script>
(function(){
  var el = document.getElementById('topbarDate');
  if (el) {
    el.textContent = new Date().toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
  }
  var toggle = document.getElementById('sidebarToggle');
  var sidebar = document.getElementById('sidebar');
  var overlay = document.getElementById('sidebarOverlay');
  function closeSidebar(){ sidebar.classList.remove('open'); overlay.classList.remove('show'); }
  if (toggle) {
    toggle.addEventListener('click', function(){
      sidebar.classList.add('open');
      overlay.classList.add('show');
    });
  }
  if (overlay) overlay.addEventListener('click', closeSidebar);
})();
</script>
