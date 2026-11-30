<?php
/**
 * Peran (hak akses) pengguna. Dipakai oleh dashboard.php, users.php, pengaturan.php, dan sidebar.
 *
 *  admin    -> semua: seperti staf, ditambah kelola penerima, kelola pengguna, menu Pengaturan
 *  staf     -> kerja harian: tambah/edit/hapus unit, tandai selesai, kirim pengingat, unggah & hapus lampiran
 * Kedua peran boleh mengubah nama, username, dan password akunnya sendiri.
 * Di tampilan, peran ditulis sebagai hak akses (lihat PERAN): admin = "Akses Penuh",
 * staf = "Akses Kerja". Kode di database tetap admin/staf.
 *
 * Akun dengan nilai lain (PERAN_NONAKTIF: bekas "Akses Lihat"/pemantau, atau pendaftaran publik
 * yang belum diaktifkan) tidak bisa login dan langsung dikeluarkan bila masih punya sesi.
 * Akses Penuh mengaktifkannya lewat menu User (pilih Akses Kerja / Akses Penuh) atau menghapusnya.
 * Penjelasan lengkap untuk pengguna ada di README.md (bagian "Peran pengguna").
 *
 * Peran dibaca dari database setiap halaman dibuka (bukan dari sesi), sehingga
 * perubahan peran oleh Admin langsung berlaku tanpa perlu login ulang.
 */
require_once __DIR__ . '/skema.php';

const PERAN = [
    'admin'    => 'Akses Penuh',
    'staf'     => 'Akses Kerja',
];

/** Status akun yang belum / tidak lagi punya hak akses (tidak bisa login) */
const PERAN_NONAKTIF = 'nonaktif';

/** Hak -> peran yang boleh. Hak yang tidak terdaftar di sini tidak diberikan ke siapa pun. */
const HAK_PERAN = [
    'kelola_unit'     => ['admin', 'staf'],   // tambah/edit unit, tandai selesai, kirim pengingat, unggah lampiran
    'hapus_data'      => ['admin', 'staf'],   // hapus unit dan lampiran (tidak bisa dibatalkan; ada konfirmasi)
    'kelola_penerima' => ['admin'],           // nomor WhatsApp & chat Telegram tujuan pengingat
    'kelola_pengguna' => ['admin'],           // tambah, ubah, hapus akun dan mengatur peran
    'atur_setelan'    => ['admin'],           // menu Pengaturan: token Fonnte/Telegram, SMTP, NOTIF_VIA (pengaturan.php)
];

/** Peran akun yang sedang login: 'admin' / 'staf', atau '' bila akunnya sudah tidak ada atau nonaktif */
function peranSaya(): string
{
    global $pdo;
    static $peran = null;
    if ($peran !== null) {
        return $peran;
    }
    pastikanTabelTambahan($pdo);
    $stmt = $pdo->prepare("SELECT peran FROM users WHERE username = ?");
    $stmt->execute([(string) ($_SESSION['username'] ?? '')]);
    $hasil = $stmt->fetchColumn();
    // Akun hilang, nonaktif, atau nilai tak dikenal: tidak punya hak apa pun
    $peran = $hasil !== false && isset(PERAN[$hasil]) ? $hasil : '';
    return $peran;
}

/** Apakah akun yang login punya hak tertentu (lihat HAK_PERAN) */
function boleh(string $hak): bool
{
    return in_array(peranSaya(), HAK_PERAN[$hak] ?? [], true);
}

/** Nama peran untuk ditampilkan, contoh "Akses Kerja"; selain admin/staf ditampilkan "Nonaktif" */
function labelPeran(string $peran): string
{
    return PERAN[$peran] ?? 'Nonaktif';
}

/** Akun yang sedang login sudah dihapus atau dinonaktifkan: akhiri sesi dan kembali ke halaman login */
function wajibAkunAktif(): void
{
    if (peranSaya() === '') {
        header('Location: logout.php');
        exit;
    }
}
