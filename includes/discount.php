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
function discount_active_map($client)
{
    $today = discount_today();
    $map = array();
    $rows = supabase_rows($client, 'product_discounts', array(
        'select' => 'product_id,type,value,start_date,end_date',
        'is_active' => 'eq.1',
        'or' => '(start_date.is.null,start_date.lte.' . $today . ')',
    ));
    foreach ($rows as $r) {
        if ($r['end_date'] !== null && $r['end_date'] < $today) continue;
        $map[(int)$r['product_id']] = $r;
    }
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
function discount_build_lines($client, $items, $checkStock = true)
{
    $ids = array();
    foreach ($items as $it) {
        $id = isset($it['id']) ? (int)$it['id'] : 0;
        if ($id > 0) $ids[$id] = $id;
    }
    if (empty($ids)) return array('ok' => false, 'msg' => 'Item tidak valid.');

    $ids = array_values($ids);
    $rows = supabase_rows($client, 'products', array(
        'select' => 'id,name,price,stock',
        'id' => 'in.(' . implode(',', $ids) . ')',
        'status' => 'eq.1',
    ));
    $prodMap = array();
    foreach ($rows as $p) $prodMap[(int)$p['id']] = $p;

    $discMap = discount_active_map($client);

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
function discount_insert_items($client, $trxId, $lines)
{
    $rows = array();
    foreach ($lines as $d) {
        $rows[] = array(
            'transaction_id' => (int)$trxId,
            'product_id' => $d['id'],
            'product_name' => $d['name'],
            'price' => $d['price'],
            'original_price' => $d['orig_price'],
            'qty' => $d['qty'],
            'subtotal' => $d['subtotal'],
            'discount_amount' => $d['discount'],
        );
    }
    if ($rows) {
        $client->insert('transaction_items', $rows, array(), 'return=minimal');
    }
}
