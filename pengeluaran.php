<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_cash_session_today();

$user = current_user();
$client = getSupabaseClient();

/* ----------------------------------------------------------
   TAMBAH PENGELUARAN
   ---------------------------------------------------------- */
$success = $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'tambah') {
    $kategori  = $_POST['kategori']  ?? '';
    $nominal   = (float)str_replace(['.',',' ],['',''], $_POST['nominal'] ?? '0');
    $keterangan= trim($_POST['keterangan'] ?? '');
    $tanggal   = $_POST['tanggal']   ?? date('Y-m-d');

    $validKat = ['Bahan Baku','Listrik','Air','Transportasi','Operasional','Gaji','Lainnya'];
    if (!in_array($kategori, $validKat)) $error = 'Kategori tidak valid.';
    elseif ($nominal <= 0) $error = 'Nominal harus lebih dari 0.';
    else {
        supabase_insert_one($client, 'expenses', array(
            'user_id' => (int)$user['id'],
            'category' => $kategori,
            'nominal' => $nominal,
            'keterangan' => $keterangan !== '' ? $keterangan : null,
            'tanggal' => $tanggal,
        ));
        $success = 'Pengeluaran berhasil ditambahkan.';
    }
}

/* ----------------------------------------------------------
   HAPUS PENGELUARAN (admin only)
   ---------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'hapus') {
    if ($user['role'] === 'admin') {
        $id = (int)($_POST['id'] ?? 0);
        $client->delete('expenses', array('id' => 'eq.' . $id), 'return=minimal');
        $success = 'Pengeluaran dihapus.';
    }
}

/* ----------------------------------------------------------
   FILTER
   ---------------------------------------------------------- */
$filterTgl  = $_GET['tgl']  ?? date('Y-m-d');
$filterKat  = $_GET['kat']  ?? 'all';

$expenseQuery = array(
    'select' => '*',
    'tanggal' => 'eq.' . $filterTgl,
    'order' => 'created_at.desc',
);
if ($filterKat !== 'all') $expenseQuery['category'] = 'eq.' . $filterKat;
$rows = supabase_rows($client, 'expenses', $expenseQuery);

$usersById = array();
foreach (supabase_rows($client, 'users', array('select' => 'id,name')) as $expenseUser) {
    $usersById[(int)$expenseUser['id']] = $expenseUser['name'];
}
foreach ($rows as &$row) {
    $row['user_name'] = isset($usersById[(int)$row['user_id']])
        ? $usersById[(int)$row['user_id']]
        : '';
}
unset($row);

$dayExpenses = supabase_rows($client, 'expenses', array(
    'select' => 'category,nominal',
    'tanggal' => 'eq.' . $filterTgl,
));
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$monthExpenses = supabase_rows($client, 'expenses', array(
    'select' => 'nominal',
    'and' => '(tanggal.gte.' . $monthStart . ',tanggal.lte.' . $monthEnd . ')',
));
$stat = array('hari' => 0, 'bulan' => 0);
$byCategory = array();
foreach ($dayExpenses as $expense) {
    $amount = (float)$expense['nominal'];
    $stat['hari'] += $amount;
    $category = $expense['category'];
    if (!isset($byCategory[$category])) $byCategory[$category] = 0;
    $byCategory[$category] += $amount;
}
foreach ($monthExpenses as $expense) $stat['bulan'] += (float)$expense['nominal'];
$byKat = array();
foreach ($byCategory as $category => $total) {
    $byKat[] = array('category' => $category, 'total' => $total);
}
usort($byKat, function ($a, $b) {
    return $b['total'] <=> $a['total'];
});

$kategoriList = ['Bahan Baku','Listrik','Air','Transportasi','Operasional','Gaji','Lainnya'];
$katColor = ['Bahan Baku'=>'var(--coral, #e85555)','Listrik'=>'var(--warning)','Air'=>'#3b9eff',
  'Transportasi'=>'var(--success)','Operasional'=>'var(--primary)','Gaji'=>'#9c55e8','Lainnya'=>'var(--ink-faint)'];

$pageTitle    = 'Pengeluaran';
$pageSubtitle = 'Catat dan pantau pengeluaran toko';
$activePage   = 'pengeluaran';

