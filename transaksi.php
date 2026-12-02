<?php
/* =============================================================
   KASIR.FIQ — Modul Transaksi (POS)
   + Fitur Simpan Pesanan (Draft) 
   + Tampilan filter kategori & grid produk
   ============================================================= */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/discount.php';
require_login();
require_cash_session_today();

$user        = current_user();
$pdo         = getDbConnection();
$cashSession = $_SESSION['cash_session']
               ?? get_today_cash_session($user['id']);

/* Kode transaksi berikutnya: ambil nomor urut TERTINGGI yang sudah ada lalu +1.
   (Sebelumnya memakai COUNT(*)+1, yang bisa menghasilkan kode kembar setelah
   ada baris yang dihapus, mis. saat draft dihapus, sehingga pembayaran gagal.) */
function next_trx_code($pdo, $isDraft)
{
    $prefix  = $isDraft ? 'KF-DRAFT-' : 'KF-';
    $pattern = $isDraft ? 'KF-DRAFT-______-%' : 'KF-______-%';
    $st = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(transaction_code,'-',-1) AS UNSIGNED)),0)
                         FROM transactions WHERE transaction_code LIKE ?");
    $st->execute(array($pattern));
    $max = (int)$st->fetchColumn();
    return $prefix . date('ymd') . '-' . str_pad($max + 1, 4, '0', STR_PAD_LEFT);
}

/* ----------------------------------------------------------
   AJAX: PROSES TRANSAKSI (BAYAR)
   ---------------------------------------------------------- */
