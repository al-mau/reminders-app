<?php
/**
 * CRON PENGINGAT DEADLINE via WhatsApp (dijalankan otomatis, bukan dibuka manual).
 * Dipanggil oleh cron-job.org setiap hari jam 07.00 WIB, contoh URL:
 *   https://<domain-vercel>/cron_wa_reminder.php?key=<CRON_SECRET>
 *
 * Alur:
 *  1. Cek key == CRON_SECRET (menu Pengaturan, selain itu .env / Vercel; kunci lama masih diterima
 *     48 jam setelah diganti) agar orang lain tidak bisa memicu kirim WA
 *  2. Ambil unit yang tanggal_akhir-nya HARI INI atau BESOK, belum dikirim hari ini,
 *     dan belum ditandai selesai
 *  3. Gabungkan semuanya menjadi 1 pesan WA -> kirim ke semua nomor penerima aktif
 *  4. Jika berhasil: tandai pengingat = 'sent' & terakhir_dikirim = hari ini
 *  5. Kirim ulang lampiran yang gagal diarsipkan ke grup Telegram, lalu bersihkan sisa lampiran
 *     tidak terpakai (lihat bersihkanLampiranGantung)
 *  6. Tampilkan laporan JSON (terlihat di riwayat cron-job.org)
 */
require_once __DIR__ . '/lib/koneksi.php';
require_once __DIR__ . '/lib/fonnte.php';
require_once __DIR__ . '/lib/onedrive.php';

header('Content-Type: application/json; charset=utf-8');

// Proteksi endpoint: wajib menyertakan key yang sama dengan CRON_SECRET (lib/setelan.php)
$keyDikirim = $_GET['key'] ?? ($_SERVER['HTTP_X_CRON_KEY'] ?? '');
if (!kunciCronValid($keyDikirim)) {
    http_response_code(401);
    echo json_encode(['status' => false, 'pesan' => 'Unauthorized']);
    exit;
}

// Pastikan kolom tambahan sudah ada (selesai_tanggal dipakai di query berikut)
pastikanTabelTambahan($pdo);

// Tanggal dihitung menurut APP_TIMEZONE (Asia/Jakarta), lihat lib/koneksi.php
$hari_ini = date('Y-m-d');

// CARI DATA: tanggal akhir BESOK atau HARI INI, belum dikirim HARI INI, belum selesai (lib/fonnte.php)
$rows = unitJatuhTempo($pdo, true);

$laporan = ['status' => true, 'tanggal' => $hari_ini, 'total' => count($rows), 'terkirim' => 0, 'gagal' => []];

if ($rows) {
    // Semua unit digabung dalam 1 pesan agar hemat kuota Fonnte & tidak terlihat spam
    $ringkasan = ringkasanUnit($rows);   // dicatat di Riwayat Kirim
    $hasil     = kirimWhatsApp(pesanPengingatGabungan($rows), 'otomatis', $ringkasan);

    // Tandai sudah dikirim agar tidak terkirim ganda hari ini
    if ($hasil['ok']) {
        tandaiTerkirimHariIni($pdo, $rows);
        $laporan['terkirim'] = count($rows);
    } else {
        // Gagal kirim: status tidak diubah, sehingga cron berikutnya akan mencoba lagi
        $laporan['gagal'] = ['alasan' => $hasil['pesan'], 'unit' => $ringkasan];
    }
}

// Sekalian bersihkan sisa lampiran tidak terpakai (upload terputus, potongan tanpa induk) sekali sehari
// Lampiran yang gagal dikirim ke grup arsip Telegram dicoba lagi (bila arsip Telegram diatur)
try {
    $laporan['arsip_lampiran'] = onedriveSinkronTertunda($pdo, 10);
} catch (Throwable $e) {
    error_log('Arsip lampiran ulang gagal: ' . $e->getMessage());
}

try {
    $laporan['potongan_lampiran_dibersihkan'] = bersihkanLampiranGantung($pdo);
} catch (PDOException $e) {
    error_log('Pembersihan lampiran gagal: ' . $e->getMessage());
}

echo json_encode($laporan);
