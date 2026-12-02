# KASIR.FIQ — Fondasi Sistem POS (Tahap 1)

Ini adalah fondasi dari aplikasi Kasir/POS lengkap sesuai spesifikasi kamu.
Tahap ini mencakup: **Login + Database 9 tabel + Sidebar layout + Modal Awal Kasir**.
Modul lain (Transaksi lengkap, Riwayat, Laporan, Pengeluaran, Pengaturan + printer) menyusul di tahap berikutnya, dibangun di atas fondasi ini.

## 1. Import Database
phpMyAdmin → **Import** → pilih `database_kasirfiq_full.sql` → Go.

Ini membuat database `kasirfiq` dengan 9 tabel yang saling berelasi:
`users`, `categories`, `products`, `cash_sessions`, `transactions`, `transaction_items`, `expenses`, `store_settings`, `sales_targets`.

Sudah termasuk data dummy: 2 akun, 3 kategori, 11 produk, 1 baris pengaturan toko, dan 3 target penjualan.

## 2. Akun Demo (password sudah di-hash bcrypt di database)
| Role  | Username | Password |
|-------|----------|----------|
| Admin | `admin`  | `admin123` |
| Kasir | `kasir1` | `kasir123` |

**Wajib ganti password ini sebelum dipakai sungguhan** — nanti bisa lewat modul Pengaturan/User Management di tahap berikutnya, atau update manual dulu di tabel `users` pakai `password_hash()`.

## 3. Struktur Folder
```
kasirfiq/
├── config/
│   └── database.php        ← koneksi PDO terpusat
├── includes/
│   ├── auth.php             ← session guard, require_login(), require_role(), dst
│   ├── sidebar.php          ← navigasi sidebar (menu otomatis nyesuain role)
│   ├── header.php           ← topbar/header halaman
│   └── footer.php           ← penutup layout + helper toast
├── assets/
│   └── css/style.css        ← design system bersama (dipakai semua halaman)
├── uploads/
│   ├── logo/                ← nanti dipakai modul Pengaturan (logo toko)
│   └── bukti/                ← nanti dipakai modul Pengeluaran (bukti foto)
├── login.php
├── logout.php
├── modal-awal.php            ← wajib diisi kasir sekali per hari
├── dashboard.php              ← fondasi, statistik lengkap menyusul
├── log-kasir.php               ← riwayat modal awal per hari (admin: semua kasir, kasir: punya sendiri)
├── pengeluaran.php              ← kasir: tambah & lihat; admin: full CRUD (edit/hapus)
└── database_kasirfiq_full.sql
```

Struktur ini modular — setiap modul baru (transaksi.php, riwayat.php, laporan.php, dst) tinggal `require_once includes/auth.php`, panggil `require_login()`/`require_role()`, lalu include sidebar+header+footer yang sama. Tidak perlu ulang kode auth atau layout di setiap file.

## 4. Alur yang Sudah Berfungsi
1. Buka `login.php` → login gagal kalau username/password salah atau akun nonaktif.
2. Login sebagai **kasir1** → karena belum ada modal awal hari ini, otomatis diarahkan ke `modal-awal.php`.
3. Isi modal awal → tersimpan ke tabel `cash_sessions` (unik per user per tanggal, tidak bisa dobel) → lanjut ke `dashboard.php`.
4. Login sebagai **admin** → langsung ke dashboard (admin tidak wajib modal awal).
5. Coba akses `dashboard.php` tanpa login (mis. buka di tab incognito) → otomatis dilempar ke `login.php`. Proteksi session aktif di semua halaman yang include `auth.php`.
6. Sidebar otomatis menyembunyikan menu **Pengeluaran** & **Pengaturan** untuk role kasir (sesuai pembagian akses admin vs kasir di spesifikasi).
7. Logout → session dihancurkan total, tombol logout minta konfirmasi dulu.

## 5. Yang Perlu Kamu Sesuaikan
```php
// config/database.php
$host = 'localhost';
$db   = 'kasirfiq';
$user = 'root';
$pass = '';
```

## 6. Log Kasir & Pengeluaran (sudah aktif)
- **Log Kasir** (`log-kasir.php`) — riwayat modal awal per hari langsung dari tabel `cash_sessions`. Admin bisa lihat & filter semua kasir, kasir cuma bisa lihat riwayat miliknya sendiri. Ada filter rentang tanggal + ringkasan total & rata-rata modal awal.
- **Pengeluaran** (`pengeluaran.php`) — kasir & admin sama-sama bisa mencatat & melihat pengeluaran (kategori, nominal, keterangan, bukti foto/PDF opsional maks 2MB). **Edit dan Hapus khusus admin** — tombolnya otomatis disembunyikan untuk role kasir, dan dijaga juga di sisi server (`require_role('admin')`) supaya tidak bisa diakali lewat request langsung. File bukti tersimpan di `uploads/bukti/`.

