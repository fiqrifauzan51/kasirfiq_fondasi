-- =========================================================
-- KASIR.FIQ — Skema Database Lengkap (Fondasi Sistem POS)
-- =========================================================
-- Cara pakai:
-- phpMyAdmin -> Import -> pilih file ini
-- ATAU: mysql -u root -p < database_kasirfiq_full.sql
--
-- Akun default setelah import:
--   Admin  -> username: admin  | password: admin123
--   Kasir  -> username: kasir1 | password: kasir123
-- (Password sudah di-hash dengan bcrypt, WAJIB diganti saat production)
-- =========================================================

CREATE DATABASE IF NOT EXISTS kasirfiq CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE kasirfiq;

-- -----------------------------------------------------
-- 1. users
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    email VARCHAR(100) DEFAULT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin','kasir') NOT NULL DEFAULT 'kasir',
    status TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 2. categories
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 3. products
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT DEFAULT NULL,
    name VARCHAR(150) NOT NULL,
    sku VARCHAR(50) DEFAULT NULL,
    price DECIMAL(12,2) NOT NULL,
    stock INT NOT NULL DEFAULT 0,
    image VARCHAR(255) DEFAULT NULL,
    status TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 4. cash_sessions  (Modal Awal Kasir per hari/sesi)
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS cash_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    tanggal DATE NOT NULL,
    modal_awal DECIMAL(12,2) NOT NULL DEFAULT 0,
    catatan VARCHAR(255) DEFAULT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    total_penjualan DECIMAL(12,2) DEFAULT NULL,
    uang_aktual DECIMAL(12,2) DEFAULT NULL,
    selisih DECIMAL(12,2) DEFAULT NULL,
    catatan_tutup VARCHAR(255) DEFAULT NULL,
    closed_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_user_date (user_id, tanggal)
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 5. transactions (header)
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    transaction_code VARCHAR(20) NOT NULL UNIQUE,
    cash_session_id INT DEFAULT NULL,
    user_id INT NOT NULL,
    customer_name VARCHAR(100) DEFAULT NULL,
    subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
    discount DECIMAL(12,2) NOT NULL DEFAULT 0,
    tax DECIMAL(12,2) NOT NULL DEFAULT 0,
    total DECIMAL(12,2) NOT NULL DEFAULT 0,
    payment_method ENUM('Cash','QRIS','Debit','E-Wallet') DEFAULT NULL,
    cash_received DECIMAL(12,2) DEFAULT NULL,
    change_amount DECIMAL(12,2) DEFAULT NULL,
    status ENUM('draft','completed','refunded') NOT NULL DEFAULT 'completed',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cash_session_id) REFERENCES cash_sessions(id) ON DELETE SET NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 6. transaction_items (detail item per transaksi)
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS transaction_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    transaction_id INT NOT NULL,
    product_id INT DEFAULT NULL,
    product_name VARCHAR(150) NOT NULL,
    price DECIMAL(12,2) NOT NULL,
    qty INT NOT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 7. expenses (pengeluaran toko)
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    category ENUM('Bahan Baku','Listrik','Air','Transportasi','Operasional','Gaji','Lainnya') NOT NULL,
    nominal DECIMAL(12,2) NOT NULL,
    keterangan VARCHAR(255) DEFAULT NULL,
    bukti VARCHAR(255) DEFAULT NULL,
    tanggal DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 8. store_settings (satu baris konfigurasi toko)
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS store_settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    store_name VARCHAR(150) NOT NULL DEFAULT 'KASIR.FIQ',
    address VARCHAR(255) DEFAULT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    logo VARCHAR(255) DEFAULT NULL,
    receipt_footer VARCHAR(255) DEFAULT 'Terima kasih atas kunjungan Anda',
    paper_size ENUM('58mm','80mm') NOT NULL DEFAULT '80mm',
    show_logo TINYINT(1) NOT NULL DEFAULT 1,
    show_cashier TINYINT(1) NOT NULL DEFAULT 1,
    show_datetime TINYINT(1) NOT NULL DEFAULT 1,
    currency VARCHAR(10) NOT NULL DEFAULT 'Rp',
    date_format VARCHAR(30) NOT NULL DEFAULT 'd-m-Y',
    printer_name VARCHAR(100) DEFAULT NULL,
    printer_connection ENUM('bluetooth','usb','none') NOT NULL DEFAULT 'none',
    printer_copies INT NOT NULL DEFAULT 1,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- -----------------------------------------------------
-- 9. sales_targets
-- -----------------------------------------------------
CREATE TABLE IF NOT EXISTS sales_targets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    target_type ENUM('daily','weekly','monthly') NOT NULL,
    target_amount DECIMAL(12,2) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_target_type (target_type)
) ENGINE=InnoDB;

-- =========================================================
-- SEED DATA (dummy, untuk pengujian)
-- =========================================================

