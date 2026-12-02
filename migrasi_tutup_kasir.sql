-- =========================================================
-- MIGRASI: Fitur Tutup Kasir
-- Jalankan file ini KALAU kamu sudah pernah import
-- database_kasirfiq_full.sql versi sebelumnya (tanpa kolom
-- penutupan kas). Kalau baru mau import dari nol, tidak perlu
-- jalankan file ini — cukup pakai database_kasirfiq_full.sql
-- yang terbaru (sudah termasuk kolom-kolom ini).
-- =========================================================

USE kasirfiq;

ALTER TABLE cash_sessions
    ADD COLUMN total_penjualan DECIMAL(12,2) DEFAULT NULL AFTER status,
    ADD COLUMN uang_aktual DECIMAL(12,2) DEFAULT NULL AFTER total_penjualan,
    ADD COLUMN selisih DECIMAL(12,2) DEFAULT NULL AFTER uang_aktual,
    ADD COLUMN catatan_tutup VARCHAR(255) DEFAULT NULL AFTER selisih;
