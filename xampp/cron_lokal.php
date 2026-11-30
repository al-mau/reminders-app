<?php
/**
 * PENGINGAT OTOMATIS VERSI XAMPP (pengganti cron-job.org).
 * Dijalankan oleh kirim_pengingat.bat lewat PHP XAMPP (bukan dibuka di browser).
 * Isinya sama persis dengan cron_wa_reminder.php; kunci CRON_SECRET yang berlaku diambil otomatis
 * (menu Pengaturan, selain itu .env), jadi file ini tidak perlu diubah saat kuncinya diganti.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/koneksi.php';
require_once __DIR__ . '/lib/setelan.php';

$_GET['key'] = (string) setelan('CRON_SECRET', '');
require __DIR__ . '/cron_wa_reminder.php';
echo PHP_EOL;