function rp($n){ return 'Rp '.number_format((float)$n,0,',','.'); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Pengeluaran — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
.exp-grid{display:grid;grid-template-columns:380px 1fr;gap:22px;align-items:start;}
@media(max-width:960px){.exp-grid{grid-template-columns:1fr;}}

.stat-exp{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:22px;}
.stat-exp-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-lg);
  padding:16px 18px;display:flex;flex-direction:column;gap:6px;}
.stat-exp-card .lbl{font-size:11.5px;color:var(--ink-faint);font-weight:700;}
.stat-exp-card .val{font-family:'JetBrains Mono',monospace;font-size:20px;font-weight:800;color:var(--danger);}

.form-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);
  padding:22px;box-shadow:var(--shadow-card);position:sticky;top:80px;}
.form-card h3{font-size:15px;font-weight:800;margin-bottom:18px;display:flex;align-items:center;gap:9px;}

.filter-bar{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-lg);
  padding:14px 18px;display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px;}
.filter-bar label{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;
  color:var(--ink-faint);display:block;margin-bottom:6px;}
.filter-bar select,.filter-bar input[type=date]{padding:9px 12px;border:1.5px solid var(--line-strong);
  border-radius:var(--radius-md);font-family:inherit;font-size:13.5px;color:var(--ink);}
.filter-bar select:focus,.filter-bar input:focus{outline:none;border-color:var(--primary);}

.kat-chips{display:flex;flex-wrap:wrap;gap:7px;margin-bottom:16px;}
.kat-chip{padding:7px 14px;border-radius:999px;font-size:12px;font-weight:700;border:1.5px solid var(--line-strong);
  background:var(--surface);color:var(--ink-soft);cursor:pointer;transition:all .12s;text-decoration:none;}
.kat-chip.active{background:var(--danger);color:#fff;border-color:var(--danger);}

.exp-item{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-lg);
  padding:14px 18px;display:flex;align-items:flex-start;gap:14px;margin-bottom:10px;box-shadow:var(--shadow-card);}
.exp-icon{width:38px;height:38px;border-radius:11px;display:flex;align-items:center;justify-content:center;
  background:var(--danger-tint);color:var(--danger);flex-shrink:0;}
.exp-icon svg{width:18px;height:18px;}
.exp-info{flex:1;min-width:0;}
.exp-kat{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.3px;color:var(--ink-faint);}
.exp-ket{font-size:13.5px;font-weight:700;margin-top:2px;}
.exp-meta{font-size:12px;color:var(--ink-faint);margin-top:3px;}
.exp-nominal{font-family:'JetBrains Mono',monospace;font-weight:800;font-size:15px;color:var(--danger);}
.exp-delete{background:none;border:none;cursor:pointer;color:var(--ink-faint);padding:4px;
  border-radius:6px;transition:all .12s;flex-shrink:0;}
.exp-delete:hover{background:var(--danger-tint);color:var(--danger);}
.exp-empty{text-align:center;padding:40px 20px;color:var(--ink-faint);font-weight:600;font-size:13px;}

.bykat-list{display:flex;flex-direction:column;gap:8px;margin-top:16px;}
.bykat-item{display:flex;align-items:center;gap:10px;}
.bykat-dot{width:10px;height:10px;border-radius:50%;flex-shrink:0;}
.bykat-name{flex:1;font-size:13px;font-weight:600;color:var(--ink-soft);}
.bykat-val{font-family:'JetBrains Mono',monospace;font-size:13px;font-weight:700;}

.success-banner{background:var(--success-tint);border:1px solid rgba(15,169,104,.3);border-radius:var(--radius-md);
  padding:12px 16px;font-size:13px;font-weight:700;color:var(--success);margin-bottom:14px;display:flex;align-items:center;gap:8px;}