## 7. Roadmap Modul Berikutnya
Dibangun bertahap di atas fondasi ini (urutan bisa didiskusikan lagi kapan pun):
- **Transaksi** — upgrade dari versi kemarin: koneksi ke tabel `products`/`categories` asli, diskon, kembalian cash, potong stok otomatis, terhubung ke `cash_session_id` yang aktif.
- **Riwayat Transaksi** — filter tanggal & metode bayar, detail transaksi, refund dengan konfirmasi.
- **Dashboard lengkap** — statistik real-time dari data transaksi & pengeluaran asli, grafik (Chart.js), progress target penjualan.
- **Laporan Penjualan** — filter periode, produk terlaris, export Excel/PDF.
- **Pengeluaran** — CRUD dengan kategori & upload bukti foto.
- **Pengaturan** — profil toko, format struk, target penjualan, dan konfigurasi printer thermal Bluetooth (pakai **Web Bluetooth API** — perlu Chrome/Edge, HTTPS atau localhost, dan printer BLE yang expose service UART/serial umum dipakai printer mini 58mm/80mm. Detail pairing & service UUID akan disesuaikan waktu itu berdasarkan tipe printer yang kamu punya).

## 8. Persiapan Supabase REST API

Skema PostgreSQL Supabase tersedia di `supabase_schema.sql`. Jalankan seluruh file
tersebut di **Supabase Dashboard → SQL Editor** sebelum memindahkan data.

Konfigurasi server ada di `config/supabase.php`. Untuk pengembangan lokal:

1. Salin `config/supabase.local.php.example` menjadi `config/supabase.local.php`.
2. Isi URL proyek (contoh: `https://PROJECT_REF.supabase.co`, tanpa `/rest/v1`)
   dan **secret/service-role API key** dari Supabase di file lokal tersebut.
   File ini diabaikan Git dan key hanya boleh digunakan dari PHP server-side.
3. Migrasi normal berhenti jika menemukan data di tabel tujuan. Jika memang ingin
   mengganti isi tabel Supabase dengan salinan MySQL, gunakan flag
   `--replace-supabase`; flag ini menghapus data pada tabel aplikasi di Supabase terlebih dahulu.
4. Jalankan migrasi dari PowerShell:

   ```powershell
   C:\xampp\php\php.exe scripts\migrate_mysql_to_supabase.php --replace-supabase
   ```

Migrasi menyalin tabel MySQL dalam urutan relasi yang benar, melakukan batch sampai
500 baris, mempertahankan ID, lalu menyelaraskan sequence PostgreSQL. Data sumber
MySQL tidak diubah. Penggantian menghapus isi tabel Supabase yang tercantum di skrip,
bukan tabel lain di proyek. Jika tabel `product_discounts` belum ada di MySQL, tabel
tujuan diskon dikosongkan dan dilewati.

**Status koneksi:** halaman aplikasi menggunakan Supabase REST API untuk membaca dan
menulis data. `config/database.php` hanya dipakai skrip migrasi sebagai koneksi ke
MySQL sumber; jangan hapus koneksi itu selama migrasi masih diperlukan. Transaksi POS,
simpan draft, dan refund memerlukan fungsi RPC di `supabase_schema.sql`.

Rentang waktu transaksi dikirim sebagai timestamp dengan zona waktu `Asia/Jakarta`.
Jika timestamp di Supabase sebelumnya dimigrasikan tanpa offset zona waktu, jangan
jalankan ulang opsi `--replace-supabase` sebelum memastikan tidak ada perubahan baru
di Supabase; opsi tersebut mengganti isi tabel aplikasi tujuan dengan data MySQL.

## 9. Persiapan Deploy ke Vercel

Proyek ini memakai PHP, sehingga deployment Vercel disiapkan memakai **Container
Runtime** dengan Dockerfile di root proyek. Runtime ini masih berstatus beta. Lihat
[dokumentasi Vercel Container Runtime](https://vercel.com/docs/functions/runtimes/container).

Sebelum deploy:

1. Jalankan ulang `supabase_schema.sql` di Supabase SQL Editor. Versi terbaru
   menambahkan tabel `app_sessions` agar login tetap tersimpan saat Vercel menjalankan
   beberapa instance. Skema menggunakan `IF NOT EXISTS` dan tidak menghapus data.
2. Push seluruh perubahan proyek ke GitHub, lalu import repository tersebut ke Vercel.
   Pilih preset **Container** jika Vercel tidak mendeteksinya otomatis.
3. Tambahkan environment variables pada Project Settings → Environment Variables:
   - `SUPABASE_URL` — URL proyek, tanpa `/rest/v1`.
   - `SUPABASE_SERVICE_ROLE_KEY` — secret/service-role key, hanya untuk server.
4. Deploy. Vercel akan membangun `Dockerfile`; Apache mendengarkan port yang disediakan
   melalui environment variable `PORT`.
5. Buka `/login.php`, tes login, lalu tes alur kasir. Periksa deployment logs bila ada
   error.

Jangan commit `config/supabase.local.php`; `.dockerignore` mengecualikannya dari image.
Folder upload lokal belum digunakan oleh alur aplikasi saat ini. Jika fitur upload
ditambahkan, simpan file di Supabase Storage, bukan di filesystem container Vercel.
