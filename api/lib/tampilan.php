<?php
/**
 * Potongan tampilan yang dipakai bersama oleh dashboard.php, users.php, login.php, register.php:
 *  - kepalaHalaman()   -> isi <head> (Bootstrap, ikon, font IBM Plex, tema.css)
 *  - sidebarAplikasi() -> menu samping (logo BRK Syariah + nama aplikasi): Daftar Unit, Penerima, Riwayat Kirim, User
 *  - merekAuth()       -> nama aplikasi di atas form Login & Daftar
 *  - kakiHalaman()     -> baris hak cipta di bawah halaman
 *  - skripBootstrap()  -> <script> Bootstrap (popup, dropdown, tombol tutup pesan)
 * Fungsi e() berasal dari koneksi.php.
 */

/** Versi tema.css: naikkan angka ini setelah mengubah tema.css agar browser memuat versi baru */
const VERSI_TEMA = 52;

/** Alamat Bootstrap 5.3 (CSS & JS) di CDN; versi cukup diganti di sini */
const BOOTSTRAP_CDN = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist';

/** Isi <head> bersama. $judul = judul tab browser, contoh "Daftar Unit" */
function kepalaHalaman(string $judul): string
{
    return '<meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>' . e($judul) . ' · Pengingat Deadline</title>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#5a171c">
    <link href="' . BOOTSTRAP_CDN . '/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="tema.css?v=' . VERSI_TEMA . '">';
}

/**
 * Menu samping (di HP menjadi bilah menu di atas).
 * @param string $aktif  'beranda', 'unit', 'penerima', 'riwayat', atau 'pengguna'
 * @param array  $angka  angka kecil di samping menu, contoh ['unit' => 12, 'penerima' => 4]
 */
function sidebarAplikasi(string $aktif, array $angka = []): string
{
    // Peran akun (lib/peran.php): selain Admin, menu ini hanya berisi akun sendiri ("Akun saya")
    $peran = function_exists('peranSaya') ? peranSaya() : 'admin';
    $menu = [
        'beranda'  => ['Beranda', 'dashboard.php?menu=beranda'],
        'unit'     => ['Daftar Unit', 'dashboard.php'],
        'penerima' => ['Penerima', 'dashboard.php?menu=penerima'],
        'riwayat'  => ['Riwayat Kirim', 'dashboard.php?menu=riwayat'],
        'pengguna' => [$peran === 'admin' ? 'User' : 'Akun saya', 'users.php'],
    ];
    if ($peran === 'admin') {
        $menu['pengaturan'] = ['Pengaturan', 'pengaturan.php'];   // hanya Admin (lihat pengaturan.php)
    }
    $html = '<aside class="side"><div class="side-isi">'
        . '<a class="brand" href="dashboard.php?menu=beranda">'
        . '<span class="brand-logo"><img src="logo-brk-syariah.webp" alt="BRK Syariah" width="160" height="33"></span>'
        . '<span class="brand-teks">Pengingat Deadline<small>Monitoring User Aplikasi Naskah Dinas</small></span></a>'
        . '<nav class="nav-side">';
    foreach ($menu as $kunci => [$label, $url]) {
        $html .= '<a href="' . $url . '"' . ($kunci === $aktif ? ' class="on" aria-current="page"' : '') . '>'
            . e($label) . (isset($angka[$kunci]) ? '<span>' . (int) $angka[$kunci] . '</span>' : '') . '</a>';
    }
    // Di HP menu bisa digeser ke samping: geser otomatis agar menu yang sedang dibuka terlihat
    $html .= '</nav><script>(function(){var n=document.currentScript.previousElementSibling,a=n.querySelector(\'a.on\');'
        . 'if(a&&a.offsetLeft+a.offsetWidth>n.clientWidth){n.scrollLeft=a.offsetLeft+a.offsetWidth-n.clientWidth+16;}})();</script>';
    return $html
        . '<div class="side-bawah"><b>' . e($_SESSION['username'] ?? 'admin') . '</b>'
        . (function_exists('labelPeran') && $peran !== '' ? '<span class="peran-saya">' . e(labelPeran($peran)) . '</span>' : '')
        . '<a class="btn-keluar" href="logout.php"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i> Keluar</a></div>'
        . '</div></aside>';
}

/** Nama aplikasi di atas kotak form halaman Login & Daftar */
function merekAuth(): string
{
    return '<div class="auth-merek">'
        . '<img src="logo-brk-syariah.webp" alt="BRK Syariah" width="180" height="37">'
        . '<div class="auth-judul">Pengingat Deadline<small>Monitoring User Aplikasi Naskah Dinas</small></div></div>';
}

/** Baris hak cipta di bawah halaman */
function kakiHalaman(): string
{
    return '<div class="kaki">&copy; ' . date('Y') . ' Aplikasi Pengingat Jadwal</div>';
}

/** Skrip Bootstrap, diletakkan sebelum </body> */
function skripBootstrap(): string
{
    return '<script src="' . BOOTSTRAP_CDN . '/js/bootstrap.bundle.min.js"></script>';
}
