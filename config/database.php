<?php
/* =============================================================
   KONEKSI DATABASE — dipakai oleh seluruh halaman.
   Sesuaikan kredensial di bawah kalau perlu.
   ============================================================= */

function getDbConnection(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $host    = 'localhost';
        $db      = 'kasirfiq';
        $user    = 'root';
        $pass    = '';
        $charset = 'utf8mb4';

        $dsn = "mysql:host=$host;dbname=$db;charset=$charset";
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
        } catch (PDOException $e) {
            die('Koneksi database gagal. Pastikan MySQL aktif dan database "kasirfiq" sudah di-import dari database_kasirfiq_full.sql.<br>Detail: ' . htmlspecialchars($e->getMessage()));
        }
    }

    return $pdo;
}
