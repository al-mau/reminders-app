<?php
/**
 * PENGATURAN ENVIRONMENT VARIABLE (menu "Pengaturan", hanya Akses Penuh)
 *
 * Token Fonnte/Telegram, SMTP, saluran pengingat (NOTIF_VIA), dan CRON_SECRET diisi langsung dari aplikasi.
 * Nilai di sini langsung berlaku dan mengalahkan .env / Vercel; tombol "Pakai .env" mengembalikan
 * ke nilai .env. Token & password disimpan terenkripsi. Logika penyimpanan: lib/setelan.php.
 * DB_* dan APP_KEY tetap di .env / Vercel. Setelah CRON_SECRET diganti, URL cron baru ditampilkan
 * sekali; kunci lama masih diterima 48 jam (CRON_MASA_PERALIHAN).
 */
require_once __DIR__ . '/lib/koneksi.php';
require_once __DIR__ . '/lib/session_handler.php';
require_once __DIR__ . '/lib/tampilan.php';
require_once __DIR__ . '/lib/peran.php';
require_once __DIR__ . '/lib/setelan.php';

if (empty($_SESSION['login'])) {
    header("Location: login.php");
    exit;
}
wajibAkunAktif();
header('Cache-Control: no-cache, no-store, must-revalidate');

// Halaman ini hanya untuk Akses Penuh; peran lain diarahkan ke Beranda
if (!boleh('atur_setelan')) {
    header("Location: dashboard.php?menu=beranda");
    exit;
}

$saya = (string) ($_SESSION['username'] ?? '');

/** URL pengingat otomatis untuk cron-job.org dengan kunci tertentu (folder aplikasi diambil dari alamat halaman ini) */
function urlCron(string $kunci): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $folder = rtrim(str_replace('\\', '/', dirname((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH))), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $folder . '/cron_wa_reminder.php?key=' . rawurlencode($kunci);
}

/** Tanggal & jam akhir masa peralihan kunci cron lama, contoh "02.12.2026 14:05" */
function akhirPeralihan(): string
{
    $lama = cronPeralihan();
    return $lama ? date('d.m.Y H:i', (int) $lama['sampai']) : '';
}

/** Simpan pesan notifikasi untuk ditampilkan setelah halaman dimuat ulang */
function flashSetelan(string $tipe, string $pesan): void
{
    $_SESSION['flash_setelan'][] = [$tipe, $pesan];
}

// ===================================================================
// AKSI: simpan / hapus satu pengaturan, lalu redirect (pola Post/Redirect/Get)
// ===================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        flashSetelan('danger', 'Sesi formulir kedaluwarsa, silakan ulangi.');
        header("Location: pengaturan.php");
        exit;
    }
    $aksi = $_POST['aksi'] ?? '';
if ($aksi === 'simpan_setelan' || $aksi === 'hapus_setelan') {
    $nama = (string) ($_POST['nama'] ?? '');
    if (!isset(SETELAN_APP[$nama])) {
        flashSetelan('danger', 'Pengaturan tidak dikenal.');
    } elseif ($aksi === 'hapus_setelan') {
        simpanSetelan($pdo, $nama, null, $saya);
        if ($nama === 'CRON_SECRET') {
            flashSetelan('warning', env('CRON_SECRET')
                ? 'CRON_SECRET kembali memakai nilai dari .env / Vercel. Pastikan URL di cron-job.org memakai kunci itu; kunci dari menu ini masih diterima sampai ' . akhirPeralihan() . '.'
                : 'CRON_SECRET di .env / Vercel belum diisi: setelah ' . akhirPeralihan() . ' pengingat otomatis akan ditolak. Isi lagi CRON_SECRET di menu ini atau di .env / Vercel.');
        } else {
            flashSetelan('warning', "$nama kembali memakai nilai dari .env / Vercel" . (env($nama) ? '.' : ' (di sana belum diisi).'));
        }
    } else {
        [$nilai, $error] = periksaSetelan($nama, $_POST['nilai'] ?? '');
        if ($error) {
            flashSetelan('danger', "$nama: $error");
        } else {
            try {
                simpanSetelan($pdo, $nama, $nilai, $saya);
                if ($nama === 'CRON_SECRET') {
                    // URL baru ditampilkan sekali saja (kunci tidak ditampilkan lagi setelah halaman ini)
                    $_SESSION['cron_url_baru'] = urlCron($nilai);
                    flashSetelan('success', 'CRON_SECRET disimpan dan langsung berlaku (tersimpan terenkripsi).'
                        . (akhirPeralihan() !== '' ? ' Kunci lama masih diterima sampai ' . akhirPeralihan() . '.' : ''));
                } else {
                    flashSetelan('success', "$nama disimpan dan langsung berlaku" . (SETELAN_APP[$nama]['rahasia'] ? ' (tersimpan terenkripsi).' : '.')
                        . ' Coba dengan tombol Kirim percobaan di menu Penerima.');
                }
            } catch (RuntimeException $e) {
                flashSetelan('danger', $e->getMessage());
            }
        }
    }
    header("Location: pengaturan.php");
    exit;
}

    header("Location: pengaturan.php");
    exit;
}

