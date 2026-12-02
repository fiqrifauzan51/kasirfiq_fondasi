/* =============================================================
   KASIR.FIQ — Printer Widget
   Widget status printer + tombol connect yang muncul di
   semua halaman (inject ke header). Simpan device ke
   sessionStorage agar tidak perlu pair ulang setiap halaman.
   ============================================================= */
document.addEventListener('DOMContentLoaded', () => {

  // Inject widget ke topbar-right
  const tbRight = document.querySelector('.topbar-right');
  if (!tbRight) return;

  const widget = document.createElement('div');
  widget.id = 'printerWidget';
  widget.style.cssText = 'display:flex;align-items:center;gap:8px;';
  widget.innerHTML = `
    <button id="btnBtConnect" title="Hubungkan Printer Bluetooth"
      style="display:flex;align-items:center;gap:7px;padding:8px 14px;border-radius:999px;
             border:1.5px solid var(--line-strong);background:var(--surface);color:var(--ink-soft);
             font-family:inherit;font-weight:700;font-size:12.5px;cursor:pointer;transition:all .15s;">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
           stroke-linecap="round"><path d="M7 7l10 10M17 7l-5 5-5 5"/><path d="M7 7h5V2l5 5-5 5"/></svg>
      <span id="btBtnLabel">Hubungkan Printer</span>
    </button>
    <div id="btStatusDot" style="width:9px;height:9px;border-radius:50%;background:var(--ink-faint);
         display:none;flex-shrink:0;" title="Status printer"></div>
  `;
  tbRight.prepend(widget);

  const btn       = document.getElementById('btnBtConnect');
  const label     = document.getElementById('btBtnLabel');
  const statusDot = document.getElementById('btStatusDot');

  // State printer global — dipakai oleh halaman transaksi & riwayat
  window._btPrinter = new BluetoothPrinter();

  function setConnected(name) {
    label.textContent = name || 'Printer Terhubung';
    btn.style.borderColor  = 'var(--success)';
    btn.style.color        = 'var(--success)';
    statusDot.style.display = 'block';
    statusDot.style.background = 'var(--success)';
    btn.title = 'Klik untuk putuskan koneksi printer';
    sessionStorage.setItem('bt_printer_name', name || 'Printer BLE');
  }

  function setDisconnected() {
    label.textContent = 'Hubungkan Printer';
    btn.style.borderColor  = 'var(--line-strong)';
    btn.style.color        = 'var(--ink-soft)';
    statusDot.style.display = 'none';
    btn.title = 'Hubungkan Printer Bluetooth';
    sessionStorage.removeItem('bt_printer_name');
  }

  window._btPrinter.onDisconnect(() => setDisconnected());

  // Cek jika sebelumnya sudah connect (indicator saja, tidak auto-reconnect karena security)
  const savedName = sessionStorage.getItem('bt_printer_name');
  if (savedName) setConnected(savedName);

  btn.addEventListener('click', async () => {
    if (window._btPrinter.connected) {
      if (!confirm('Putuskan koneksi printer?')) return;
      await window._btPrinter.disconnect();
      setDisconnected();
      return;
    }

    if (!BluetoothPrinter.isSupported()) {
      alert('Web Bluetooth tidak didukung.\nGunakan Chrome atau Edge.\nPastikan akses via localhost atau HTTPS.');
      return;
    }

    label.textContent = 'Menghubungkan...';
    btn.disabled = true;

    try {
      const name = await window._btPrinter.connect();
      setConnected(name);
      if (typeof showToast === 'function') showToast('✓ Printer "' + name + '" terhubung.');
    } catch (e) {
      setDisconnected();
      if (e.name !== 'NotFoundError') { // NotFoundError = user cancel dialog
        alert('Gagal konek printer:\n' + e.message);
      }
    } finally {
      btn.disabled = false;
    }
  });
});

/* =============================================================
   Helper global: cetak struk dari data transaksi
   Dipanggil oleh transaksi.php dan riwayat.php
   ============================================================= */
window.printReceiptBluetooth = async function(trx, store) {
  const printer = window._btPrinter;
  if (!printer || !printer.connected) {
    if (typeof showToast === 'function') showToast('Printer belum terhubung. Klik "Hubungkan Printer" di atas.');
    return false;
  }
  try {
    const data = EscPos.buildReceipt(trx, store);
    await printer.print(data);
    if (typeof showToast === 'function') showToast('✓ Struk dicetak.');
    return true;
  } catch (e) {
    if (typeof showToast === 'function') showToast('Gagal cetak: ' + e.message);
    return false;
  }
};

window.testPrintBluetooth = async function() {
  const printer = window._btPrinter;
  if (!printer || !printer.connected) {
    alert('Printer belum terhubung.');
    return;
  }
  try {
    await printer.print(EscPos.buildTestPage());
    if (typeof showToast === 'function') showToast('✓ Test print dikirim.');
  } catch(e) {
    alert('Gagal: ' + e.message);
  }
};