if (
    isset($_GET['action']) &&
    $_GET['action'] === 'proses_transaksi' &&
    $_SERVER['REQUEST_METHOD'] === 'POST'
) {
    header('Content-Type: application/json');

    $raw      = json_decode(file_get_contents('php://input'), true);
    $items    = $raw['items']          ?? [];
    $metode   = $raw['metode']         ?? '';
    $nama     = trim($raw['nama']      ?? '');
    $cash     = (float)($raw['cash_received'] ?? 0);
    $draft_id = (int)($raw['draft_id'] ?? 0);

    $validMetode = ['Cash','QRIS','Debit','E-Wallet'];
    if (empty($items) || !in_array($metode, $validMetode, true)) {
        echo json_encode(['ok'=>false,'msg'=>'Data tidak lengkap.']);
        exit;
    }

    $calc = discount_build_lines($pdo, $items, true);
    if (!$calc['ok']) { echo json_encode(['ok'=>false,'msg'=>$calc['msg']]); exit; }
    $detail   = $calc['lines'];
    $gross    = $calc['gross'];
    $discount = $calc['discount'];
    $total    = $calc['total'];

    if ($metode === 'Cash' && $cash < $total) {
        echo json_encode(['ok'=>false,'msg'=>'Uang diterima kurang dari total transaksi.']);
        exit;
    }
    $kembalian = $metode === 'Cash' ? ($cash - $total) : 0;

    if ($draft_id > 0) {
        $stmt = $pdo->prepare("SELECT transaction_code FROM transactions WHERE id=? AND user_id=? AND status='draft'");
        $stmt->execute([$draft_id, $user['id']]);
        $draft = $stmt->fetch();
        if (!$draft) {
            echo json_encode(['ok'=>false,'msg'=>'Draft tidak ditemukan atau bukan milik Anda.']);
            exit;
        }
        $kode = $draft['transaction_code'];
        $pdo->prepare("DELETE FROM transaction_items WHERE transaction_id=?")->execute([$draft_id]);
        $trxId = $draft_id;
    } else {
        $kode  = next_trx_code($pdo, false);
        $trxId = null;
    }

    $pdo->beginTransaction();
    try {
        $cashSessId = $cashSession['id'] ?? null;
        if ($draft_id > 0) {
            $s = $pdo->prepare("UPDATE transactions SET 
                cash_session_id=?, user_id=?, customer_name=?, subtotal=?, discount=?, total=?,
                payment_method=?, cash_received=?, change_amount=?, status='completed'
                WHERE id=?");
            $s->execute([$cashSessId, $user['id'], $nama?:null, $gross, $discount, $total,
                         $metode, $metode==='Cash'?$cash:null, $metode==='Cash'?$kembalian:null, $draft_id]);
            $trxId = $draft_id;
        } else {
            $s = $pdo->prepare("INSERT INTO transactions
                (transaction_code,cash_session_id,user_id,customer_name,subtotal,discount,tax,total,
                 payment_method,cash_received,change_amount,status)
                VALUES(?,?,?,?,?,?,0,?,?,?,?,'completed')");
            $s->execute([$kode,$cashSessId,$user['id'],$nama?:null,$gross,$discount,$total,
                         $metode,$metode==='Cash'?$cash:null,$metode==='Cash'?$kembalian:null]);
            $trxId = (int)$pdo->lastInsertId();
        }

        discount_insert_items($pdo, $trxId, $detail);
        $ss = $pdo->prepare("UPDATE products SET stock=stock-? WHERE id=?");
        foreach ($detail as $d) {
            $ss->execute([$d['qty'],$d['id']]);
        }
        $pdo->commit();

        $store = $pdo->query("SELECT store_name,address,phone,receipt_footer FROM store_settings LIMIT 1")->fetch();

        echo json_encode([
            'ok'   => true,
            'trx'  => [
                'id'         => $trxId,
                'kode'       => $kode,
                'waktu'      => date('d M Y, H:i'),
                'metode'     => $metode,
                'nama'       => $nama,
                'subtotal'   => $gross,
                'discount'   => $discount,
                'total'      => $total,
                'cash'       => $cash,
                'kembalian'  => $kembalian,
                'items'      => $detail,
                'store'      => $store,
            ]
        ]);
    } catch (\Throwable $e) {
        $pdo->rollBack();
        echo json_encode(['ok'=>false,'msg'=>'Gagal menyimpan: '.$e->getMessage()]);
    }
    exit;
}

/* ----------------------------------------------------------
   AJAX: SIMPAN DRAFT
   ---------------------------------------------------------- */
if (isset($_GET['action']) && $_GET['action'] === 'simpan_draft' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $raw   = json_decode(file_get_contents('php://input'), true);
    $items = $raw['items'] ?? [];
    $nama  = trim($raw['nama'] ?? '');

    if (empty($items)) {
        echo json_encode(['ok'=>false,'msg'=>'Keranjang kosong.']);
        exit;
    }

    $calc = discount_build_lines($pdo, $items, true);
    if (!$calc['ok']) { echo json_encode(['ok'=>false,'msg'=>$calc['msg']]); exit; }
    $detail   = $calc['lines'];
    $gross    = $calc['gross'];
    $discount = $calc['discount'];
    $total    = $calc['total'];

    $kode  = next_trx_code($pdo, true);

    $pdo->beginTransaction();
    try {
        $cashSessId = $cashSession['id'] ?? null;
        $s = $pdo->prepare("INSERT INTO transactions
            (transaction_code,cash_session_id,user_id,customer_name,subtotal,discount,tax,total,
             payment_method,status)
            VALUES(?,?,?,?,?,?,0,?,NULL,'draft')");
        $s->execute([$kode,$cashSessId,$user['id'],$nama?:null,$gross,$discount,$total]);
        $trxId = (int)$pdo->lastInsertId();

        discount_insert_items($pdo, $trxId, $detail);
        $pdo->commit();

        echo json_encode(['ok'=>true, 'draft_id'=>$trxId, 'kode'=>$kode]);
    } catch (\Throwable $e) {
        $pdo->rollBack();
        echo json_encode(['ok'=>false,'msg'=>'Gagal menyimpan draft: '.$e->getMessage()]);
    }
    exit;
}

/* ----------------------------------------------------------
   AJAX: LOAD DRAFT
   ---------------------------------------------------------- */
if (isset($_GET['action']) && $_GET['action'] === 'load_draft') {
    header('Content-Type: application/json');
    $draft_id = (int)($_GET['id'] ?? 0);
    if ($draft_id <= 0) {
        echo json_encode(['ok'=>false,'msg'=>'ID draft tidak valid.']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT id, transaction_code, customer_name, total FROM transactions 
                           WHERE id=? AND user_id=? AND status='draft'");
    $stmt->execute([$draft_id, $user['id']]);
    $trx = $stmt->fetch();
    if (!$trx) {
        echo json_encode(['ok'=>false,'msg'=>'Draft tidak ditemukan atau sudah dibayar.']);
        exit;
    }

    $rowsStmt = $pdo->prepare("SELECT product_id, qty FROM transaction_items WHERE transaction_id=?");
    $rowsStmt->execute([$draft_id]);
    $reqItems = [];
    foreach ($rowsStmt->fetchAll() as $it) {
        $reqItems[] = ['id' => (int)$it['product_id'], 'qty' => (int)$it['qty']];
    }

    // Harga dihitung ulang dengan diskon yang berlaku SEKARANG (bukan harga saat draft dibuat)
    $calc = discount_build_lines($pdo, $reqItems, false);
    if (!$calc['ok']) {
        echo json_encode(['ok'=>false,'msg'=>'Menu pada draft ini sudah tidak tersedia.']);
        exit;
    }

    $cart = [];
    foreach ($calc['lines'] as $ln) {
        $cart[] = [
            'id'         => $ln['id'],
            'name'       => $ln['name'],
            'price'      => $ln['price'],
            'orig_price' => $ln['orig_price'],
            'qty'        => $ln['qty'],
            'subtotal'   => $ln['subtotal'],
            'disc_label' => $ln['disc_label'],
        ];
    }

    echo json_encode([
        'ok'            => true,
        'customer_name' => $trx['customer_name'],
        'total'         => $calc['total'],
        'price_changed' => abs($calc['total'] - (float)$trx['total']) > 0.5,
        'items'         => $cart,
        'draft_id'      => $trx['id'],
        'draft_code'    => $trx['transaction_code'],
    ]);
    exit;
}

/* ----------------------------------------------------------
   AJAX: DAFTAR DRAFT
   ---------------------------------------------------------- */
if (isset($_GET['action']) && $_GET['action'] === 'list_draft') {
    header('Content-Type: application/json');
    $stmt = $pdo->prepare("SELECT id, transaction_code, customer_name, total, created_at 
                           FROM transactions 
                           WHERE user_id=? AND status='draft' 
                           ORDER BY created_at DESC");
    $stmt->execute([$user['id']]);
    $drafts = $stmt->fetchAll();
    echo json_encode(['ok'=>true, 'drafts'=>$drafts]);
    exit;
}

/* ----------------------------------------------------------
   AJAX: HAPUS DRAFT
   ---------------------------------------------------------- */
if (isset($_GET['action']) && $_GET['action'] === 'hapus_draft' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $draft_id = (int)(json_decode(file_get_contents('php://input'), true)['id'] ?? 0);
    if ($draft_id <= 0) {
        echo json_encode(['ok'=>false,'msg'=>'ID draft tidak valid.']);
        exit;
    }
    $stmt = $pdo->prepare("DELETE FROM transactions WHERE id=? AND user_id=? AND status='draft'");
    $stmt->execute([$draft_id, $user['id']]);
    if ($stmt->rowCount() > 0) {
        echo json_encode(['ok'=>true]);
    } else {
        echo json_encode(['ok'=>false,'msg'=>'Draft tidak ditemukan atau sudah diproses.']);
    }
    exit;
}

/* ----------------------------------------------------------
   DATA AWAL: produk + kategori
   ---------------------------------------------------------- */
$categories = $pdo->query("SELECT id,name FROM categories ORDER BY name")->fetchAll();

$products   = $pdo->query(
    "SELECT p.id, p.name, p.price, p.stock, p.category_id, c.name AS cat_name
     FROM products p LEFT JOIN categories c ON c.id=p.category_id
     WHERE p.status=1 ORDER BY c.name, p.name"
)->fetchAll();

/* Diskon yang sedang berlaku (dihitung di server) */
$discMap = discount_active_map($pdo);

/* Inisial 2 huruf untuk avatar + harga setelah diskon */
foreach ($products as &$p) {
    $dsc = isset($discMap[(int)$p['id']]) ? $discMap[(int)$p['id']] : null;
    $p['final_price'] = discount_apply($p['price'], $dsc);
    $p['disc_label']  = $dsc ? discount_label($dsc) : '';
    $words = explode(' ', $p['name']);
    $p['initials'] = strtoupper(substr($words[0],0,1) . (isset($words[1]) ? substr($words[1],0,1) : substr($words[0],1,1)));
}
unset($p);

$pageTitle    = 'Transaksi';
$pageSubtitle = 'Buat transaksi baru';
$activePage   = 'transaksi';

function rp($n){ return 'Rp '.number_format((float)$n,0,',','.'); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Transaksi — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
/* ---- POS Layout ---- */
.pos-wrap{display:grid;grid-template-columns:1fr 370px;gap:20px;align-items:start;}
@media(max-width:1100px){.pos-wrap{grid-template-columns:1fr;}}

/* ---- Toolbar ---- */
.pos-toolbar{display:flex;gap:12px;margin-bottom:14px;flex-wrap:wrap;align-items:center;}
.search-wrap{flex:1;min-width:200px;position:relative;}
.search-wrap input{
  width:100%;padding:11px 14px 11px 40px;border:1.5px solid var(--line-strong);
  border-radius:var(--radius-md);font-family:inherit;font-size:14px;color:var(--ink);
  background:var(--surface);transition:border-color .15s;
}
.search-wrap input:focus{outline:none;border-color:var(--primary);}
.search-wrap svg{position:absolute;left:13px;top:50%;transform:translateY(-50%);width:17px;height:17px;color:var(--ink-faint);}

/* ---- Draft button & list ---- */
.draft-area { display: flex; gap: 10px; align-items: center; }
.draft-btn { 
  padding: 9px 16px; border-radius: var(--radius-md); border: 1.5px solid var(--line-strong);
  background: var(--surface); font-weight: 700; font-size: 13px; cursor: pointer;
  display: flex; align-items: center; gap: 6px; transition: all .12s;
}
.draft-btn:hover { border-color: var(--primary); color: var(--primary); }
.draft-btn svg { width: 18px; height: 18px; }

.draft-dropdown {
  position: relative;
}
.draft-list {
  display: none;
  position: absolute; top: calc(100% + 8px); right: 0;
  background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-lg);
  box-shadow: var(--shadow-pop); min-width: 260px; max-height: 320px; overflow-y: auto;
  z-index: 50; padding: 6px 0;
}
.draft-list.show { display: block; }
.draft-item {
  padding: 10px 16px; display: flex; justify-content: space-between; align-items: center;
  border-bottom: 1px solid var(--line); cursor: pointer; transition: background .1s;
}
.draft-item:hover { background: var(--bg); }
.draft-item .info { font-size: 13px; }
.draft-item .info .code { font-weight: 700; color: var(--primary-dark); }
.draft-item .info .customer { color: var(--ink-soft); font-size: 12px; }
.draft-item .total { font-weight: 700; font-family: 'JetBrains Mono', monospace; }
.draft-item .hapus { color: var(--danger); font-size: 12px; cursor: pointer; padding: 0 6px; }
.draft-item .hapus:hover { background: var(--danger-tint); border-radius: 4px; }
.draft-empty { padding: 16px; text-align: center; color: var(--ink-faint); font-weight: 600; }
.draft-loader { padding: 12px; text-align: center; color: var(--ink-faint); }

/* ---- Kategori chips ---- */
.cat-chips{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;}
.cat-chip{
  padding:6px 16px;border-radius:999px;font-size:12.5px;font-weight:700;border:1.5px solid var(--line-strong);
  background:var(--surface);color:var(--ink-soft);cursor:pointer;transition:all .15s;white-space:nowrap;
}
.cat-chip:hover{border-color:var(--primary);color:var(--primary);}
.cat-chip.active{background:var(--primary);color:#fff;border-color:var(--primary);}

/* ---- Produk grid ---- */
.prod-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(148px,1fr));gap:13px;}
.prod-card{
  background:var(--surface);border:1.5px solid var(--line);border-radius:var(--radius-lg);
  padding:14px 12px;cursor:pointer;transition:all .15s;display:flex;flex-direction:column;gap:10px;
  position:relative;
}
.prod-card:hover:not(.out-of-stock){border-color:var(--primary);box-shadow:0 4px 16px -8px rgba(91,79,232,.25);transform:translateY(-2px);}
.prod-card:active:not(.out-of-stock){transform:translateY(0);}
.prod-card.out-of-stock{opacity:.45;cursor:not-allowed;}
.prod-avatar{
  width:100%;aspect-ratio:1.3/1;border-radius:var(--radius-md);
  background:var(--primary-tint);display:flex;align-items:center;justify-content:center;position:relative;
}
.prod-avatar span{font-size:24px;font-weight:800;color:var(--primary-dark);}
.cat-dot{
  position:absolute;top:7px;right:7px;font-size:9px;font-weight:800;letter-spacing:.3px;
  text-transform:uppercase;padding:3px 7px;border-radius:999px;
  background:rgba(255,255,255,.85);color:var(--primary-dark);border:1px solid var(--primary-tint-strong);
}
.prod-name{font-size:13px;font-weight:700;line-height:1.35;}
.prod-price{font-family:'JetBrains Mono',monospace;font-size:12.5px;font-weight:700;color:var(--primary-dark);}
.prod-price.disc{color:var(--success);}
.prod-price-old{font-family:'JetBrains Mono',monospace;font-size:11px;font-weight:600;color:var(--ink-faint);text-decoration:line-through;line-height:1.2;}
.disc-badge{position:absolute;top:7px;left:7px;background:var(--danger);color:#fff;font-family:'JetBrains Mono',monospace;
  font-size:10.5px;font-weight:800;padding:3px 8px;border-radius:999px;box-shadow:0 2px 6px -2px rgba(229,72,77,.6);}
.ci-old{color:var(--ink-faint);text-decoration:line-through;margin-right:4px;}
.sum-row.disc-row{color:var(--success);}
.struk-item.disc{color:var(--success);font-size:11.5px;margin-top:-3px;}
.struk-item.disc .nm,.struk-item.disc .am{color:var(--success);}
.prod-stock{font-size:11px;color:var(--ink-faint);font-weight:600;}
.prod-add{
  position:absolute;bottom:10px;right:10px;width:26px;height:26px;border-radius:8px;
  background:var(--primary);color:#fff;display:flex;align-items:center;justify-content:center;
  font-size:17px;font-weight:800;opacity:0;transform:scale(.7);transition:all .15s;border:none;cursor:pointer;
}
.prod-card:hover:not(.out-of-stock) .prod-add{opacity:1;transform:scale(1);}
.stock-badge-0{position:absolute;top:0;left:0;right:0;bottom:0;border-radius:var(--radius-lg);
  display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;color:var(--danger);background:rgba(255,255,255,.7);}
.empty-grid{grid-column:1/-1;text-align:center;padding:50px 20px;color:var(--ink-faint);}

/* ---- Cart sidebar ---- */
.cart-panel{
  background:var(--surface);border:1.5px solid var(--line);border-radius:var(--radius-xl);
  position:sticky;top:80px;display:flex;flex-direction:column;gap:0;overflow:hidden;
  box-shadow:var(--shadow-pop);
}
.cart-head{padding:16px 18px;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;}
.cart-head h3{font-size:15px;font-weight:800;}
.cart-count-badge{background:var(--primary);color:#fff;font-size:11px;font-weight:800;padding:3px 9px;border-radius:999px;}
.cart-items{padding:12px 14px;display:flex;flex-direction:column;gap:9px;max-height:240px;overflow-y:auto;}
.cart-items::-webkit-scrollbar{width:4px;}
.cart-items::-webkit-scrollbar-thumb{background:var(--line-strong);border-radius:10px;}
.cart-empty-msg{text-align:center;padding:24px 10px;color:var(--ink-faint);font-size:13px;font-weight:600;}
.cart-item{display:flex;align-items:center;gap:10px;background:var(--bg);border-radius:var(--radius-md);padding:9px 11px;}
.ci-avatar{width:32px;height:32px;border-radius:8px;background:var(--primary-tint);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:11.5px;color:var(--primary-dark);flex-shrink:0;}
.ci-info{flex:1;min-width:0;}
.ci-name{font-size:12.5px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.ci-price{font-family:'JetBrains Mono',monospace;font-size:11px;color:var(--ink-soft);}
.qty-ctrl{display:flex;align-items:center;gap:5px;}
.qty-btn{width:22px;height:22px;border-radius:7px;border:1.5px solid var(--line-strong);background:var(--surface);font-weight:800;font-size:13px;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:background .12s;}
.qty-btn:hover{background:var(--primary-tint);}
.qty-num{font-family:'JetBrains Mono',monospace;font-size:12.5px;font-weight:700;min-width:18px;text-align:center;}

.cart-divider{height:1px;background:var(--line);margin:0;}
.cart-form{padding:14px 18px;display:flex;flex-direction:column;gap:12px;}
.field-lbl{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:var(--ink-faint);margin-bottom:7px;display:block;}

/* Metode pembayaran */
.pay-grid{display:grid;grid-template-columns:1fr 1fr;gap:7px;}
.pay-btn{
  padding:10px 6px;border-radius:var(--radius-md);border:1.5px solid var(--line-strong);
  background:var(--surface);color:var(--ink-soft);font-weight:700;font-size:12.5px;
  cursor:pointer;text-align:center;transition:all .12s;display:flex;flex-direction:column;align-items:center;gap:4px;
}
.pay-btn svg{width:18px;height:18px;}
.pay-btn:hover{border-color:var(--primary);color:var(--primary);}
.pay-btn.active{background:var(--primary);color:#fff;border-color:var(--primary);}

/* Cash input */
.cash-box{display:none;flex-direction:column;gap:8px;animation:fadein .2s ease;}
.cash-box.show{display:flex;}
.cash-quick{display:flex;gap:6px;flex-wrap:wrap;}
.cash-quick button{
  flex:1;min-width:72px;padding:7px 4px;border-radius:var(--radius-sm);border:1.5px solid var(--line-strong);
  background:var(--surface);font-size:11.5px;font-weight:700;cursor:pointer;color:var(--ink-soft);transition:all .12s;
}
.cash-quick button:hover{border-color:var(--primary);color:var(--primary);}

/* Summary box */
.summary-box{background:var(--bg);border-radius:var(--radius-md);padding:13px 14px;display:flex;flex-direction:column;gap:7px;}
.sum-row{display:flex;justify-content:space-between;font-size:13px;color:var(--ink-soft);}
.sum-row.total{font-size:16px;font-weight:800;color:var(--ink);padding-top:8px;border-top:1.5px dashed var(--line-strong);}
.sum-row span:last-child{font-family:'JetBrains Mono',monospace;font-weight:700;}
.kembalian-row{display:flex;justify-content:space-between;font-size:13px;font-weight:700;color:var(--success);background:var(--success-tint);padding:8px 10px;border-radius:var(--radius-sm);}
.kembalian-row span:last-child{font-family:'JetBrains Mono',monospace;}

.btn-group { display: flex; gap: 8px; }
.btn-bayar{
  flex: 1; padding:15px; border-radius:var(--radius-md); border:none; cursor:pointer;
  background:var(--primary); color:#fff; font-family:inherit; font-weight:800; font-size:14.5px;
  transition:all .15s;
}
.btn-bayar:hover:not(:disabled){background:var(--primary-dark);}
.btn-bayar:disabled{opacity:.4;cursor:not-allowed;}
.btn-simpan{ 
  padding:15px 16px; border-radius:var(--radius-md); border:1.5px solid var(--primary);
  background:transparent; color:var(--primary); font-weight:800; font-size:13px; cursor:pointer;
  transition:all .15s; white-space:nowrap;
}
.btn-simpan:hover{ background:var(--primary-tint); }
.btn-batal{
  width:100%;padding:10px;border-radius:var(--radius-md);border:1.5px solid var(--line-strong);
  background:var(--surface);color:var(--danger);font-family:inherit;font-weight:700;font-size:13px;cursor:pointer;
}
.btn-batal:hover{background:var(--danger-tint);}

/* ---- Struk Modal ---- */
.modal-overlay{position:fixed;inset:0;background:rgba(26,26,46,.5);backdrop-filter:blur(4px);
  z-index:100;display:none;align-items:center;justify-content:center;padding:16px;}
.modal-overlay.show{display:flex;animation:fadein .25s ease;}
.struk-modal{
  width:100%;max-width:360px;background:var(--surface);border-radius:var(--radius-xl);
  border:1.5px solid var(--line);box-shadow:var(--shadow-pop);overflow:hidden;
}
.struk-head{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:20px 22px;text-align:center;}
.struk-head .check{width:44px;height:44px;border-radius:50%;background:rgba(255,255,255,.2);display:flex;align-items:center;justify-content:center;margin:0 auto 10px;}
.struk-head h3{font-size:16px;font-weight:800;margin-bottom:3px;}
.struk-head .kode{font-family:'JetBrains Mono',monospace;font-size:12px;opacity:.8;}
.struk-body{padding:16px 20px;}
.struk-meta{display:flex;justify-content:space-between;font-size:12px;color:var(--ink-soft);margin-bottom:5px;font-weight:600;}
.struk-meta b{color:var(--ink);}
.struk-sep{border:none;border-top:1.5px dashed var(--line-strong);margin:12px 0;}
.struk-item{display:flex;justify-content:space-between;font-size:12.5px;font-weight:600;margin-bottom:6px;}
.struk-item .nm{color:var(--ink-soft);}
.struk-item .am{font-family:'JetBrains Mono',monospace;color:var(--ink);}
.struk-total-row{display:flex;justify-content:space-between;font-size:13px;color:var(--ink-soft);margin-bottom:4px;}
.struk-total-row.grand{font-size:16px;font-weight:800;color:var(--primary-dark);margin-top:6px;}
.struk-total-row span:last-child{font-family:'JetBrains Mono',monospace;}
.struk-footer-text{text-align:center;font-size:11.5px;color:var(--ink-faint);margin-top:10px;font-weight:600;}
.struk-actions{padding:14px 20px;border-top:1px solid var(--line);display:flex;gap:10px;}
.struk-actions button{flex:1;padding:11px;border-radius:var(--radius-md);font-family:inherit;font-weight:700;font-size:13px;cursor:pointer;border:1.5px solid var(--line-strong);}
.struk-actions .btn-close-modal{background:var(--surface);color:var(--ink);}
.struk-actions .btn-print{background:var(--primary);color:#fff;border-color:var(--primary);}

@keyframes fadein{from{opacity:0;transform:translateY(6px);}to{opacity:1;transform:translateY(0);}}
@media print{
  body *{visibility:hidden !important;}
  #printArea, #printArea *{visibility:visible !important;}
  #printArea{
    position:fixed;top:0;left:0;
    width:58mm;margin:0;padding:2mm;
    font-family:'Courier New',Courier,monospace;
    font-size:9pt;line-height:1.4;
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

      <div class="pos-wrap">

        <!-- ===== Kiri: Produk ===== -->
        <div>
          <div class="pos-toolbar">
            <div class="search-wrap">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
              <input type="text" id="searchInput" placeholder="Cari produk...">
            </div>
            <div class="draft-area">
              <div class="draft-dropdown">
                <button class="draft-btn" id="btnDraftList" title="Lihat pesanan tersimpan">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v16H4z"/><path d="M8 8h8v2H8zM8 12h6v2H8zM8 16h4v2H8z"/></svg>
                  Pesanan Tersimpan
                </button>
                <div class="draft-list" id="draftList">
                  <div class="draft-loader">Memuat...</div>
                </div>
              </div>
            </div>
          </div>

          <!-- ===== FILTER KATEGORI ===== -->
          <div class="cat-chips" id="catChips">
            <button class="cat-chip active" data-cat="all">Semua</button>
            <?php foreach($categories as $c): ?>
            <button class="cat-chip" data-cat="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></button>
            <?php endforeach; ?>
          </div>

          <div class="prod-grid" id="prodGrid"></div>
        </div>

        <!-- ===== Kanan: Cart ===== -->
        <div class="cart-panel">
          <div class="cart-head">
            <h3>Keranjang</h3>
            <span class="cart-count-badge" id="cartBadge">0 item</span>
          </div>

          <div class="cart-items" id="cartItems">
            <div class="cart-empty-msg" id="cartEmpty">Pilih produk di sebelah kiri</div>
          </div>

          <div class="cart-divider"></div>
          <div class="cart-form">

            <div>
              <span class="field-lbl">Nama Pelanggan (opsional)</span>
              <input type="text" id="namaInput" class="form-control" style="padding:10px 12px;font-size:13px;">
            </div>

            <div>
              <span class="field-lbl">Metode Pembayaran</span>
              <div class="pay-grid" id="payGrid">
                <button class="pay-btn" data-pay="Cash">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="6" width="20" height="12" rx="2"/><path d="M12 12h.01M6 12h.01M18 12h.01"/></svg>
                  Cash
                </button>
                <button class="pay-btn" data-pay="QRIS">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3M17 17h3M14 20h3"/></svg>
                  QRIS
                </button>
                <button class="pay-btn" data-pay="Debit">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2"/><path d="M1 10h22"/></svg>
                  Debit
                </button>
                <button class="pay-btn" data-pay="E-Wallet">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-5Z"/><circle cx="16" cy="12" r="1.5"/></svg>
                  E-Wallet
                </button>
              </div>
            </div>

            <div class="cash-box" id="cashBox">
              <span class="field-lbl">Uang Diterima</span>
              <input type="text" inputmode="numeric" id="cashInput" class="form-control" placeholder="mis. 100.000" style="padding:10px 12px;font-size:13px;">
              <div class="cash-quick" id="cashQuick"></div>
            </div>

            <div class="summary-box">
              <div class="sum-row"><span>Subtotal</span><span id="sumSubtotal">Rp 0</span></div>
              <div class="sum-row disc-row" id="sumDiskonRow" style="display:none;"><span>Diskon</span><span id="sumDiskon">- Rp 0</span></div>
              <div class="sum-row total"><span>TOTAL</span><span id="sumTotal">Rp 0</span></div>
            </div>
            <div class="kembalian-row" id="kembalianRow" style="display:none;">
              <span>Kembalian</span><span id="kembalianVal">Rp 0</span>
            </div>

            <div class="btn-group">
              <button class="btn-bayar" id="btnBayar" disabled>Bayar</button>
              <button class="btn-simpan" id="btnSimpan" title="Simpan pesanan untuk nanti">Simpan</button>
            </div>
            <button class="btn-batal" id="btnBatal">Batalkan Transaksi</button>
          </div>
        </div>

      </div><!-- /.pos-wrap -->
    </div>

    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
</div>

<!-- ===== Struk Modal ===== -->
<div class="modal-overlay" id="strukModal">
  <div class="struk-modal">
    <div class="struk-head">
      <div class="check">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round"><path d="M20 6 9 17l-5-5"/></svg>
      </div>
      <h3>Transaksi Berhasil</h3>
      <div class="kode" id="strukKode">#KF-000000-0001</div>
    </div>
    <div class="struk-body">
      <div class="struk-meta"><span>Toko</span><b id="strukToko">KASIR.FIQ</b></div>
      <div class="struk-meta"><span>Waktu</span><b id="strukWaktu">-</b></div>
      <div class="struk-meta"><span>Kasir</span><b id="strukKasir"><?= htmlspecialchars($user['name']) ?></b></div>
      <div class="struk-meta" id="strukNamaRow" style="display:none;"><span>Pelanggan</span><b id="strukNama">-</b></div>
      <div class="struk-meta"><span>Pembayaran</span><b id="strukMetode">-</b></div>
      <hr class="struk-sep">
      <div id="strukItems"></div>
      <hr class="struk-sep">
      <div class="struk-total-row"><span>Subtotal</span><span id="strukSubtotal">Rp 0</span></div>
      <div class="struk-total-row" id="strukDiskonRow" style="display:none;color:var(--success);"><span>Diskon</span><span id="strukDiskon">- Rp 0</span></div>
      <div class="struk-total-row grand"><span>Total</span><span id="strukTotal">Rp 0</span></div>
      <div class="struk-total-row" id="strukCashRow" style="display:none;"><span>Tunai</span><span id="strukCash">Rp 0</span></div>
      <div class="struk-total-row" id="strukKembaliRow" style="display:none;" style="color:var(--success);"><span>Kembalian</span><span id="strukKembali">Rp 0</span></div>
      <div class="struk-footer-text" id="strukFooter">Terima kasih!</div>
    </div>
    <div class="struk-actions">
      <button class="btn-close-modal" id="btnCloseStruk">Tutup</button>
      <button class="btn-print" id="btnPrintStruk">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>
        Cetak Struk
      </button>
    </div>
  </div>
</div>

<!-- ===== Hidden Print Area (58mm thermal) ===== -->
<div id="printArea" style="display:none;"></div>

<script>
const PRODUCTS = <?= json_encode(array_values($products), JSON_UNESCAPED_UNICODE) ?>;
const CATS     = <?= json_encode($categories, JSON_UNESCAPED_UNICODE) ?>;
let currentTrx = null;
let currentDraftId = 0;

let cart    = [];
let filter  = 'all';
let search  = '';
let metode  = null;

const rp = n => 'Rp ' + Number(n).toLocaleString('id-ID');
const esc = s => { const d=document.createElement('div'); d.textContent=s; return d.innerHTML; };

/* =====================================================
   RENDER PRODUK
   ===================================================== */
function renderProds(){
  const grid = document.getElementById('prodGrid');
  const q    = search.trim().toLowerCase();
  const list = PRODUCTS.filter(p=>{
    const matchCat = filter === 'all' || String(p.category_id) === String(filter);
    const matchQ   = !q || p.name.toLowerCase().includes(q);
    return matchCat && matchQ;
  });

  if (!list.length){
    grid.innerHTML = '<div class="empty-grid">Produk tidak ditemukan.</div>';
    return;
  }

  grid.innerHTML = list.map(p=>{
    const kosong = p.stock <= 0;
    const catColors = {
      'Coffee':'#FFF3E0','Filter Coffee':'#FFF3E0',
      'Powder':'#F3E5F5','Other Drinks':'#E8F5E9',
      'Add On Minuman':'#F5F5F5','Makanan Berat':'#E3F2FD',
      'Cemilan':'#FFF8E1','Desert':'#FCE4EC',
      'Other Food':'#E8EAF6','Add On Makanan':'#F5F5F5',
    };
    const catText = {
      'Coffee':'#E65100','Filter Coffee':'#BF360C',
      'Powder':'#6A1B9A','Other Drinks':'#1B5E20',
      'Add On Minuman':'#424242','Makanan Berat':'#0D47A1',
      'Cemilan':'#F57F17','Desert':'#880E4F',
      'Other Food':'#1A237E','Add On Makanan':'#424242',
    };
    const bg   = catColors[p.cat_name]  || 'var(--primary-tint)';
    const col  = catText[p.cat_name]    || 'var(--primary-dark)';
    return `<div class="prod-card${kosong?' out-of-stock':''}" data-id="${p.id}">
      <div class="prod-avatar" style="background:${bg}">
        <span style="color:${col}">${esc(p.initials)}</span>
        <span class="cat-dot">${esc(p.cat_name||'')}</span>
        ${p.disc_label ? '<span class="disc-badge">'+esc(p.disc_label)+'</span>' : ''}
      </div>
      <div class="prod-name">${esc(p.name)}</div>
      <div style="display:flex;justify-content:space-between;align-items:center;">
        ${p.disc_label
          ? `<div><div class="prod-price-old">${rp(p.price)}</div><div class="prod-price disc">${rp(p.final_price)}</div></div>`
          : `<div class="prod-price">${rp(p.price)}</div>`}
        <div class="prod-stock">Stok: ${p.stock}</div>
      </div>
      ${kosong ? '<div class="stock-badge-0">Habis</div>' : '<button class="prod-add" tabindex="-1">+</button>'}
    </div>`;
  }).join('');

  grid.querySelectorAll('.prod-card:not(.out-of-stock)').forEach(el=>{
    el.addEventListener('click', ()=> addCart(parseInt(el.dataset.id)));
  });
}

/* =====================================================
   CART
   ===================================================== */
function addCart(id){
  const prod = PRODUCTS.find(p=>p.id===id);
  if (!prod || prod.stock <= 0) return;
  const ex = cart.find(c=>c.id===id);
  if (ex){
    if (ex.qty >= prod.stock){ showToast('Stok tidak cukup!'); return; }
    ex.qty++;
  } else {
    cart.push({id:prod.id, name:prod.name, price:parseFloat(prod.final_price), orig:parseFloat(prod.price), initials:prod.initials, qty:1, maxStock:prod.stock});
  }
  currentDraftId = 0;
  renderCart(); updateSummary();
}

function changeQty(id, delta){
  const idx = cart.findIndex(c=>c.id===id);
  if (idx<0) return;
  cart[idx].qty += delta;
  if (cart[idx].qty <= 0) cart.splice(idx,1);
  currentDraftId = 0;
  renderCart(); updateSummary();
}

function renderCart(){
  const wrap  = document.getElementById('cartItems');
  const badge = document.getElementById('cartBadge');
  const total = cart.reduce((s,c)=>s+c.qty,0);
  badge.textContent = total + ' item';

  if (!cart.length){
    wrap.innerHTML = '<div class="cart-empty-msg">Pilih produk di sebelah kiri</div>';
    return;
  }
  wrap.innerHTML = cart.map(c=>`
    <div class="cart-item">
      <div class="ci-avatar">${esc(c.initials)}</div>
      <div class="ci-info">
        <div class="ci-name">${esc(c.name)}</div>
        <div class="ci-price">${(c.orig||c.price) > c.price ? '<s class="ci-old">'+rp(c.orig)+'</s>' : ''}${rp(c.price)}</div>
      </div>
      <div class="qty-ctrl">
        <button class="qty-btn" data-act="minus" data-id="${c.id}">−</button>
        <span class="qty-num">${c.qty}</span>
        <button class="qty-btn" data-act="plus" data-id="${c.id}">+</button>
      </div>
    </div>`).join('');

  wrap.querySelectorAll('.qty-btn').forEach(btn=>{
    btn.addEventListener('click',()=> changeQty(parseInt(btn.dataset.id), btn.dataset.act==='plus'?1:-1));
  });
}

function getGross(){ return cart.reduce((s,c)=>s+(c.orig||c.price)*c.qty,0); }

function updateSummary(){
  const subtotal = cart.reduce((s,c)=>s+c.price*c.qty,0);   // total yang harus dibayar (setelah diskon)
  const gross    = getGross();                               // total harga normal
  const diskon   = gross - subtotal;
  document.getElementById('sumSubtotal').textContent = rp(gross);
  document.getElementById('sumDiskonRow').style.display = diskon > 0 ? 'flex' : 'none';
  document.getElementById('sumDiskon').textContent   = '- ' + rp(diskon);
  document.getElementById('sumTotal').textContent    = rp(subtotal);

  if (metode==='Cash') updateKembalian(subtotal);
  else { document.getElementById('kembalianRow').style.display='none'; }

  const cashOk = metode!=='Cash' || (getCash() >= subtotal && subtotal > 0);
  document.getElementById('btnBayar').disabled = !(cart.length>0 && metode && cashOk && subtotal>0);
}

function getTotal(){ return cart.reduce((s,c)=>s+c.price*c.qty,0); }
function getCash(){
  const raw = document.getElementById('cashInput').value.replace(/\D/g,'');
  return Number(raw)||0;
}

function updateKembalian(subtotal){
  const cash = getCash();
  const row  = document.getElementById('kembalianRow');
  if (cash >= subtotal && subtotal > 0){
    document.getElementById('kembalianVal').textContent = rp(cash-subtotal);
    row.style.display='flex';
  } else {
    row.style.display='none';
  }
}

/* =====================================================
   METODE BAYAR
   ===================================================== */
document.getElementById('payGrid').addEventListener('click', e=>{
  const btn = e.target.closest('.pay-btn');
  if (!btn) return;
  document.querySelectorAll('.pay-btn').forEach(b=>b.classList.remove('active'));
  btn.classList.add('active');
  metode = btn.dataset.pay;

  const cashBox = document.getElementById('cashBox');
  if (metode==='Cash'){
    cashBox.classList.add('show');
    buildQuickCash();
  } else {
    cashBox.classList.remove('show');
    document.getElementById('kembalianRow').style.display='none';
  }
  updateSummary();
});

function buildQuickCash(){
  const total = getTotal();
  const multiples = [total, Math.ceil(total/10000)*10000, Math.ceil(total/50000)*50000, Math.ceil(total/100000)*100000];
  const uniq = [...new Set(multiples)].filter(v=>v>0).slice(0,4);
  document.getElementById('cashQuick').innerHTML = uniq.map(v=>
    `<button type="button" onclick="setCash(${v})">${rp(v)}</button>`
  ).join('');
}
function setCash(v){
  document.getElementById('cashInput').value = Number(v).toLocaleString('id-ID');
  updateKembalian(getTotal());
  updateSummary();
}
document.getElementById('cashInput').addEventListener('input',function(){
  let raw = this.value.replace(/\D/g,'');
  this.value = raw ? Number(raw).toLocaleString('id-ID') : '';
  updateKembalian(getTotal());
  updateSummary();
});

/* =====================================================
   FILTER & SEARCH
   ===================================================== */
document.getElementById('catChips').addEventListener('click',e=>{
  const btn = e.target.closest('.cat-chip');
  if (!btn) return;
  document.querySelectorAll('.cat-chip').forEach(b=>b.classList.remove('active'));
  btn.classList.add('active');
  filter = btn.dataset.cat;
  renderProds();
});
let sdTimer;
document.getElementById('searchInput').addEventListener('input',e=>{
  clearTimeout(sdTimer);
  sdTimer=setTimeout(()=>{ search=e.target.value; renderProds(); },130);
});

/* =====================================================
   BAYAR (AJAX)
   ===================================================== */
document.getElementById('btnBayar').addEventListener('click', async ()=>{
  if (!cart.length||!metode) return;
  const subtotal = getTotal();
  const cash     = metode==='Cash' ? getCash() : 0;
  if (metode==='Cash' && cash < subtotal){ showToast('Uang diterima kurang!'); return; }

  const btn = document.getElementById('btnBayar');
  btn.disabled=true; btn.textContent='Memproses...';

  try {
    const res = await fetch('?action=proses_transaksi',{
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body: JSON.stringify({
        items: cart.map(c=>({id:c.id,qty:c.qty})),
        metode, 
        nama: document.getElementById('namaInput').value.trim(),
        cash_received: cash,
        draft_id: currentDraftId
      })
    });
    const data = await res.json();
    if (!data.ok){ showToast(data.msg||'Gagal.'); return; }

    showStruk(data.trx);
    autoPrintThermal(data.trx);
    resetCart();
    loadDraftList();
  } catch(e){
    showToast('Terjadi kesalahan jaringan.');
  } finally {
    btn.textContent='Bayar';
    updateSummary();
  }
});

/* =====================================================
   SIMPAN DRAFT
   ===================================================== */
document.getElementById('btnSimpan').addEventListener('click', async ()=>{
  if (!cart.length) { showToast('Keranjang kosong.'); return; }

  const btn = document.getElementById('btnSimpan');
  btn.disabled = true;
  btn.textContent = 'Menyimpan...';

  try {
    const res = await fetch('?action=simpan_draft', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        items: cart.map(c=>({id:c.id, qty:c.qty})),
        nama: document.getElementById('namaInput').value.trim()
      })
    });
    const data = await res.json();
    if (!data.ok) {
      showToast(data.msg || 'Gagal menyimpan.');
    } else {
      showToast('Pesanan disimpan sebagai draft #' + data.kode);
      resetCart();
      loadDraftList();
    }
  } catch(e) {
    showToast('Terjadi kesalahan.');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Simpan';
  }
});

/* =====================================================
   DAFTAR DRAFT
   ===================================================== */
const draftListEl = document.getElementById('draftList');
const btnDraftList = document.getElementById('btnDraftList');

btnDraftList.addEventListener('click', (e) => {
  e.stopPropagation();
  if (draftListEl.classList.contains('show')) {
    draftListEl.classList.remove('show');
    return;
  }
  draftListEl.classList.add('show');
  loadDraftList();
});

document.addEventListener('click', (e) => {
  if (!e.target.closest('.draft-dropdown')) {
    draftListEl.classList.remove('show');
  }
});

async function loadDraftList() {
  draftListEl.innerHTML = '<div class="draft-loader">Memuat...</div>';
  try {
    const res = await fetch('?action=list_draft');
    const data = await res.json();
    if (!data.ok) {
      draftListEl.innerHTML = '<div class="draft-empty">Gagal memuat.</div>';
      return;
    }
    if (!data.drafts.length) {
      draftListEl.innerHTML = '<div class="draft-empty">Belum ada pesanan tersimpan.</div>';
      return;
    }
    let html = '';
    data.drafts.forEach(d => {
      const total = rp(d.total);
      const customer = d.customer_name || 'Tanpa nama';
      html += `
        <div class="draft-item" data-id="${d.id}">
          <div class="info">
            <div class="code">#${d.transaction_code}</div>
            <div class="customer">${esc(customer)}</div>
            <div style="font-size:11px;color:var(--ink-faint);">${d.created_at}</div>
          </div>
          <div style="display:flex;align-items:center;gap:8px;">
            <span class="total">${total}</span>
            <span class="hapus" title="Hapus draft" data-id="${d.id}">✕</span>
          </div>
        </div>
      `;
    });
    draftListEl.innerHTML = html;
    draftListEl.querySelectorAll('.draft-item').forEach(el => {
      el.addEventListener('click', (e) => {
        if (e.target.classList.contains('hapus')) return;
        const id = el.dataset.id;
        loadDraft(id);
        draftListEl.classList.remove('show');
      });
      const hapusBtn = el.querySelector('.hapus');
      hapusBtn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!confirm('Hapus draft ini?')) return;
        const id = el.dataset.id;
        try {
          const res = await fetch('?action=hapus_draft', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: parseInt(id) })
          });
          const data = await res.json();
          if (data.ok) {
            showToast('Draft dihapus.');
            loadDraftList();
          } else {
            showToast(data.msg || 'Gagal hapus.');
          }
        } catch (e) {
          showToast('Terjadi kesalahan.');
        }
      });
    });
  } catch(e) {
    draftListEl.innerHTML = '<div class="draft-empty">Gagal memuat.</div>';
  }
}

async function loadDraft(id) {
  try {
    const res = await fetch('?action=load_draft&id=' + id);
    const data = await res.json();
    if (!data.ok) {
      showToast(data.msg || 'Gagal memuat draft.');
      return;
    }
    cart = data.items.map(it => {
      const prod = PRODUCTS.find(p => p.id === it.id);
      const initials = prod ? prod.initials : '??';
      return {
        id: it.id,
        name: it.product_name || it.name,
        price: parseFloat(it.price),
        orig: parseFloat(it.orig_price || it.price),
        qty: parseInt(it.qty),
        initials: initials,
        maxStock: 999
      };
    });
    document.getElementById('namaInput').value = data.customer_name || '';
    currentDraftId = data.draft_id;
    renderCart();
    updateSummary();
    showToast(data.price_changed
      ? 'Draft #' + data.draft_code + ' dimuat — harga disesuaikan dengan diskon terbaru.'
      : 'Draft #' + data.draft_code + ' dimuat.');
  } catch(e) {
    showToast('Gagal memuat draft.');
  }
}

/* =====================================================
   STRUK MODAL
   ===================================================== */
function showStruk(t){
  currentTrx = t;
  document.getElementById('strukKode').textContent  = '#'+t.kode;
  document.getElementById('strukWaktu').textContent = t.waktu;
  document.getElementById('strukMetode').textContent= t.metode;
  document.getElementById('strukToko').textContent  = t.store && t.store.store_name ? t.store.store_name : (t.store_name||'KASIR.FIQ');
  document.getElementById('strukFooter').textContent= (t.store ? t.store.receipt_footer : null)||'Terima kasih!';

  const namaRow = document.getElementById('strukNamaRow');
  if (t.nama){ namaRow.style.display='flex'; document.getElementById('strukNama').textContent=t.nama; }
  else namaRow.style.display='none';

  document.getElementById('strukItems').innerHTML = t.items.map(i=>{
    const disc = Number(i.discount||0);
    let h = `<div class="struk-item"><span class="nm">${i.qty}x ${esc(i.name)}</span><span class="am">${rp(Number(i.subtotal)+disc)}</span></div>`;
    if (disc > 0) h += `<div class="struk-item disc"><span class="nm">&nbsp;&nbsp;Diskon ${esc(i.disc_label||'')}</span><span class="am">- ${rp(disc)}</span></div>`;
    return h;
  }).join('');

  const tDisc = Number(t.discount||0);
  document.getElementById('strukSubtotal').textContent = rp(Number(t.total)+tDisc);
  document.getElementById('strukDiskonRow').style.display = tDisc > 0 ? 'flex' : 'none';
  document.getElementById('strukDiskon').textContent   = '- ' + rp(tDisc);
  document.getElementById('strukTotal').textContent    = rp(t.total);

  const cashRow   = document.getElementById('strukCashRow');
  const kembRow   = document.getElementById('strukKembaliRow');
  if (t.metode==='Cash'){
    cashRow.style.display='flex'; document.getElementById('strukCash').textContent=rp(t.cash);
    kembRow.style.display='flex'; document.getElementById('strukKembali').textContent=rp(t.kembalian);
  } else {
    cashRow.style.display='none'; kembRow.style.display='none';
  }

  document.getElementById('strukModal').classList.add('show');
}

document.getElementById('btnCloseStruk').addEventListener('click',()=>{
  document.getElementById('strukModal').classList.remove('show');
});
document.getElementById('strukModal').addEventListener('click',e=>{
  if (e.target.id==='strukModal') document.getElementById('strukModal').classList.remove('show');
});

/* =====================================================
   CETAK STRUK
   ===================================================== */
let currentTrxId = null;
function autoPrintThermal(trxData) {
  currentTrxId = trxData.id;
}

function buildPrintArea(t) {
  const W  = 32;
  const sep  = '-'.repeat(W);
  const sep2 = '='.repeat(W);
  const pad  = (l,r,w=W)=>{ l=String(l); r=String(r); if(l.length+r.length+1>w) l=l.substring(0,w-r.length-1); return l+' '.repeat(Math.max(1,w-l.length-r.length))+r; };
  const center = s=>{ s=String(s).substring(0,W); return ' '.repeat(Math.floor((W-s.length)/2))+s; };
  const rpF  = n=>'Rp '+Number(n).toLocaleString('id-ID');

  const store = t.store || {};
  let html = `<div style="font-family:'Courier New',monospace;font-size:9pt;line-height:1.5;color:#000;white-space:pre;">`;
  html += center((store.store_name||'KASIR.FIQ').toUpperCase()) + '\n';
  if (store.address) html += center(store.address) + '\n';
  if (store.phone)   html += center('Telp: '+store.phone) + '\n';
  html += sep + '\n';
  html += pad('ID:', '#'+(t.kode||'-')) + '\n';
  html += pad('Waktu:', t.waktu||'-') + '\n';
  html += pad('Kasir:', '<?= htmlspecialchars($user["name"]) ?>') + '\n';
  if (t.nama) html += pad('Pelanggan:', t.nama) + '\n';
  html += pad('Bayar:', t.metode||'-') + '\n';
  html += sep + '\n';
  (t.items||[]).forEach(it=>{
    const nama = String(it.product_name||it.nama||'-').substring(0,W);
    const disc = Number(it.discount||0);
    const unit = Number(it.price||it.harga||0) + (disc > 0 ? disc / Math.max(1, Number(it.qty)) : 0);
    html += nama + '\n';
    html += pad('  '+it.qty+'x '+rpF(unit), rpF(Number(it.subtotal)+disc)) + '\n';
    if (disc > 0) html += pad('  Diskon '+(it.disc_label||''), '-'+rpF(disc)) + '\n';
  });
  html += sep + '\n';
  html += pad('Subtotal', rpF(Number(t.total||0)+Number(t.discount||0))) + '\n';
  if (Number(t.discount||0) > 0) html += pad('Diskon', '-'+rpF(t.discount)) + '\n';
  html += '<b>'+pad('TOTAL', rpF(t.total||0))+'</b>\n';
  if ((t.metode||t.payment_method)==='Cash') {
    html += pad('Tunai', rpF(t.cash||t.cash_received||0)) + '\n';
    html += pad('Kembali', rpF(t.kembalian||t.change_amount||0)) + '\n';
  }
  html += sep2 + '\n';
  html += center(store.receipt_footer||'Terima kasih!') + '\n';
  html += '\n\n\n';
  html += `</div>`;
  document.getElementById('printArea').innerHTML = html;
}

document.getElementById('btnPrintStruk').addEventListener('click', function(){
  if (!currentTrx) {
    showToast('Tidak ada data struk.');
    return;
  }
  buildPrintArea(currentTrx);
  window.print();
});

/* =====================================================
   RESET CART
   ===================================================== */
function resetCart(){
  cart=[]; metode=null; currentDraftId=0;
  document.getElementById('namaInput').value='';
  document.getElementById('cashInput').value='';
  document.querySelectorAll('.pay-btn').forEach(b=>b.classList.remove('active'));
  document.getElementById('cashBox').classList.remove('show');
  document.getElementById('kembalianRow').style.display='none';
  renderCart(); updateSummary(); renderProds();
}
document.getElementById('btnBatal').addEventListener('click',()=>{
  if (!cart.length && !metode) return;
  if (!confirm('Yakin ingin membatalkan transaksi ini?')) return;
  resetCart();
  showToast('Transaksi dibatalkan.');
});

/* =====================================================
   INIT
   ===================================================== */
renderProds();
renderCart();
loadDraftList();
</script>
</body>
</html>