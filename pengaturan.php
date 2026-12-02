<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_role('admin');

$client = getSupabaseClient();
$user = current_user();

$saved = $savedTarget = $savedUser = '';
$error = '';

/* ----------------------------------------------------------
   SAVE PROFIL TOKO
   ---------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {

        case 'save_toko':
            $fields = [
                'store_name'     => trim($_POST['store_name']     ?? ''),
                'address'        => trim($_POST['address']        ?? ''),
                'phone'          => trim($_POST['phone']          ?? ''),
                'receipt_footer' => trim($_POST['receipt_footer'] ?? ''),
            ];
            if (!$fields['store_name']) { $error = 'Nama toko wajib diisi.'; break; }
            $client->update('store_settings', array('id' => 'eq.1'), $fields, 'return=minimal');
            $saved = 'Profil toko berhasil disimpan.';
            break;

        case 'save_target':
            $daily   = (float)str_replace(['.',',' ],['',''], $_POST['target_daily']   ?? '0');
            $weekly  = (float)str_replace(['.',',' ],['',''], $_POST['target_weekly']  ?? '0');
            $monthly = (float)str_replace(['.',',' ],['',''], $_POST['target_monthly'] ?? '0');
            foreach (array(
                'daily' => $daily,
                'weekly' => $weekly,
                'monthly' => $monthly,
            ) as $type => $amount) {
                supabase_upsert_one($client, 'sales_targets', array(
                    'target_type' => $type,
                    'target_amount' => $amount,
                    'updated_at' => date('c'),
                ), 'target_type');
            }
            $savedTarget = 'Target penjualan berhasil disimpan.';
            break;

        case 'add_user':
            if ($user['role'] !== 'admin') break;
            $name  = trim($_POST['new_name']     ?? '');
            $uname = trim($_POST['new_username'] ?? '');
            $pass  = $_POST['new_password']      ?? '';
            $role  = in_array($_POST['new_role']??'', ['admin','kasir']) ? $_POST['new_role'] : 'kasir';
            if (!$name||!$uname||strlen($pass)<6) { $error = 'Lengkapi data user (password minimal 6 karakter).'; break; }
            try {
                supabase_insert_one($client, 'users', array(
                    'name' => $name,
                    'username' => $uname,
                    'password' => password_hash($pass, PASSWORD_DEFAULT),
                    'role' => $role,
                ));
                $savedUser = 'User "'.$uname.'" berhasil ditambahkan.';
            } catch (RuntimeException $e) {
                if (strpos($e->getMessage(), 'HTTP 409') !== false) {
                    $error = 'Username sudah dipakai.';
                } else {
                    throw $e;
                }
            }
            break;

        case 'toggle_user':
            if ($user['role'] !== 'admin') break;
            $uid    = (int)($_POST['uid'] ?? 0);
            $status = (int)($_POST['status'] ?? 0);
            if ($uid === $user['id']) { $error = 'Tidak bisa menonaktifkan akun sendiri.'; break; }
            $client->update(
                'users',
                array('id' => 'eq.' . $uid),
                array('status' => $status ? 0 : 1),
                'return=minimal'
            );
            break;
    }
}

$settings = supabase_first($client, 'store_settings', array('select' => '*'));
$targetRows = supabase_rows($client, 'sales_targets', array('select' => 'target_type,target_amount'));
$targets = array();
foreach ($targetRows as $targetRow) $targets[$targetRow['target_type']] = $targetRow['target_amount'];
$users = supabase_rows($client, 'users', array(
    'select' => 'id,name,username,role,status,created_at',
    'order' => 'role.asc,name.asc',
));

$pageTitle    = 'Pengaturan';
$pageSubtitle = 'Profil toko, target penjualan, manajemen user';
$activePage   = 'pengaturan';

function rp($n){ return 'Rp '.number_format((float)$n,0,',','.'); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Pengaturan — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
.tab-nav{display:flex;gap:4px;background:var(--surface);border:1px solid var(--line);
  border-radius:999px;padding:5px;width:fit-content;margin-bottom:22px;}
.tab-btn{padding:9px 20px;border-radius:999px;border:none;background:transparent;
  font-family:inherit;font-size:13.5px;font-weight:700;color:var(--ink-soft);cursor:pointer;transition:all .15s;}
.tab-btn.active{background:var(--primary);color:#fff;}
.tab-panel{display:none;} .tab-panel.active{display:block;}

.setting-grid{display:grid;grid-template-columns:1fr 1fr;gap:22px;}
@media(max-width:880px){.setting-grid{grid-template-columns:1fr;}}

.section-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--radius-xl);
  padding:24px;box-shadow:var(--shadow-card);margin-bottom:20px;}
.section-card h3{font-size:15px;font-weight:800;margin-bottom:18px;display:flex;align-items:center;gap:9px;}

.saved-ok{background:var(--success-tint);border:1px solid rgba(15,169,104,.3);border-radius:var(--radius-md);
  padding:12px 16px;font-size:13px;font-weight:700;color:var(--success);margin-bottom:14px;display:flex;align-items:center;gap:8px;}

.user-row{display:flex;align-items:center;gap:14px;padding:13px 0;border-bottom:1px solid var(--line);}
.user-row:last-child{border-bottom:none;}
.user-avatar{width:36px;height:36px;border-radius:10px;background:var(--primary-tint);color:var(--primary-dark);
  display:flex;align-items:center;justify-content:center;font-weight:800;font-size:14px;flex-shrink:0;}
.user-info{flex:1;min-width:0;}
.user-info .nm{font-size:14px;font-weight:700;}
.user-info .un{font-size:12px;color:var(--ink-faint);}
.role-badge{font-size:11px;font-weight:800;padding:3px 9px;border-radius:999px;}
.role-admin{background:var(--primary-tint);color:var(--primary-dark);}
.role-kasir{background:var(--success-tint);color:var(--success);}
.toggle-form button{padding:6px 12px;border-radius:var(--radius-sm);font-size:12px;font-weight:700;
  border:1.5px solid;cursor:pointer;font-family:inherit;transition:all .12s;}
</style>
</head>
<body>
<div class="app-layout">
  <?php include __DIR__ . '/includes/sidebar.php'; ?>
  <div class="main-content">
    <?php include __DIR__ . '/includes/header.php'; ?>
    <div class="page-body">

      <?php if($error): ?><div class="form-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

      <!-- Tab nav -->
      <div class="tab-nav">
        <button class="tab-btn active" data-tab="toko">Profil Toko</button>
        <button class="tab-btn" data-tab="target">Target Penjualan</button>
        <button class="tab-btn" data-tab="user">Manajemen User</button>
        <button class="tab-btn" data-tab="printer">Printer</button>
      </div>

      <!-- ===== TAB: PROFIL TOKO ===== -->
      <div class="tab-panel active" id="tab-toko">
        <?php if($saved): ?><div class="saved-ok"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M20 6 9 17l-5-5"/></svg><?= htmlspecialchars($saved) ?></div><?php endif; ?>
        <div class="setting-grid">
          <div class="section-card">
            <h3><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2" stroke-linecap="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>Profil Toko</h3>
            <form method="POST">
              <input type="hidden" name="action" value="save_toko">
              <div class="form-group"><label>Nama Toko</label>
                <input type="text" name="store_name" class="form-control" value="<?= htmlspecialchars($settings['store_name']??'') ?>" required></div>
              <div class="form-group"><label>Alamat</label>
                <textarea name="address" class="form-control" rows="2"><?= htmlspecialchars($settings['address']??'') ?></textarea></div>
              <div class="form-group"><label>Nomor Telepon</label>
                <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars($settings['phone']??'') ?>"></div>
              <div class="form-group"><label>Footer Struk</label>
                <input type="text" name="receipt_footer" class="form-control" value="<?= htmlspecialchars($settings['receipt_footer']??'') ?>" placeholder="mis. Terima kasih, sampai jumpa!"></div>
              <button type="submit" class="btn btn-primary">Simpan Profil</button>
            </form>
          </div>
          <div class="section-card" style="background:var(--primary-tint);border-color:var(--primary-tint-strong);">
            <h3 style="color:var(--primary-dark);">Preview Struk</h3>
            <div style="font-family:'JetBrains Mono',monospace;font-size:12px;line-height:1.8;color:var(--ink);">
              <div style="text-align:center;font-weight:700;"><?= strtoupper(htmlspecialchars($settings['store_name']??'KASIR.FIQ')) ?></div>
              <?php if($settings['address']??''): ?><div style="text-align:center;"><?= htmlspecialchars($settings['address']) ?></div><?php endif; ?>
              <?php if($settings['phone']??''): ?><div style="text-align:center;">Telp: <?= htmlspecialchars($settings['phone']) ?></div><?php endif; ?>
              <div>--------------------------------</div>
              <div>ID : #KF-240101-0001</div>
              <div>Waktu: <?= date('d/m/Y H:i') ?></div>
              <div>Kasir: <?= htmlspecialchars($user['name']) ?></div>
              <div>Bayar: Cash</div>
              <div>--------------------------------</div>
              <div>Cappuccino</div>
              <div>  1x Rp 25.000      Rp 25.000</div>
              <div>Matcha Latte</div>
              <div>  2x Rp 27.000      Rp 54.000</div>
              <div>--------------------------------</div>
              <div>Subtotal        Rp 79.000</div>
              <div><b>TOTAL           Rp 79.000</b></div>
              <div>Tunai           Rp 100.000</div>
              <div>Kembali         Rp 21.000</div>
              <div>================================</div>
              <div style="text-align:center;"><?= htmlspecialchars($settings['receipt_footer']??'Terima kasih!') ?></div>
            </div>
          </div>
        </div>
      </div>

      <!-- ===== TAB: TARGET ===== -->
      <div class="tab-panel" id="tab-target">
        <?php if($savedTarget): ?><div class="saved-ok"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M20 6 9 17l-5-5"/></svg><?= htmlspecialchars($savedTarget) ?></div><?php endif; ?>
        <div class="section-card" style="max-width:480px;">
          <h3><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2" stroke-linecap="round"><path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/></svg>Target Penjualan</h3>
          <form method="POST">
            <input type="hidden" name="action" value="save_target">
            <?php foreach(['daily'=>'Harian','weekly'=>'Mingguan','monthly'=>'Bulanan'] as $k=>$lbl): ?>
            <div class="form-group">
              <label>Target <?= $lbl ?> (Rp)</label>
              <input type="text" inputmode="numeric" name="target_<?= $k ?>" class="form-control target-input"
                value="<?= number_format((float)($targets[$k]??0),0,',','.') ?>">
            </div>
            <?php endforeach; ?>
            <button type="submit" class="btn btn-primary">Simpan Target</button>
          </form>
        </div>
      </div>

      <!-- ===== TAB: USER ===== -->
      <div class="tab-panel" id="tab-user">
        <?php if($savedUser): ?><div class="saved-ok"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M20 6 9 17l-5-5"/></svg><?= htmlspecialchars($savedUser) ?></div><?php endif; ?>
        <div class="setting-grid">
          <div class="section-card">
            <h3><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2" stroke-linecap="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>Tambah User</h3>
            <form method="POST">
              <input type="hidden" name="action" value="add_user">
              <div class="form-group"><label>Nama Lengkap</label><input type="text" name="new_name" class="form-control" placeholder="mis. Andi Kasir"></div>
              <div class="form-group"><label>Username</label><input type="text" name="new_username" class="form-control" placeholder="mis. kasir2"></div>
              <div class="form-group"><label>Password (min. 6 karakter)</label><input type="password" name="new_password" class="form-control"></div>
              <div class="form-group"><label>Role</label>
                <select name="new_role" class="form-control">
                  <option value="kasir">Kasir</option>
                  <option value="admin">Admin</option>
                </select>
              </div>
              <button type="submit" class="btn btn-primary">Tambah User</button>
            </form>
          </div>
          <div class="section-card">
            <h3>Daftar User</h3>
            <?php foreach($users as $u): ?>
            <div class="user-row">
              <div class="user-avatar"><?= strtoupper(substr($u['name'],0,1)) ?></div>
              <div class="user-info">
                <div class="nm"><?= htmlspecialchars($u['name']) ?></div>
                <div class="un">@<?= htmlspecialchars($u['username']) ?> · <span class="role-badge role-<?= $u['role'] ?>"><?= $u['role'] ?></span></div>
              </div>
              <span class="badge <?= $u['status']?'badge-green':'badge-red' ?>"><?= $u['status']?'Aktif':'Nonaktif' ?></span>
              <?php if($u['id'] !== $user['id']): ?>
              <form method="POST" class="toggle-form" onsubmit="return confirm('<?= $u['status']?'Nonaktifkan':'Aktifkan' ?> user ini?')">
                <input type="hidden" name="action" value="toggle_user">
                <input type="hidden" name="uid" value="<?= $u['id'] ?>">
                <input type="hidden" name="status" value="<?= $u['status'] ?>">
                <button type="submit" style="<?= $u['status']?'border-color:var(--danger);color:var(--danger);':'border-color:var(--success);color:var(--success);' ?>">
                  <?= $u['status']?'Nonaktifkan':'Aktifkan' ?>
                </button>
              </form>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <!-- ===== TAB: PRINTER ===== -->
      <div class="tab-panel" id="tab-printer">
        <div class="section-card" style="max-width:600px;">
          <h3><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2" stroke-linecap="round"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>Pengaturan Printer</h3>
          <p style="font-size:13.5px;color:var(--ink-soft);margin-bottom:18px;line-height:1.7;">
            Printer RPP02N menggunakan koneksi Bluetooth. Pengaturan detail printer ada di halaman khusus.
          </p>
          <a href="pengaturan-printer.php" class="btn btn-primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>
            Buka Pengaturan Printer
          </a>
        </div>
      </div>

    </div>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<script>
// Tab switching
document.querySelectorAll('.tab-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    btn.classList.add('active');
    document.getElementById('tab-' + btn.dataset.tab).classList.add('active');
  });
});

// Format angka target
document.querySelectorAll('.target-input').forEach(inp => {
  inp.addEventListener('input', function(){
    let raw = this.value.replace(/\D/g,'');
    this.value = raw ? Number(raw).toLocaleString('id-ID') : '';
  });
});
</script>
</body>
</html>
