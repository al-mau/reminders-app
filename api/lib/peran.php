<?php
/**
 * Peran (hak akses) pengguna. Dipakai oleh dashboard.php, users.php, pengaturan.php, dan sidebar.
 *
 *  admin     -> semua: seperti non_admin, ditambah kelola penerima, kelola pengguna, menu Pengaturan
 *  non_admin -> kerja harian: tambah/edit/hapus unit, tandai selesai, kirim pengingat, unggah & hapus lampiran
 * Kedua peran boleh mengubah nama, username, dan password akunnya sendiri.
 * Di tampilan (lihat PERAN): admin = "Admin", non_admin = "Non Admin". Kode di database: admin / non_admin
 * (kode lama 'staf' diubah otomatis menjadi 'non_admin' oleh migrasi di lib/skema.php).
 *
 * Hanya dua nilai ini yang ada di kolom users.peran; nilai lain dihapus oleh migrasi (lib/skema.php).
 * Sebagai pengaman, akun dengan nilai lain tidak punya hak apa pun dan langsung dikeluarkan.
 * Penjelasan lengkap untuk pengguna ada di README.md (bagian "Peran pengguna").
 *
 * Peran dibaca dari database setiap halaman dibuka (bukan dari sesi), sehingga
 * perubahan peran oleh Admin langsung berlaku tanpa perlu login ulang.
 */
require_once __DIR__ . '/skema.php';

const PERAN = [
    'admin'     => 'Admin',
    'non_admin' => 'Non Admin',
];

/** Hak -> peran yang boleh. Hak yang tidak terdaftar di sini tidak diberikan ke siapa pun. */
const HAK_PERAN = [
    'kelola_unit'     => ['admin', 'non_admin'],   // tambah/edit unit, tandai selesai, kirim pengingat, unggah lampiran
    'hapus_data'      => ['admin', 'non_admin'],   // hapus unit dan lampiran (tidak bisa dibatalkan; ada konfirmasi)
    'kelola_penerima' => ['admin'],           // nomor WhatsApp & chat Telegram tujuan pengingat
    'kelola_pengguna' => ['admin'],           // tambah, ubah, hapus akun dan mengatur peran
    'atur_setelan'    => ['admin'],           // menu Pengaturan: token Fonnte/Telegram, SMTP, NOTIF_VIA (pengaturan.php)
];

/** Peran akun yang sedang login: 'admin' / 'non_admin', atau '' bila akunnya sudah tidak ada */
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
    // Akun hilang atau nilai tak dikenal: tidak punya hak apa pun
    $peran = $hasil !== false && isset(PERAN[$hasil]) ? $hasil : '';
    return $peran;
}

/** Apakah akun yang login punya hak tertentu (lihat HAK_PERAN) */
function boleh(string $hak): bool
{
    return in_array(peranSaya(), HAK_PERAN[$hak] ?? [], true);
}

/** Nama peran untuk ditampilkan, contoh "Non Admin" */
function labelPeran(string $peran): string
{
    return PERAN[$peran] ?? '-';
}

/** Akun yang sedang login sudah dihapus: akhiri sesi dan kembali ke halaman login */
function wajibAkunAktif(): void
{
    if (peranSaya() === '') {
        header('Location: logout.php');
        exit;
    }
}
