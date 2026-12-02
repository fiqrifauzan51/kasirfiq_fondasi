-- =========================================================
-- FITUR DISKON MENU — KASIR.FIQ
-- Jalankan SEKALI di phpMyAdmin: pilih database
-- (if0_xxxxxxxx_kasirfiq) → tab SQL → paste → Go
--
-- Aman: tidak mengubah/menghapus data lama.
-- Kalau muncul error "Duplicate column name" berarti
-- migrasi ini sudah pernah dijalankan — abaikan saja.
-- =========================================================

-- 1. Tabel diskon per menu (satu menu = satu pengaturan diskon)
CREATE TABLE IF NOT EXISTS `product_discounts` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `product_id`  INT NOT NULL,
  `type`        ENUM('percent','nominal') NOT NULL DEFAULT 'percent',
  `value`       DECIMAL(12,2) NOT NULL,
  `start_date`  DATE DEFAULT NULL,
  `end_date`    DATE DEFAULT NULL,
  `is_active`   TINYINT(1) NOT NULL DEFAULT 1,
  `created_by`  INT DEFAULT NULL,
  `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_product` (`product_id`),
  CONSTRAINT `fk_disc_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 2. Simpan harga normal & nominal potongan di setiap item transaksi
--    (kolom price & subtotal tetap berisi harga yang benar-benar dibayar,
--     jadi laporan lama tetap benar)
ALTER TABLE `transaction_items`
  ADD COLUMN `original_price`   DECIMAL(12,2) NULL AFTER `price`,
  ADD COLUMN `discount_amount`  DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `subtotal`;
