<?php
/* =============================================================
   KASIR.FIQ — Riwayat Transaksi
   Tabel transaksi + filter tanggal + metode + search + detail
   modal + cetak ulang struk + refund (admin & kasir sendiri)
   ============================================================= */
require_once __DIR__ . '/includes/auth.php';
require_login();
require_cash_session_today();

$user = current_user();
$pdo  = getDbConnection();

/* ----------------------------------------------------------
   AJAX: DETAIL TRANSAKSI
   ---------------------------------------------------------- */
if (isset($_GET['action']) && $_GET['action'] === 'detail') {
    header('Content-Type: application/json');
    $id = (int)($_GET['id'] ?? 0);

    // Kasir hanya bisa lihat transaksi sesi kasnya hari ini
    $where = $user['role'] === 'admin'
        ? "WHERE t.id = ?"
        : "WHERE t.id = ? AND t.user_id = ?";
    $params = $user['role'] === 'admin' ? [$id] : [$id, $user['id']];

    $stmt = $pdo->prepare("
        SELECT t.*, u.name AS kasir_name,
               ss.store_name, ss.address, ss.phone, ss.receipt_footer
        FROM transactions t
        JOIN users u ON u.id = t.user_id
        LEFT JOIN store_settings ss ON ss.id = 1
        $where LIMIT 1");
    $stmt->execute($params);
    $trx = $stmt->fetch();
    if (!$trx) { echo json_encode(['ok'=>false,'msg'=>'Transaksi tidak ditemukan.']); exit; }

    $si = $pdo->prepare("SELECT * FROM transaction_items WHERE transaction_id = ?");
    $si->execute([$id]);
    $trx['items'] = $si->fetchAll();
    $trx['ok'] = true;
    echo json_encode($trx, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ----------------------------------------------------------
   AJAX: REFUND (admin & kasir sendiri)
   ---------------------------------------------------------- */
if (isset($_GET['action']) && $_GET['action'] === 'refund' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $id = (int)(json_decode(file_get_contents('php://input'),true)['id'] ?? 0);

    // <--- PERUBAHAN UNTUK KASIR: ambil transaksi, cek kepemilikan
    $stmt = $pdo->prepare("SELECT * FROM transactions WHERE id=? AND status='completed'");
    $stmt->execute([$id]);
    $trx = $stmt->fetch();
    if (!$trx) { echo json_encode(['ok'=>false,'msg'=>'Transaksi tidak ditemukan atau sudah direfund.']); exit; }

    // Jika bukan admin, pastikan kasir hanya refund transaksi miliknya sendiri
    if ($user['role'] !== 'admin' && $trx['user_id'] != $user['id']) {
        echo json_encode(['ok'=>false,'msg'=>'Anda tidak berhak membatalkan transaksi ini.']);
        exit;
    }

    $pdo->beginTransaction();
    try {
        // Kembalikan stok
        $items = $pdo->prepare("SELECT product_id, qty FROM transaction_items WHERE transaction_id=?");
        $items->execute([$id]);
        $upd = $pdo->prepare("UPDATE products SET stock=stock+? WHERE id=?");
        foreach ($items->fetchAll() as $it) {
            if ($it['product_id']) $upd->execute([$it['qty'], $it['product_id']]);
        }
        $pdo->prepare("UPDATE transactions SET status='refunded' WHERE id=?")->execute([$id]);
        $pdo->commit();
        echo json_encode(['ok'=>true]);
    } catch (\Throwable $e) {
        $pdo->rollBack();
        echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]);
    }
    exit;
}

/* ----------------------------------------------------------
   FILTER PARAMS
   ---------------------------------------------------------- */
$filterTgl    = $_GET['tgl']    ?? date('Y-m-d');
$filterMetode = $_GET['metode'] ?? 'all';
$filterStatus = $_GET['status'] ?? 'all';
$filterSearch = trim($_GET['q'] ?? '');

// Batasan: kasir hanya lihat transaksinya sendiri
$whereUser = "AND t.status <> 'draft' " . ($user['role'] === 'admin' ? '' : 'AND t.user_id = :uid');

// <--- PERUBAHAN UNTUK KASIR: tambahkan t.user_id ke SELECT
$sql = "SELECT t.id, t.transaction_code, t.created_at, t.total,
               t.payment_method, t.status, t.customer_name,
               t.cash_received, t.change_amount, t.discount, t.tax,
               u.name AS kasir_name,
               t.user_id  -- <--- tambahkan ini
        FROM transactions t
        JOIN users u ON u.id = t.user_id
        WHERE DATE(t.created_at) = :tgl
        $whereUser";

$params = [':tgl' => $filterTgl];
if ($user['role'] !== 'admin') $params[':uid'] = $user['id'];

if ($filterMetode !== 'all') {
    $sql .= " AND t.payment_method = :metode";
    $params[':metode'] = $filterMetode;
}
if ($filterStatus !== 'all') {
    $sql .= " AND t.status = :status";
    $params[':status'] = $filterStatus;
}
if ($filterSearch !== '') {
    $sql .= " AND (t.transaction_code LIKE :q OR t.customer_name LIKE :q2)";
    $params[':q']  = '%'.$filterSearch.'%';
    $params[':q2'] = '%'.$filterSearch.'%';
}

$sql .= " ORDER BY t.created_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

/* Statistik ringkas */
$stmtStat = $pdo->prepare("
    SELECT
        COUNT(*) AS jml,
        COALESCE(SUM(CASE WHEN status='completed' THEN total ELSE 0 END),0) AS total_completed,
        COALESCE(SUM(CASE WHEN status='refunded' THEN 1 ELSE 0 END),0) AS jml_refund
    FROM transactions t WHERE DATE(t.created_at)=:tgl $whereUser");
$statParams = [':tgl'=>$filterTgl];
if ($user['role'] !== 'admin') $statParams[':uid'] = $user['id'];
$stmtStat->execute($statParams);
$stat = $stmtStat->fetch();

$pageTitle  = 'Riwayat Transaksi';
$pageSubtitle = 'Semua transaksi berdasarkan tanggal';
$activePage = 'riwayat';

function rp($n){ return 'Rp '.number_format((float)$n,0,',','.'); }
function tgl_indo($dt){
    $bulan = ['','Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
    $d = new DateTime($dt);
    return $d->format('d').' '.$bulan[(int)$d->format('m')].' '.$d->format('Y').', '.$d->format('H:i');
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Riwayat Transaksi — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
.filter-bar{
  background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);
  padding:16px 20px;display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:20px;
}
.filter-bar .fg{display:flex;flex-direction:column;gap:6px;}
.filter-bar label{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:var(--ink-faint);}
.filter-bar select,.filter-bar input[type=date],.filter-bar input[type=text]{
  padding:9px 12px;border:1.5px solid var(--line-strong);border-radius:var(--radius-md);
  font-family:inherit;font-size:13.5px;color:var(--ink);background:var(--surface);
}
.filter-bar select:focus,.filter-bar input:focus{outline:none;border-color:var(--primary);}
.filter-bar .fg-search{flex:1;min-width:200px;}

.stat-mini{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:20px;}
.stat-mini-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-lg);
  padding:16px 18px;display:flex;flex-direction:column;gap:5px;}
.stat-mini-card .lbl{font-size:11.5px;font-weight:700;color:var(--ink-faint);}
.stat-mini-card .val{font-family:'JetBrains Mono',monospace;font-size:20px;font-weight:800;}
@media(max-width:600px){.stat-mini{grid-template-columns:1fr 1fr;}}

.badge-completed{background:var(--success-tint);color:var(--success);}
.badge-refunded{background:var(--danger-tint);color:var(--danger);}

/* Aksi tombol di tabel */
.tbl-actions{display:flex;gap:6px;flex-wrap:wrap;}
.btn-sm{
  padding:6px 11px;border-radius:var(--radius-sm);font-size:12px;font-weight:700;
  border:1.5px solid var(--line-strong);background:var(--surface);color:var(--ink-soft);
  cursor:pointer;display:inline-flex;align-items:center;gap:5px;transition:all .12s;
}
.btn-sm svg{width:13px;height:13px;}
.btn-sm:hover{border-color:var(--primary);color:var(--primary);background:var(--primary-tint);}
.btn-sm.danger:hover{border-color:var(--danger);color:var(--danger);background:var(--danger-tint);}

/* Detail & Struk Modal */
.modal-overlay{position:fixed;inset:0;background:rgba(26,26,46,.5);backdrop-filter:blur(4px);
  z-index:100;display:none;align-items:center;justify-content:center;padding:16px;}
.modal-overlay.show{display:flex;animation:fadein .22s ease;}
@keyframes fadein{from{opacity:0;transform:translateY(5px);}to{opacity:1;transform:translateY(0);}}

.detail-modal{width:100%;max-width:480px;background:var(--surface);border-radius:var(--radius-xl);
  border:1.5px solid var(--line);box-shadow:var(--shadow-pop);max-height:90vh;overflow-y:auto;display:flex;flex-direction:column;}
.detail-modal::-webkit-scrollbar{width:4px;}
.detail-modal::-webkit-scrollbar-thumb{background:var(--line-strong);}
.modal-head{padding:18px 22px;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;background:var(--surface);z-index:2;}
.modal-head h3{font-size:15px;font-weight:800;}
.modal-close{width:30px;height:30px;border-radius:8px;border:1.5px solid var(--line-strong);background:var(--surface);cursor:pointer;display:flex;align-items:center;justify-content:center;color:var(--ink-soft);}
.modal-body{padding:18px 22px;flex:1;}
.detail-meta{display:flex;justify-content:space-between;font-size:13px;margin-bottom:8px;}
.detail-meta .k{color:var(--ink-faint);font-weight:600;}
.detail-meta .v{font-weight:700;font-family:'JetBrains Mono',monospace;text-align:right;}
.detail-sep{border:none;border-top:1.5px dashed var(--line-strong);margin:12px 0;}
.detail-item{display:flex;justify-content:space-between;font-size:13px;padding:7px 0;border-bottom:1px solid var(--line);}
.detail-item:last-child{border-bottom:none;}
.detail-item .ni{color:var(--ink-soft);font-weight:600;}
.detail-item .am{font-family:'JetBrains Mono',monospace;font-weight:700;}
.total-line{display:flex;justify-content:space-between;font-size:14px;color:var(--ink-soft);margin-top:8px;}
.total-line.grand{font-size:17px;font-weight:800;color:var(--primary-dark);margin-top:6px;}
.total-line span:last-child{font-family:'JetBrains Mono',monospace;}
.modal-foot{padding:14px 22px;border-top:1px solid var(--line);display:flex;gap:10px;position:sticky;bottom:0;background:var(--surface);}
.modal-foot button{flex:1;padding:11px;border-radius:var(--radius-md);font-family:inherit;font-weight:700;font-size:13px;cursor:pointer;border:1.5px solid var(--line-strong);}
.btn-mf-close{background:var(--surface);color:var(--ink);}
.btn-mf-print{background:var(--primary);color:#fff;border-color:var(--primary);}
.btn-mf-refund{background:var(--danger-tint);color:var(--danger);border-color:var(--danger);}

/* Struk print area */
.struk-print-area{display:none;}
@media print{
  body *{visibility:hidden !important;}
  .struk-print-area,.struk-print-area *{visibility:visible !important;}
  .struk-print-area{
    display:block!important;position:fixed;top:0;left:0;
    width:58mm;padding:2mm;
    font-family:'Courier New',Courier,monospace;font-size:9pt;line-height:1.4;
    color:#000;background:#fff;
  }
  @page{margin:0;size:58mm auto;}
}
</style>
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">

      <!-- Statistik mini -->
      <div class="stat-mini">
        <div class="stat-mini-card">
          <div class="lbl">Total Transaksi</div>
          <div class="val"><?= (int)$stat['jml'] ?></div>
        </div>
        <div class="stat-mini-card">
          <div class="lbl">Total Penjualan</div>
          <div class="val" style="font-size:17px;"><?= rp($stat['total_completed']) ?></div>
        </div>
        <div class="stat-mini-card">
          <div class="lbl">Transaksi Direfund</div>
          <div class="val" style="color:var(--danger);"><?= (int)$stat['jml_refund'] ?></div>
        </div>
      </div>

      <!-- Filter bar -->
      <form method="GET" class="filter-bar">
        <div class="fg">
          <label>Tanggal</label>
          <input type="date" name="tgl" value="<?= htmlspecialchars($filterTgl) ?>">
        </div>
        <div class="fg">
          <label>Metode Bayar</label>
          <select name="metode">
            <option value="all" <?= $filterMetode==='all'?'selected':'' ?>>Semua</option>
            <?php foreach(['Cash','QRIS','Debit','E-Wallet'] as $m): ?>
            <option value="<?= $m ?>" <?= $filterMetode===$m?'selected':'' ?>><?= $m ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fg">
          <label>Status</label>
          <select name="status">
            <option value="all" <?= $filterStatus==='all'?'selected':'' ?>>Semua</option>
            <option value="completed" <?= $filterStatus==='completed'?'selected':'' ?>>Selesai</option>
            <option value="refunded" <?= $filterStatus==='refunded'?'selected':'' ?>>Direfund</option>
          </select>
        </div>
        <div class="fg fg-search">
          <label>Cari ID / Pelanggan</label>
          <input type="text" name="q" value="<?= htmlspecialchars($filterSearch) ?>" >
        </div>
        <button type="submit" class="btn btn-primary" style="height:40px;align-self:flex-end;">Terapkan</button>
        <a href="riwayat.php" class="btn btn-secondary" style="height:40px;align-self:flex-end;">Reset</a>
      </form>

      <!-- Tabel -->
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>ID Transaksi</th>
              <th>Waktu</th>
              <?php if($user['role']==='admin'): ?><th>Kasir</th><?php endif; ?>
              <th>Pelanggan</th>
              <th>Metode</th>
              <th>Total</th>
              <th>Status</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
          <?php if(empty($rows)): ?>
            <tr><td colspan="8" style="text-align:center;padding:40px;color:var(--ink-faint);font-weight:600;">Tidak ada transaksi ditemukan.</td></tr>
          <?php else: ?>
            <?php foreach($rows as $r): ?>
            <tr>
              <td><span class="font-mono" style="font-weight:700;color:var(--primary-dark);">#<?= htmlspecialchars($r['transaction_code']) ?></span></td>
              <td style="color:var(--ink-soft);font-size:12.5px;"><?= tgl_indo($r['created_at']) ?></td>
              <?php if($user['role']==='admin'): ?><td><?= htmlspecialchars($r['kasir_name']) ?></td><?php endif; ?>
              <td><?= $r['customer_name'] ? htmlspecialchars($r['customer_name']) : '<span style="color:var(--ink-faint);">—</span>' ?></td>
              <td><span class="badge badge-violet"><?= htmlspecialchars($r['payment_method']) ?></span></td>
              <td class="font-mono" style="font-weight:700;"><?= rp($r['total']) ?></td>
              <td>
                <?php if($r['status']==='completed'): ?>
                  <span class="badge badge-completed">● Selesai</span>
                <?php else: ?>
                  <span class="badge badge-refunded">● Direfund</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="tbl-actions">
                  <button class="btn-sm btn-detail" data-id="<?= $r['id'] ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
                    Detail
                  </button>
                  <button class="btn-sm btn-reprint" data-id="<?= $r['id'] ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>
                    Struk
                  </button>
                  <button class="btn-sm btn-print-thermal" data-id="<?= $r['id'] ?>" title="Cetak ke printer thermal">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 3H8L4 7h16l-4-4Z"/><circle cx="16" cy="14" r="1"/></svg>
                    Print
                  </button>

                  <!-- <--- PERUBAHAN UNTUK KASIR: tombol refund muncul jika admin ATAU (kasir dan transaksi miliknya) -->
                  <?php if(
                      ($user['role'] === 'admin' ||
                       ($user['role'] === 'kasir' && isset($r['user_id']) && $r['user_id'] == $user['id']))
                       && $r['status'] === 'completed'
                  ): ?>
                  <button class="btn-sm danger btn-refund" data-id="<?= $r['id'] ?>" data-kode="<?= htmlspecialchars($r['transaction_code']) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/></svg>
                    Refund
                  </button>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          <?php endif; ?>
          </tbody>
        </table>
      </div>

    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<!-- ===== Detail Modal ===== -->
<div class="modal-overlay" id="detailOverlay">
  <div class="detail-modal" id="detailModal">
    <div class="modal-head">
      <h3 id="detailTitle">Detail Transaksi</h3>
      <button class="modal-close" id="btnCloseDetail">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 6 6 18M6 6l12 12"/></svg>
      </button>
    </div>
    <div class="modal-body" id="detailBody">
      <div style="text-align:center;padding:30px;color:var(--ink-faint);">Memuat...</div>
    </div>
    <div class="modal-foot" id="detailFoot">
      <button class="btn-mf-close" id="btnCloseDetail2">Tutup</button>
      <button class="btn-mf-print" id="btnPrintDetail">Cetak Struk</button>
      <button class="btn-mf-refund" id="btnRefundDetail" style="display:none;">Refund</button>
    </div>
  </div>
</div>

<!-- Area cetak struk -->
<div class="struk-print-area" id="strukPrintArea"></div>

<script>
const isAdmin = <?= $user['role']==='admin' ? 'true' : 'false' ?>;
const kasirName = <?= json_encode($user['name']) ?>;

const rp = n => 'Rp ' + Number(n).toLocaleString('id-ID');
const esc = s => { const d=document.createElement('div'); d.textContent=s; return d.innerHTML; };

function bulan(m){ return ['','Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'][m]; }
function fmtDt(s){
  const d=new Date(s.replace(' ','T'));
  return d.getDate()+' '+bulan(d.getMonth()+1)+' '+d.getFullYear()+', '+String(d.getHours()).padStart(2,'0')+':'+String(d.getMinutes()).padStart(2,'0');
}

let currentTrx = null;

/* ---------- Fetch detail ---------- */
async function loadDetail(id) {
  document.getElementById('detailOverlay').classList.add('show');
  document.getElementById('detailBody').innerHTML = '<div style="text-align:center;padding:30px;color:var(--ink-faint);">Memuat...</div>';

  const res  = await fetch('?action=detail&id='+id);
  const data = await res.json();
  if (!data.ok) { document.getElementById('detailBody').innerHTML='<div style="padding:20px;color:var(--danger);">'+esc(data.msg)+'</div>'; return; }

  currentTrx = data;
  document.getElementById('detailTitle').textContent = '#'+data.transaction_code;

  const items = data.items.map(i=>{
    const disc = Number(i.discount_amount||0);
    let h = `<div class="detail-item"${disc>0?' style="border-bottom:none;"':''}><span class="ni">${i.qty}x ${esc(i.product_name)}</span><span class="am">${rp(Number(i.subtotal)+disc)}</span></div>`;
    if (disc > 0) h += `<div class="detail-item" style="padding-top:0;font-size:12px;"><span class="ni" style="color:var(--success);">&nbsp;&nbsp;Diskon</span><span class="am" style="color:var(--success);">- ${rp(disc)}</span></div>`;
    return h;
  }).join('');

  const cashRow = data.payment_method==='Cash'
    ? `<div class="total-line"><span>Tunai</span><span>${rp(data.cash_received)}</span></div>
       <div class="total-line"><span>Kembalian</span><span>${rp(data.change_amount)}</span></div>` : '';

  const statusHtml = data.status==='completed'
    ? '<span class="badge badge-completed">● Selesai</span>'
    : '<span class="badge badge-refunded">● Direfund</span>';

  document.getElementById('detailBody').innerHTML = `
    <div class="detail-meta"><span class="k">ID Transaksi</span><span class="v">#${esc(data.transaction_code)}</span></div>
    <div class="detail-meta"><span class="k">Waktu</span><span class="v" style="font-family:inherit;">${fmtDt(data.created_at)}</span></div>
    <div class="detail-meta"><span class="k">Kasir</span><span class="v" style="font-family:inherit;">${esc(data.kasir_name)}</span></div>
    <div class="detail-meta"><span class="k">Pelanggan</span><span class="v" style="font-family:inherit;">${data.customer_name ? esc(data.customer_name) : '—'}</span></div>
    <div class="detail-meta"><span class="k">Metode Bayar</span><span class="v" style="font-family:inherit;">${esc(data.payment_method)}</span></div>
    <div class="detail-meta"><span class="k">Status</span><span>${statusHtml}</span></div>
    <hr class="detail-sep">
    <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:var(--ink-faint);margin-bottom:10px;">Item Pembelian</div>
    ${items}
    <hr class="detail-sep">
    <div class="total-line"><span>Subtotal</span><span>${rp(Number(data.total)+Number(data.discount||0))}</span></div>
    ${Number(data.discount||0)>0 ? `<div class="total-line" style="color:var(--success);"><span>Diskon</span><span>- ${rp(data.discount)}</span></div>` : ''}
    <div class="total-line grand"><span>Total</span><span>${rp(data.total)}</span></div>
    ${cashRow}
  `;

  const btnRefund = document.getElementById('btnRefundDetail');
  // <--- PERUBAHAN UNTUK KASIR: refund di modal juga mengikuti aturan yang sama
  const canRefund = (isAdmin || (data.user_id == <?= $user['id'] ?>)) && data.status === 'completed';
  btnRefund.style.display = canRefund ? '' : 'none';
  btnRefund.dataset.id   = data.id;
  btnRefund.dataset.kode = data.transaction_code;
}

/* ---------- Event listeners ---------- */
document.querySelectorAll('.btn-detail').forEach(btn=>{
  btn.addEventListener('click', ()=> loadDetail(btn.dataset.id));
});
document.querySelectorAll('.btn-reprint').forEach(btn=>{
  btn.addEventListener('click', ()=> loadDetail(btn.dataset.id).then(()=> setTimeout(()=>{ buildPrintArea(currentTrx); window.print(); }, 400)));
});

document.getElementById('btnCloseDetail').addEventListener('click', closeDetail);
document.getElementById('btnCloseDetail2').addEventListener('click', closeDetail);
document.getElementById('detailOverlay').addEventListener('click', e=>{ if(e.target.id==='detailOverlay') closeDetail(); });
function closeDetail(){ document.getElementById('detailOverlay').classList.remove('show'); currentTrx=null; }

document.getElementById('btnPrintDetail').addEventListener('click', ()=>{
  if (!currentTrx) return;
  buildPrintArea(currentTrx);
  window.print();
});

/* ---------- Refund ---------- */
document.getElementById('btnRefundDetail').addEventListener('click', async function(){
  const id   = this.dataset.id;
  const kode = this.dataset.kode;
  if (!confirm(`Yakin refund transaksi #${kode}?\nStok produk akan dikembalikan. Tindakan ini tidak dapat diurungkan.`)) return;

  const res  = await fetch('?action=refund',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:parseInt(id)})});
  const data = await res.json();
  if (data.ok) { showToast('Transaksi berhasil direfund.'); setTimeout(()=>location.reload(),1000); }
  else showToast(data.msg||'Gagal refund.');
});

