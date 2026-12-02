-- =========================================================
-- UPDATE MENU — Seperempat Coffee (Winaya Utama St, Tasikmalaya)
-- Jalankan di phpMyAdmin: Database kasirfiq → SQL → paste → Go
-- ATAU: mysql -u root -p kasirfiq < update_menu.sql
--
-- Script ini:
-- 1. Hapus kategori & produk lama (dummy)
-- 2. Masukkan kategori & produk baru sesuai menu asli
-- =========================================================
USE kasirfiq;

-- Nonaktifkan FK sementara biar bisa hapus urut
SET FOREIGN_KEY_CHECKS = 0;

-- Bersihkan data lama
TRUNCATE TABLE transaction_items;
TRUNCATE TABLE transactions;
TRUNCATE TABLE cash_sessions;
TRUNCATE TABLE products;
TRUNCATE TABLE categories;

SET FOREIGN_KEY_CHECKS = 1;

-- -------------------------------------------------------
-- KATEGORI
-- -------------------------------------------------------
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

-- -------------------------------------------------------
-- PRODUK — COFFEE
-- -------------------------------------------------------
INSERT INTO products (category_id, name, sku, price, stock) VALUES
(1, 'Butterscotch',  'COF-001', 15000, 999),
(1, 'Pistachio',     'COF-002', 15000, 999),
(1, 'Mochaccino',    'COF-003', 15000, 999),
(1, 'Mazagran',      'COF-004', 15000, 999),
(1, 'Mont Blanc',    'COF-005', 15000, 999),
(1, 'Cold Brew',     'COF-006', 10000, 999),

-- FILTER COFFEE
(2, 'V60',           'FIL-001', 15000, 999),
(2, 'Japanese',      'FIL-002', 15000, 999),

-- POWDER
(3, 'Matcha',           'POW-001', 10000, 999),
(3, 'Chocolate',        'POW-002', 10000, 999),
(3, 'Redvelvet',        'POW-003', 10000, 999),
(3, 'Matcha Cheese',    'POW-004', 15000, 999),
(3, 'Choco Cheese',     'POW-005', 15000, 999),
(3, 'Redvelvet Cheese', 'POW-006', 15000, 999),

-- OTHER DRINKS
(4, 'Lemon Tea',        'OTH-001', 10000, 999),
(4, 'Lychee Tea',       'OTH-002', 10000, 999),
(4, 'Milk Tea',         'OTH-003', 10000, 999),
(4, 'Sweet Pineaple',   'OTH-004', 10000, 999),
(4, 'Lovely Lemon',     'OTH-005', 10000, 999),

-- ADD ON MINUMAN
(5, 'Double Shoot',     'ADM-001',  5000, 999),

-- MAKANAN BERAT
(6, 'Nasi Ayam Pop',              'MAK-001', 15000, 999),
(6, 'Nasi Ayam Pop Hot Bbq',      'MAK-002', 15000, 999),
(6, 'Nasi Telor',                 'MAK-003', 10000, 999),
(6, 'Nasi Telor Sambal Kecap',    'MAK-004', 10000, 999),
(6, 'Nasi Telor Sambal Matah',    'MAK-005', 10000, 999),
(6, 'Mie Rebus Cincang',          'MAK-006', 10000, 999),
(6, 'Mie Rebus Cincang Pedas',    'MAK-007', 10000, 999),
(6, 'Mie Goreng Cincang',         'MAK-008', 10000, 999),
(6, 'Mie Goreng Cincang Pedas',   'MAK-009', 10000, 999),

-- CEMILAN
(7, 'Kentang Goreng', 'CEM-001', 10000, 999),
(7, 'Sosis Goreng',   'CEM-002', 10000, 999),
(7, 'Fish Roll',      'CEM-003', 10000, 999),
(7, 'Mix Platter',    'CEM-004', 15000, 999),

-- DESERT
(8, 'Tiramissu Clasic',     'DES-001', 15000, 999),
(8, 'Tiramissu Strawberry', 'DES-002', 15000, 999),
(8, 'Pisang Goreng Keju',   'DES-003', 10000, 999),
(8, 'Pisang Goreng Coklat', 'DES-004', 10000, 999),

-- OTHER FOOD
(9, 'Beef Burger',    'OTF-001', 18000, 999),
(9, 'Chicken Burger', 'OTF-002', 16000, 999),

-- ADD ON MAKANAN
(10, 'Nasi',         'ADF-001', 5000, 999),
(10, 'Telor',        'ADF-002', 5000, 999),
(10, 'Sosis',        'ADF-003', 5000, 999),
(10, 'Keju Cheedar', 'ADF-004', 5000, 999);

-- -------------------------------------------------------
-- Update inisial avatar otomatis (2 huruf dari nama)
-- Tidak ada kolom inisial di schema ini, handled di PHP
-- -------------------------------------------------------

SELECT CONCAT('✓ Total produk: ', COUNT(*)) AS status FROM products;
SELECT CONCAT('✓ Total kategori: ', COUNT(*)) AS status FROM categories;
