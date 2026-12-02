-- =========================================================
-- MIGRASI: Fitur Simpan Pesanan (Draft / Hold Order)
-- Jalankan file ini di phpMyAdmin atau terminal MySQL:
-- mysql -u root -p kasirfiq < migrasi_simpan_pesanan.sql
-- =========================================================

USE kasirfiq;

ALTER TABLE transactions 
    MODIFY COLUMN payment_method ENUM('Cash','QRIS','Debit','E-Wallet') DEFAULT NULL,
    MODIFY COLUMN status ENUM('draft','completed','refunded') NOT NULL DEFAULT 'completed';