document.querySelectorAll('.btn-refund').forEach(btn=>{
  btn.addEventListener('click', async function(){
    const id   = this.dataset.id;
    const kode = this.dataset.kode;
    if (!confirm(`Yakin refund transaksi #${kode}?\nStok produk akan dikembalikan.`)) return;
    const res  = await fetch('?action=refund',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:parseInt(id)})});
    const data = await res.json();
    if (data.ok) { showToast('Direfund.'); setTimeout(()=>location.reload(),1000); }
    else showToast(data.msg||'Gagal.');
  });
});

/* ---------- Cetak struk — versi hosting: window.print() ---------- */
async function printThermal(trxId) {
  await loadDetail(trxId);
  setTimeout(() => window.print(), 400);
}

document.querySelectorAll('.btn-print-thermal').forEach(btn => {
  btn.addEventListener('click', async function(){
    const orig = this.innerHTML;
    this.disabled = true; this.textContent = 'Memuat...';
    await printThermal(this.dataset.id);
    this.disabled = false; this.innerHTML = orig;
  });
});

document.getElementById('btnRefundDetail').insertAdjacentHTML('afterend',
  '<button class="btn-mf-print" id="btnPrintThermalDetail" style="background:var(--success);border-color:var(--success);">Cetak Struk</button>'
);
document.getElementById('btnPrintThermalDetail').addEventListener('click', function(){
  window.print();
});

