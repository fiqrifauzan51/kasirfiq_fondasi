/* =============================================================
   KASIR.FIQ — Bluetooth Printer (Web Bluetooth API)
   Target: RPP02N dan printer thermal BLE lainnya (ESC/POS)

   Cara kerja:
   1. BluetoothPrinter.connect()   → scan & pair printer BLE
   2. BluetoothPrinter.print(data) → kirim Uint8Array ESC/POS
   3. BluetoothPrinter.disconnect()

   Service UUID yang dicoba berurutan:
   - 0000ff00  → paling umum (RPP02, Xprinter BLE)
   - 000018f0  → iDPRT / RPP02N
   - e7810a71  → Peripage / G2
   - 49535343  → ISSC BLE SPP
   ============================================================= */

const BT_SERVICES = [
  '0000ff00-0000-1000-8000-00805f9b34fb',
  '000018f0-0000-1000-8000-00805f9b34fb',
  'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
  '49535343-fe7d-4ae5-8fa9-9fafd205e455',
];

const BT_WRITE_CHARS = [
  '0000ff02-0000-1000-8000-00805f9b34fb',
  '00002af1-0000-1000-8000-00805f9b34fb',
  'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
  '49535343-8841-43f4-a8d4-ecbe34729bb3',
  '0000ff01-0000-1000-8000-00805f9b34fb',
];

class BluetoothPrinter {
  constructor() {
    this.device    = null;
    this.server    = null;
    this.writeChar = null;
    this.connected = false;
    this._onDisconnect = null;
  }

  static isSupported() {
    return typeof navigator !== 'undefined' && !!navigator.bluetooth;
  }

  async connect() {
    if (!BluetoothPrinter.isSupported()) {
      throw new Error('Web Bluetooth tidak didukung browser ini.\nGunakan Chrome atau Edge versi terbaru.\nPastikan diakses via HTTPS atau localhost.');
    }

    this.device = await navigator.bluetooth.requestDevice({
      acceptAllDevices: true,
      optionalServices: BT_SERVICES,
    });

    this.device.addEventListener('gattserverdisconnected', () => {
      this.connected = false;
      this.writeChar = null;
      if (typeof this._onDisconnect === 'function') this._onDisconnect();
    });

    this.server = await this.device.gatt.connect();

    // Coba semua service UUID
    let service = null;
    for (const uuid of BT_SERVICES) {
      try { service = await this.server.getPrimaryService(uuid); break; }
      catch (_) {}
    }

    if (!service) {
      // Fallback: ambil semua primary service
      try {
        const svcs = await this.server.getPrimaryServices();
        if (svcs.length) service = svcs[0];
      } catch (_) {}
    }

    if (!service) throw new Error('Service printer tidak ditemukan.\nPastikan printer RPP02N menyala dan belum konek ke perangkat lain.');

    // Cari characteristic write
    this.writeChar = null;
    for (const uuid of BT_WRITE_CHARS) {
      try {
        const ch = await service.getCharacteristic(uuid);
        if (ch.properties.write || ch.properties.writeWithoutResponse) {
          this.writeChar = ch; break;
        }
      } catch (_) {}
    }

    // Fallback: scan semua characteristic
    if (!this.writeChar) {
      const chars = await service.getCharacteristics();
      for (const ch of chars) {
        if (ch.properties.write || ch.properties.writeWithoutResponse) {
          this.writeChar = ch; break;
        }
      }
    }

    if (!this.writeChar) throw new Error('Write characteristic tidak ditemukan.\nCoba matikan & nyalakan kembali printer, lalu connect ulang.');

    this.connected = true;
    return this.device.name || 'Printer BLE';
  }

  async print(data /* Uint8Array */) {
    if (!this.connected || !this.writeChar) throw new Error('Printer belum terhubung. Klik "Hubungkan Printer" terlebih dahulu.');

    const CHUNK = 100;
    const useNoResponse = !this.writeChar.properties.write && this.writeChar.properties.writeWithoutResponse;

    for (let i = 0; i < data.length; i += CHUNK) {
      const chunk = data.slice(i, i + CHUNK);
      if (useNoResponse) {
        await this.writeChar.writeValueWithoutResponse(chunk);
      } else {
        await this.writeChar.writeValue(chunk);
      }
      await new Promise(r => setTimeout(r, 20));
    }
  }

  async disconnect() {
    if (this.device && this.device.gatt.connected) this.device.gatt.disconnect();
    this.connected = false;
    this.writeChar = null;
  }

  onDisconnect(fn) { this._onDisconnect = fn; }
}

/* =============================================================
   ESC/POS BUILDER — 58mm (32 karakter per baris)
   ============================================================= */
