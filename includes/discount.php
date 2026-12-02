<?php
/* =============================================================
   KASIR.FIQ — Helper Diskon Menu
   Satu-satunya tempat harga akhir dihitung. Dipakai oleh
   transaksi.php (bayar, simpan draft, muat draft) dan diskon.php.
   Harga SELALU dihitung di server, bukan dari browser.
   ============================================================= */

/** Tanggal hari ini (zona waktu Indonesia, konsisten di server mana pun). */
function discount_today()
{
    $dt = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
    return $dt->format('Y-m-d');
}

/**
 * Apakah tabel & kolom diskon sudah ada di database?
 * Kalau belum (migrasi tambah_diskon.sql belum dijalankan), fitur diskon
 * dimatikan otomatis dan kasir tetap berjalan normal tanpa error.
 */
function discount_ready($pdo)
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $t = $pdo->query("SHOW TABLES LIKE 'product_discounts'")->fetch();
        $c = $pdo->query("SHOW COLUMNS FROM transaction_items LIKE 'discount_amount'")->fetch();
        $ready = ($t && $c) ? true : false;
    } catch (Exception $e) {
        $ready = false;
    }
    return $ready;
}

/** Hitung harga setelah diskon. $disc = array('type'=>..., 'value'=>...) atau null. */
function discount_apply($price, $disc)
{
    $price = (float)$price;
    if (!$disc) return $price;
    $v = (float)$disc['value'];
    if ($disc['type'] === 'percent') {
        $final = round($price * (100 - $v) / 100);
    } else {
        $final = $price - $v;
    }
    if ($final < 0) $final = 0;
    if ($final > $price) $final = $price;
    return (float)$final;
}

/** Label singkat untuk badge: "-20%" atau "-Rp 3.000". */
function discount_label($disc)
{
    if (!$disc) return '';
    if ($disc['type'] === 'percent') {
        $v = (float)$disc['value'];
        return '-' . rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',') . '%';
    }
    return '-Rp ' . number_format((float)$disc['value'], 0, ',', '.');
}

/**
 * Semua diskon yang SEDANG berlaku hari ini, dalam bentuk
 * array(product_id => array('type'=>, 'value'=>, 'start_date'=>, 'end_date'=>)).
 */
function discount_active_map($pdo)
{
    if (!discount_ready($pdo)) return array();
    $today = discount_today();
    $stmt = $pdo->prepare(
        "SELECT product_id, type, value, start_date, end_date
         FROM product_discounts
         WHERE is_active = 1
           AND (start_date IS NULL OR start_date <= ?)
           AND (end_date   IS NULL OR end_date   >= ?)"
    );
    $stmt->execute(array($today, $today));
    $map = array();
    foreach ($stmt->fetchAll() as $r) $map[(int)$r['product_id']] = $r;
    return $map;
}

/**
 * Bangun baris keranjang dari daftar item {id, qty} dengan harga
 * yang dihitung server. Mengembalikan:
 *   array('ok'=>true, 'lines'=>[...], 'gross'=>..., 'discount'=>..., 'total'=>...)
 *   atau array('ok'=>false, 'msg'=>...)
 * Setiap baris: id, name, price (harga bayar/unit), orig_price, qty,
 *               subtotal (bayar), discount (potongan baris), disc_label.
 * $checkStock = true untuk bayar/simpan draft; false untuk memuat draft.
 */
function discount_build_lines($pdo, $items, $checkStock = true)
{
    $ids = array();
    foreach ($items as $it) {
        $id = isset($it['id']) ? (int)$it['id'] : 0;
        if ($id > 0) $ids[$id] = $id;
    }
    if (empty($ids)) return array('ok' => false, 'msg' => 'Item tidak valid.');

    $ids = array_values($ids);
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, name, price, stock FROM products WHERE id IN($ph) AND status = 1");
    $stmt->execute($ids);
    $prodMap = array();
    foreach ($stmt->fetchAll() as $p) $prodMap[(int)$p['id']] = $p;

    $discMap = discount_active_map($pdo);

    $lines = array();
    $gross = 0; $discTotal = 0; $total = 0;
    foreach ($items as $it) {
        $pid = isset($it['id']) ? (int)$it['id'] : 0;
        $qty = max(1, isset($it['qty']) ? (int)$it['qty'] : 1);
        if (!isset($prodMap[$pid])) continue;
        $prod = $prodMap[$pid];

        if ($checkStock && (int)$prod['stock'] < $qty) {
            return array('ok' => false, 'msg' => 'Stok ' . $prod['name'] . ' tidak cukup (tersisa ' . $prod['stock'] . ')');
        }

        $orig  = (float)$prod['price'];
        $disc  = isset($discMap[$pid]) ? $discMap[$pid] : null;
        $final = discount_apply($orig, $disc);

        $lineGross = $orig * $qty;
        $lineTotal = $final * $qty;
        $gross     += $lineGross;
        $total     += $lineTotal;
        $discTotal += ($lineGross - $lineTotal);

        $lines[] = array(
            'id'         => $pid,
            'name'       => $prod['name'],
            'price'      => $final,
            'orig_price' => $orig,
            'qty'        => $qty,
            'subtotal'   => $lineTotal,
            'discount'   => $lineGross - $lineTotal,
            'disc_label' => $disc ? discount_label($disc) : '',
        );
    }

    if (empty($lines)) return array('ok' => false, 'msg' => 'Produk tidak valid.');

    return array('ok' => true, 'lines' => $lines, 'gross' => $gross, 'discount' => $discTotal, 'total' => $total);
}

/**
 * Simpan baris item ke transaction_items. Bila migrasi diskon sudah dijalankan,
 * harga normal & nominal potongan ikut disimpan; bila belum, format lama dipakai.
 */
function discount_insert_items($pdo, $trxId, $lines)
{
    if (discount_ready($pdo)) {
        $st = $pdo->prepare(
            "INSERT INTO transaction_items
             (transaction_id, product_id, product_name, price, original_price, qty, subtotal, discount_amount)
             VALUES (?,?,?,?,?,?,?,?)"
        );
        foreach ($lines as $d) {
            $st->execute(array($trxId, $d['id'], $d['name'], $d['price'], $d['orig_price'], $d['qty'], $d['subtotal'], $d['discount']));
        }
    } else {
        $st = $pdo->prepare(
            "INSERT INTO transaction_items (transaction_id, product_id, product_name, price, qty, subtotal)
             VALUES (?,?,?,?,?,?)"
        );
        foreach ($lines as $d) {
            $st->execute(array($trxId, $d['id'], $d['name'], $d['price'], $d['qty'], $d['subtotal']));
        }
    }
}
