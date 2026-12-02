<?php
/* =============================================================
   KASIR.FIQ — Diskon Menu (khusus Admin)
   Admin memberi diskon per menu: persen atau nominal, aktif/nonaktif,
   dan periode tanggal opsional. Kasir hanya memakai hasilnya di
   halaman Transaksi (harga dihitung di server).
   ============================================================= */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/discount.php';
require_role('admin');

$user  = current_user();
$client = getSupabaseClient();

if (empty($_SESSION['csrf_diskon'])) {
    $_SESSION['csrf_diskon'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_diskon'];

function json_out($arr) { header('Content-Type: application/json'); echo json_encode($arr); exit; }

function valid_date($s)
{
    if ($s === null || $s === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : false;
}

/* ----------------------------------------------------------
   AJAX (POST JSON): simpan / hapus / toggle
   ---------------------------------------------------------- */
if (isset($_GET['action']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = json_decode(file_get_contents('php://input'), true);
    if (!is_array($raw)) json_out(array('ok' => false, 'msg' => 'Permintaan tidak valid.'));
    if (!isset($raw['csrf']) || !hash_equals($csrf, (string)$raw['csrf'])) {
        json_out(array('ok' => false, 'msg' => 'Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.'));
    }
    $pid = isset($raw['product_id']) ? (int)$raw['product_id'] : 0;
    $prod = supabase_first($client, 'products', array(
        'select' => 'id,name,price',
        'id' => 'eq.' . $pid,
    ));
    if (!$prod) json_out(array('ok' => false, 'msg' => 'Menu tidak ditemukan.'));

    if ($_GET['action'] === 'hapus') {
        $client->delete('product_discounts', array('product_id' => 'eq.' . $pid), 'return=minimal');
        json_out(array('ok' => true));
    }

    if ($_GET['action'] === 'toggle') {
        $on = !empty($raw['is_active']) ? 1 : 0;
        $client->update(
            'product_discounts',
            array('product_id' => 'eq.' . $pid),
            array('is_active' => $on, 'updated_at' => date('c')),
            'return=minimal'
        );
        json_out(array('ok' => true));
    }

    if ($_GET['action'] === 'simpan') {
        $type  = isset($raw['type']) ? $raw['type'] : '';
        $value = isset($raw['value']) ? (float)$raw['value'] : 0;
        $start = valid_date(isset($raw['start_date']) ? $raw['start_date'] : null);
        $end   = valid_date(isset($raw['end_date'])   ? $raw['end_date']   : null);
        $on    = !empty($raw['is_active']) ? 1 : 0;
        $price = (float)$prod['price'];

        if (!in_array($type, array('percent', 'nominal'), true)) json_out(array('ok' => false, 'msg' => 'Tipe diskon tidak valid.'));
        if ($start === false || $end === false) json_out(array('ok' => false, 'msg' => 'Format tanggal tidak valid.'));
        if ($start && $end && $end < $start) json_out(array('ok' => false, 'msg' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.'));

        if ($type === 'percent') {
            if ($value < 1 || $value > 99) json_out(array('ok' => false, 'msg' => 'Diskon persen harus antara 1 dan 99.'));
            $value = round($value, 2);
        } else {
            $value = round($value);
            if ($value < 1) json_out(array('ok' => false, 'msg' => 'Nominal diskon harus lebih dari 0.'));
            if ($value >= $price) json_out(array('ok' => false, 'msg' => 'Nominal diskon harus lebih kecil dari harga menu (Rp ' . number_format($price, 0, ',', '.') . ').'));
        }

        supabase_upsert_one($client, 'product_discounts', array(
            'product_id' => $pid,
            'type' => $type,
            'value' => $value,
            'start_date' => $start,
            'end_date' => $end,
            'is_active' => $on,
            'created_by' => (int)$user['id'],
            'updated_at' => date('c'),
        ), 'product_id');
        json_out(array('ok' => true));
    }

    json_out(array('ok' => false, 'msg' => 'Aksi tidak dikenal.'));
}

/* ----------------------------------------------------------
   DATA: daftar menu + diskon + filter
   ---------------------------------------------------------- */
$q      = trim(isset($_GET['q']) ? $_GET['q'] : '');
$katF   = isset($_GET['kat']) ? (int)$_GET['kat'] : 0;
$statF  = isset($_GET['status']) ? $_GET['status'] : 'all';
$today  = discount_today();

$categories = supabase_rows($client, 'categories', array('select' => 'id,name', 'order' => 'name.asc'));
$categoryNames = array();
foreach ($categories as $category) $categoryNames[(int)$category['id']] = $category['name'];

$rows = supabase_rows($client, 'products', array(
    'select' => 'id,name,price,category_id',
    'status' => 'eq.1',
));
$discountRows = supabase_rows($client, 'product_discounts', array(
    'select' => 'product_id,type,value,start_date,end_date,is_active',
));
$discountsByProduct = array();
foreach ($discountRows as $discountRow) {
    $discountsByProduct[(int)$discountRow['product_id']] = $discountRow;
}

$rows = array_values(array_filter($rows, function ($row) use ($q, $katF) {
    return ($q === '' || stripos($row['name'], $q) !== false)
        && ($katF <= 0 || (int)$row['category_id'] === $katF);
}));
foreach ($rows as &$row) {
    $row['cat_name'] = isset($categoryNames[(int)$row['category_id']])
        ? $categoryNames[(int)$row['category_id']]
        : '';
    $discount = isset($discountsByProduct[(int)$row['id']])
        ? $discountsByProduct[(int)$row['id']]
        : array();
    $row['d_type'] = isset($discount['type']) ? $discount['type'] : null;
    $row['d_value'] = isset($discount['value']) ? $discount['value'] : null;
    $row['start_date'] = isset($discount['start_date']) ? $discount['start_date'] : null;
    $row['end_date'] = isset($discount['end_date']) ? $discount['end_date'] : null;
    $row['d_active'] = isset($discount['is_active']) ? $discount['is_active'] : null;
}
unset($row);
usort($rows, function ($a, $b) {
    $categoryComparison = strcasecmp($a['cat_name'], $b['cat_name']);
    return $categoryComparison !== 0 ? $categoryComparison : strcasecmp($a['name'], $b['name']);
});

$cnt = array('live' => 0, 'scheduled' => 0, 'expired' => 0, 'off' => 0);
$list = array();
foreach ($rows as $r) {
    if ($r['d_type'] === null) {
        $r['state'] = 'none';
    } elseif (!(int)$r['d_active']) {
        $r['state'] = 'off';
    } elseif ($r['start_date'] && $r['start_date'] > $today) {
        $r['state'] = 'scheduled';
    } elseif ($r['end_date'] && $r['end_date'] < $today) {
        $r['state'] = 'expired';
    } else {
        $r['state'] = 'live';
    }
    if (isset($cnt[$r['state']])) $cnt[$r['state']]++;

    if ($r['state'] === 'live') {
        $r['final'] = discount_apply($r['price'], array('type' => $r['d_type'], 'value' => $r['d_value']));
    } else {
        $r['final'] = null;
    }

    if ($statF === 'live'  && $r['state'] !== 'live')  continue;
    if ($statF === 'none'  && $r['state'] !== 'none')  continue;
    if ($statF === 'other' && !in_array($r['state'], array('off', 'scheduled', 'expired'), true)) continue;
    $list[] = $r;
}

$pageTitle    = 'Diskon Menu';
$pageSubtitle = 'Atur diskon per menu — otomatis berlaku di halaman Transaksi';
$activePage   = 'diskon';

function rp($n) { return 'Rp ' . number_format((float)$n, 0, ',', '.'); }
function tgl_pendek($d) { return $d ? date('d/m/Y', strtotime($d)) : null; }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Diskon Menu — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
.stat-trio{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:20px;}
@media(max-width:700px){.stat-trio{grid-template-columns:1fr;}}
.stat-mini{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-lg);padding:16px 18px;}
.stat-mini .lbl{font-size:11.5px;font-weight:700;color:var(--ink-faint);}
.stat-mini .val{font-family:'JetBrains Mono',monospace;font-size:22px;font-weight:800;margin-top:4px;}

.filter-bar{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);
  padding:16px 20px;display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:18px;}
.filter-bar .fg{display:flex;flex-direction:column;gap:6px;}
.filter-bar .fg-grow{flex:1;min-width:180px;}
.filter-bar label{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:var(--ink-faint);}
.filter-bar select,.filter-bar input[type=text]{padding:9px 12px;border:1.5px solid var(--line-strong);
  border-radius:var(--radius-md);font-family:inherit;font-size:13.5px;color:var(--ink);background:var(--surface);}
.filter-bar select:focus,.filter-bar input:focus{outline:none;border-color:var(--primary);}

.price-old{color:var(--ink-faint);text-decoration:line-through;font-family:'JetBrains Mono',monospace;font-size:12.5px;}
.price-new{font-family:'JetBrains Mono',monospace;font-weight:800;color:var(--success);}
.price-norm{font-family:'JetBrains Mono',monospace;font-weight:700;}
.disc-tag{display:inline-block;background:var(--danger-tint);color:var(--danger);font-family:'JetBrains Mono',monospace;
  font-weight:800;font-size:12px;padding:3px 9px;border-radius:999px;}
.periode{font-size:12px;color:var(--ink-soft);}
.state-live{background:var(--success-tint);color:var(--success);}
.state-scheduled{background:var(--primary-tint);color:var(--primary-dark);}
.state-expired{background:var(--line);color:var(--ink-soft);}
.state-off{background:var(--warning-tint);color:var(--warning);}

.tbl-actions{display:flex;gap:6px;flex-wrap:wrap;}
.btn-sm{padding:6px 12px;border-radius:var(--radius-sm);font-size:12px;font-weight:700;
  border:1.5px solid var(--line-strong);background:var(--surface);color:var(--ink-soft);cursor:pointer;font-family:inherit;transition:all .12s;}
.btn-sm:hover{border-color:var(--primary);color:var(--primary);background:var(--primary-tint);}
.btn-sm.main{background:var(--primary);border-color:var(--primary);color:#fff;}
.btn-sm.main:hover{background:var(--primary-dark);}
.btn-sm.danger:hover{border-color:var(--danger);color:var(--danger);background:var(--danger-tint);}

.notice{border-radius:var(--radius-lg);padding:16px 20px;margin-bottom:18px;font-size:13.5px;line-height:1.7;}
.notice.warn{background:var(--warning-tint);border:1.5px solid rgba(226,164,0,.35);color:var(--ink-soft);}

/* Modal */
.modal-overlay{position:fixed;inset:0;background:rgba(26,26,46,.5);backdrop-filter:blur(4px);z-index:100;
  display:none;align-items:center;justify-content:center;padding:16px;}
.modal-overlay.show{display:flex;}
.modal-box{width:100%;max-width:440px;background:var(--surface);border-radius:var(--radius-xl);
  border:1.5px solid var(--line);box-shadow:var(--shadow-pop);max-height:92vh;overflow-y:auto;}
.modal-head{padding:18px 22px;border-bottom:1px solid var(--line);}
.modal-head h3{font-size:16px;font-weight:800;}
.modal-head .sub{font-size:12.5px;color:var(--ink-faint);margin-top:3px;}
.modal-body{padding:20px 22px;}
.seg{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:16px;}
.seg button{padding:10px;border-radius:var(--radius-md);border:1.5px solid var(--line-strong);background:var(--surface);
  font-family:inherit;font-weight:700;font-size:13px;color:var(--ink-soft);cursor:pointer;}
.seg button.active{background:var(--primary);color:#fff;border-color:var(--primary);}
.two{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
.preview{background:var(--success-tint);border:1.5px solid rgba(15,169,104,.3);border-radius:var(--radius-md);
  padding:12px 14px;margin:4px 0 16px;display:flex;justify-content:space-between;align-items:center;font-size:13px;}
.preview.bad{background:var(--danger-tint);border-color:rgba(229,72,77,.3);color:var(--danger);}
.preview b{font-family:'JetBrains Mono',monospace;font-size:15px;}
.chk{display:flex;align-items:center;gap:9px;font-size:13.5px;font-weight:600;margin-bottom:18px;cursor:pointer;}
.modal-foot{padding:14px 22px;border-top:1px solid var(--line);display:flex;gap:10px;}
.modal-foot button{flex:1;padding:12px;border-radius:var(--radius-md);font-family:inherit;font-weight:700;font-size:13.5px;cursor:pointer;border:1.5px solid var(--line-strong);}
.modal-foot .b-cancel{background:var(--surface);color:var(--ink);}
.modal-foot .b-save{background:var(--primary);color:#fff;border-color:var(--primary);}
.modal-foot .b-save:disabled{opacity:.5;cursor:not-allowed;}
</style>
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">

      <div class="stat-trio">
        <div class="stat-mini"><div class="lbl">Sedang berlaku</div><div class="val" style="color:var(--success);"><?= $cnt['live'] ?></div></div>
        <div class="stat-mini"><div class="lbl">Terjadwal</div><div class="val" style="color:var(--primary-dark);"><?= $cnt['scheduled'] ?></div></div>
        <div class="stat-mini"><div class="lbl">Nonaktif / berakhir</div><div class="val" style="color:var(--ink-soft);"><?= $cnt['off'] + $cnt['expired'] ?></div></div>
      </div>

      <form method="GET" class="filter-bar">
        <div class="fg fg-grow">
          <label>Cari menu</label>
          <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="mis. Cappuccino">
        </div>
        <div class="fg">
          <label>Kategori</label>
          <select name="kat">
            <option value="0">Semua</option>
            <?php foreach ($categories as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= $katF === (int)$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fg">
          <label>Status</label>
          <select name="status">
            <option value="all"  <?= $statF === 'all'  ? 'selected' : '' ?>>Semua menu</option>
            <option value="live" <?= $statF === 'live' ? 'selected' : '' ?>>Sedang diskon</option>
            <option value="other" <?= $statF === 'other' ? 'selected' : '' ?>>Nonaktif / terjadwal / berakhir</option>
            <option value="none" <?= $statF === 'none' ? 'selected' : '' ?>>Belum ada diskon</option>
          </select>
        </div>
        <button type="submit" class="btn btn-primary" style="height:40px;">Terapkan</button>
        <a href="diskon.php" class="btn btn-secondary" style="height:40px;">Reset</a>
      </form>

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Menu</th><th>Kategori</th><th>Harga Normal</th><th>Diskon</th>
              <th>Periode</th><th>Harga Diskon</th><th>Status</th><th>Aksi</th>
            </tr>
          </thead>
          <tbody>
          <?php if (empty($list)): ?>
            <tr><td colspan="8" style="text-align:center;padding:40px;color:var(--ink-faint);font-weight:600;">Tidak ada menu yang cocok.</td></tr>
          <?php else: foreach ($list as $r):
              $hasDisc = ($r['state'] !== 'none');
              $periode = '';
              if ($r['start_date'] || $r['end_date']) {
                  $periode = ($r['start_date'] ? tgl_pendek($r['start_date']) : '…') . ' – ' . ($r['end_date'] ? tgl_pendek($r['end_date']) : '…');
              }
              $stateLabel = array('live' => 'Berlaku', 'scheduled' => 'Terjadwal', 'expired' => 'Berakhir', 'off' => 'Nonaktif');
          ?>
            <tr>
              <td style="font-weight:700;"><?= htmlspecialchars($r['name']) ?></td>
              <td style="color:var(--ink-soft);"><?= htmlspecialchars($r['cat_name'] ?? '-') ?></td>
              <td class="<?= $r['final'] !== null ? 'price-old' : 'price-norm' ?>"><?= rp($r['price']) ?></td>
              <td>
                <?php if ($hasDisc): ?>
                  <span class="disc-tag"><?= htmlspecialchars(discount_label(array('type' => $r['d_type'], 'value' => $r['d_value']))) ?></span>
                <?php else: ?><span style="color:var(--ink-faint);">—</span><?php endif; ?>
              </td>
              <td class="periode"><?= $hasDisc ? ($periode !== '' ? htmlspecialchars($periode) : 'Tanpa batas') : '—' ?></td>
              <td><?= $r['final'] !== null ? '<span class="price-new">' . rp($r['final']) . '</span>' : '<span style="color:var(--ink-faint);">—</span>' ?></td>
              <td>
                <?php if ($hasDisc): ?>
                  <span class="badge state-<?= $r['state'] ?>"><?= $stateLabel[$r['state']] ?></span>
                <?php else: ?><span style="color:var(--ink-faint);font-size:12px;">Belum ada</span><?php endif; ?>
              </td>
              <td>
                <div class="tbl-actions">
                  <button class="btn-sm main btn-atur"
                    data-id="<?= (int)$r['id'] ?>"
                    data-name="<?= htmlspecialchars($r['name'], ENT_QUOTES) ?>"
                    data-price="<?= (float)$r['price'] ?>"
                    data-type="<?= htmlspecialchars((string)$r['d_type'], ENT_QUOTES) ?>"
                    data-value="<?= $r['d_value'] !== null ? (float)$r['d_value'] : '' ?>"
                    data-start="<?= htmlspecialchars((string)$r['start_date'], ENT_QUOTES) ?>"
                    data-end="<?= htmlspecialchars((string)$r['end_date'], ENT_QUOTES) ?>"
                    data-active="<?= $hasDisc ? (int)$r['d_active'] : 1 ?>"><?= $hasDisc ? 'Ubah' : 'Beri Diskon' ?></button>
                  <?php if ($hasDisc): ?>
                  <button class="btn-sm btn-toggle" data-id="<?= (int)$r['id'] ?>" data-on="<?= (int)$r['d_active'] ?>">
                    <?= (int)$r['d_active'] ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                  <button class="btn-sm danger btn-hapus" data-id="<?= (int)$r['id'] ?>" data-name="<?= htmlspecialchars($r['name'], ENT_QUOTES) ?>">Hapus</button>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>

    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<!-- Modal atur diskon -->
<div class="modal-overlay" id="discModal">
  <div class="modal-box">
    <div class="modal-head">
      <h3 id="mName">Atur Diskon</h3>
      <div class="sub">Harga normal: <b id="mPrice">Rp 0</b></div>
    </div>
    <div class="modal-body">
      <div class="seg" id="mSeg">
        <button type="button" data-type="percent" class="active">Persen (%)</button>
        <button type="button" data-type="nominal">Nominal (Rp)</button>
      </div>
      <div class="form-group">
        <label id="mValLabel">Besar diskon (%)</label>
        <input type="text" inputmode="decimal" id="mValue" class="form-control" placeholder="mis. 20">
      </div>
      <div class="preview" id="mPreview"><span>Harga setelah diskon</span><b id="mFinal">—</b></div>
      <div class="two">
        <div class="form-group">
          <label>Mulai (opsional)</label>
          <input type="date" id="mStart" class="form-control">
        </div>
        <div class="form-group">
          <label>Selesai (opsional)</label>
          <input type="date" id="mEnd" class="form-control">
        </div>
      </div>
      <label class="chk"><input type="checkbox" id="mActive" checked> Diskon aktif</label>
    </div>
    <div class="modal-foot">
      <button type="button" class="b-cancel" id="mCancel">Batal</button>
      <button type="button" class="b-save" id="mSave">Simpan Diskon</button>
    </div>
  </div>
</div>

<script>
const CSRF = <?= json_encode($csrf) ?>;
const rpF  = n => 'Rp ' + Number(n).toLocaleString('id-ID');

const modal   = document.getElementById('discModal');
const mValue  = document.getElementById('mValue');
const mPrev   = document.getElementById('mPreview');
const mFinal  = document.getElementById('mFinal');
const mSave   = document.getElementById('mSave');
let cur = { id: 0, price: 0, type: 'percent' };

function setType(t) {
  cur.type = t;
  document.querySelectorAll('#mSeg button').forEach(b => b.classList.toggle('active', b.dataset.type === t));
  document.getElementById('mValLabel').textContent = t === 'percent' ? 'Besar diskon (%)' : 'Potongan harga (Rp)';
  mValue.placeholder = t === 'percent' ? 'mis. 20' : 'mis. 3000';
  updatePreview();
}

function parseVal() {
  let s = mValue.value.trim();
  if (cur.type === 'nominal') s = s.replace(/\D/g, '');
  else s = s.replace(',', '.');
  const n = parseFloat(s);
  return isNaN(n) ? 0 : n;
}

// Sama persis dengan perhitungan server (discount_apply di PHP)
function calcFinal(price, type, v) {
  let f = type === 'percent' ? Math.round(price * (100 - v) / 100) : price - v;
  return Math.max(0, Math.min(price, f));
}

function validate() {
  const v = parseVal();
  if (!v) return 'Isi besar diskon.';
  if (cur.type === 'percent' && (v < 1 || v > 99)) return 'Persen harus 1–99.';
  if (cur.type === 'nominal' && v >= cur.price) return 'Potongan harus lebih kecil dari harga.';
  const s = document.getElementById('mStart').value, e = document.getElementById('mEnd').value;
  if (s && e && e < s) return 'Tanggal selesai sebelum tanggal mulai.';
  return '';
}

function updatePreview() {
  const err = validate();
  if (err) {
    mPrev.classList.add('bad'); mPrev.firstElementChild.textContent = err; mFinal.textContent = '';
    mSave.disabled = true; return;
  }
  mPrev.classList.remove('bad'); mPrev.firstElementChild.textContent = 'Harga setelah diskon';
  mFinal.textContent = rpF(calcFinal(cur.price, cur.type, parseVal()));
  mSave.disabled = false;
}

document.querySelectorAll('#mSeg button').forEach(b => b.addEventListener('click', () => { mValue.value = ''; setType(b.dataset.type); }));
mValue.addEventListener('input', function () {
  if (cur.type === 'nominal') { const r = this.value.replace(/\D/g, ''); this.value = r ? Number(r).toLocaleString('id-ID') : ''; }
  updatePreview();
});
document.getElementById('mStart').addEventListener('change', updatePreview);
document.getElementById('mEnd').addEventListener('change', updatePreview);

document.querySelectorAll('.btn-atur').forEach(btn => btn.addEventListener('click', () => {
  cur.id = parseInt(btn.dataset.id); cur.price = parseFloat(btn.dataset.price);
  document.getElementById('mName').textContent = btn.dataset.name;
  document.getElementById('mPrice').textContent = rpF(cur.price);
  const t = btn.dataset.type || 'percent';
  setType(t);
  const val = btn.dataset.value;
  mValue.value = val === '' ? '' : (t === 'nominal' ? Number(val).toLocaleString('id-ID') : String(parseFloat(val)));
  document.getElementById('mStart').value = btn.dataset.start || '';
  document.getElementById('mEnd').value   = btn.dataset.end || '';
  document.getElementById('mActive').checked = btn.dataset.active !== '0';
  updatePreview();
  modal.classList.add('show');
  setTimeout(() => mValue.focus(), 50);
}));

function closeModal() { modal.classList.remove('show'); }
document.getElementById('mCancel').addEventListener('click', closeModal);
modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });

async function post(action, body) {
  const res = await fetch('?action=' + action, {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(Object.assign({ csrf: CSRF }, body))
  });
  return res.json();
}

mSave.addEventListener('click', async () => {
  if (validate()) return;
  mSave.disabled = true; mSave.textContent = 'Menyimpan...';
  try {
    const d = await post('simpan', {
      product_id: cur.id, type: cur.type, value: parseVal(),
      start_date: document.getElementById('mStart').value || null,
      end_date:   document.getElementById('mEnd').value || null,
      is_active:  document.getElementById('mActive').checked ? 1 : 0
    });
    if (d.ok) { showToast('Diskon disimpan.'); setTimeout(() => location.reload(), 700); }
    else { showToast(d.msg || 'Gagal menyimpan.'); mSave.disabled = false; }
  } catch (e) { showToast('Kesalahan jaringan.'); mSave.disabled = false; }
  mSave.textContent = 'Simpan Diskon';
});

document.querySelectorAll('.btn-toggle').forEach(btn => btn.addEventListener('click', async () => {
  const turnOn = btn.dataset.on === '0';
  const d = await post('toggle', { product_id: parseInt(btn.dataset.id), is_active: turnOn ? 1 : 0 });
  if (d.ok) { showToast(turnOn ? 'Diskon diaktifkan.' : 'Diskon dinonaktifkan.'); setTimeout(() => location.reload(), 600); }
  else showToast(d.msg || 'Gagal.');
}));

document.querySelectorAll('.btn-hapus').forEach(btn => btn.addEventListener('click', async () => {
  if (!confirm('Hapus diskon untuk "' + btn.dataset.name + '"?')) return;
  const d = await post('hapus', { product_id: parseInt(btn.dataset.id) });
  if (d.ok) { showToast('Diskon dihapus.'); setTimeout(() => location.reload(), 600); }
  else showToast(d.msg || 'Gagal.');
}));
</script>
</body>
</html>