class EscPos {
  static INIT()         { return [0x1B, 0x40]; }
  static LF(n = 1)     { return Array(n).fill(0x0A); }
  static CUT()         { return [0x1D, 0x56, 0x42, 0x00]; }
  static BOLD_ON()     { return [0x1B, 0x45, 0x01]; }
  static BOLD_OFF()    { return [0x1B, 0x45, 0x00]; }
  static ALIGN_LEFT()  { return [0x1B, 0x61, 0x00]; }
  static ALIGN_CENTER(){ return [0x1B, 0x61, 0x01]; }

  static text(str) {
    const buf = [];
    for (let i = 0; i < str.length; i++) {
      const c = str.charCodeAt(i);
      buf.push(c < 256 ? c : 0x3F);
    }
    return buf;
  }

  static line(str) { return [...this.text(str), 0x0A]; }
  static sep(c = '-', w = 32) { return this.line(c.repeat(w)); }

  static twoCol(left, right, w = 32) {
    left  = String(left);
    right = String(right);
    if (left.length + right.length + 1 > w) left = left.substring(0, w - right.length - 1);
    const pad = Math.max(1, w - left.length - right.length);
    return this.line(left + ' '.repeat(pad) + right);
  }

  static rpFormat(n) {
    return 'Rp ' + Number(n).toLocaleString('id-ID');
  }

  static buildReceipt(trx, store) {
    const W = 32;
    let b = [];
    const storeName = (store?.store_name || 'KASIR.FIQ').substring(0, W);
    const address   = (store?.address    || '').substring(0, W);
    const phone     =  store?.phone      || '';
    const footer    =  store?.receipt_footer || 'Terima kasih!';

    b.push(...this.INIT());
    b.push(...this.ALIGN_CENTER());
    b.push(...this.BOLD_ON());
    b.push(...this.line(storeName.toUpperCase()));
    b.push(...this.BOLD_OFF());
    if (address) b.push(...this.line(address));
    if (phone)   b.push(...this.line('Telp: ' + phone));
    b.push(...this.ALIGN_LEFT());
    b.push(...this.sep());

    const kode  = trx.kode  || trx.transaction_code || '-';
    const waktu = trx.waktu || (trx.created_at ? trx.created_at.substring(0,16).replace('T',' ') : '-');
    const kasir = trx.kasir_name || trx.kasir || '-';

    b.push(...this.twoCol('ID', '#' + kode));
    b.push(...this.twoCol('Waktu', waktu));
    b.push(...this.twoCol('Kasir', kasir));
    if (trx.nama || trx.customer_name)
      b.push(...this.twoCol('Pelanggan', trx.nama || trx.customer_name));
    b.push(...this.twoCol('Bayar', trx.metode || trx.payment_method || '-'));
    b.push(...this.sep());

    for (const it of (trx.items || [])) {
      const nama   = String(it.product_name || it.nama || '-').substring(0, W);
      const qty    = Number(it.qty   || 1);
      const harga  = Number(it.price || it.harga || 0);
      const subtot = Number(it.subtotal || qty * harga);
      b.push(...this.line(nama));
      b.push(...this.twoCol('  ' + qty + 'x ' + this.rpFormat(harga), this.rpFormat(subtot)));
    }

    b.push(...this.sep());
    const total    = Number(trx.total    || 0);
    const subtotal = Number(trx.subtotal || total);
    b.push(...this.twoCol('Subtotal', this.rpFormat(subtotal)));
    b.push(...this.BOLD_ON());
    b.push(...this.twoCol('TOTAL', this.rpFormat(total)));
    b.push(...this.BOLD_OFF());

    const metode = trx.metode || trx.payment_method || '';
    if (metode === 'Cash') {
      b.push(...this.twoCol('Tunai',   this.rpFormat(trx.cash || trx.cash_received || 0)));
      b.push(...this.twoCol('Kembali', this.rpFormat(trx.kembalian || trx.change_amount || 0)));
    }

    b.push(...this.sep('='));
    b.push(...this.ALIGN_CENTER());
    b.push(...this.line(footer.substring(0, W)));
    b.push(...this.LF(3));
    b.push(...this.CUT());

    return new Uint8Array(b);
  }

  static buildTestPage() {
    let b = [];
    b.push(...this.INIT());
    b.push(...this.ALIGN_CENTER());
    b.push(...this.BOLD_ON());
    b.push(...this.line('KASIR.FIQ TEST PRINT'));
    b.push(...this.BOLD_OFF());
    b.push(...this.sep());
    b.push(...this.ALIGN_LEFT());
    b.push(...this.line('Printer terhubung!'));
    b.push(...this.line('Waktu: ' + new Date().toLocaleString('id-ID')));
    b.push(...this.sep());
    b.push(...this.ALIGN_CENTER());
    b.push(...this.line('Konfigurasi berhasil.'));
    b.push(...this.LF(3));
    b.push(...this.CUT());
    return new Uint8Array(b);
  }
}

window.BluetoothPrinter = BluetoothPrinter;
window.EscPos           = EscPos;