// ===================================================================
// DATA TAMPILAN
// ===================================================================
$setelanApp = setelanTersimpan();
$flash = $_SESSION['flash_setelan'] ?? [];
$cronUrlBaru = $_SESSION['cron_url_baru'] ?? '';
unset($_SESSION['flash_setelan'], $_SESSION['cron_url_baru']);
$cronAkhirPeralihan = akhirPeralihan();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <?= kepalaHalaman('Pengaturan'); ?>
</head>
<body class="app">

<?= sidebarAplikasi('pengaturan'); ?>

<main class="isi">
    <div class="kepala d-flex align-items-end justify-content-between gap-3 flex-wrap">
        <div>
            <h1>Pengaturan</h1>
            <div class="kepala-sub">Token WhatsApp &amp; Telegram, pengaturan email (SMTP), saluran pengingat, dan kunci pengingat otomatis · hanya untuk Akses Penuh</div>
        </div>
    </div>
    <?php foreach ($flash as [$tipe, $pesan]): ?>
        <div class="alert alert-<?= e($tipe); ?> alert-dismissible fade show" role="alert">
            <?= e($pesan); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endforeach; ?>
    <?php if ($cronUrlBaru !== ''): ?>
        <div class="alert alert-warning" role="alert">
            <div class="fw-semibold mb-1">Perbarui URL di cron-job.org</div>
            <div class="mb-2">Salin URL ini ke job pengingat di cron-job.org (Edit → URL). URL ini hanya ditampilkan sekali.
                <?php if ($cronAkhirPeralihan !== ''): ?>Sampai <b><?= e($cronAkhirPeralihan); ?></b> URL lama masih diterima, jadi pengingat otomatis tetap jalan.<?php endif; ?></div>
            <div class="input-group">
                <input type="text" class="form-control mono" id="cronUrlBaru" value="<?= e($cronUrlBaru); ?>" readonly onfocus="this.select()">
                <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('cronUrlBaru').value).then(() => { this.textContent = 'Tersalin'; })">Salin</button>
            </div>
            <div class="form-text">Versi XAMPP tidak perlu diubah: <span class="mono">kirim_pengingat.bat</span> otomatis memakai kunci baru.</div>
        </div>
    <?php endif; ?>

    <!-- Pengaturan Environment Variable: diisi dari aplikasi, mengalahkan .env / Vercel (lib/setelan.php) -->
    <section class="card" id="setelan">
        <div class="card-header d-flex justify-content-between align-items-baseline"><h2>Environment Variable
            <button type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline" data-bs-toggle="modal" data-bs-target="#modalBantuanSetelan"
                    title="Ringkasan variabel" aria-label="Ringkasan variabel"><i class="fa-regular fa-circle-question" aria-hidden="true"></i></button></h2><span><?= count($setelanApp); ?> dari <?= count(SETELAN_APP); ?> diisi di sini</span></div>
        <div class="table-responsive">
            <table class="tabel-a">
                <thead>
                    <tr>
                        <th>Variabel</th>
                        <th>Untuk</th>
                        <th>Nilai yang dipakai</th>
                        <th><span class="visually-hidden">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach (SETELAN_APP as $nama => $info): $isi = $setelanApp[$nama] ?? null; ?>
                    <tr>
                        <td data-label="Variabel"><span class="nama mono"><?= e($nama); ?></span><div class="form-text mt-0"><?= e($info['ket']); ?></div></td>
                        <td data-label="Untuk"><?= e($info['untuk']); ?></td>
                        <td data-label="Nilai yang dipakai">
                            <?php if ($isi && $isi['rusak']): ?>
                                <span class="teks-merah">Tidak bisa dibuka (APP_KEY / CRON_SECRET berubah), simpan ulang</span>
                            <?php elseif ($isi): ?>
                                <span class="mono text-nowrap"><?= e(tampilanSetelan($nama, (string) $isi['nilai'])); ?></span>
                                <div class="form-text mt-0">Dari menu ini · <?= e($isi['oleh'] ?: '-'); ?>, <?= e(date('d.m.Y H:i', strtotime((string) $isi['diubah']))); ?></div>
                            <?php elseif (env($nama) !== null && env($nama) !== ''): ?>
                                <span class="text-body-secondary">Dari .env / Vercel</span>
                            <?php elseif (in_array($nama, ['EMAIL_PENGIRIM', 'EMAIL_NAMA_PENGIRIM'], true)): ?>
                                <span class="text-body-secondary">Kosong (opsional)</span>
                            <?php else: ?>
                                <span class="teks-merah">Belum diisi</span>
                            <?php endif; ?>
                            <?php if ($nama === 'CRON_SECRET' && $cronAkhirPeralihan !== ''): ?>
                                <div class="form-text mt-0">Kunci lama masih diterima sampai <?= e($cronAkhirPeralihan); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="aksi">
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#modalSetelan<?= e($nama); ?>">Ubah</button>
                                <?php if ($isi): ?>
                                <form method="POST" action="pengaturan.php" onsubmit="return confirm(this.dataset.konfirmasi)"
                                      data-konfirmasi="Hapus <?= e($nama); ?> dari menu ini dan kembali memakai nilai dari .env / Vercel?">
                                    <?= csrf_field(); ?>
                                    <input type="hidden" name="aksi" value="hapus_setelan">
                                    <input type="hidden" name="nama" value="<?= e($nama); ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Pakai .env</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="catatan mb-2">
            Nilai di sini langsung berlaku tanpa mengubah file <code>.env</code> atau Redeploy, dan mengalahkan nilai di <code>.env</code> / Vercel.
            Token dan password disimpan terenkripsi dan tidak ditampilkan lagi. <code>DB_*</code> dan <code>APP_KEY</code> tetap diatur di <code>.env</code> / Vercel.
            Mengganti <code>CRON_SECRET</code> di sini tidak mengubah kunci enkripsi; kunci lama masih diterima 48 jam agar ada waktu memperbarui URL di cron-job.org.
        </p>
    </section>

    <?= kakiHalaman(); ?>
