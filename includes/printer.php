<?php
/* =============================================================
   KASIR.FIQ — Printer Helper (VERSI HOSTING)
   exec() tidak tersedia di shared hosting → semua cetak
   dilakukan via window.print() di browser.
   File ini tetap ada agar tidak error 404 saat di-require.
   ============================================================= */

class PrinterHelper
{
    public static function getConfig()
    {
        return ['printer_name'=>null,'printer_connection'=>'none','printer_copies'=>1];
    }

    public static function sendToPort(string $data, string $port, int $copies=1)
    {
        return ['ok'=>false,'msg'=>'Print via COM port tidak tersedia di hosting. Gunakan tombol "Cetak Struk" di modal untuk cetak via browser.'];
    }

    public static function testPrint(string $port, int $copies=1)
    {
        return ['ok'=>false,'msg'=>'Fitur ini tidak tersedia di hosting. Cetak struk via dialog print browser.'];
    }

    public static function printReceipt(array $trx, array $store, string $port, int $copies=1)
    {
        return ['ok'=>false,'msg'=>'Print via COM port tidak tersedia. Gunakan tombol "Cetak Struk" di modal.'];
    }

    public static function buildReceipt(array $trx, array $store)
    {
        return '';
    }
}