</style>
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">

      <!-- Stat mini -->
      <div class="stat-exp">
        <div class="stat-exp-card">
          <div class="lbl">Pengeluaran Hari Ini</div>
          <div class="val"><?= rp($stat['hari']) ?></div>
        </div>
        <div class="stat-exp-card">
          <div class="lbl">Pengeluaran Bulan Ini</div>
          <div class="val"><?= rp($stat['bulan']) ?></div>
        </div>
      </div>

      <div class="exp-grid">

        <!-- Form tambah -->
        <div class="form-card">
          <h3>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--danger)" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="10"/><path d="M12 8v8M8 12h8"/></svg>
            Catat Pengeluaran
          </h3>

          <?php if($success): ?>
          <div class="success-banner">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M20 6 9 17l-5-5"/></svg>
            <?= htmlspecialchars($success) ?>
          </div>
          <?php endif; ?>
          <?php if($error): ?><div class="form-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

          <form method="POST" novalidate>
            <input type="hidden" name="action" value="tambah">
            <div class="form-group">
              <label>Tanggal</label>
              <input type="date" name="tanggal" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="form-group">
              <label>Kategori</label>
              <select name="kategori" class="form-control" required>
                <option value="">-- Pilih Kategori --</option>
                <?php foreach($kategoriList as $k): ?>
                <option value="<?= $k ?>"><?= $k ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label>Nominal (Rp)</label>
              <input type="text" inputmode="numeric" id="nominalInput" name="nominal"
                class="form-control" placeholder="mis. 150.000" required>
            </div>
            <div class="form-group">
              <label>Keterangan (opsional)</label>
              <textarea name="keterangan" class="form-control" rows="3"
                placeholder="mis. Beli biji kopi 1kg"></textarea>
            </div>
            <button type="submit" class="btn btn-primary btn-block">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16"><circle cx="12" cy="12" r="10"/><path d="M12 8v8M8 12h8"/></svg>
              Simpan Pengeluaran
            </button>
          </form>

          <!-- Ringkasan per kategori -->
          <?php if(!empty($byKat)): ?>
          <div style="margin-top:20px;padding-top:18px;border-top:1px solid var(--line);">
            <div style="font-size:12.5px;font-weight:800;color:var(--ink-faint);text-transform:uppercase;letter-spacing:.4px;margin-bottom:10px;">Rincian Hari Ini</div>
            <div class="bykat-list">
              <?php foreach($byKat as $bk): ?>
              <div class="bykat-item">
                <div class="bykat-dot" style="background:<?= $katColor[$bk['category']] ?? 'var(--ink-faint)' ?>"></div>
                <div class="bykat-name"><?= htmlspecialchars($bk['category']) ?></div>
                <div class="bykat-val"><?= rp($bk['total']) ?></div>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endif; ?>
        </div>

        <!-- Daftar pengeluaran -->
        <div>
          <form method="GET" class="filter-bar">
            <div>
              <label>Tanggal</label>
              <input type="date" name="tgl" value="<?= htmlspecialchars($filterTgl) ?>">
            </div>
            <div>
              <label>Kategori</label>
              <select name="kat">
                <option value="all" <?= $filterKat==='all'?'selected':'' ?>>Semua</option>
                <?php foreach($kategoriList as $k): ?>
                <option value="<?= $k ?>" <?= $filterKat===$k?'selected':'' ?>><?= $k ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <button type="submit" class="btn btn-primary" style="height:40px;align-self:flex-end;">Filter</button>
            <a href="pengeluaran.php" class="btn btn-secondary" style="height:40px;align-self:flex-end;">Reset</a>
          </form>

          <?php if(empty($rows)): ?>
            <div class="exp-empty">Belum ada pengeluaran pada tanggal ini.</div>
          <?php else: ?>
            <?php foreach($rows as $r): ?>
            <div class="exp-item">
              <div class="exp-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
              </div>
              <div class="exp-info">
                <div class="exp-kat"><?= htmlspecialchars($r['category']) ?></div>
                <div class="exp-ket"><?= $r['keterangan'] ? htmlspecialchars($r['keterangan']) : '<span style="color:var(--ink-faint);">Tidak ada keterangan</span>' ?></div>
                <div class="exp-meta"><?= date('d M Y, H:i', strtotime($r['created_at'])) ?> · <?= htmlspecialchars($r['user_name']) ?></div>
              </div>
              <div class="exp-nominal"><?= rp($r['nominal']) ?></div>
              <?php if($user['role']==='admin'): ?>
              <form method="POST" style="margin:0;" onsubmit="return confirm('Yakin hapus pengeluaran ini?')">
                <input type="hidden" name="action" value="hapus">
                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                <button type="submit" class="exp-delete" title="Hapus">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                </button>
              </form>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>

      </div>
    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<script>
document.getElementById('nominalInput').addEventListener('input', function(){
  let raw = this.value.replace(/\D/g,'');
  this.value = raw ? Number(raw).toLocaleString('id-ID') : '';
});
</script>
</body>
</html>