</main>

<!-- Popup ringkasan (tombol ? di judul Pengaturan Environment Variable) -->
<div class="modal fade" id="modalBantuanSetelan" tabindex="-1" aria-labelledby="judulBantuanSetelan" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="judulBantuanSetelan">Ringkasan Environment Variable</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-3 tabel-ringkas">
                        <thead class="d-none d-sm-table-header-group"><tr><th>Variabel</th><th>Didapat dari</th></tr></thead>
                        <tbody>
                        <?php foreach (SETELAN_APP as $nama => $info): ?>
                            <tr>
                                <?php // Di HP kedua sel bersusun (d-block) agar nama variabel tidak terpotong ?>
                                <td class="d-block d-sm-table-cell"><span class="mono"><?= e($nama); ?></span><div class="small text-body-secondary"><?= e($info['untuk']); ?></div></td>
                                <td class="d-block d-sm-table-cell"><?= e($info['sumber']); ?><div class="small text-body-secondary"><?= e($info['wajib']); ?></div></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="mb-2"><b>Setelah mengisi:</b> buka menu <b>Penerima</b>, lalu tekan <b>Kirim percobaan ke penerima aktif</b> di setiap saluran. Bila gagal, alasannya tampil di pesan merah atau di <b>Riwayat Kirim</b>.</p>
                <p class="mb-0 text-body-secondary">Token dan password bersifat rahasia; jangan dibagikan lewat chat. Aplikasi menyimpannya terenkripsi dan hanya menampilkan 4 karakter terakhir.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Mengerti</button>
            </div>
        </div>
    </div>