-- Akun default (password sudah di-hash bcrypt)
-- admin / admin123
-- kasir1 / kasir123
INSERT INTO users (name, username, email, password, role) VALUES
('Administrator', 'admin', 'admin@kasirfiq.local', '$2y$10$2t8ONiCD6myZLXU4Pw6FdeuWIQ4OLpqU8LJ64tZOpOowv2ncmF28K', 'admin'),
('Kasir Satu', 'kasir1', 'kasir1@kasirfiq.local', '$2y$10$Yi2LzDSqiL4FN.T4.LKRIuqdyvAYFc1VXrhUiiDVm.2uaK7LPWBH6', 'kasir');

INSERT INTO categories (id, name) VALUES
(1, 'Coffee'),
(2, 'Filter Coffee'),
(3, 'Powder'),
(4, 'Other Drinks'),
(5, 'Add On Minuman'),
(6, 'Makanan Berat'),
(7, 'Cemilan'),
(8, 'Desert'),
(9, 'Other Food'),
(10, 'Add On Makanan');

INSERT INTO products (category_id, name, sku, price, stock) VALUES
-- COFFEE
(1, 'Butterscotch',            'COF-001', 15000, 999),
(1, 'Pistachio',               'COF-002', 15000, 999),
(1, 'Mochaccino',              'COF-003', 15000, 999),
(1, 'Mazagran',                'COF-004', 15000, 999),
(1, 'Mont Blanc',              'COF-005', 15000, 999),
(1, 'Cold Brew',               'COF-006', 10000, 999),
-- FILTER COFFEE
(2, 'V60',                     'FIL-001', 15000, 999),
(2, 'Japanese',                'FIL-002', 15000, 999),
-- POWDER
(3, 'Matcha',                  'POW-001', 10000, 999),
(3, 'Chocolate',               'POW-002', 10000, 999),
(3, 'Redvelvet',               'POW-003', 10000, 999),
(3, 'Matcha Cheese',           'POW-004', 15000, 999),
(3, 'Choco Cheese',            'POW-005', 15000, 999),
(3, 'Redvelvet Cheese',        'POW-006', 15000, 999),
-- OTHER DRINKS
(4, 'Lemon Tea',               'OTH-001', 10000, 999),
(4, 'Lychee Tea',              'OTH-002', 10000, 999),
(4, 'Milk Tea',                'OTH-003', 10000, 999),
(4, 'Sweet Pineaple',          'OTH-004', 10000, 999),
(4, 'Lovely Lemon',            'OTH-005', 10000, 999),
-- ADD ON MINUMAN
(5, 'Double Shoot',            'ADM-001',  5000, 999),
-- MAKANAN BERAT
(6, 'Nasi Ayam Pop',           'MAK-001', 15000, 999),
(6, 'Nasi Ayam Pop Hot Bbq',   'MAK-002', 15000, 999),
(6, 'Nasi Telor',              'MAK-003', 10000, 999),
(6, 'Nasi Telor Sambal Kecap', 'MAK-004', 10000, 999),
(6, 'Nasi Telor Sambal Matah', 'MAK-005', 10000, 999),
(6, 'Mie Rebus Cincang',       'MAK-006', 10000, 999),
(6, 'Mie Rebus Cincang Pedas', 'MAK-007', 10000, 999),
(6, 'Mie Goreng Cincang',      'MAK-008', 10000, 999),
(6, 'Mie Goreng Cincang Pedas','MAK-009', 10000, 999),
-- CEMILAN
(7, 'Kentang Goreng',          'CEM-001', 10000, 999),
(7, 'Sosis Goreng',            'CEM-002', 10000, 999),
(7, 'Fish Roll',               'CEM-003', 10000, 999),
(7, 'Mix Platter',             'CEM-004', 15000, 999),
-- DESERT
(8, 'Tiramissu Clasic',        'DES-001', 15000, 999),
(8, 'Tiramissu Strawberry',    'DES-002', 15000, 999),
(8, 'Pisang Goreng Keju',      'DES-003', 10000, 999),
(8, 'Pisang Goreng Coklat',    'DES-004', 10000, 999),
-- OTHER FOOD
(9, 'Beef Burger',             'OTF-001', 18000, 999),
(9, 'Chicken Burger',          'OTF-002', 16000, 999),
-- ADD ON MAKANAN
(10, 'Nasi',                   'ADF-001',  5000, 999),
(10, 'Telor',                  'ADF-002',  5000, 999),
(10, 'Sosis',                  'ADF-003',  5000, 999),
(10, 'Keju Cheedar',           'ADF-004',  5000, 999);

INSERT INTO store_settings (store_name, address, phone, receipt_footer, paper_size) VALUES
('Seperempat Coffee', 'Winaya Utama St, Tasikmalaya 46115', '', 'Terima kasih, sampai jumpa lagi!', '58mm');

INSERT INTO sales_targets (target_type, target_amount) VALUES
('daily', 1500000),
('weekly', 9000000),
('monthly', 40000000);