/* ---------- Build print area ---------- */
function buildPrintArea(t) {
  const el = document.getElementById('strukPrintArea');
  const sep = '--------------------------------';
  const items = t.items.map(i=>{
    const disc = Number(i.discount_amount||0);
    const nm = i.product_name.substring(0,18).padEnd(18,' ');
    const am = rp(Number(i.subtotal)+disc).padStart(14,' ');
    let l = `${i.qty}x ${nm}${am}`;
    if (disc > 0) l += '\n   Diskon' + ('-'+rp(disc)).padStart(26,' ');
    return l;
  }).join('\n');
  const diskonLine = Number(t.discount||0) > 0 ? 'Diskon        ' + ('-'+rp(t.discount)).padStart(18,' ') + '\n' : '';

  const cashLines = t.payment_method==='Cash'
    ? `\nTunai         ${rp(t.cash_received).padStart(18,' ')}\nKembalian     ${rp(t.change_amount).padStart(18,' ')}` : '';

  el.innerHTML = `<pre style="font-family:monospace;font-size:12px;line-height:1.6;white-space:pre-wrap;">
${(t.store_name||'KASIR.FIQ').toUpperCase().padStart(20,' ')}
${(t.address||'').padStart(20,' ')}
${sep}
ID : #${t.transaction_code}
Tgl: ${fmtDt(t.created_at)}
Kasir: ${t.kasir_name||kasirName}
${t.customer_name?'Pelanggan: '+t.customer_name:''}
${sep}
${items}
${sep}
Subtotal      ${rp(Number(t.total)+Number(t.discount||0)).padStart(18,' ')}
${diskonLine}TOTAL         ${rp(t.total).padStart(18,' ')}${cashLines}
${sep}
Metode: ${t.payment_method}
${sep}
  ${t.receipt_footer||'Terima kasih!'}
</pre>`;
}
</script>
</body>
</html>