</div>
<?php // Popup "Ubah" untuk setiap Environment Variable (hanya Akses Penuh) ?>
<?php foreach (SETELAN_APP as $nama => $info): $isi = $setelanApp[$nama] ?? null; ?>
<div class="modal fade" id="modalSetelan<?= e($nama); ?>" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="pengaturan.php" autocomplete="off">
                <div class="modal-header">
                    <h5 class="modal-title">Ubah · <span class="mono"><?= e($nama); ?></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="simpan_setelan">
                    <input type="hidden" name="nama" value="<?= e($nama); ?>">
                    <?php if ($nama === 'NOTIF_VIA'): $aktif = explode(',', strtolower((string) setelan('NOTIF_VIA', 'wa'))); ?>
                        <div class="form-label">Saluran yang dipakai</div>
                        <?php foreach (['wa' => 'WhatsApp', 'telegram' => 'Telegram', 'email' => 'Email'] as $kode => $label): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="nilai[]" value="<?= $kode; ?>" id="via<?= $kode; ?>" <?= in_array($kode, array_map('trim', $aktif), true) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="via<?= $kode; ?>"><?= $label; ?></label>
                        </div>
                        <?php endforeach; ?>
                    <?php elseif ($nama === 'CRON_SECRET'): ?>
                        <label class="form-label" for="nilaiCRON_SECRET">Kunci baru</label>
                        <div class="input-group">
                            <input type="text" id="nilaiCRON_SECRET" name="nilai" class="form-control mono" maxlength="128" minlength="24" pattern="[A-Za-z0-9_\-]{24,128}"
                                   autocomplete="off" spellcheck="false" required placeholder="Klik Buat acak">
                            <button type="button" class="btn btn-outline-secondary" data-cron-acak>Buat acak</button>
                        </div>
                        <div class="form-text">24–128 huruf/angka. Berlaku langsung setelah disimpan; URL cron baru lalu ditampilkan untuk disalin ke cron-job.org. Kunci lama masih diterima 48 jam.</div>
                    <?php elseif ($info['rahasia']): ?>
                        <label class="form-label" for="nilai<?= e($nama); ?>">Nilai baru</label>
                        <div class="input-group">
                            <input type="password" id="nilai<?= e($nama); ?>" name="nilai" class="form-control mono" maxlength="255" autocomplete="new-password" required
                                   placeholder="<?= $isi ? 'Isi untuk mengganti nilai yang tersimpan' : 'Tempel nilainya di sini'; ?>">
                            <?= tombol_mata(); ?>
                        </div>
                    <?php else: ?>
                        <label class="form-label" for="nilai<?= e($nama); ?>">Nilai</label>
                        <input type="<?= $nama === 'SMTP_PORT' ? 'number' : 'text'; ?>" id="nilai<?= e($nama); ?>" name="nilai" class="form-control mono" maxlength="255" required
                               value="<?= e((string) setelan($nama, '')); ?>">
                    <?php endif; ?>
                    <?php if ($nama !== 'CRON_SECRET'): ?><div class="form-text"><?= e($info['ket']); ?>. Berlaku langsung setelah disimpan.</div><?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?= skripBootstrap(); ?>
<?= skrip_mata(); ?>
<script>
// Tombol "Buat acak" CRON_SECRET: 40 karakter huruf & angka dari generator acak browser
document.querySelectorAll('[data-cron-acak]').forEach((tombol) => tombol.addEventListener('click', () => {
    const huruf = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    const acak = crypto.getRandomValues(new Uint32Array(40));
    tombol.previousElementSibling.value = Array.from(acak, (n) => huruf[n % huruf.length]).join('');
}));
</script>
</body>
</html>
