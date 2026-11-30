<?php
/**
 * DASHBOARD (halaman utama setelah login)
 *
 * Susunan file ini:
 *  1. AKSI             -> proses tombol/form (tambah, edit, hapus unit, kirim WA manual,
 *                         tandai selesai, lampiran, penerima WA). Semua lewat POST + CSRF,
 *                         dan dicek hak aksesnya per peran (lib/peran.php).
 *  2. DATA TAMPILAN    -> statistik (tab status), pencarian/filter/halaman tabel, lampiran,
 *                         penerima, riwayat kirim, pengingat otomatis terakhir
 *  3. HTML             -> sidebar (lib/tampilan.php) + satu menu sesuai ?menu=:
 *                         Daftar Unit (bawaan), Penerima, Riwayat Kirim; popup tambah/edit/lampiran
 *  4. JavaScript       -> upload lampiran per potongan + progress bar
 */
require_once __DIR__ . '/lib/koneksi.php';
require_once __DIR__ . '/lib/session_handler.php';
require_once __DIR__ . '/lib/fonnte.php';
require_once __DIR__ . '/lib/tampilan.php';
require_once __DIR__ . '/lib/peran.php';
require_once __DIR__ . '/lib/onedrive.php';

// Cek status login: belum login -> lempar ke halaman login
if (empty($_SESSION['login'])) {
    header("Location: login.php");
    exit;
}
wajibAkunAktif(); // akun sudah dihapus Admin -> keluar

// Jangan simpan halaman di cache browser (data harus selalu terbaru)
header('Cache-Control: no-cache, no-store, must-revalidate');

pastikanTabelTambahan($pdo); // buat tabel tambahan jika belum ada (lihat lib/skema.php)

/** Label unit untuk pesan notifikasi, contoh: "01 adrian group" */
function labelUnit(PDO $pdo, int $id): string
{
    $stmt = $pdo->prepare("SELECT kode_unit, nama_unit FROM deadline WHERE id = ?");
    $stmt->execute([$id]);
    $u = $stmt->fetch();
    return $u ? "{$u['kode_unit']} {$u['nama_unit']}" : "#$id";
}

/** Balasan JSON untuk permintaan dari JavaScript (upload lampiran berpotongan) */
function jsonKeluar(array $data, int $kode = 200): void
{
    http_response_code($kode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/** Tanggal pendek bahasa Indonesia untuk tabel, contoh: "2026-10-05" -> "05 Okt 2026" (tanpa tahun: "05 Okt") */
function tglPendek(string $tanggal, bool $tahun = true): string
{
    static $bulan = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $t = strtotime($tanggal);
    return date('d', $t) . ' ' . $bulan[(int) date('n', $t)] . ($tahun ? ' ' . date('Y', $t) : '');
}

/** Gabung daftar kata: ['A'] -> "A", ['A', 'B'] -> "A dan B", ['A', 'B', 'C'] -> "A, B, dan C" */
function gabungKata(array $kata): string
{
    $akhir = array_pop($kata);
    if (!$kata) {
        return (string) $akhir;
    }
    return implode(', ', $kata) . (count($kata) > 1 ? ',' : '') . ' dan ' . $akhir;
}

/** Teks yang aman dipotong ke baris baru hanya setelah "/" atau sebelum "@" (nomor surat, email) */
function bolehPatah(string $teks): string
{
    return str_replace(['/', '@'], ['/<wbr>', '<wbr>@'], e($teks));
}

/** No HP tersimpan 628xxx -> ditampilkan 08xxx */
function nomorHpTampil(?string $nomor): string
{
    $nomor = (string) $nomor;
    return substr($nomor, 0, 2) === '62' ? '0' . substr($nomor, 2) : $nomor;
}

/** No HP untuk kolom isian berawalan +62: 628xxx -> 8xxx */
function nomorHpForm(?string $nomor): string
{
    $nomor = (string) $nomor;
    return substr($nomor, 0, 2) === '62' ? substr($nomor, 2) : $nomor;
}

/** Email untuk kolom isian berakhiran @gmail.com: nama@gmail.com -> nama */
function emailTampil(?string $email): string
{
    $email = (string) $email;
    return strtolower(substr($email, -10)) === '@gmail.com' ? substr($email, 0, -10) : $email;
}

/**
 * Tombol pindah halaman: [‹ Sebelumnya] [2 / 5] [Berikutnya ›].
 * Parameter lain di URL (pencarian, tanggal, halaman tabel lain) tetap dipertahankan.
 * Tidak tampil jika hanya ada 1 halaman.
 */
function tombolHalaman(int $hal, int $jumlah, string $param, string $jangkar): string
{
    if ($jumlah <= 1) {
        return '';
    }
    $url = static function (int $ke) use ($param, $jangkar): string {
        $q = array_filter(array_merge($_GET, [$param => $ke]), static fn($v) => $v !== '' && $v !== null);
        unset($q['status']);
        return 'dashboard.php?' . e(http_build_query($q)) . '#' . $jangkar;
    };
    $sebelum = $hal > 1
        ? '<a class="btn btn-outline-secondary btn-sm" href="' . $url($hal - 1) . '">&lsaquo; Sebelumnya</a>'
        : '<span class="btn btn-outline-secondary btn-sm disabled">&lsaquo; Sebelumnya</span>';
    $sesudah = $hal < $jumlah
        ? '<a class="btn btn-outline-secondary btn-sm" href="' . $url($hal + 1) . '">Berikutnya &rsaquo;</a>'
        : '<span class="btn btn-outline-secondary btn-sm disabled">Berikutnya &rsaquo;</span>';
    return '<div class="halaman d-flex align-items-center gap-2">' . $sebelum . '<span class="mono">' . $hal . ' / ' . $jumlah . '</span>' . $sesudah . '</div>';
}

/** Pecah kolom ringkasan riwayat menjadi daftar unit "(kode) nama" (satu unit per baris) */
function daftarUnitRiwayat(string $ringkasan): array
{
    $ringkasan = trim($ringkasan);
    if ($ringkasan === '' || $ringkasan === '-') {
        return ['-'];
    }
    return array_values(array_filter(array_map('trim', explode("\n", $ringkasan)), 'strlen'));
}

/**
 * Alamat kembali setelah aksi POST: halaman menu yang sama, dengan pencarian / filter / halaman
 * tabel yang sedang dibuka (diambil dari halaman asal form). Pesan & popup lama dibuang.
 * @param string $menu   'unit', 'penerima', atau 'riwayat'
 * @param array  $tambah parameter tambahan, contoh ['status' => 'success_add'] atau ['lampiran' => 5]
 */
function kembaliKe(string $menu, array $tambah = [], string $jangkar = ''): string
{
    $q = [];
    $asal = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($asal !== '' && basename((string) parse_url($asal, PHP_URL_PATH)) === 'dashboard.php') {
        parse_str((string) parse_url($asal, PHP_URL_QUERY), $q);
        if (($q['menu'] ?? 'unit') !== $menu) {
            $q = []; // dari menu lain: jangan bawa filter menu tersebut
        }
        $q = array_intersect_key($q, array_flip(['filter', 'search', 'dari', 'sampai', 'hal', 'cari_wa', 'status_wa', 'tgl_wa', 'hal_wa']));
        $q = array_filter($q, static fn($v) => is_string($v) && $v !== '');
    }
    $q = ($menu === 'unit' ? [] : ['menu' => $menu]) + $q + $tambah;
    return 'dashboard.php' . ($q ? '?' . http_build_query($q) : '') . ($jangkar !== '' ? '#' . $jangkar : '');
}

/** Arahkan browser ke alamat kembaliKe() lalu hentikan skrip (dipakai setelah setiap aksi POST) */
function kembali(string $menu, array $tambah = [], string $jangkar = ''): void
{
    header('Location: ' . kembaliKe($menu, $tambah, $jangkar));
    exit;
}

/**
 * Penerima yang dicentang di popup kirim manual, per saluran yang dipilih (name="penerima_wa[]" dst, berisi id).
 * Id dicocokkan dengan penerima aktif di database. Saluran tanpa penerima di menu Penerima (memakai cadangan
 * WA_TARGET / TELEGRAM_CHAT_ID / EMAIL_TARGET) tidak dibatasi.
 * @return array|string pilihan untuk kirimWhatsApp(), atau pesan kesalahan
 */
function pilihanPenerimaDariPost(PDO $pdo, array $via)
{
    $nama   = ['wa' => 'WhatsApp', 'telegram' => 'Telegram', 'email' => 'Email'];
    $aktif  = penerimaAktifPerSaluran($pdo);   // lib/fonnte.php
    $pilihan = [];
    foreach ($via as $saluran) {
        if (!$aktif[$saluran]) {
            continue;
        }
        $id = array_map('intval', (array) ($_POST['penerima_' . $saluran] ?? []));
        $pilihan[$saluran] = array_values(array_map(static fn($p) => (string) $p['nilai'],
            array_filter($aktif[$saluran], static fn($p) => in_array((int) $p['id'], $id, true))));
        if (!$pilihan[$saluran]) {
            return 'Pilih minimal satu penerima ' . $nama[$saluran] . '.';
        }
    }
    return $pilihan;
}

/**
 * Bagian "Kirim lewat" di popup kirim manual: centang saluran, dan di bawah setiap saluran yang dicentang
 * daftar penerima aktifnya (awalnya semua tercentang). $awalan membedakan id antar popup.
 */
function blokKirimLewat(string $awalan, array $centang, array $siap, array $penerima): string
{
    $nama = ['wa' => 'WhatsApp', 'telegram' => 'Telegram', 'email' => 'Email'];
    $html = '';
    foreach ($nama as $kode => $label) {
        $bisa = in_array($kode, $siap, true);
        $on   = $bisa && in_array($kode, $centang, true);
        $html .= '<div class="mb-2" data-saluran><div class="form-check">'
            . '<input class="form-check-input" type="checkbox" name="via[]" value="' . $kode . '" id="' . $awalan . 'Via_' . $kode . '" data-saluran-cek'
            . ($bisa ? ($on ? ' checked' : '') : ' disabled') . '>'
            . '<label class="form-check-label" for="' . $awalan . 'Via_' . $kode . '">' . $label
            . ($bisa ? '' : ' <small class="redup">(belum diatur)</small>') . '</label></div>';
        if ($bisa && !empty($penerima[$kode])) {
            $html .= '<div class="pilih-penerima" data-saluran-penerima' . ($on ? '' : ' hidden') . '>';
            foreach ($penerima[$kode] as $p) {
                $id = $awalan . 'P_' . $kode . '_' . (int) $p['id'];
                $html .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="penerima_' . $kode . '[]" value="'
                    . (int) $p['id'] . '" id="' . $id . '" checked><label class="form-check-label" for="' . $id . '">' . e($p['nama'])
                    . ' <small class="redup">' . e($p['nilai']) . '</small></label></div>';
            }
            $html .= '</div>';
        } elseif ($bisa) {
            $html .= '<div class="pilih-penerima"><small class="redup">Belum ada penerima di menu Penerima; memakai penerima cadangan dari pengaturan.</small></div>';
        }
        $html .= '</div>';
    }
    return $html;
}

/** Menu halaman asal form (dari alamat halaman sebelumnya), untuk aksi yang bisa datang dari menu mana saja */
function menuAsal(): string
{
    parse_str((string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_QUERY), $q);
    return in_array($q['menu'] ?? '', ['penerima', 'riwayat'], true) ? $q['menu'] : 'unit';
}

/** Simpan pesan notifikasi (hijau/merah) untuk ditampilkan setelah halaman dimuat ulang */
function flash(string $tipe, string $pesan): void
{
    $_SESSION['flash'][] = [$tipe, $pesan];
}

// ===================================================================
// AKSI (semua perubahan data wajib POST + token CSRF)
// ===================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Upload melebihi post_max_size -> PHP mengosongkan $_POST
    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('danger', 'Ukuran upload terlalu besar. Maksimal ' . formatUkuran(LAMPIRAN_MAKS_BYTE) . ' per file.');
        kembali('unit');
    }

    $ajax = !empty($_POST['ajax']);

    if (!csrf_valid()) {
        if ($ajax) {
            jsonKeluar(['ok' => false, 'pesan' => 'Sesi formulir kedaluwarsa, muat ulang halaman.'], 403);
        }
        kembali(menuAsal(), ['status' => 'csrf']);
    }

    $aksi = $_POST['aksi'] ?? '';

    // --- HAK AKSES per aksi (lihat lib/peran.php). Aksi yang tidak terdaftar hanya untuk Admin. ---
    $hakAksi = [
        'simpan' => 'kelola_unit', 'update' => 'kelola_unit', 'kirim_wa' => 'kelola_unit', 'kirim_jatuh_tempo' => 'kelola_unit',
        'tandai_selesai' => 'kelola_unit', 'batal_selesai' => 'kelola_unit', 'upload_lampiran' => 'kelola_unit',
        'lampiran_mulai' => 'kelola_unit', 'lampiran_bagian' => 'kelola_unit', 'lampiran_selesai' => 'kelola_unit',
        'hapus' => 'hapus_data', 'hapus_lampiran' => 'hapus_data',
        'tambah_penerima' => 'kelola_penerima', 'edit_penerima' => 'kelola_penerima', 'toggle_penerima' => 'kelola_penerima',
        'hapus_penerima' => 'kelola_penerima', 'tambah_telegram' => 'kelola_penerima', 'ubah_nama_telegram' => 'kelola_penerima',
        'toggle_telegram' => 'kelola_penerima', 'hapus_telegram' => 'kelola_penerima', 'cari_telegram' => 'kelola_penerima',
        'tambah_email' => 'kelola_penerima', 'edit_email' => 'kelola_penerima', 'toggle_email' => 'kelola_penerima',
        'hapus_email' => 'kelola_penerima', 'uji_email' => 'kelola_penerima', 'uji_wa' => 'kelola_penerima', 'uji_telegram' => 'kelola_penerima',
        'onedrive_mulai' => 'kelola_penerima', 'onedrive_cek' => 'kelola_penerima', 'onedrive_putuskan' => 'kelola_penerima',
        'arsip_tg_simpan' => 'kelola_penerima', 'arsip_tg_hapus' => 'kelola_penerima', 'arsip_tg_uji' => 'kelola_penerima', 'arsip_tg_cari' => 'kelola_penerima',
        'folder_manual_simpan' => 'kelola_penerima', 'folder_manual_hapus' => 'kelola_penerima',
        'onedrive_sinkron' => 'kelola_penerima', 'arsip_email_simpan' => 'kelola_penerima', 'arsip_email_hapus' => 'kelola_penerima', 'arsip_email_uji' => 'kelola_penerima', 'onedrive_folder' => 'kelola_penerima', 'onedrive_folder_hapus' => 'kelola_penerima',
    ];
    if (!boleh($hakAksi[$aksi] ?? 'kelola_pengguna')) {
        $pesanTolak = 'Akun Anda (' . labelPeran(peranSaya()) . ') tidak punya izin untuk melakukan aksi ini.';
        if ($ajax) {
            jsonKeluar(['ok' => false, 'pesan' => $pesanTolak], 403);
        }
        flash('danger', $pesanTolak);
        kembali(menuAsal());
    }

    // --- UPLOAD LAMPIRAN BERPOTONGAN (dipanggil JavaScript) ---
    if (in_array($aksi, ['lampiran_mulai', 'lampiran_bagian', 'lampiran_selesai'], true)) {
        try {
            if ($aksi === 'lampiran_mulai') {
                $id = mulaiLampiran($pdo, (int) ($_POST['deadline_id'] ?? 0), (string) ($_POST['nama'] ?? ''),
                    (int) ($_POST['ukuran'] ?? 0), $_SESSION['username'] ?? null);
                jsonKeluar(['ok' => true, 'id' => $id, 'ukuran_bagian' => LAMPIRAN_BAGIAN_BYTE]);
            }
            if ($aksi === 'lampiran_bagian') {
                simpanBagianLampiran($pdo, (int) ($_POST['id'] ?? 0), (int) ($_POST['urutan'] ?? -1), $_FILES['bagian'] ?? []);
                jsonKeluar(['ok' => true]);
            }
            selesaikanLampiran($pdo, (int) ($_POST['id'] ?? 0));
            // Salin ke OneDrive (bila terhubung); kegagalan tidak membatalkan upload ke aplikasi
            $od = onedriveSalinBaru($pdo, [(int) ($_POST['id'] ?? 0)]);
            if ($od && $od['gagal']) {
                flash('warning', 'Lampiran tersimpan di aplikasi, tetapi belum masuk arsip (dicoba lagi otomatis): ' . $od['alasan']);
            }
            jsonKeluar(['ok' => true, 'onedrive' => $od]);
        } catch (InvalidArgumentException $e) {
            jsonKeluar(['ok' => false, 'pesan' => $e->getMessage()], 422);
        }
    }

    // --- 1. TAMBAH / 2. EDIT DATA ---
    if ($aksi === 'simpan' || $aksi === 'update') {
        $id            = (int) ($_POST['id'] ?? 0);
        $kode_unit     = trim($_POST['kode_unit'] ?? '');
        $nama_unit     = trim($_POST['nama_unit'] ?? '');
        $tanggal_awal  = $_POST['tanggal_awal'] ?? '';
        $tanggal_akhir = $_POST['tanggal_akhir'] ?? '';
        // Nomor surat (opsional) -> ditulis di pesan pengingat sebagai "Berdasarkan Nomor Surat"
        $no_surat      = trim($_POST['no_surat'] ?? '');
        // Kontak penanggung jawab unit (opsional)
        $keterangan       = trim($_POST['keterangan'] ?? '');
        // Form hanya meminta bagian depan email; tanpa "@" dianggap akun Gmail
        $email         = lengkapiEmail((string) ($_POST['email'] ?? ''));
        $no_hp         = trim($_POST['no_hp'] ?? '');
        // Form sudah menampilkan +62, jadi nomor boleh diketik mulai dari 8
        if (substr(preg_replace('/\D/', '', $no_hp), 0, 1) === '8') {
            $no_hp = '0' . $no_hp;
        }

        $salahKontak = null;
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150)) {
            $salahKontak = 'Format email tidak valid (contoh: nama@gmail.com).';
        } elseif ($no_hp !== '') {
            [$no_hp, $salahNomor] = periksaNomorWaBaru($no_hp);
            if ($salahNomor) {
                $salahKontak = str_replace('Nomor WA', 'No HP', $salahNomor);
            }
        }
        if ($salahKontak === null && mb_strlen($keterangan) > 100) {
            $salahKontak = 'Keterangan maksimal 100 karakter.';
        }
        if ($salahKontak === null && mb_strlen($no_surat) > 100) {
            $salahKontak = 'No. surat maksimal 100 karakter.';
        }
        if ($salahKontak !== null) {
            if ($ajax) {
                jsonKeluar(['ok' => false, 'pesan' => $salahKontak], 422);
            }
            flash('danger', $salahKontak);
            kembali('unit');
        }
        $no_surat = $no_surat === '' ? null : $no_surat;
        $keterangan = $keterangan === '' ? null : $keterangan;
        $email   = $email === '' ? null : $email;
        $no_hp   = $no_hp === '' ? null : $no_hp;

        if ($kode_unit === '' || $nama_unit === '' || !tanggal_valid($tanggal_awal) || !tanggal_valid($tanggal_akhir)) {
            if ($ajax) {
                jsonKeluar(['ok' => false, 'pesan' => 'Data tidak valid. Pastikan semua kolom terisi dengan benar.'], 422);
            }
            kembali('unit', ['status' => 'invalid']);
        }
        if ($tanggal_akhir < $tanggal_awal) {
            if ($ajax) {
                jsonKeluar(['ok' => false, 'pesan' => 'Tanggal akhir tidak boleh lebih awal dari tanggal awal.'], 422);
            }
            kembali('unit', ['status' => 'invalid_tanggal']);
        }

        if ($aksi === 'simpan') {
            $stmt = $pdo->prepare("INSERT INTO deadline (kode_unit, nama_unit, no_surat, keterangan, email, no_hp, tanggal_awal, tanggal_akhir, pengingat) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')");
            $stmt->execute([$kode_unit, $nama_unit, $no_surat, $keterangan, $email, $no_hp, $tanggal_awal, $tanggal_akhir]);
            $idBaru = (int) $pdo->lastInsertId();

            // Dari JavaScript: lampiran diunggah per potongan setelah unit dibuat
            if ($ajax) {
                jsonKeluar(['ok' => true, 'id' => $idBaru]);
            }

            $files = daftarFileUpload('lampiran');
            if ($files) {
                $hasil = simpanLampiran($pdo, $idBaru, $files, $_SESSION['username'] ?? null);
                foreach ($hasil['gagal'] as $pesan) {
                    flash('warning', 'Lampiran tidak disimpan — ' . $pesan);
                }
                $od = onedriveSalinBaru($pdo, $hasil['id']);
                if ($od && $od['gagal']) {
                    flash('warning', 'Lampiran belum masuk arsip (dicoba lagi otomatis): ' . $od['alasan']);
                }
            }
            kembali('unit', ['status' => 'success_add']);
        } else {
            // Jika tanggal akhir diubah (deadline diperpanjang), reset status pengingat & status selesai
            // agar cron kembali mengingatkan menjelang deadline yang baru.
            // tanggal_akhir diisi paling akhir: MySQL memproses SET berurutan, jadi IF() di atasnya
            // masih membandingkan dengan tanggal akhir yang lama.
            $stmt = $pdo->prepare(
                "UPDATE deadline
                 SET kode_unit = ?, nama_unit = ?, no_surat = ?, keterangan = ?, email = ?, no_hp = ?, tanggal_awal = ?,
                     pengingat = IF(tanggal_akhir <> ?, 'pending', pengingat),
                     terakhir_dikirim = IF(tanggal_akhir <> ?, NULL, terakhir_dikirim),
                     selesai_oleh = IF(tanggal_akhir <> ?, NULL, selesai_oleh),
                     selesai_tanggal = IF(tanggal_akhir <> ?, NULL, selesai_tanggal),
                     tanggal_akhir = ?
                 WHERE id = ?"
            );
            $stmt->execute([$kode_unit, $nama_unit, $no_surat, $keterangan, $email, $no_hp, $tanggal_awal, $tanggal_akhir, $tanggal_akhir, $tanggal_akhir, $tanggal_akhir, $tanggal_akhir, $id]);
            kembali('unit', ['status' => 'success_update']);
        }
    }

    // --- 3. HAPUS DATA ---
    if ($aksi === 'hapus') {
        $id = (int) ($_POST['id'] ?? 0);
        hapusLampiranUnit($pdo, $id);
        $pdo->prepare("DELETE FROM deadline WHERE id = ?")->execute([$id]);
        kembali('unit', ['status' => 'success_delete']);
    }

    // --- 4. KIRIM WA MANUAL ---
    if ($aksi === 'kirim_wa') {
        $stmt = $pdo->prepare("SELECT * FROM deadline WHERE id = ?");
        $stmt->execute([(int) ($_POST['id'] ?? 0)]);
        $data_wa = $stmt->fetch();

        if (!$data_wa) {
            kembali('unit', ['status' => 'not_found']);
        }

        $pesan  = "*NOTIFIKASI PENGINGAT DEADLINE*\n\n";
        $pesan .= "Halo Admin, berikut detail unit:\n\n";
        $pesan .= detailUnitPesan($data_wa) . "\n";   // isi sama dengan pesan otomatis (lib/fonnte.php)
        // Kalimat penutup sama dengan pesan otomatis (cron_wa_reminder.php)
        $pesan .= "Mohon segera update kembali usernya sebelum tanggal " . date('d-m-Y', strtotime($data_wa['tanggal_akhir']));

        $label = '(' . $data_wa['kode_unit'] . ') ' . $data_wa['nama_unit'];
        // Saluran dicentang di popup "Kirim pengingat sekarang" (boleh lebih dari satu);
        // hanya saluran yang pengaturannya sudah lengkap yang dipakai
        $via = array_values(array_intersect(saluranSiap(), (array) ($_POST['via'] ?? [])));
        if (!$via) {
            flash('warning', 'Pilih minimal satu saluran pengiriman yang sudah diatur.');
            kembali('unit');
        }

        $pilihan = pilihanPenerimaDariPost($pdo, $via);
        if (is_string($pilihan)) {
            flash('warning', $pilihan);
            kembali('unit');
        }

        // Kirim manual tidak mengubah status pengingat unit (pengingat otomatis tetap berjalan sesuai jadwal)
        $hasil = kirimWhatsApp($pesan, 'manual', $label, $via, $pilihan);
        if (!$hasil['ok']) {
            $_SESSION['flash_wa_error'] = $hasil['pesan'];
        } else {
            flash('success', $hasil['pesan'] . '.');
        }
        kembali('unit', ['status' => $hasil['ok'] ? 'wa_sent' : 'wa_failed']);
    }

    // --- 4a. KIRIM PENGINGAT JATUH TEMPO: unit yang dicentang dari jangka pengingat otomatis
    // (tenggat hari ini & besok, belum selesai) dalam 1 pesan, isi sama dengan pesan otomatis jam 07.00.
    // Sama seperti kirim manual per unit: status pengingat unit tidak diubah (pengingat otomatis tetap berjalan).
    if ($aksi === 'kirim_jatuh_tempo') {
        $asal = ($_POST['asal'] ?? '') === 'beranda' ? 'beranda' : 'unit';
        $rows = unitJatuhTempo($pdo, false);   // lib/fonnte.php; termasuk yang sudah terkirim otomatis hari ini
        if (!$rows) {
            flash('info', 'Tidak ada unit yang jatuh tempo hari ini atau besok.');
            kembali($asal);
        }
        // Hanya unit yang dicentang di popup; id dari form dicocokkan lagi dengan daftar jatuh tempo di server
        $dipilih = array_map('intval', (array) ($_POST['unit'] ?? []));
        $rows    = array_values(array_filter($rows, static fn($r) => in_array((int) $r['id'], $dipilih, true)));
        if (!$rows) {
            flash('warning', 'Pilih minimal satu unit yang akan diingatkan.');
            kembali($asal);
        }
        $via = array_values(array_intersect(saluranSiap(), (array) ($_POST['via'] ?? [])));
        if (!$via) {
            flash('warning', 'Pilih minimal satu saluran pengiriman yang sudah diatur.');
            kembali($asal);
        }
        $pilihan = pilihanPenerimaDariPost($pdo, $via);
        if (is_string($pilihan)) {
            flash('warning', $pilihan);
            kembali($asal);
        }
        $hasil = kirimWhatsApp(pesanPengingatGabungan($rows), 'manual', ringkasanUnit($rows), $via, $pilihan);
        if ($hasil['ok']) {
            flash('success', 'Pengingat ' . count($rows) . ' unit jatuh tempo terkirim. ' . $hasil['pesan'] . '.');
        } else {
            flash('danger', 'Pengingat jatuh tempo gagal dikirim: ' . $hasil['pesan']);
        }
        kembali($asal);
    }

    // --- 4b. TANDAI SELESAI / BATALKAN ---
    // Unit selesai = user unit sudah di-update. Pengingat otomatis berhenti dan unit tidak
    // dihitung sebagai Terlewat. Dicatat siapa yang menandai dan kapan.
    if ($aksi === 'tandai_selesai' || $aksi === 'batal_selesai') {
        $id    = (int) ($_POST['id'] ?? 0);
        $label = labelUnit($pdo, $id);
        if ($aksi === 'tandai_selesai') {
            $oleh = potong((string) ($_SESSION['username'] ?? 'admin'), 100);
            $pdo->prepare("UPDATE deadline SET selesai_tanggal = ?, selesai_oleh = ? WHERE id = ? AND selesai_tanggal IS NULL")
                ->execute([date('Y-m-d H:i:s'), $oleh, $id]);
            flash('success', "Unit $label ditandai selesai. Pengingat otomatis untuk unit ini dihentikan.");
        } else {
            $pdo->prepare("UPDATE deadline SET selesai_tanggal = NULL, selesai_oleh = NULL WHERE id = ?")->execute([$id]);
            flash('info', "Status selesai unit $label dibatalkan.");
        }
        kembali('unit');
    }

    // --- 5. UPLOAD LAMPIRAN KE UNIT YANG SUDAH ADA ---
    if ($aksi === 'upload_lampiran') {
        $deadlineId = (int) ($_POST['deadline_id'] ?? 0);
        $cek = $pdo->prepare("SELECT 1 FROM deadline WHERE id = ?");
        $cek->execute([$deadlineId]);

        if (!$cek->fetchColumn()) {
            kembali('unit', ['status' => 'not_found']);
        }

        $files = daftarFileUpload('lampiran');
        if (!$files) {
            flash('warning', 'Pilih file yang akan diunggah terlebih dahulu.');
        } else {
            $hasil = simpanLampiran($pdo, $deadlineId, $files, $_SESSION['username'] ?? null);
            $od = onedriveSalinBaru($pdo, $hasil['id']);
            if ($hasil['berhasil'] > 0) {
                flash('success', $hasil['berhasil'] . ' lampiran berhasil diunggah' . ($od && $od['ok'] ? ' dan ' . labelArsip(onedriveMode($pdo)) : '') . '.');
            }
            if ($od && $od['gagal']) {
                flash('warning', 'Lampiran belum masuk arsip (dicoba lagi otomatis): ' . $od['alasan']);
            }
            foreach ($hasil['gagal'] as $pesan) {
                flash('danger', 'Lampiran gagal — ' . $pesan);
            }
        }
        kembali('unit', ['lampiran' => $deadlineId]);
    }

    // --- 6. HAPUS LAMPIRAN ---
    if ($aksi === 'hapus_lampiran') {
        $stmt = $pdo->prepare("SELECT deadline_id, nama_file FROM lampiran WHERE id = ?");
        $stmt->execute([(int) ($_POST['id'] ?? 0)]);
        $lamp = $stmt->fetch() ?: ['deadline_id' => 0, 'nama_file' => '?'];
        $deadlineId = (int) $lamp['deadline_id'];

        hapusLampiranLengkap($pdo, (int) ($_POST['id'] ?? 0));
        flash('warning', 'Lampiran dihapus.');
        kembali('unit', $deadlineId ? ['lampiran' => $deadlineId] : []);
    }

    // --- 7. KELOLA PENERIMA WA ---
    if ($aksi === 'tambah_penerima') {
        $nama  = trim((string) ($_POST['nama'] ?? ''));
        [$nomor, $salahNomor] = periksaNomorWaBaru((string) ($_POST['nomor'] ?? ''));

        if ($nama === '' || $salahNomor) {
            flash('danger', $nama === '' ? 'Nama penerima wajib diisi.' : $salahNomor);
        } else {
            try {
                $cek = $pdo->prepare("SELECT nama, aktif FROM wa_penerima WHERE nomor = ?");
                $cek->execute([$nomor]);
                $ada = $cek->fetch();

                if ($ada) {
                    flash('warning', "Nomor $nomor sudah terdaftar atas nama \"{$ada['nama']}\" (status: "
                        . ((int) $ada['aktif'] === 1 ? 'aktif' : 'nonaktif — klik tombol ▶ untuk mengaktifkan') . ').');
                } else {
                    $pdo->prepare("INSERT INTO wa_penerima (nama, nomor, dibuat_tanggal) VALUES (?, ?, ?)")
                        ->execute([potong($nama, 100), $nomor, date('Y-m-d H:i:s')]);
                    flash('success', "Nomor $nomor ($nama) ditambahkan sebagai penerima WA.");
                }
            } catch (PDOException $e) {
                // Tampilkan penyebab asli agar mudah ditelusuri (hanya terlihat oleh admin yang login)
                error_log('Tambah penerima WA gagal: ' . $e->getMessage());
                flash('danger', 'Gagal menyimpan nomor: ' . $e->getMessage());
            }
        }
        kembali('penerima', [], 'penerima');
    }

    // Edit penerima WA: nama dan nomor (misalnya user mengganti nomor HP)
    if ($aksi === 'edit_penerima') {
        $pid   = (int) ($_POST['id'] ?? 0);
        $nama  = trim((string) ($_POST['nama'] ?? ''));
        [$nomor, $salahNomor] = periksaNomorWaBaru((string) ($_POST['nomor'] ?? ''));

        if ($nama === '' || $salahNomor) {
            flash('danger', $nama === '' ? 'Nama penerima wajib diisi.' : $salahNomor);
        } else {
            $cek = $pdo->prepare("SELECT nama FROM wa_penerima WHERE nomor = ? AND id <> ?");
            $cek->execute([$nomor, $pid]);
            $ada = $cek->fetchColumn();
            if ($ada !== false) {
                flash('warning', "Nomor $nomor sudah terdaftar atas nama \"$ada\".");
            } else {
                $nama = potong($nama, 100);
                $pdo->prepare("UPDATE wa_penerima SET nama = ?, nomor = ? WHERE id = ?")->execute([$nama, $nomor, $pid]);
                flash('success', "Penerima \"$nama\" disimpan dengan nomor +$nomor.");
            }
        }
        kembali('penerima', [], 'penerima');
    }

    // Edit nama penerima Telegram (chat id tidak berubah)
    if ($aksi === 'ubah_nama_telegram') {
        $nama  = trim((string) ($_POST['nama'] ?? ''));
        if ($nama === '') {
            flash('danger', 'Nama penerima tidak boleh kosong.');
        } else {
            $nama = potong($nama, 100);
            $pdo->prepare("UPDATE telegram_penerima SET nama = ? WHERE id = ?")->execute([$nama, (int) ($_POST['id'] ?? 0)]);
            flash('success', "Nama penerima diubah menjadi \"$nama\".");
        }
        kembali('penerima', [], 'telegram');
    }

    // Aktif/nonaktifkan atau hapus penerima WhatsApp / Telegram / Email (satu pola untuk ketiga saluran)
    $salurPenerima = [
        'penerima' => ['wa_penerima', 'penerima', 'Nomor penerima dihapus.'],
        'telegram' => ['telegram_penerima', 'telegram', 'Chat Telegram penerima dihapus.'],
        'email'    => ['email_penerima', 'email', 'Email penerima dihapus.'],
    ];
    if (preg_match('/^(toggle|hapus)_(penerima|telegram|email)$/', $aksi, $m)) {
        [$tabel, $jangkar, $pesanHapus] = $salurPenerima[$m[2]];
        $pid = (int) ($_POST['id'] ?? 0);
        if ($m[1] === 'toggle') {
            $pdo->prepare("UPDATE $tabel SET aktif = 1 - aktif WHERE id = ?")->execute([$pid]);
        } else {
            $pdo->prepare("DELETE FROM $tabel WHERE id = ?")->execute([$pid]);
            flash('warning', $pesanHapus);
        }
        kembali('penerima', [], $jangkar);
    }

    // --- 8. KELOLA PENERIMA TELEGRAM ---
    if ($aksi === 'tambah_telegram') {
        $nama   = trim((string) ($_POST['nama'] ?? ''));
        $chatId = preg_replace('/\s+/', '', (string) ($_POST['chat_id'] ?? ''));

        if ($nama === '' || !chatIdTelegramValid($chatId)) {
            flash('danger', 'Nama wajib diisi dan Chat ID Telegram harus berupa angka (grup diawali tanda minus, contoh: -1001234567890).');
        } else {
            try {
                $cek = $pdo->prepare("SELECT nama, aktif FROM telegram_penerima WHERE chat_id = ?");
                $cek->execute([$chatId]);
                $ada = $cek->fetch();

                if ($ada) {
                    flash('warning', "Chat ID $chatId sudah terdaftar atas nama \"{$ada['nama']}\" (status: "
                        . ((int) $ada['aktif'] === 1 ? 'aktif' : 'nonaktif — klik tombol ▶ untuk mengaktifkan') . ').');
                } else {
                    $pdo->prepare("INSERT INTO telegram_penerima (nama, chat_id, dibuat_tanggal) VALUES (?, ?, ?)")
                        ->execute([potong($nama, 100), $chatId, date('Y-m-d H:i:s')]);
                    flash('success', "Chat Telegram $nama ($chatId) ditambahkan sebagai penerima.");
                }
            } catch (PDOException $e) {
                error_log('Tambah penerima Telegram gagal: ' . $e->getMessage());
                flash('danger', 'Gagal menyimpan Chat ID: ' . $e->getMessage());
            }
        }
        kembali('penerima', [], 'telegram');
    }

    // Cari chat yang baru mengirim pesan ke bot -> ditampilkan sekali di panel Telegram (tombol "Tambah")
    if ($aksi === 'cari_telegram') {
        $hasil = cariChatTelegram();
        if (!$hasil['ok']) {
            flash('danger', 'Gagal mencari chat Telegram: ' . $hasil['pesan']);
        } elseif (!$hasil['chat']) {
            flash('warning', 'Belum ada chat baru. Minta penerima membuka bot lalu klik Start (di grup: ketik /start@nama_bot), kemudian klik Cari lagi.');
        } else {
            $_SESSION['tg_ditemukan'] = $hasil['chat'];
        }
        kembali('penerima', [], 'telegram');
    }

    // --- 9. KELOLA PENERIMA EMAIL ---
    if ($aksi === 'tambah_email' || $aksi === 'edit_email') {
        $pid  = (int) ($_POST['id'] ?? 0);
        $nama = trim((string) ($_POST['nama'] ?? ''));
        [$email, $salahEmail] = periksaEmailBaru((string) ($_POST['email'] ?? ''));

        if ($nama === '' || $salahEmail) {
            flash('danger', $nama === '' ? 'Nama penerima wajib diisi.' : $salahEmail);
        } else {
            try {
                $cek = $pdo->prepare("SELECT nama, aktif FROM email_penerima WHERE email = ? AND id <> ?");
                $cek->execute([$email, $aksi === 'edit_email' ? $pid : 0]);
                $ada  = $cek->fetch();
                $nama = potong($nama, 100);

                if ($ada) {
                    flash('warning', "Email $email sudah terdaftar atas nama \"{$ada['nama']}\" (status: "
                        . ((int) $ada['aktif'] === 1 ? 'aktif' : 'nonaktif — klik Aktifkan untuk memakainya lagi') . ').');
                } elseif ($aksi === 'edit_email') {
                    $pdo->prepare("UPDATE email_penerima SET nama = ?, email = ? WHERE id = ?")->execute([$nama, $email, $pid]);
                    flash('success', "Penerima \"$nama\" disimpan dengan email $email.");
                } else {
                    $pdo->prepare("INSERT INTO email_penerima (nama, email, dibuat_tanggal) VALUES (?, ?, ?)")
                        ->execute([$nama, $email, date('Y-m-d H:i:s')]);
                    flash('success', "Email $email ($nama) ditambahkan sebagai penerima.");
                }
            } catch (PDOException $e) {
                error_log('Simpan penerima email gagal: ' . $e->getMessage());
                flash('danger', 'Gagal menyimpan email: ' . $e->getMessage());
            }
        }
        kembali('penerima', [], 'email');
    }

    // Kirim email percobaan ke penerima aktif untuk memastikan pengaturan SMTP benar (tidak dicatat di riwayat)
    // Pesan percobaan ke penerima aktif WhatsApp / Telegram (tidak dicatat di Riwayat Kirim, sama seperti email percobaan)
    if ($aksi === 'uji_wa' || $aksi === 'uji_telegram') {
        $wa    = $aksi === 'uji_wa';
        $pesan = "*PESAN PERCOBAAN*\n\nPengaturan " . ($wa ? 'WhatsApp' : 'Telegram') . " Aplikasi Pengingat Deadline sudah benar.\n"
            . 'Pengingat deadline akan dikirim ke ' . ($wa ? 'nomor' : 'chat') . ' ini setiap hari pukul 07.00 WIB.';
        $hasil = $wa ? kirimKeFonnte($pesan, implode(',', daftarNomorPenerima())) : kirimKeTelegram($pesan, daftarChatTelegram());
        $nama  = $wa ? 'WhatsApp' : 'Telegram';
        flash($hasil['ok'] ? 'success' : 'danger', ($hasil['ok'] ? "$nama percobaan: " : "$nama percobaan gagal: ") . $hasil['pesan']);
        kembali('penerima', [], $wa ? 'penerima' : 'telegram');
    }

    if ($aksi === 'uji_email') {
        $hasil = kirimKeEmail(
            "*EMAIL PERCOBAAN*\n\nPengaturan email Aplikasi Pengingat Jadwal sudah benar.\nPengingat deadline akan dikirim ke alamat ini.",
            daftarEmailPenerima(),
            'Percobaan email Pengingat Deadline'
        );
        flash($hasil['ok'] ? 'success' : 'danger', ($hasil['ok'] ? 'Email percobaan: ' : 'Email percobaan gagal: ') . $hasil['pesan']);
        kembali('penerima', [], 'email');
    }

    // --- 10b. ARSIP LAMPIRAN KE GRUP TELEGRAM (Akses Penuh) ---
    if (str_starts_with($aksi, 'arsip_tg_')) {
        try {
            if (!setelan('TELEGRAM_BOT_TOKEN')) {
                throw new RuntimeException('Isi TELEGRAM_BOT_TOKEN di menu Pengaturan terlebih dahulu.');
            }
            if ($aksi === 'arsip_tg_cari') {
                $hasil = cariChatTelegram();
                if (!$hasil['ok']) {
                    throw new RuntimeException('Gagal mencari grup: ' . $hasil['pesan']);
                }
                $grup = array_filter($hasil['chat'], fn($c) => $c['jenis'] !== 'Pribadi');
                $grup
                    ? $_SESSION['tg_arsip_ditemukan'] = $grup
                    : flash('warning', 'Belum ada grup terdeteksi. Tambahkan bot ke grup arsip, kirim satu pesan di grup (mis. /start@nama_bot), lalu klik Cari grup lagi.');
            } elseif ($aksi === 'arsip_tg_simpan') {
                $chat = trim((string) ($_POST['chat_id'] ?? ''));
                if (!chatIdTelegramValid($chat)) {
                    throw new RuntimeException('Chat ID tidak valid. Chat ID grup berupa angka diawali tanda minus, contoh -1001234567890.');
                }
                simpanPengaturan($pdo, 'arsip_telegram', $chat);
                simpanPengaturan($pdo, 'arsip_telegram_nama', potong(trim((string) ($_POST['nama'] ?? '')), 100) ?: null);
                flash('success', 'Grup arsip Telegram disimpan. Klik "Kirim file uji" untuk memastikan bot bisa mengirim file ke grup.');
            } elseif ($aksi === 'arsip_tg_hapus') {
                simpanPengaturan($pdo, 'arsip_telegram', null);
                simpanPengaturan($pdo, 'arsip_telegram_nama', null);
                flash('warning', arsipTelegram($pdo) !== ''
                    ? 'Grup dari dashboard dihapus; kembali memakai TELEGRAM_ARSIP_CHAT_ID dari Environment Variables.'
                    : 'Arsip ke grup Telegram dihentikan. File yang sudah ada di grup tetap tersimpan.');
            } else {
                if (arsipTelegram($pdo) === '') {
                    throw new RuntimeException('Pilih atau isi grup arsip terlebih dahulu.');
                }
                $hasil = kirimFileArsipTelegram($pdo, 'uji-arsip.txt',
                    "File uji arsip lampiran.\nBila file ini muncul di grup, arsip Telegram sudah siap.\nDikirim: " . date('d-m-Y H.i'),
                    "🧪 <b>File uji arsip lampiran</b>\nDikirim dari menu Penerima → Arsip Lampiran.");
                $hasil['ok']
                    ? flash('success', 'File uji terkirim. Cek grup Telegram: harus ada file uji-arsip.txt.')
                    : flash('danger', 'File uji gagal dikirim: ' . $hasil['pesan']
                        . (stripos($hasil['pesan'], 'not found') !== false || stripos($hasil['pesan'], 'kicked') !== false ? ' (pastikan bot sudah menjadi anggota grup).' : ''));
            }
        } catch (Throwable $e) {
            flash('danger', 'Arsip Telegram: ' . $e->getMessage());
        }
        kembali('penerima', [], 'onedrive');
    }

    // --- 10a. LINK FOLDER ONEDRIVE UNTUK UPLOAD MANUAL (Akses Penuh) ---
    if ($aksi === 'folder_manual_simpan' || $aksi === 'folder_manual_hapus') {
        try {
            if ($aksi === 'folder_manual_simpan') {
                $link  = periksaLinkFolderManual((string) ($_POST['link_manual'] ?? ''));
                $label = jenisLinkFolder($link) === 'terabox' ? 'TeraBox' : 'OneDrive';
                simpanPengaturan($pdo, 'onedrive_link_manual', $link);
                flash('success', "Link folder $label disimpan. Tombol \"Buka folder $label\" kini tampil di jendela Lampiran setiap unit."
                    . ($label === 'TeraBox' ? ' Catatan: link TeraBox hanya untuk melihat; file ditambahkan oleh pemilik akun di terabox.com.' : ''));
            } else {
                simpanPengaturan($pdo, 'onedrive_link_manual', null);
                flash('warning', 'Link folder dihapus dari aplikasi (isi folder tidak berubah).');
            }
        } catch (Throwable $e) {
            flash('danger', 'Folder arsip: ' . $e->getMessage());
        }
        kembali('penerima', [], 'onedrive');
    }

    // --- 10. ARSIP ONEDRIVE LEWAT EMAIL + POWER AUTOMATE (Akses Penuh) ---
    if (str_starts_with($aksi, 'arsip_email_')) {
        try {
            if ($aksi === 'arsip_email_simpan') {
                $alamat = strtolower(trim((string) ($_POST['arsip_email'] ?? '')));
                if (!filter_var($alamat, FILTER_VALIDATE_EMAIL) || strlen($alamat) > 190) {
                    throw new RuntimeException('Alamat email arsip tidak valid.');
                }
                simpanPengaturan($pdo, 'arsip_email', $alamat);
                flash('success', "Alamat arsip disimpan: $alamat. Klik \"Kirim email uji\" untuk memastikan alur Power Automate menyimpan file ke OneDrive.");
            } elseif ($aksi === 'arsip_email_hapus') {
                simpanPengaturan($pdo, 'arsip_email', null);
                flash('warning', arsipEmail($pdo) !== ''
                    ? 'Alamat dari dashboard dihapus; kembali memakai ARSIP_EMAIL dari Environment Variables.'
                    : 'Pengiriman arsip lewat email dihentikan. Lampiran baru tidak lagi dikirim ke arsip.');
            } else {
                $ke = arsipEmail($pdo);
                if ($ke === '') {
                    throw new RuntimeException('Isi alamat email arsip terlebih dahulu.');
                }
                $isi = "Email uji arsip lampiran.\nBila alur Power Automate sudah benar, file ini tersimpan di folder OneDrive tujuan,\n"
                    . "di dalam subfolder \"UJI - Email Uji Arsip\". Folder uji tersebut boleh dihapus.\nDikirim: " . date('d-m-Y H.i');
                $hasil = kirimEmailLampiran($ke, subjekArsip('UJI', 'Email Uji Arsip'),
                    "*Email uji arsip lampiran*\n\nDikirim dari menu Penerima → Arsip Lampiran. Lampiran: uji-arsip.txt",
                    'uji-arsip.txt', $isi);
                $hasil['ok']
                    ? flash('success', "Email uji terkirim ke $ke. Dalam 1–5 menit cek folder OneDrive: harus ada subfolder \"UJI - Email Uji Arsip\" berisi uji-arsip.txt.")
                    : flash('danger', 'Email uji gagal: ' . $hasil['pesan']);
            }
        } catch (Throwable $e) {
            flash('danger', 'Arsip OneDrive: ' . $e->getMessage());
        }
        kembali('penerima', [], 'onedrive');
    }

    // --- 11. PENYIMPANAN ONEDRIVE (Akses Penuh) ---
    if (str_starts_with($aksi, 'onedrive_')) {
        try {
            if ($aksi !== 'onedrive_sinkron' && !onedriveDiatur()) {
                throw new RuntimeException('Isi ONEDRIVE_CLIENT_ID di Environment Variables terlebih dahulu.');
            }
            if ($aksi === 'onedrive_mulai') {
                onedriveMulaiHubung($pdo);
                flash('info', 'Buka halaman login Microsoft, masukkan kodenya, lalu klik "Saya sudah login".');
            } elseif ($aksi === 'onedrive_cek') {
                $status = onedriveCekHubung($pdo);
                $status === 'terhubung'
                    ? flash('success', 'OneDrive terhubung. Lampiran baru akan otomatis disalin ke OneDrive.')
                    : flash('warning', 'Belum terdeteksi login. Selesaikan login Microsoft dengan kode di bawah, lalu klik lagi.');
            } elseif ($aksi === 'onedrive_folder') {
                if (!onedriveSiap($pdo)) {
                    throw new RuntimeException('Hubungkan akun Microsoft terlebih dahulu.');
                }
                $tujuan = onedriveSetelLink($pdo, (string) ($_POST['link_folder'] ?? ''));
                flash('success', 'Folder tujuan diatur: "' . $tujuan['nama'] . '". Lampiran baru akan disalin ke folder ini.');
            } elseif ($aksi === 'onedrive_folder_hapus') {
                onedriveHapusTujuan($pdo);
                flash('warning', 'Link folder dihapus. Lampiran baru disalin ke folder bawaan: ' . onedriveFolder() . '.');
            } elseif ($aksi === 'onedrive_putuskan') {
                onedrivePutuskan($pdo);
                flash('warning', 'OneDrive diputuskan. Lampiran baru tidak lagi disalin (file yang sudah ada di OneDrive tetap aman).');
            } else {
                // Coba lagi semua yang gagal (hitungan percobaan direset), lalu salin yang belum tersimpan
                $pdo->exec("UPDATE lampiran SET onedrive_coba = 0 WHERE onedrive_status = 'gagal'");
                if (onedriveMode($pdo) === null) {
                    throw new RuntimeException('Arsip OneDrive belum aktif.');
                }
                $hasil = onedriveSinkronTertunda($pdo, 15, true);
                $sisa  = onedriveRingkasan($pdo);
                flash($hasil['gagal'] ? 'warning' : 'success', ucfirst(labelArsip(onedriveMode($pdo))) . ": {$hasil['ok']} file" . ($hasil['gagal'] ? ", gagal {$hasil['gagal']}" : '')
                    . ($sisa['belum'] + $sisa['gagal'] ? '. Masih ada ' . ($sisa['belum'] + $sisa['gagal']) . ' file, klik lagi untuk melanjutkan.' : '.'));
            }
        } catch (Throwable $e) {
            flash('danger', 'OneDrive: ' . $e->getMessage());
        }
        kembali('penerima', [], 'onedrive');
    }

    kembali('unit');
}

// ===================================================================
// DATA UNTUK TAMPILAN
// ===================================================================
$today    = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));

// Daftar unit & riwayat ditampilkan 5 per halaman (?hal=2, ?hal=3, ...)
const DATA_PER_HALAMAN = 5;

// --- STATISTIK RINGKAS (dihitung langsung di database) ---
// Hari Ini / H-1 / Mendatang / Terlewat hanya menghitung unit yang BELUM selesai
$stmtStat = $pdo->prepare(
    "SELECT
        COUNT(*)                                                         AS total,
        COALESCE(SUM(selesai_tanggal IS NULL AND tanggal_akhir = :t1), 0) AS hari_ini,
        COALESCE(SUM(selesai_tanggal IS NULL AND tanggal_akhir = :b1), 0) AS h1,
        COALESCE(SUM(selesai_tanggal IS NULL AND tanggal_akhir > :b2), 0) AS mendatang,
        COALESCE(SUM(selesai_tanggal IS NULL AND tanggal_akhir < :t2), 0) AS terlewat,
        COALESCE(SUM(selesai_tanggal IS NOT NULL), 0)                    AS selesai
     FROM deadline"
);
$stmtStat->execute([':t1' => $today, ':b1' => $tomorrow, ':b2' => $tomorrow, ':t2' => $today]);
$stat = $stmtStat->fetch();

$stat_total     = (int) $stat['total'];
$stat_hari_ini  = (int) $stat['hari_ini'];
$stat_h1        = (int) $stat['h1'];
$stat_mendatang = (int) $stat['mendatang'];
$stat_terlewat  = (int) $stat['terlewat'];
$stat_selesai   = (int) $stat['selesai'];

// --- UNIT BELUM SELESAI untuk lonceng & Beranda: terlewat paling atas, lalu deadline terdekat ---
$belum_selesai = [];
foreach ($pdo->query(
    "SELECT id, kode_unit, nama_unit, no_surat, keterangan, tanggal_awal, tanggal_akhir
     FROM deadline WHERE selesai_tanggal IS NULL ORDER BY tanggal_akhir, id DESC"
)->fetchAll() as $r) {
    $r['sisa_hari']      = hitungSisaHari($r['tanggal_akhir']);
    $r['selesai_tanggal'] = null;
    $belum_selesai[]     = $r;
}

// --- SEARCH, FILTER, DAN PAGINATION ---
$search = trim((string) ($_GET['search'] ?? ''));
// Rentang tanggal pencarian (opsional): unit dengan tanggal awal >= dari, dan tanggal akhir <= sampai
$tgl_dari   = (string) ($_GET['dari'] ?? '');
$tgl_sampai = (string) ($_GET['sampai'] ?? '');
$tgl_dari   = tanggal_valid($tgl_dari) ? $tgl_dari : '';
$tgl_sampai = tanggal_valid($tgl_sampai) ? $tgl_sampai : '';
$filter = (string) ($_GET['filter'] ?? 'semua');
$filter = $filter === 'expired' ? 'terlewat' : $filter; // tautan lama ?filter=expired
$filter_valid = ['semua', 'hari_ini', 'h1', 'mendatang', 'terlewat', 'selesai'];
if (!in_array($filter, $filter_valid, true)) {
    $filter = 'semua';
}

$where  = [];
$params = [];

if ($search !== '') {
    $where[]            = "(kode_unit LIKE :s1 OR nama_unit LIKE :s2 OR keterangan LIKE :s3 OR email LIKE :s4 OR no_hp LIKE :s5 OR no_surat LIKE :s6)";
    foreach ([':s1', ':s2', ':s3', ':s4', ':s5', ':s6'] as $k) {
        $params[$k] = "%$search%";
    }
}

if ($tgl_dari !== '') {
    $where[]         = "tanggal_awal >= :dari";
    $params[':dari'] = $tgl_dari;
}
if ($tgl_sampai !== '') {
    $where[]           = "tanggal_akhir <= :sampai";
    $params[':sampai'] = $tgl_sampai;
}

// Filter status dari tab status (Hari Ini, H-1, Mendatang, Terlewat = belum selesai; Selesai)
switch ($filter) {
    case 'hari_ini':
        $where[] = "selesai_tanggal IS NULL AND tanggal_akhir = :f";
        $params[':f'] = $today;
        break;
    case 'h1':
        $where[] = "selesai_tanggal IS NULL AND tanggal_akhir = :f";
        $params[':f'] = $tomorrow;
        break;
    case 'mendatang':
        $where[] = "selesai_tanggal IS NULL AND tanggal_akhir > :f";
        $params[':f'] = $tomorrow;
        break;
    case 'terlewat':
        $where[] = "selesai_tanggal IS NULL AND tanggal_akhir < :f";
        $params[':f'] = $today;
        break;
    case 'selesai':
        $where[] = "selesai_tanggal IS NOT NULL";
        break;
}

$where_sql = $where ? "WHERE " . implode(' AND ', $where) : "";

$stmtCount = $pdo->prepare("SELECT COUNT(*) FROM deadline $where_sql");
$stmtCount->execute($params);
$total_rows = (int) $stmtCount->fetchColumn();

$jumlah_hal = max(1, (int) ceil($total_rows / DATA_PER_HALAMAN));
$hal        = min($jumlah_hal, max(1, (int) ($_GET['hal'] ?? 1)));
// ?fokus=ID (dari lonceng / Beranda): pindah ke halaman tempat unit itu berada, lalu barisnya disorot
$fokus = (int) ($_GET['fokus'] ?? 0);
if ($fokus > 0) {
    $stmtUrut = $pdo->prepare(
        "SELECT id FROM deadline $where_sql
         ORDER BY (selesai_tanggal IS NOT NULL),
                  CASE WHEN selesai_tanggal IS NULL THEN tanggal_akhir END,
                  selesai_tanggal DESC, id DESC"
    );
    $stmtUrut->execute($params);
    $posisi = array_search($fokus, array_map('intval', $stmtUrut->fetchAll(PDO::FETCH_COLUMN)), true);
    if ($posisi !== false) {
        $hal = intdiv($posisi, DATA_PER_HALAMAN) + 1;
    }
}
$offset     = ($hal - 1) * DATA_PER_HALAMAN;

// LIMIT/OFFSET berupa integer -> aman disisipkan langsung
// Urutan: unit yang belum selesai dulu, deadline terdekat di atas (terlewat paling atas);
// unit selesai di bawah, yang paling baru diselesaikan di atas
$stmtData = $pdo->prepare(
    "SELECT * FROM deadline $where_sql
     ORDER BY (selesai_tanggal IS NOT NULL),
              CASE WHEN selesai_tanggal IS NULL THEN tanggal_akhir END,
              selesai_tanggal DESC, id DESC
     LIMIT " . DATA_PER_HALAMAN . " OFFSET $offset"
);
$stmtData->execute($params);

$data_tampil = [];
foreach ($stmtData->fetchAll() as $row) {
    $row['sisa_hari'] = hitungSisaHari($row['tanggal_akhir']);
    $data_tampil[]    = $row;
}

// --- LAMPIRAN UNTUK UNIT YANG TAMPIL (tanpa isi file) ---
$lampiran_per_unit = [];
if ($data_tampil) {
    $ids = array_map(static fn($r) => (int) $r['id'], $data_tampil);
    $stmtLamp = $pdo->query(
        "SELECT id, deadline_id, nama_file, ekstensi, ukuran, diunggah_oleh, dibuat_tanggal, onedrive_status, onedrive_url, onedrive_pesan
         FROM lampiran WHERE selesai = 1 AND deadline_id IN (" . implode(',', $ids) . ") ORDER BY id"
    );
    foreach ($stmtLamp->fetchAll() as $l) {
        $lampiran_per_unit[(int) $l['deadline_id']][] = $l;
    }
}
$buka_lampiran = (int) ($_GET['lampiran'] ?? 0);

// --- ONEDRIVE: status salinan lampiran & kartu pengaturan (menu Penerima, Akses Penuh) ---
$od_diatur = onedriveDiatur();
$od_siap   = $od_diatur && onedriveSiap($pdo);
$od_mode   = onedriveMode($pdo);
$od_manual = linkFolderManual($pdo);
$od_manual_tb = $od_manual !== '' && jenisLinkFolder($od_manual) === 'terabox';
$od_manual_label = $od_manual_tb ? 'TeraBox' : 'OneDrive';
$tg_arsip  = arsipTelegram($pdo);
$tg_arsip_ditemukan = $_SESSION['tg_arsip_ditemukan'] ?? [];
unset($_SESSION['tg_arsip_ditemukan']);

// --- PENGIRIMAN TERAKHIR per unit dari Riwayat Kirim (otomatis maupun manual) ---
// Riwayat mencatat unit sebagai "(kode) nama", satu unit per baris (lihat cron_wa_reminder.php & kirim manual).
//  $bukti_pengingat[id]  = pengiriman terakhir apa pun statusnya (bukti untuk unit yang sudah selesai)
//  $kirim_terakhir[id]   = pengiriman terakhir (manual/otomatis) yang berhasil/sebagian (kolom Terkirim Tgl)
$bukti_pengingat = $kirim_terakhir = [];
$cariKirim = $pdo->prepare(
    "SELECT waktu, jenis, status FROM log_pengiriman
     WHERE ringkasan = ? OR ringkasan LIKE ? OR ringkasan LIKE ? OR ringkasan LIKE ?
     ORDER BY id DESC LIMIT 30"
);
foreach ($data_tampil as $row) {
    $label = '(' . $row['kode_unit'] . ') ' . $row['nama_unit'];
    $suka  = addcslashes($label, '%_\\');
    $cariKirim->execute([$label, $suka . "\n%", "%\n" . $suka, "%\n" . $suka . "\n%"]);
    $log = $cariKirim->fetchAll();
    $bukti_pengingat[(int) $row['id']] = $log[0] ?? null;
    foreach ($log as $l) {
        if ($l['status'] !== 'gagal') {
            $kirim_terakhir[(int) $row['id']] = $l;
            break;
        }
    }
}

// --- PENERIMA WA ---
$penerima_list   = $pdo->query("SELECT * FROM wa_penerima ORDER BY id")->fetchAll();
$penerima_aktif  = count(array_filter($penerima_list, static fn($p) => (int) $p['aktif'] === 1));
$wa_target_env   = normalisasiNomorWa((string) env('WA_TARGET', ''));
$telegram_list   = $pdo->query("SELECT * FROM telegram_penerima ORDER BY id")->fetchAll();
$telegram_aktif  = count(array_filter($telegram_list, static fn($t) => (int) $t['aktif'] === 1));
$telegram_env    = $telegram_list ? [] : array_filter(preg_split('/[\s,;]+/', (string) env('TELEGRAM_CHAT_ID', '')), 'chatIdTelegramValid');
$email_list      = $pdo->query("SELECT * FROM email_penerima ORDER BY id")->fetchAll();
$email_aktif     = count(array_filter($email_list, static fn($m) => (int) $m['aktif'] === 1));
$email_env       = $email_list ? [] : array_filter(preg_split('/[\s,;]+/', (string) env('EMAIL_TARGET', '')), static fn($a) => (bool) filter_var($a, FILTER_VALIDATE_EMAIL));
// Hasil tombol "Cari chat" (sekali tampil). Chat yang sudah terdaftar tidak ditampilkan lagi.
$tg_ditemukan    = array_diff_key($_SESSION['tg_ditemukan'] ?? [], array_flip(array_column($telegram_list, 'chat_id')));
unset($_SESSION['tg_ditemukan']);

// --- RIWAYAT PENGIRIMAN WA: pencarian + 5 per halaman (?hal_wa=2, ...), terbaru di atas ---
$cari_wa   = trim((string) ($_GET['cari_wa'] ?? ''));
$status_wa = in_array($_GET['status_wa'] ?? '', ['berhasil', 'sebagian', 'gagal'], true) ? $_GET['status_wa'] : '';
$tgl_wa    = tanggal_valid((string) ($_GET['tgl_wa'] ?? '')) ? (string) $_GET['tgl_wa'] : '';

$where_wa  = [];
$params_wa = [];
if ($cari_wa !== '') {
    // Cocokkan unit, nomor penerima, keterangan error, dan NAMA penerima (nama -> nomor dari daftar penerima)
    $kolom = ["ringkasan LIKE :q1", "penerima LIKE :q2", "keterangan LIKE :q3"];
    $params_wa += [':q1' => "%$cari_wa%", ':q2' => "%$cari_wa%", ':q3' => "%$cari_wa%"];
    foreach ($penerima_list as $i => $p) {
        if (stripos($p['nama'], $cari_wa) !== false) {
            $kolom[] = "penerima LIKE :n$i";
            $params_wa[":n$i"] = '%' . $p['nomor'] . '%';
        }
    }
    foreach ($email_list as $i => $m) {
        if (stripos($m['nama'], $cari_wa) !== false) {
            $kolom[] = "penerima LIKE :m$i";
            $params_wa[":m$i"] = '%em:' . $m['email'] . '%';
        }
    }
    $where_wa[] = '(' . implode(' OR ', $kolom) . ')';
}
if ($status_wa !== '') {
    $where_wa[] = "status = :st";
    $params_wa[':st'] = $status_wa;
}
if ($tgl_wa !== '') {
    $where_wa[] = "waktu >= :t1 AND waktu < :t2";
    $params_wa[':t1'] = "$tgl_wa 00:00:00";
    $params_wa[':t2'] = date('Y-m-d', strtotime("$tgl_wa +1 day")) . ' 00:00:00';
}
$where_wa_sql      = $where_wa ? 'WHERE ' . implode(' AND ', $where_wa) : '';
$menyaring_riwayat = (bool) $where_wa;

$stmtWa = $pdo->prepare("SELECT COUNT(*) FROM log_pengiriman $where_wa_sql");
$stmtWa->execute($params_wa);
$total_wa      = (int) $stmtWa->fetchColumn();
$jumlah_hal_wa = max(1, (int) ceil($total_wa / DATA_PER_HALAMAN));
$hal_wa        = min($jumlah_hal_wa, max(1, (int) ($_GET['hal_wa'] ?? 1)));
$stmtWa = $pdo->prepare("SELECT * FROM log_pengiriman $where_wa_sql ORDER BY id DESC LIMIT " . DATA_PER_HALAMAN . " OFFSET " . (($hal_wa - 1) * DATA_PER_HALAMAN));
$stmtWa->execute($params_wa);
$riwayat_wa = $stmtWa->fetchAll();
// Nomor -> nama penerima, agar kolom Penerima di riwayat menampilkan nama (bukan hanya nomor).
// Nomor yang sudah dihapus dari daftar penerima tetap tampil sebagai nomor saja.
$nama_penerima = array_column($penerima_list, 'nama', 'nomor');
$nama_telegram = array_column($telegram_list, 'nama', 'chat_id');
$nama_email    = array_column($email_list, 'nama', 'email');
$saluran_notif = saluranNotifikasi(); // contoh ['wa'], ['wa', 'telegram', 'email'] (NOTIF_VIA)
// Saluran yang bisa dipilih di tombol kirim manual (token / SMTP sudah diisi)
$saluran_siap  = saluranSiap();
// Unit dalam jangka pengingat otomatis (tenggat hari ini & besok, belum selesai) untuk tombol "Kirim jatuh tempo"
$jatuh_tempo   = boleh('kelola_unit') ? unitJatuhTempo($pdo, false) : [];
// Penerima aktif per saluran untuk pilihan penerima di popup kirim manual
$penerima_pilihan = boleh('kelola_unit') ? penerimaAktifPerSaluran($pdo) : ['wa' => [], 'telegram' => [], 'email' => []];

// --- PESAN NOTIFIKASI ---
$alerts = [
    'success_add'     => ['success', 'Data berhasil disimpan!'],
    'success_update'  => ['info', 'Data berhasil diperbarui!'],
    'success_delete'  => ['warning', 'Data berhasil dihapus!'],
    'wa_sent'         => ['success', 'Pesan pengingat berhasil dikirim!'],
    'wa_failed'       => ['danger', 'Gagal mengirim pesan. Cek pengaturan & penerima WhatsApp/Telegram/Email.'],
    'invalid'         => ['danger', 'Data tidak valid. Pastikan semua kolom terisi dengan benar.'],
    'invalid_tanggal' => ['danger', 'Tanggal akhir tidak boleh lebih awal dari tanggal awal.'],
    'not_found'       => ['danger', 'Data tidak ditemukan.'],
    'csrf'            => ['danger', 'Sesi formulir kedaluwarsa, silakan ulangi.'],
];
$status_key = (string) ($_GET['status'] ?? '');
$alert      = $alerts[$status_key] ?? null;
$wa_error   = $_SESSION['flash_wa_error'] ?? null;
$flash_list = $_SESSION['flash'] ?? [];
unset($_SESSION['flash_wa_error'], $_SESSION['flash']);


// --- MENU YANG DIBUKA: Beranda, Daftar Unit (bawaan), Penerima, Riwayat Kirim ---
$menu = in_array($_GET['menu'] ?? '', ['beranda', 'penerima', 'riwayat'], true) ? $_GET['menu'] : 'unit';

// --- TAB STATUS di atas tabel unit: [filter, label, jumlah, perlu perhatian?] ---
$tab_status = [
    ['semua', 'Semua', $stat_total, false],
    ['hari_ini', 'Hari ini', $stat_hari_ini, $stat_hari_ini > 0],
    ['h1', 'Besok', $stat_h1, false],
    ['mendatang', 'Mendatang', $stat_mendatang, false],
    ['terlewat', 'Terlewat', $stat_terlewat, $stat_terlewat > 0],
    ['selesai', 'Selesai', $stat_selesai, false],
];

// --- PENGINGAT OTOMATIS TERAKHIR (bilah info di bawah tabel unit) ---
$pengingat_terakhir = $pdo->query("SELECT waktu, ringkasan, penerima, status FROM log_pengiriman WHERE jenis = 'otomatis' ORDER BY id DESC LIMIT 1")->fetch() ?: null;

// --- TANGGAL HARI INI dalam bahasa Indonesia, contoh: Kamis, 02 Oktober 2026 ---
$nama_hari  = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
$nama_bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$tanggal_hari_ini = $nama_hari[(int) date('w')] . ', ' . date('d') . ' ' . $nama_bulan[(int) date('n')] . ' ' . date('Y');
// Ada pencarian / filter aktif? (untuk keterangan & tombol hapus filter)
$sedang_menyaring = $search !== '' || $filter !== 'semua' || $tgl_dari !== '' || $tgl_sampai !== '';

$accept_lampiran = '.' . implode(',.', array_keys(LAMPIRAN_TIPE));
$info_lampiran   = 'PDF, gambar, Word, Excel, CSV, TXT. Maks ' . formatUkuran(LAMPIRAN_MAKS_BYTE) . ' per file.';

/** Kolom Deadline: titik warna + keterangan, contoh "● Terlewat 9 hari". Unit selesai: siapa/kapan + bukti pengingat. */
function selStatus(array $row, ?array $bukti): string
{
    if ($row['selesai_tanggal'] !== null) {
        $oleh = e((string) $row['selesai_oleh']);
        $html = '<div class="st hijau">Selesai</div>'
            . '<div class="st-sub" title="Ditandai selesai oleh ' . $oleh . ' pada ' . tglPendek($row['selesai_tanggal']) . '">oleh ' . $oleh . ', ' . tglPendek($row['selesai_tanggal'], false) . '</div>';
        $html .= $bukti
            ? '<div class="st-sub" title="Bukti: pengingat terakhir unit ini di Riwayat Kirim">pengingat ' . tglPendek($bukti['waktu'], false) . ', '
                . '<span class="' . ($bukti['status'] === 'gagal' ? 'teks-merah' : '') . '">' . e($bukti['status']) . '</span></div>'
            : '<div class="st-sub">belum ada pengingat</div>';
        return $html;
    }
    $sisa = (int) $row['sisa_hari'];
    if ($sisa < 0) {
        return '<div class="st merah">Terlewat ' . abs($sisa) . ' hari</div><div class="st-sub">belum ditandai selesai</div>';
    }
    if ($sisa === 0) {
        return '<div class="st merah">Jatuh tempo hari ini</div>';
    }
    if ($sisa === 1) {
        return '<div class="st amber">Besok</div>';
    }
    return '<div class="st abu">' . $sisa . ' hari lagi</div>';
}

/** Status singkat satu unit belum selesai, contoh "Terlewat 3 hari", "Hari ini", "Besok", "5 hari lagi" + kelas warna */
function statusSingkat(int $sisa): array
{
    if ($sisa < 0) {
        return ['Terlewat ' . abs($sisa) . ' hari', 'merah'];
    }
    if ($sisa === 0) {
        return ['Hari ini', 'merah'];
    }
    if ($sisa === 1) {
        return ['Besok', 'amber'];
    }
    return [$sisa . ' hari lagi', 'abu'];
}

/** Tautan ke satu unit di Daftar Unit (pindah ke halamannya lalu baris unit disorot) */
/** Menu "⋯" untuk satu penerima: ubah, aktif/nonaktif, hapus (formulir & modal sama seperti sebelumnya) */
function menuPenerima(int $id, bool $aktif, string $aksiToggle, string $aksiHapus, string $konfirmasi, string $labelUbah, string $atributUbah): string
{
    $csrf = csrf_field();
    return '<div class="dropdown">'
        . '<button type="button" class="btn btn-outline-secondary btn-sm btn-titik" data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-label="Aksi penerima" title="Aksi">&#8943;</button>'
        . '<ul class="dropdown-menu dropdown-menu-end menu-aksi">'
        . '<li><button type="button" class="dropdown-item" data-bs-toggle="modal" ' . $atributUbah . '>' . e($labelUbah) . '</button></li>'
        . '<li><form method="POST" action="dashboard.php">' . $csrf . '<input type="hidden" name="aksi" value="' . e($aksiToggle) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button type="submit" class="dropdown-item">' . ($aktif ? 'Nonaktifkan' : 'Aktifkan') . '</button></form></li>'
        . '<li><hr class="dropdown-divider"></li>'
        . '<li><form method="POST" action="dashboard.php" onsubmit="return confirm(\'' . e($konfirmasi) . '\')">' . $csrf . '<input type="hidden" name="aksi" value="' . e($aksiHapus) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button type="submit" class="dropdown-item teks-merah">Hapus</button></form></li>'
        . '</ul></div>';
}

function tautanFokus(int $id): string
{
    return 'dashboard.php?fokus=' . $id . '#unit-' . $id;
}

/** Lonceng di kepala halaman: jumlah unit belum ditandai selesai + daftar unitnya (klik -> buka di Daftar Unit) */
function loncengUnit(array $unit): string
{
    $jumlah  = count($unit);
    $penting = count(array_filter($unit, static fn($u) => (int) $u['sisa_hari'] <= 0));
    ob_start(); ?>
    <div class="dropdown lonceng">
        <button type="button" class="btn btn-outline-secondary btn-lonceng" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
                aria-label="<?= $jumlah; ?> unit belum ditandai selesai" title="Unit belum ditandai selesai">
            <i class="fa-<?= $jumlah ? 'solid' : 'regular'; ?> fa-bell" aria-hidden="true"></i>
            <?php if ($jumlah): ?><span class="lonceng-angka<?= $penting ? ' penting' : ''; ?>"><?= $jumlah > 99 ? '99+' : $jumlah; ?></span><?php endif; ?>
        </button>
        <div class="dropdown-menu dropdown-menu-end menu-lonceng">
            <div class="lonceng-kepala"><b>Belum ditandai selesai</b><span><?= $jumlah; ?> unit</span></div>
            <?php if (!$jumlah): ?>
                <div class="lonceng-kosong">Semua unit sudah ditandai selesai.</div>
            <?php else: ?>
            <div class="lonceng-daftar">
                <?php foreach ($unit as $u): [$teks, $warna] = statusSingkat((int) $u['sisa_hari']); ?>
                <a class="dropdown-item lonceng-item" href="<?= tautanFokus((int) $u['id']); ?>">
                    <span class="min-w-0"><span class="nama"><?= e($u['nama_unit']); ?></span><span class="kode"><?= e($u['kode_unit']); ?> · <?= tglPendek($u['tanggal_akhir']); ?></span></span>
                    <span class="lonceng-st <?= $warna; ?>"><?= e($teks); ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <a class="lonceng-kaki" href="dashboard.php?menu=beranda">Lihat di Beranda &rarr;</a>
        </div>
    </div>
    <?php return ob_get_clean();
}

/** Satu baris unit di Beranda (dipakai dua kali agar daftar bisa bergulir tanpa putus) */
function barisBeranda(array $u, bool $salinan): string
{
    [$teks, $warna] = statusSingkat((int) $u['sisa_hari']);
    $atr = $salinan ? ' tabindex="-1"' : '';
    return '<a class="beranda-item" href="' . tautanFokus((int) $u['id']) . '"' . $atr . '>'
        . '<span class="lonceng-st ' . $warna . '">' . e($teks) . '</span>'
        . '<span class="beranda-unit"><span class="nama">' . e($u['nama_unit']) . '</span>'
        . '<span class="kode">' . e($u['kode_unit']) . (!empty($u['no_surat']) ? ' · ' . e($u['no_surat']) : '') . '</span>'
        . (!empty($u['keterangan']) ? '<span class="beranda-ket">' . e($u['keterangan']) . '</span>' : '') . '</span>'
        . '<span class="beranda-tgl mono">' . tglPendek($u['tanggal_akhir']) . '</span></a>';
}

/** Tombol aksi satu unit: "Tandai selesai" / "Batalkan" + menu ⋯ (edit, lampiran, kirim sekarang, hapus) */
function aksiUnit(array $row, int $jmlLampiran): string
{
    $id      = (int) $row['id'];
    $selesai = $row['selesai_tanggal'] !== null;
    $tanya   = $selesai ? 'Batalkan status selesai unit ini?' : 'Tandai unit ini selesai (user sudah di-update)? Pengingat otomatis untuk unit ini dihentikan.';
    $kelola  = boleh('kelola_unit');
    $hapus   = boleh('hapus_data');
    ob_start(); ?>
    <div class="aksi">
        <?php if ($kelola): ?>
        <form method="POST" action="dashboard.php" onsubmit="return confirm('<?= $tanya; ?>')">
            <?= csrf_field(); ?>
            <input type="hidden" name="aksi" value="<?= $selesai ? 'batal_selesai' : 'tandai_selesai'; ?>">
            <input type="hidden" name="id" value="<?= $id; ?>">
            <button type="submit" class="btn btn-outline-secondary btn-sm"><?= $selesai ? 'Batalkan' : 'Tandai selesai'; ?></button>
        </form>
        <?php endif; ?>
        <div class="dropdown">
            <button type="button" class="btn btn-outline-secondary btn-sm btn-titik" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Aksi lain" title="Aksi lain">&#8943;</button>
            <ul class="dropdown-menu dropdown-menu-end menu-aksi">
                <?php if ($kelola): ?>
                <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modalEdit<?= $id; ?>">Edit</button></li>
                <?php endif; ?>
                <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modalLampiran<?= $id; ?>">Lampiran<?= $jmlLampiran ? ' <span class="angka">' . $jmlLampiran . '</span>' : ''; ?></button></li>
                <?php if ($kelola): ?>
                <li><hr class="dropdown-divider"></li>
                <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modalKirim"
                            data-id="<?= $id; ?>" data-unit="<?= e('(' . $row['kode_unit'] . ') ' . $row['nama_unit']); ?>">Kirim pengingat sekarang&hellip;</button></li>
                <?php endif; ?>
                <?php if ($hapus): ?>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Hapus unit ini beserta lampirannya?')">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="hapus">
                        <input type="hidden" name="id" value="<?= $id; ?>">
                        <button type="submit" class="dropdown-item teks-merah">Hapus unit</button>
                    </form>
                </li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
    <?php return (string) ob_get_clean();
}

$judul_menu = ['beranda' => 'Beranda', 'unit' => 'Daftar Unit', 'penerima' => 'Penerima', 'riwayat' => 'Riwayat Kirim'][$menu];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <?= kepalaHalaman($judul_menu); ?>
    <link rel="apple-touch-icon" href="https://cdn-icons-png.flaticon.com/512/3602/3602145.png">
    <style>
        /* Daftar file yang dipilih (sebelum disimpan) */
        .daftar-pilihan .list-group-item { padding: 6px 10px; font-size: .85rem; }
        /* Popup pratinjau file sebelum disimpan (di atas popup Bootstrap) */
        #pratinjauLokal { position: fixed; inset: 0; z-index: 2000; background: rgba(29, 37, 40, .75); display: none; padding: 16px; }
        #pratinjauLokal.tampil { display: flex; }
        #pratinjauLokal .kotak { background: #fff; border-radius: 6px; width: 100%; max-width: 1000px; margin: auto; height: 100%; display: flex; flex-direction: column; overflow: hidden; }
        #pratinjauLokal .bilah { display: flex; align-items: center; gap: 8px; padding: 10px 14px; border-bottom: 1px solid var(--garis); }
        #pratinjauLokal .wadah { flex: 1; min-height: 0; background: var(--kertas); }
        #pratinjauLokal iframe { width: 100%; height: 100%; border: 0; background: #fff; display: block; }
        #pratinjauLokal img { max-width: 100%; max-height: 100%; display: block; margin: auto; }
    </style>
</head>
<body class="app">

<?= sidebarAplikasi($menu, ['beranda' => count($belum_selesai), 'unit' => $stat_total, 'penerima' => $penerima_aktif + $telegram_aktif + $email_aktif]); ?>

<main class="isi">

    <!-- Judul halaman -->
    <div class="kepala d-flex align-items-end justify-content-between gap-3 flex-wrap">
        <div>
            <h1><?= e($judul_menu); ?></h1>
            <div class="kepala-sub">
                <?= e($tanggal_hari_ini); ?>
                <?php if ($menu === 'unit' || $menu === 'beranda'): ?> · pengingat otomatis setiap hari pukul 07.00 WIB<?php endif; ?>
                <?php if ($menu === 'penerima'): ?> · nomor WhatsApp, chat Telegram, dan alamat email yang menerima pengingat<?php endif; ?>
                <?php if ($menu === 'riwayat'): ?> · <?= $total_wa; ?> pengiriman<?= $menyaring_riwayat ? ' sesuai pencarian' : ''; ?><?php endif; ?>
            </div>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?= loncengUnit($belum_selesai); ?>
            <?php if (($menu === 'unit' || $menu === 'beranda') && boleh('kelola_unit')): ?>
                <button type="button" class="btn btn-outline-secondary text-nowrap" data-bs-toggle="modal" data-bs-target="#modalJatuhTempo"
                    <?= $jatuh_tempo ? '' : 'disabled'; ?> title="<?= $jatuh_tempo ? 'Kirim satu pengingat berisi semua unit yang tenggatnya hari ini & besok' : 'Tidak ada unit yang tenggatnya hari ini atau besok'; ?>">
                    <i class="fa-solid fa-paper-plane me-1"></i><span class="d-none d-sm-inline">Kirim jatuh tempo</span><span class="d-sm-none">Jatuh tempo</span><span class="badge text-bg-light ms-2"><?= count($jatuh_tempo); ?></span>
                </button>
            <?php endif; ?>
            <?php if ($menu === 'unit' && boleh('kelola_unit')): ?>
                <button type="button" class="btn btn-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#modalTambah">+ Tambah unit</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($alert): ?>
        <div class="alert alert-<?= $alert[0]; ?> alert-dismissible fade show" role="alert">
            <?= e($alert[1]); ?>
            <?php if ($status_key === 'wa_failed' && $wa_error): ?>
                <br><small>Detail: <?= e($wa_error); ?></small>
            <?php endif; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php foreach ($flash_list as [$tipe, $pesan]): ?>
        <div class="alert alert-<?= e($tipe); ?> alert-dismissible fade show" role="alert">
            <?= e($pesan); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endforeach; ?>

<?php if ($menu === 'unit'): ?>
    <!-- ================= DAFTAR UNIT ================= -->
    <section class="card" id="daftar">
        <?php // Tab status: klik untuk menampilkan unit dengan status tersebut ?>
        <nav class="nav nav-underline tabs" aria-label="Filter status">
            <?php foreach ($tab_status as [$kunci, $label, $nilai, $penting]): ?>
                <a href="dashboard.php<?= $kunci === 'semua' ? '' : '?filter=' . $kunci; ?>" class="nav-link<?= $filter === $kunci ? ' active' : ''; ?><?= $penting ? ' penting' : ''; ?>"<?= $filter === $kunci ? ' aria-current="page"' : ''; ?>>
                    <?= e($label); ?> <i><?= (int) $nilai; ?></i>
                </a>
            <?php endforeach; ?>
        </nav>

        <?php // Pencarian: nama / kode unit + rentang tanggal ?>
        <form method="GET" action="dashboard.php" class="bar">
            <?php if ($filter !== 'semua'): ?><input type="hidden" name="filter" value="<?= e($filter); ?>"><?php endif; ?>
            <input type="text" name="search" class="form-control bar-cari" placeholder="Cari unit, no. surat, atau detail" value="<?= e($search); ?>" aria-label="Cari unit, no. surat, keterangan, email, atau No HP">
            <label class="bar-tgl" title="Tampilkan unit dengan tanggal awal mulai tanggal ini">
                <span>Awal</span><input type="date" name="dari" class="form-control" value="<?= e($tgl_dari); ?>" aria-label="Tanggal awal">
            </label>
            <label class="bar-tgl" title="Tampilkan unit dengan tanggal akhir sampai tanggal ini">
                <span>Akhir</span><input type="date" name="sampai" class="form-control" value="<?= e($tgl_sampai); ?>" aria-label="Tanggal akhir">
            </label>
            <button type="submit" class="btn btn-outline-secondary">Cari</button>
            <?php if ($sedang_menyaring): ?>
                <a href="dashboard.php" class="btn btn-link">Hapus filter</a>
            <?php endif; ?>
            <span class="bar-ket"><?= (int) $total_rows; ?> unit · <?= $filter === 'selesai' ? 'terakhir diselesaikan di atas' : 'deadline terdekat di atas'; ?></span>
        </form>

        <div class="table-responsive">
            <table class="tabel-a tabel-unit">
                <thead>
                    <tr>
                        <th style="width:17%">Unit</th>
                        <th style="width:14%">No. Surat</th>
                        <th style="width:18%">Detail</th>
                        <th style="width:14%">Periode</th>
                        <th style="width:14%">Deadline</th>
                        <th style="width:11%">Terkirim Tgl</th>
                        <th class="text-end"><span class="visually-hidden">Aksi</span></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$data_tampil): ?>
                    <tr><td colspan="7"><div class="kosong"><?= $sedang_menyaring ? 'Tidak ada unit yang cocok dengan filter ini.' : (boleh('kelola_unit') ? 'Belum ada unit. Klik “+ Tambah unit” untuk mulai.' : 'Belum ada unit.'); ?></div></td></tr>
                <?php endif; ?>
                <?php foreach ($data_tampil as $row): $id = (int) $row['id']; ?>
                    <tr id="unit-<?= $id; ?>" class="<?= trim(($row['selesai_tanggal'] !== null ? 'baris-selesai' : '') . ($id === $fokus ? ' baris-sorot' : '')); ?>">
                        <td data-label="Unit">
                            <div class="nama"><?= e($row['nama_unit']); ?></div>
                            <div class="kode"><?= e($row['kode_unit']); ?></div>
                        </td>
                        <td data-label="No. Surat" class="kontak">
                            <?= !empty($row['no_surat']) ? bolehPatah($row['no_surat']) : '<span class="redup">–</span>'; ?>
                        </td>
                        <td data-label="Detail" class="kontak">
                            <?php if (empty($row['keterangan']) && empty($row['email']) && empty($row['no_hp'])): ?>
                                <span class="redup">–</span>
                            <?php else: ?>
                                <?php if (!empty($row['keterangan'])): ?><div><?= e($row['keterangan']); ?></div><?php endif; ?>
                                <?php if (!empty($row['email'])): ?><div><?= bolehPatah($row['email']); ?></div><?php endif; ?>
                                <?php if (!empty($row['no_hp'])): ?><div class="mono"><?= e(nomorHpTampil($row['no_hp'])); ?></div><?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td data-label="Periode" class="mono" title="Tanggal awal s/d tanggal akhir">
                            <?= tglPendek($row['tanggal_awal']); ?> &rarr; <br><b><?= tglPendek($row['tanggal_akhir']); ?></b>
                        </td>
                        <td data-label="Deadline"><?= selStatus($row, $bukti_pengingat[$id] ?? null); ?></td>
                        <td data-label="Terkirim Tgl" class="mono">
                            <?php
                            // Kiriman terakhir dari Riwayat Kirim; jika riwayat tidak ditemukan (misal unit diganti namanya),
                            // pakai tanggal pengingat otomatis yang tersimpan di unit.
                            $kirim = $kirim_terakhir[$id] ?? (!empty($row['terakhir_dikirim']) ? ['waktu' => $row['terakhir_dikirim']] : null);
                            ?>
                            <?php if (!$kirim): ?>
                                <span class="redup">&mdash;</span>
                            <?php else: ?>
                                <span title="Pengingat terakhir terkirim (detail saluran & jenis ada di Riwayat Kirim)"><?= tglPendek($kirim['waktu']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end"><?= aksiUnit($row, count($lampiran_per_unit[$id] ?? [])); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($jumlah_hal > 1): ?>
        <div class="card-footer justify-content-end">
            <?= tombolHalaman($hal, $jumlah_hal, 'hal', 'daftar'); ?>
        </div>
        <?php endif; ?>
    </section>

    <?php // Bilah info: pengingat otomatis terakhir + saluran yang aktif ?>
    <section class="card info">
        <span>Pengingat otomatis terakhir:
            <?php if ($pengingat_terakhir): ?>
                <b><?= tglPendek($pengingat_terakhir['waktu']) . ', ' . date('H.i', strtotime($pengingat_terakhir['waktu'])); ?></b>
                · <?= count(daftarUnitRiwayat($pengingat_terakhir['ringkasan'])); ?> unit
                · <span class="<?= $pengingat_terakhir['status'] === 'berhasil' ? '' : 'teks-merah'; ?>"><?= e($pengingat_terakhir['status']); ?></span>
            <?php else: ?>
                <b>belum pernah</b>
            <?php endif; ?>
        </span>
        <span>Saluran aktif: <b><?= e(gabungKata(array_map('namaSaluran', $saluran_notif))); ?></b></span>
        <a href="dashboard.php?menu=riwayat">Lihat riwayat &rarr;</a>
    </section>

<?php elseif ($menu === 'beranda'): ?>
    <!-- ================= BERANDA ================= -->
    <div class="row g-3 beranda-ringkas">
        <?php foreach ([['terlewat', 'Terlewat', $stat_terlewat, 'merah'], ['hari_ini', 'Jatuh tempo hari ini', $stat_hari_ini, 'merah'],
                        ['h1', 'Besok (H-1)', $stat_h1, 'amber'], ['mendatang', 'Mendatang', $stat_mendatang, 'abu']] as [$f, $label, $n, $warna]): ?>
        <div class="col-6 col-lg-3">
            <a class="card kartu-angka <?= $n > 0 ? $warna : ''; ?>" href="dashboard.php?filter=<?= $f; ?>">
                <span class="kartu-label"><?= e($label); ?></span>
                <span class="kartu-nilai"><?= (int) $n; ?></span>
                <span class="kartu-sub">unit belum selesai</span>
            </a>
        </div>
        <?php endforeach; ?>
    </div>

    <section class="card" id="belum-selesai">
        <div class="card-header d-flex justify-content-between align-items-baseline">
            <h2>Unit belum ditandai selesai</h2><span><?= count($belum_selesai); ?> unit</span>
        </div>
        <?php if (!$belum_selesai): ?>
            <div class="kosong">Semua unit sudah ditandai selesai.</div>
        <?php else: $gulir = count($belum_selesai) > 4; ?>
            <div class="beranda-gulir<?= $gulir ? ' bergerak' : ''; ?>" style="--durasi: <?= max(12, count($belum_selesai) * 4); ?>s">
                <div class="beranda-jalur">
                    <div class="beranda-daftar"><?php foreach ($belum_selesai as $u) { echo barisBeranda($u, false); } ?></div>
                    <?php if ($gulir): ?><div class="beranda-daftar" aria-hidden="true"><?php foreach ($belum_selesai as $u) { echo barisBeranda($u, true); } ?></div><?php endif; ?>
                </div>
            </div>
            <div class="card-footer"><span><?= $gulir ? 'Daftar bergerak otomatis; arahkan kursor atau sentuh untuk berhenti. ' : ''; ?>Klik unit untuk membukanya di Daftar Unit.</span><a href="dashboard.php">Buka Daftar Unit &rarr;</a></div>
        <?php endif; ?>
    </section>

<?php elseif ($menu === 'penerima'): ?>
    <!-- ================= PENERIMA ================= -->
    <?php
    $kelola_penerima  = boleh('kelola_penerima');
    $telegram_dipakai = in_array('telegram', $saluran_notif, true);
    $email_dipakai    = in_array('email', $saluran_notif, true);
    ?>
    <div class="label-bagian">Penerima pengingat</div>
    <div class="row">
        <!-- WhatsApp -->
        <div class="col-xl-4 col-lg-6 d-flex">
        <section class="card kartu-saluran flex-fill" id="penerima">
            <div class="card-header d-flex justify-content-between align-items-baseline">
                <h2><i class="fa-brands fa-whatsapp" aria-hidden="true"></i> WhatsApp</h2>
                <span><?= $penerima_aktif; ?> aktif<?= in_array('wa', $saluran_notif, true) ? '' : ' · tidak dipakai'; ?></span>
            </div>
            <?php if (!in_array('wa', $saluran_notif, true)): ?>
                <p class="catatan">WhatsApp sedang tidak dipakai (<code>NOTIF_VIA</code> tanpa <code>wa</code>). Pengingat dikirim lewat saluran lain.</p>
            <?php endif; ?>
            <div class="daftar-penerima">
            <?php if (!$penerima_list): ?>
                <p class="catatan">Belum ada nomor.<?php if ($wa_target_env !== ''): ?> Saat ini pengingat dikirim ke nomor dari pengaturan server (<b><?= e($wa_target_env); ?></b>).<?php endif; ?></p>
            <?php endif; ?>
            <?php foreach ($penerima_list as $p): $aktif = (int) $p['aktif'] === 1; ?>
                <div class="baris-penerima <?= $aktif ? '' : 'nonaktif'; ?>">
                    <div>
                        <div class="nama"><?= e($p['nama']); ?><?= $aktif ? '' : ' <span class="badge tanda">nonaktif</span>'; ?></div>
                        <div class="kode">+<?= e($p['nomor']); ?></div>
                    </div>
                    <?php if ($kelola_penerima): ?>
                    <?= menuPenerima((int) $p['id'], $aktif, 'toggle_penerima', 'hapus_penerima', 'Hapus nomor ini dari penerima WhatsApp?',
                        'Edit', 'data-bs-target="#modalEditWa" data-id="' . (int) $p['id'] . '" data-nama="' . e($p['nama']) . '" data-nomor="' . e($p['nomor']) . '"'); ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if ($kelola_penerima): ?>
            <div class="form-tambah">
                <form method="POST" action="dashboard.php">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="tambah_penerima">
                    <div class="label-kecil">Tambah nomor</div>
                    <input type="text" name="nama" class="form-control mb-2" placeholder="Nama penerima, contoh: Admin Kantor" maxlength="100" required aria-label="Nama penerima WhatsApp">
                    <div class="baris-input">
                        <input type="tel" name="nomor" class="form-control" placeholder="08xxxxxxxxxx" inputmode="numeric" maxlength="20" pattern="[0-9+\(\)\s.\-]+" title="Hanya angka, boleh memakai spasi, tanda - atau +" required aria-label="Nomor WhatsApp">
                        <button type="submit" class="btn btn-primary">Tambah</button>
                    </div>
                    <div class="form-text">Nomor HP Indonesia yang diawali 08.</div>
                </form>
                <form method="POST" action="dashboard.php" class="mt-3">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="uji_wa">
                    <button type="submit" class="btn btn-outline-secondary w-100" <?= setelan('FONNTE_TOKEN') ? '' : 'disabled title="Isi FONNTE_TOKEN di menu Pengaturan dulu"'; ?>><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Kirim percobaan ke penerima aktif</button>
                </form>
            </div>
            <?php endif; ?>
        </section>
        </div>

        <!-- Telegram -->
        <div class="col-xl-4 col-lg-6 d-flex">
        <section class="card kartu-saluran flex-fill" id="telegram">
            <div class="card-header d-flex justify-content-between align-items-baseline">
                <h2><i class="fa-brands fa-telegram" aria-hidden="true"></i> Telegram</h2>
                <span><?= $telegram_aktif; ?> aktif<?= $telegram_dipakai ? '' : ' · tidak dipakai'; ?></span>
            </div>
            <?php if (!$telegram_dipakai): ?>
                <p class="catatan">Telegram belum dipakai. Isi <code>TELEGRAM_BOT_TOKEN</code> dan tambahkan <code>telegram</code> pada <code>NOTIF_VIA</code> di menu Pengaturan.</p>
            <?php endif; ?>
            <div class="daftar-penerima">
            <?php if (!$telegram_list): ?>
                <p class="catatan">Belum ada chat.<?php if ($telegram_env): ?> Saat ini pengingat dikirim ke Chat ID dari pengaturan server (<b><?= e(implode(', ', $telegram_env)); ?></b>).<?php endif; ?></p>
            <?php endif; ?>
            <?php foreach ($telegram_list as $t): $aktif = (int) $t['aktif'] === 1; ?>
                <div class="baris-penerima <?= $aktif ? '' : 'nonaktif'; ?>">
                    <div>
                        <div class="nama"><?= e($t['nama']); ?><?= $aktif ? '' : ' <span class="badge tanda">nonaktif</span>'; ?></div>
                        <div class="kode">ID <?= e($t['chat_id']); ?><?= strncmp($t['chat_id'], '-', 1) === 0 ? ' · grup' : ''; ?></div>
                    </div>
                    <?php if ($kelola_penerima): ?>
                    <?= menuPenerima((int) $t['id'], $aktif, 'toggle_telegram', 'hapus_telegram', 'Hapus chat ini dari penerima Telegram?',
                        'Ubah nama', 'data-bs-target="#modalNamaPenerima" data-aksi="ubah_nama_telegram" data-id="' . (int) $t['id'] . '" data-nama="' . e($t['nama']) . '" data-info="Telegram ID ' . e($t['chat_id']) . '"'); ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php // Hasil tombol "Cari chat": klik Tambah untuk langsung menyimpan ?>
            <?php if ($tg_ditemukan && $kelola_penerima): ?>
                <div class="label-kecil px-20 mt-3">Chat ditemukan</div>
                <?php foreach ($tg_ditemukan as $cid => $c): ?>
                    <div class="baris-penerima ditemukan">
                        <div>
                            <div class="nama"><?= e($c['nama']); ?> <span class="badge tanda"><?= e($c['jenis']); ?></span></div>
                            <div class="kode">ID <?= e((string) $cid); ?></div>
                        </div>
                        <form method="POST" action="dashboard.php">
                            <?= csrf_field(); ?>
                            <input type="hidden" name="aksi" value="tambah_telegram">
                            <input type="hidden" name="nama" value="<?= e($c['nama']); ?>">
                            <input type="hidden" name="chat_id" value="<?= e((string) $cid); ?>">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Tambah</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            </div>
            <?php if ($kelola_penerima): ?>
            <div class="form-tambah">
                <form method="POST" action="dashboard.php">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="tambah_telegram">
                    <div class="label-kecil">Tambah chat</div>
                    <input type="text" name="nama" class="form-control mb-2" placeholder="Nama penerima, contoh: Grup Admin" maxlength="100" required aria-label="Nama penerima Telegram">
                    <div class="baris-input">
                        <input type="text" name="chat_id" class="form-control" placeholder="Chat ID, contoh: -100123…" inputmode="numeric" pattern="-?[0-9]{3,20}" title="Angka; grup diawali tanda minus" required aria-label="Chat ID Telegram">
                        <button type="submit" class="btn btn-primary">Tambah</button>
                    </div>
                    <div class="form-text">Chat ID grup diawali tanda minus.</div>
                </form>
                <form method="POST" action="dashboard.php" class="mt-3">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="uji_telegram">
                    <button type="submit" class="btn btn-outline-secondary w-100" <?= setelan('TELEGRAM_BOT_TOKEN') ? '' : 'disabled title="Isi TELEGRAM_BOT_TOKEN di menu Pengaturan dulu"'; ?>><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Kirim percobaan ke penerima aktif</button>
                </form>
                <form method="POST" action="dashboard.php" class="mt-2">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="cari_telegram">
                    <button type="submit" class="btn btn-outline-secondary w-100" <?= setelan('TELEGRAM_BOT_TOKEN') ? '' : 'disabled title="Isi TELEGRAM_BOT_TOKEN di menu Pengaturan dulu"'; ?>><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Cari chat yang sudah klik Start di bot</button>
                </form>
            </div>
            <?php endif; ?>
        </section>
        </div>

        <!-- Email -->
        <div class="col-xl-4 col-lg-6 d-flex">
        <section class="card kartu-saluran flex-fill" id="email">
            <div class="card-header d-flex justify-content-between align-items-baseline">
                <h2><i class="fa-solid fa-envelope" aria-hidden="true"></i> Email</h2>
                <span><?= $email_aktif; ?> aktif<?= $email_dipakai ? '' : ' · tidak dipakai'; ?></span>
            </div>
            <?php if (!$email_dipakai): ?>
                <p class="catatan">Email belum dipakai untuk pengingat otomatis. Isi <code>SMTP_HOST</code>, <code>SMTP_USER</code>, <code>SMTP_PASS</code>, lalu tambahkan <code>email</code> pada <code>NOTIF_VIA</code> di menu Pengaturan.</p>
            <?php endif; ?>
            <div class="daftar-penerima">
            <?php if (!$email_list): ?>
                <p class="catatan">Belum ada alamat email.<?php if ($email_env): ?> Saat ini pengingat dikirim ke email dari pengaturan server (<b><?= e(implode(', ', $email_env)); ?></b>).<?php endif; ?></p>
            <?php endif; ?>
            <?php foreach ($email_list as $m): $aktif = (int) $m['aktif'] === 1; ?>
                <div class="baris-penerima <?= $aktif ? '' : 'nonaktif'; ?>">
                    <div>
                        <div class="nama"><?= e($m['nama']); ?><?= $aktif ? '' : ' <span class="badge tanda">nonaktif</span>'; ?></div>
                        <div class="kode"><?= e($m['email']); ?></div>
                    </div>
                    <?php if ($kelola_penerima): ?>
                    <?= menuPenerima((int) $m['id'], $aktif, 'toggle_email', 'hapus_email', 'Hapus alamat ini dari penerima Email?',
                        'Edit', 'data-bs-target="#modalEditEmail" data-id="' . (int) $m['id'] . '" data-nama="' . e($m['nama']) . '" data-email="' . e(emailTampil($m['email'])) . '"'); ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if ($kelola_penerima): ?>
            <div class="form-tambah">
                <form method="POST" action="dashboard.php">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="tambah_email">
                    <div class="label-kecil">Tambah email</div>
                    <input type="text" name="nama" class="form-control mb-2" placeholder="Nama penerima, contoh: Admin Kantor" maxlength="100" required aria-label="Nama penerima Email">
                    <div class="baris-input">
                        <div class="input-group input-email">
                            <input type="text" name="email" class="form-control" placeholder="nama" maxlength="150" autocomplete="off" autocapitalize="off" spellcheck="false" required aria-label="Alamat email">
                            <span class="input-group-text">@gmail.com</span>
                        </div>
                        <button type="submit" class="btn btn-primary">Tambah</button>
                    </div>
                    <div class="form-text">Email selain Gmail: ketik alamat lengkapnya.</div>
                </form>
                <form method="POST" action="dashboard.php" class="mt-3">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="aksi" value="uji_email">
                    <button type="submit" class="btn btn-outline-secondary w-100" <?= emailSiap() ? '' : 'disabled title="Isi SMTP_HOST, SMTP_USER, dan SMTP_PASS di menu Pengaturan dulu"'; ?>><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Kirim percobaan ke penerima aktif</button>
                </form>
            </div>
            <?php endif; ?>
        </section>
        </div>
    </div>
    <?php if (!$kelola_penerima): ?>
        <p class="catatan mx-0">Daftar penerima hanya bisa diubah oleh pengguna dengan Akses Penuh. Hubungi pengelola aplikasi bila ada nomor atau chat yang perlu ditambah atau diganti.</p>
    <?php endif; ?>

    <?php if ($kelola_penerima): $od_kode = $od_diatur && !$od_siap ? onedriveKodeMenunggu($pdo) : null; ?>
    <!-- Arsip lampiran -->
    <div class="row mt-2">
    <div class="col-12">
    <section class="card" id="onedrive">
        <div class="card-header d-flex justify-content-between align-items-baseline">
            <h2><i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i> Arsip Lampiran</h2>
            <span><?= ['graph' => 'otomatis · OneDrive', 'email' => 'otomatis · email', 'telegram' => 'otomatis · Telegram'][$od_mode] ?? ($od_manual !== '' ? 'manual' : 'belum aktif'); ?></span>
        </div>
        <p class="arsip-intro">Folder manual hanya menampilkan tombol <b>Buka folder</b> di jendela Lampiran. Arsip otomatis menyalin setiap lampiran baru memakai satu cara yang aktif, dengan urutan prioritas OneDrive langsung → Email → Telegram.</p>
        <div class="row g-0">

            <!-- 1. Folder manual -->
            <div class="col-lg-4 panel-arsip">
                <h3 class="judul-panel"><i class="fa-solid fa-folder-open" aria-hidden="true"></i> Folder arsip <span class="badge tanda">manual</span>
                    <?php if ($od_manual !== ''): ?><span class="badge tanda aktif">tersimpan</span><?php endif; ?></h3>
                <p class="ket">Simpan link folder OneDrive atau TeraBox. Di jendela Lampiran setiap unit muncul tombol <b>Buka folder</b>.</p>
                <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="folder_manual_simpan">
                    <label for="link-manual" class="label-kecil">Link folder</label>
                    <div class="baris-input">
                        <input type="url" id="link-manual" name="link_manual" required maxlength="2000" class="form-control"
                            value="<?= e($od_manual); ?>" placeholder="https://…sharepoint.com/:f:/g/…">
                        <button type="submit" class="btn btn-outline-secondary">Simpan</button>
                    </div>
                    <div class="form-text">OneDrive: Bagikan → Salin link. TeraBox: link berbagi.</div>
                </form>
                <?php if ($od_manual !== ''): ?>
                <div class="aksi-panel">
                    <a href="<?= e($od_manual); ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> Buka folder <?= $od_manual_label; ?></a>
                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Hapus link folder dari aplikasi?')"><?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="folder_manual_hapus"><button type="submit" class="btn btn-link btn-sm">Hapus link</button></form>
                </div>
                <?php if ($od_manual_tb): ?>
                <p class="ket mt-2 mb-0">Link TeraBox hanya untuk melihat dan mengunduh. File ditambahkan pemilik akun di terabox.com. Gunakan untuk data contoh.</p>
                <?php endif; ?>
                <?php endif; ?>
            </div>

            <!-- 2. Grup Telegram -->
            <div class="col-lg-4 panel-arsip">
                <h3 class="judul-panel"><i class="fa-brands fa-telegram" aria-hidden="true"></i> Grup Telegram <span class="badge tanda">otomatis</span>
                    <?php if ($od_mode === 'telegram'): ?><span class="badge tanda aktif">aktif</span><?php endif; ?></h3>
                <p class="ket">Bot pengingat mengirim setiap lampiran baru sebagai file ke grup arsip. Untuk demo / data contoh.</p>
                <?php if (!setelan('TELEGRAM_BOT_TOKEN')): ?>
                    <p class="ket teks-merah mb-0">TELEGRAM_BOT_TOKEN belum diatur (isi di menu Pengaturan).</p>
                <?php else: ?>
                    <?php if ($tg_arsip !== ''): $tg_nama = ambilPengaturan($pdo, 'arsip_telegram_nama'); ?>
                    <div class="status-panel">
                        Grup: <b><?= e($tg_nama ?: 'Grup arsip'); ?></b> <span class="mono">(<?= e($tg_arsip); ?>)</span>
                        <?php if ($od_mode !== 'telegram' && $od_mode !== null): ?><br><span class="teks-merah">Tidak dipakai karena <?= $od_mode === 'graph' ? 'OneDrive langsung' : 'arsip email'; ?> sedang aktif.</span><?php endif; ?>
                        <?php if ($od_mode === 'telegram'): $od_r = onedriveRingkasan($pdo); ?>
                        <br>Terarsip <b><?= $od_r['ok']; ?></b> · gagal <b class="<?= $od_r['gagal'] ? 'teks-merah' : ''; ?>"><?= $od_r['gagal']; ?></b> · lampiran lama <b><?= $od_r['belum']; ?></b>
                        <?php endif; ?>
                    </div>
                    <div class="aksi-panel">
                        <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="arsip_tg_uji">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Kirim file uji</button></form>
                        <?php if ($od_mode === 'telegram' && $od_r['belum'] + $od_r['gagal']): ?>
                        <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="onedrive_sinkron">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Arsipkan lampiran lama</button></form>
                        <?php endif; ?>
                        <form method="POST" action="dashboard.php" onsubmit="return confirm('Hentikan arsip ke grup Telegram?')"><?= csrf_field(); ?>
                            <input type="hidden" name="aksi" value="arsip_tg_hapus"><button type="submit" class="btn btn-link btn-sm teks-merah">Hentikan</button></form>
                    </div>
                    <?php endif; ?>
                    <?php foreach ($tg_arsip_ditemukan as $cid => $c): ?>
                    <div class="baris-penerima ditemukan">
                        <div><div class="nama"><?= e($c['nama']); ?> <span class="badge tanda"><?= e($c['jenis']); ?></span></div><div class="kode">ID <?= e((string) $cid); ?></div></div>
                        <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="arsip_tg_simpan">
                            <input type="hidden" name="chat_id" value="<?= e((string) $cid); ?>"><input type="hidden" name="nama" value="<?= e($c['nama']); ?>">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Pakai grup ini</button></form>
                    </div>
                    <?php endforeach; ?>
                    <form method="POST" action="dashboard.php" class="mt-3"><?= csrf_field(); ?><input type="hidden" name="aksi" value="arsip_tg_simpan">
                        <label for="tg-arsip" class="label-kecil"><?= $tg_arsip !== '' ? 'Ganti grup (Chat ID)' : 'Chat ID grup'; ?></label>
                        <div class="baris-input">
                            <input type="text" id="tg-arsip" name="chat_id" required maxlength="25" inputmode="numeric" class="form-control mono" placeholder="-1001234567890">
                            <button type="submit" class="btn btn-outline-secondary">Simpan</button>
                        </div>
                    </form>
                    <form method="POST" action="dashboard.php" class="mt-2"><?= csrf_field(); ?><input type="hidden" name="aksi" value="arsip_tg_cari">
                        <button type="submit" class="btn btn-outline-secondary btn-sm w-100"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Cari grup yang sudah ada botnya</button></form>
                <?php endif; ?>
            </div>

            <!-- 3. OneDrive kantor (email + Power Automate, atau langsung) -->
            <div class="col-lg-4 panel-arsip">
            <?php if ($od_siap): $od_r = onedriveRingkasan($pdo); $od_tujuan = onedriveTujuan($pdo); ?>
                <h3 class="judul-panel"><i class="fa-brands fa-microsoft" aria-hidden="true"></i> OneDrive langsung <span class="badge tanda">otomatis</span> <span class="badge tanda aktif">aktif</span></h3>
                <div class="status-panel">
                    Akun: <b class="text-break"><?= e((string) ambilPengaturan($pdo, 'onedrive_akun')); ?></b><br>
                    Folder:
                    <?php if ($od_tujuan): ?>
                        <?= $od_tujuan['url'] ? '<a href="' . e($od_tujuan['url']) . '" target="_blank" rel="noopener"><b>' . e($od_tujuan['nama']) . '</b></a>' : '<b>' . e($od_tujuan['nama']) . '</b>'; ?>
                    <?php else: ?>
                        <span class="mono"><?= e(onedriveFolder()); ?></span> <span class="redup">(bawaan)</span>
                    <?php endif; ?><br>
                    Tersimpan <b><?= $od_r['ok']; ?></b> · menunggu <b><?= $od_r['belum']; ?></b> · gagal <b class="<?= $od_r['gagal'] ? 'teks-merah' : ''; ?>"><?= $od_r['gagal']; ?></b>
                </div>
                <form method="POST" action="dashboard.php" class="mt-3"><?= csrf_field(); ?><input type="hidden" name="aksi" value="onedrive_folder">
                    <label for="link-folder" class="label-kecil"><?= $od_tujuan ? 'Ganti folder tujuan' : 'Link folder tujuan'; ?></label>
                    <div class="baris-input">
                        <input type="url" id="link-folder" name="link_folder" required maxlength="2000" class="form-control" placeholder="https://…sharepoint.com/:f:/g/…">
                        <button type="submit" class="btn btn-outline-secondary">Simpan</button>
                    </div>
                </form>
                <div class="aksi-panel">
                    <?php if ($od_r['belum'] + $od_r['gagal']): ?>
                    <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="onedrive_sinkron">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">Salin yang belum tersimpan</button></form>
                    <?php endif; ?>
                    <?php if ($od_tujuan): ?>
                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Hapus link folder dan kembali ke folder bawaan?')"><?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="onedrive_folder_hapus"><button type="submit" class="btn btn-link btn-sm">Folder bawaan</button></form>
                    <?php endif; ?>
                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Putuskan OneDrive? Lampiran baru tidak akan disalin lagi.')"><?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="onedrive_putuskan"><button type="submit" class="btn btn-link btn-sm teks-merah">Putuskan</button></form>
                </div>
                <p class="ket mt-2 mb-0">Lampiran baru langsung disalin saat diunggah; yang gagal dicoba lagi setiap pagi.</p>
            <?php else: $od_arsip = arsipEmail($pdo); $od_r = onedriveRingkasan($pdo); ?>
                <h3 class="judul-panel"><i class="fa-solid fa-envelope" aria-hidden="true"></i> Email + Power Automate <span class="badge tanda">otomatis</span>
                    <?php if ($od_mode === 'email'): ?><span class="badge tanda aktif">aktif</span><?php endif; ?></h3>
                <p class="ket">Setiap lampiran dikirim sebagai email ke alamat arsip, lalu <b>Power Automate</b> menyimpannya ke folder OneDrive kantor.</p>
                <?php if (!emailSiap()): ?>
                    <p class="ket teks-merah">Pengaturan SMTP belum lengkap, jadi email arsip belum bisa dikirim.</p>
                <?php endif; ?>
                <?php if ($od_mode === 'email'): ?>
                <div class="status-panel">Terkirim <b><?= $od_r['ok']; ?></b> · gagal <b class="<?= $od_r['gagal'] ? 'teks-merah' : ''; ?>"><?= $od_r['gagal']; ?></b> · lampiran lama <b><?= $od_r['belum']; ?></b></div>
                <?php endif; ?>
                <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="arsip_email_simpan">
                    <label for="arsip-email" class="label-kecil">Alamat email arsip</label>
                    <div class="baris-input">
                        <input type="email" id="arsip-email" name="arsip_email" required maxlength="190" class="form-control"
                            value="<?= e($od_arsip); ?>" placeholder="corsec@brksyariah.co.id">
                        <button type="submit" class="btn btn-outline-secondary">Simpan</button>
                    </div>
                    <div class="form-text">Subjek: <span class="mono"><?= e(ARSIP_TAG); ?> &lt;kode&gt; - &lt;nama unit&gt;</span>. Panduan alur ada di README.</div>
                </form>
                <?php if ($od_mode === 'email'): ?>
                <div class="aksi-panel">
                    <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="arsip_email_uji">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">Kirim email uji</button></form>
                    <?php if ($od_r['belum'] + $od_r['gagal']): ?>
                    <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="onedrive_sinkron">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">Arsipkan lampiran lama</button></form>
                    <?php endif; ?>
                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Hentikan pengiriman arsip lewat email?')"><?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="arsip_email_hapus"><button type="submit" class="btn btn-link btn-sm teks-merah">Hentikan</button></form>
                </div>
                <?php endif; ?>
                <?php if ($od_diatur): ?>
                <div class="sub-panel">
                    <div class="label-kecil">Cara langsung (Client ID dari tim IT)</div>
                    <?php if ($od_kode): ?>
                    <ol class="ket ps-3 mb-2">
                        <li>Buka <a href="<?= e($od_kode['url']); ?>" target="_blank" rel="noopener"><?= e(preg_replace('#^https?://#', '', $od_kode['url'])); ?></a></li>
                        <li>Masukkan kode <b class="mono od-kode"><?= e($od_kode['kode']); ?></b>, lalu login dengan akun Microsoft pemilik OneDrive.</li>
                        <li>Kembali ke sini dan klik tombol di bawah.</li>
                    </ol>
                    <form method="POST" action="dashboard.php" class="d-inline"><?= csrf_field(); ?><input type="hidden" name="aksi" value="onedrive_cek">
                        <button type="submit" class="btn btn-primary btn-sm">Saya sudah login</button></form>
                    <span class="ket ms-2">Kode berlaku sampai <?= date('H.i', (int) $od_kode['berlaku']); ?></span>
                    <?php else: ?>
                    <form method="POST" action="dashboard.php"><?= csrf_field(); ?><input type="hidden" name="aksi" value="onedrive_mulai">
                        <button type="submit" class="btn btn-outline-secondary btn-sm w-100"><i class="fa-brands fa-microsoft" aria-hidden="true"></i> Hubungkan OneDrive</button></form>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>
            </div>
        </div>
    </section>
    </div>
    </div>
    <?php endif; ?>

<?php else: ?>
    <!-- ================= RIWAYAT KIRIM ================= -->
    <section class="card" id="riwayat">
        <form method="GET" action="dashboard.php" class="bar">
            <input type="hidden" name="menu" value="riwayat">
            <input type="text" name="cari_wa" class="form-control bar-cari" placeholder="Cari unit atau penerima" value="<?= e($cari_wa); ?>" aria-label="Cari unit atau penerima">
            <select name="status_wa" class="form-select bar-pilih" aria-label="Status pengiriman">
                <option value="">Semua status</option>
                <option value="berhasil" <?= $status_wa === 'berhasil' ? 'selected' : ''; ?>>Berhasil</option>
                <option value="sebagian" <?= $status_wa === 'sebagian' ? 'selected' : ''; ?>>Sebagian gagal</option>
                <option value="gagal" <?= $status_wa === 'gagal' ? 'selected' : ''; ?>>Gagal</option>
            </select>
            <label class="bar-tgl" title="Tanggal kirim"><span>Tanggal</span><input type="date" name="tgl_wa" class="form-control" value="<?= e($tgl_wa); ?>" aria-label="Tanggal kirim"></label>
            <button type="submit" class="btn btn-outline-secondary">Cari</button>
            <?php if ($menyaring_riwayat): ?>
                <a href="dashboard.php?menu=riwayat" class="btn btn-link">Hapus filter</a>
            <?php endif; ?>
        </form>
        <div class="table-responsive">
            <table class="tabel-a tabel-riwayat">
                <thead><tr><th style="width:15%">Waktu</th><th style="width:10%">Jenis</th><th style="width:28%">Unit</th><th>Penerima</th><th style="width:17%">Status</th></tr></thead>
                <tbody>
                <?php if (!$riwayat_wa): ?>
                    <tr><td colspan="5"><div class="kosong"><?= $menyaring_riwayat ? 'Tidak ada riwayat yang cocok dengan pencarian.' : 'Belum ada riwayat pengiriman.'; ?></div></td></tr>
                <?php endif; ?>
                <?php foreach ($riwayat_wa as $w):
                    $ok = $w['status'] === 'berhasil';
                    // Hasil per saluran ['wa' => [...], 'telegram' => [...], 'email' => [...]] jika dikirim lewat beberapa saluran sekaligus
                    $per_saluran = array_column(!empty($w['detail']) ? (json_decode($w['detail'], true) ?: []) : [], null, 'saluran');
                ?>
                    <tr>
                        <td data-label="Waktu" class="mono"><?= tglPendek($w['waktu']); ?><br><span class="redup"><?= date('H.i', strtotime($w['waktu'])); ?></span></td>
                        <td data-label="Jenis"><?= e(ucfirst($w['jenis'])); ?></td>
                        <td data-label="Unit">
                            <?php foreach (daftarUnitRiwayat($w['ringkasan']) as $unit): ?>
                                <div><?= e($unit); ?></div>
                            <?php endforeach; ?>
                        </td>
                        <td data-label="Penerima">
                            <?php foreach (array_filter(array_map('trim', explode(',', $w['penerima'])), static fn($n) => $n !== '' && $n !== '-') as $no): ?>
                                <?php $sal = ['tg:' => 'telegram', 'em:' => 'email'][substr($no, 0, 3)] ?? 'wa'; ?>
                                <div class="penerima-riwayat">
                                    <?php if (isset($per_saluran[$sal])):
                                        $ok_sal = !empty($per_saluran[$sal]['ok']);
                                        // Email mencatat alamat yang gagal ("..., gagal ke a@b.com, c@d.com") -> tandai per alamat
                                        if ($ok_sal && $sal === 'email' && preg_match('/gagal ke (.+)$/', (string) $per_saluran[$sal]['pesan'], $cocok)) {
                                            $ok_sal = !in_array(substr($no, 3), array_map('trim', explode(',', $cocok[1])), true);
                                        }
                                    ?>
                                        <span class="<?= $ok_sal ? 'teks-hijau' : 'teks-merah'; ?>" title="<?= $ok_sal ? 'Terkirim' : 'Gagal'; ?>"><?= $ok_sal ? '✓' : '✗'; ?></span>
                                    <?php endif; ?>
                                    <?php if ($sal === 'telegram'): $cid = substr($no, 3); ?>
                                        <?= e($nama_telegram[$cid] ?? 'Telegram'); ?> <span class="kode">Telegram <?= e($cid); ?></span>
                                    <?php elseif ($sal === 'email'): $alamat = substr($no, 3); ?>
                                        <?= e($nama_email[$alamat] ?? 'Email'); ?> <span class="kode"><?= e($alamat); ?></span>
                                    <?php elseif (isset($nama_penerima[$no])): ?>
                                        <?= e($nama_penerima[$no]); ?> <span class="kode">+<?= e($no); ?></span>
                                    <?php else: ?>
                                        <span class="kode">+<?= e($no); ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <?php if (trim($w['penerima']) === '-'): ?><span class="redup">&mdash;</span><?php endif; ?>
                        </td>
                        <td data-label="Status">
                            <?php if ($w['status'] === 'berhasil'): ?>
                                <div class="st hijau">Berhasil</div>
                            <?php elseif ($w['status'] === 'sebagian'): ?>
                                <div class="st amber">Sebagian gagal</div>
                            <?php else: ?>
                                <div class="st merah">Gagal</div>
                            <?php endif; ?>
                            <?php // Alasan gagal: per saluran (pengiriman lewat beberapa saluran sekaligus) atau keterangan biasa ?>
                            <?php // Saluran yang berhasil tetapi gagal ke sebagian penerima (contoh: "Terkirim ke 2 alamat email, gagal ke x@y.com") juga ditampilkan ?>
                            <?php foreach ($per_saluran as $sal => $h): if (empty($h['pesan']) || (!empty($h['ok']) && stripos($h['pesan'], 'gagal') === false)) continue; ?>
                                <div class="st-sub teks-merah"><?= e(namaSaluran($sal) . ': ' . $h['pesan']); ?></div>
                            <?php endforeach; ?>
                            <?php if (!$per_saluran && $w['keterangan'] && (!$ok || stripos($w['keterangan'], 'gagal') !== false)): ?><div class="st-sub teks-merah"><?= e($w['keterangan']); ?></div><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($jumlah_hal_wa > 1): ?>
        <div class="card-footer justify-content-end">
            <?= tombolHalaman($hal_wa, $jumlah_hal_wa, 'hal_wa', 'riwayat'); ?>
        </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

    <?= kakiHalaman(); ?>
</main>

<?php if ($menu === 'penerima' && boleh('kelola_penerima')): ?>
    <!-- Popup Edit Penerima WhatsApp (nama & nomor). Isinya diisi dari tombol "Edit" yang diklik. -->
    <div class="modal fade" id="modalEditWa" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="dashboard.php">
                    <div class="modal-header">
                        <h5 class="modal-title">Edit penerima WhatsApp</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="edit_penerima">
                        <input type="hidden" name="id" value="">
                        <div class="mb-3">
                            <label class="form-label" for="editWaNama">Nama</label>
                            <input type="text" id="editWaNama" name="nama" class="form-control" maxlength="100" required>
                        </div>
                        <label class="form-label" for="editWaNomor">Nomor WhatsApp</label>
                        <input type="tel" id="editWaNomor" name="nomor" class="form-control" maxlength="20" inputmode="tel" pattern="[0-9+\(\)\s.\-]+" title="Hanya angka, boleh memakai spasi, tanda - atau +" required>
                        <div class="form-text">Boleh ditulis 08…, 62…, atau +62…. Ganti nomor ini jika pemiliknya berganti nomor HP.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Popup Edit Penerima Email (nama & alamat). Isinya diisi dari tombol "Edit" yang diklik. -->
    <div class="modal fade" id="modalEditEmail" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="dashboard.php">
                    <div class="modal-header">
                        <h5 class="modal-title">Edit penerima Email</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="edit_email">
                        <input type="hidden" name="id" value="">
                        <div class="mb-3">
                            <label class="form-label" for="editEmailNama">Nama</label>
                            <input type="text" id="editEmailNama" name="nama" class="form-control" maxlength="100" required>
                        </div>
                        <label class="form-label" for="editEmailAlamat">Alamat email</label>
                        <div class="input-group input-email">
                            <input type="text" id="editEmailAlamat" name="email" class="form-control" maxlength="150" autocomplete="off" autocapitalize="off" spellcheck="false" required>
                            <span class="input-group-text">@gmail.com</span>
                        </div>
                        <div class="form-text">Email selain Gmail: ketik alamat lengkapnya.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Popup Ubah Nama Penerima Telegram. Isinya diisi dari tombol "Ubah nama" yang diklik. -->
    <div class="modal fade" id="modalNamaPenerima" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="dashboard.php">
                    <div class="modal-header">
                        <h5 class="modal-title">Ubah nama penerima</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="ubah_nama_telegram">
                        <input type="hidden" name="id" value="">
                        <div class="kode mb-2" data-info></div>
                        <label class="form-label">Nama</label>
                        <input type="text" name="nama" class="form-control" maxlength="100" required>
                        <div class="form-text">Nama ini tampil di daftar penerima dan di Riwayat Kirim.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>
    // Isi popup Edit WA sesuai penerima yang tombolnya diklik
    document.getElementById('modalEditWa').addEventListener('show.bs.modal', (ev) => {
        const tombol = ev.relatedTarget;
        const form = ev.target.querySelector('form');
        if (!tombol) return;
        form.elements['id'].value = tombol.dataset.id;
        form.elements['nama'].value = tombol.dataset.nama;
        form.elements['nomor'].value = '+' + tombol.dataset.nomor;
    });
    document.getElementById('modalEditWa').addEventListener('shown.bs.modal', (ev) => {
        ev.target.querySelector('input[name=nama]').focus();
    });
    // Isi popup Edit Email sesuai penerima yang tombolnya diklik
    document.getElementById('modalEditEmail').addEventListener('show.bs.modal', (ev) => {
        const tombol = ev.relatedTarget;
        const form = ev.target.querySelector('form');
        if (!tombol) return;
        form.elements['id'].value = tombol.dataset.id;
        form.elements['nama'].value = tombol.dataset.nama;
        form.elements['email'].value = tombol.dataset.email;
        // Perbarui tampilan akhiran @gmail.com sesuai alamat yang diisi
        form.elements['email'].dispatchEvent(new Event('input'));
    });
    document.getElementById('modalEditEmail').addEventListener('shown.bs.modal', (ev) => {
        ev.target.querySelector('input[name=nama]').focus();
    });
    // Isi popup Ubah Nama sesuai penerima Telegram yang tombolnya diklik
    document.getElementById('modalNamaPenerima').addEventListener('show.bs.modal', (ev) => {
        const tombol = ev.relatedTarget;
        const form = ev.target.querySelector('form');
        if (!tombol) return;
        // form.elements[...] dipakai karena form.id berarti atribut id milik form, bukan input bernama "id"
        form.elements['aksi'].value = tombol.dataset.aksi;
        form.elements['id'].value = tombol.dataset.id;
        form.elements['nama'].value = tombol.dataset.nama;
        ev.target.querySelector('[data-info]').textContent = tombol.dataset.info;
    });
    document.getElementById('modalNamaPenerima').addEventListener('shown.bs.modal', (ev) => {
        const input = ev.target.querySelector('input[name=nama]');
        input.focus();
        input.select();
    });
    </script>
<?php endif; ?>

<?php if (($menu === 'unit' || $menu === 'beranda') && boleh('kelola_unit')): ?>
    <script>
    // Popup kirim manual: daftar penerima tampil di bawah saluran yang dicentang
    document.addEventListener('change', (ev) => {
        const cek = ev.target.closest('[data-saluran-cek]');
        const daftar = cek && cek.closest('[data-saluran]').querySelector('[data-saluran-penerima]');
        if (daftar) daftar.hidden = !cek.checked;
    });
    // Siap kirim bila minimal satu saluran dicentang dan setiap saluran tercentang punya penerima tercentang
    window.saluranValid = (form) => {
        const dipilih = [...form.querySelectorAll('[data-saluran]')].filter((b) => b.querySelector('[data-saluran-cek]:checked'));
        return dipilih.length > 0 && dipilih.every((b) => {
            const daftar = b.querySelector('[data-saluran-penerima]');
            return !daftar || daftar.querySelector('input:checked');
        });
    };
    </script>
<?php endif; ?>

<?php if (($menu === 'unit' || $menu === 'beranda') && $jatuh_tempo): ?>
    <?php $centang_jt = array_intersect($saluran_notif, $saluran_siap) ?: $saluran_siap; $hari_ini_jt = date('Y-m-d'); ?>
    <!-- Popup Kirim Pengingat Jatuh Tempo: semua unit tenggat hari ini & besok dalam satu pesan -->
    <div class="modal fade" id="modalJatuhTempo" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST" action="dashboard.php" onsubmit="this.querySelector('[type=submit]').disabled = true;">
                    <div class="modal-header">
                        <h5 class="modal-title">Kirim pengingat jatuh tempo</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="kirim_jatuh_tempo">
                        <input type="hidden" name="asal" value="<?= e($menu); ?>">
                        <p class="mb-3">Unit yang dicentang dikirim dalam <b>satu pesan</b>, sama seperti pengingat otomatis pukul 07.00.</p>
                        <div class="d-flex justify-content-between align-items-baseline mb-2">
                            <div class="label-kecil">Unit (tenggat hari ini &amp; besok)</div>
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" id="jtSemua" checked data-jt-semua>
                                <label class="form-check-label small" for="jtSemua">Pilih semua</label>
                            </div>
                        </div>
                        <div class="mb-3">
                            <?php foreach ($jatuh_tempo as $u): $idu = (int) $u['id']; ?>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="unit[]" value="<?= $idu; ?>" id="jtUnit_<?= $idu; ?>" checked data-jt-unit>
                                    <label class="form-check-label" for="jtUnit_<?= $idu; ?>"><?= e('(' . $u['kode_unit'] . ') ' . $u['nama_unit']); ?>
                                        <small class="redup">· <?= $u['tanggal_akhir'] === $hari_ini_jt ? 'hari ini' : 'besok'; ?><?= $u['terakhir_dikirim'] === $hari_ini_jt ? ' · sudah diingatkan hari ini' : ''; ?></small></label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="label-kecil mb-2">Kirim lewat</div>
                        <?= blokKirimLewat('jt', $centang_jt, $saluran_siap, $penerima_pilihan); ?>
                        <div class="form-text">Pesan dikirim ke penerima yang dicentang pada setiap saluran. Pengiriman ini tidak mengubah jadwal pengingat otomatis.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary" data-jt-kirim>Kirim <?= count($jatuh_tempo); ?> unit</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>
    // Popup jatuh tempo: "Pilih semua" & jumlah unit di tombol Kirim mengikuti centang unit
    (() => {
        const modal = document.getElementById('modalJatuhTempo');
        const semua = modal.querySelector('[data-jt-semua]');
        const unit = [...modal.querySelectorAll('[data-jt-unit]')];
        const kirim = modal.querySelector('[data-jt-kirim]');
        const form = modal.querySelector('form');
        const segarkan = () => {
            const n = unit.filter((c) => c.checked).length;
            semua.checked = n === unit.length;
            semua.indeterminate = n > 0 && n < unit.length;
            kirim.textContent = n ? 'Kirim ' + n + ' unit' : 'Pilih unit';
            kirim.disabled = n === 0 || !window.saluranValid(form);
        };
        semua.addEventListener('change', () => { unit.forEach((c) => { c.checked = semua.checked; }); segarkan(); });
        form.addEventListener('change', segarkan);
        segarkan();
    })();
    </script>
<?php endif; ?>

<?php if ($menu === 'unit'): ?>
    <?php if (boleh('kelola_unit')): // Popup tambah & edit hanya untuk Admin dan Staf ?>
    <?php
    // Saluran yang tercentang saat popup dibuka: saluran pengingat otomatis (NOTIF_VIA) yang sudah diatur,
    // atau semua saluran yang sudah diatur bila tidak ada yang cocok
    $centang_awal = array_intersect($saluran_notif, $saluran_siap) ?: $saluran_siap;
    ?>
    <!-- Popup Kirim Pengingat Sekarang: pilih satu atau beberapa saluran. Unit diisi dari tombol yang diklik. -->
    <div class="modal fade" id="modalKirim" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="dashboard.php">
                    <div class="modal-header">
                        <h5 class="modal-title">Kirim pengingat sekarang</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="kirim_wa">
                        <input type="hidden" name="id" value="">
                        <div class="nama mb-3" data-unit></div>
                        <div class="label-kecil mb-2">Kirim lewat</div>
                        <?= blokKirimLewat('kirim', $centang_awal, $saluran_siap, $penerima_pilihan); ?>
                        <div class="form-text">Pesan dikirim ke penerima yang dicentang pada setiap saluran (daftar dari menu Penerima).</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary" data-tombol-kirim>Kirim</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- Popup Tambah Unit (lampiran diunggah per potongan oleh JavaScript di bawah) -->
    <div class="modal fade" id="modalTambah" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="dashboard.php" enctype="multipart/form-data" data-upload="unit-baru">
                    <div class="modal-header">
                        <h5 class="modal-title">Tambah unit</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="simpan">
                        <div class="mb-3">
                            <label class="form-label">Nama unit</label>
                            <input type="text" name="nama_unit" class="form-control" placeholder="contoh: BRKS Cabang Pekanbaru" maxlength="150" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Kode unit</label>
                            <input type="text" name="kode_unit" class="form-control" placeholder="contoh: 105BRKS2026" maxlength="50" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">No. surat <span class="redup fw-normal">(opsional)</span></label>
                            <input type="text" name="no_surat" class="form-control" placeholder="contoh: CTT/105/X/2026" maxlength="100">
                            <div class="form-text">Ikut tertulis di pesan pengingat: "Berdasarkan Nomor Surat".</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Keterangan <span class="redup fw-normal">(opsional)</span></label>
                            <input type="text" name="keterangan" class="form-control" placeholder="contoh: Pgs SPV Operasional" maxlength="100">
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-sm-6">
                                <label class="form-label">Email <span class="redup fw-normal">(opsional)</span></label>
                                <div class="input-group input-email">
                                    <input type="text" name="email" class="form-control" placeholder="nama" maxlength="150" autocomplete="off" autocapitalize="off" spellcheck="false">
                                    <span class="input-group-text">@gmail.com</span>
                                </div>
                                <div class="form-text">Email selain Gmail: ketik alamat lengkapnya.</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">No HP <span class="redup fw-normal">(opsional)</span></label>
                                <div class="input-group">
                                    <span class="input-group-text">+62</span>
                                    <input type="tel" name="no_hp" class="form-control" placeholder="81234567890" inputmode="numeric" maxlength="20" pattern="[0-9+\(\)\s.\-]+" title="Hanya angka, boleh memakai spasi, tanda - atau +">
                                </div>
                            </div>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-6">
                                <label class="form-label">Tanggal awal</label>
                                <input type="date" name="tanggal_awal" class="form-control" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label">Deadline (tanggal akhir)</label>
                                <input type="date" name="tanggal_akhir" class="form-control" required>
                            </div>
                        </div>
                        <label class="form-label">Lampiran <span class="redup fw-normal">(opsional)</span></label>
                        <input type="file" name="lampiran[]" class="form-control" multiple accept="<?= e($accept_lampiran); ?>">
                        <div class="form-text"><?= e($info_lampiran); ?></div>
                        <div class="progress mt-2 d-none" style="height: 6px;" data-progres><div class="progress-bar" role="progressbar" style="width: 0%"></div></div>
                        <div class="small redup mt-1 d-none" data-progres-teks></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan unit</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Popup Edit (diletakkan di luar tabel agar HTML valid) -->
    <?php foreach ($data_tampil as $row): ?>
    <div class="modal fade" id="modalEdit<?= (int) $row['id']; ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="dashboard.php">
                    <div class="modal-header">
                        <h5 class="modal-title">Edit unit</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="update">
                        <input type="hidden" name="id" value="<?= (int) $row['id']; ?>">
                        <div class="mb-3">
                            <label class="form-label">Nama unit</label>
                            <input type="text" name="nama_unit" class="form-control" value="<?= e($row['nama_unit']); ?>" maxlength="150" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Kode unit</label>
                            <input type="text" name="kode_unit" class="form-control" value="<?= e($row['kode_unit']); ?>" maxlength="50" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">No. surat <span class="redup fw-normal">(opsional)</span></label>
                            <input type="text" name="no_surat" class="form-control" value="<?= e($row['no_surat'] ?? ''); ?>" placeholder="contoh: CTT/105/X/2026" maxlength="100">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Keterangan <span class="redup fw-normal">(opsional)</span></label>
                            <input type="text" name="keterangan" class="form-control" value="<?= e($row['keterangan'] ?? ''); ?>" maxlength="100">
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-sm-6">
                                <label class="form-label">Email <span class="redup fw-normal">(opsional)</span></label>
                                <div class="input-group input-email">
                                    <input type="text" name="email" class="form-control" value="<?= e(emailTampil($row['email'] ?? '')); ?>" placeholder="nama" maxlength="150" autocomplete="off" autocapitalize="off" spellcheck="false">
                                    <span class="input-group-text">@gmail.com</span>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label">No HP <span class="redup fw-normal">(opsional)</span></label>
                                <div class="input-group">
                                    <span class="input-group-text">+62</span>
                                    <input type="tel" name="no_hp" class="form-control" value="<?= e(nomorHpForm($row['no_hp'] ?? '')); ?>" placeholder="81234567890" inputmode="numeric" maxlength="20" pattern="[0-9+\(\)\s.\-]+" title="Hanya angka, boleh memakai spasi, tanda - atau +">
                                </div>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-6">
                                <label class="form-label">Tanggal awal</label>
                                <input type="date" name="tanggal_awal" class="form-control" value="<?= e($row['tanggal_awal']); ?>" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label">Deadline (tanggal akhir)</label>
                                <input type="date" name="tanggal_akhir" class="form-control" value="<?= e($row['tanggal_akhir']); ?>" required>
                            </div>
                        </div>
                        <div class="form-text mt-2">Mengubah deadline (memperpanjang) akan mengaktifkan lagi pengingat otomatis dan menghapus status selesai.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

    <?php endif; ?>

    <!-- Popup Lampiran -->
    <?php foreach ($data_tampil as $row): $lampiran_unit = $lampiran_per_unit[(int) $row['id']] ?? []; ?>
    <div class="modal fade" id="modalLampiran<?= (int) $row['id']; ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Lampiran · <?= e($row['nama_unit']); ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <?php if (!$lampiran_unit): ?>
                        <p class="redup small my-2">Belum ada lampiran untuk unit ini.</p>
                    <?php endif; ?>
                    <?php foreach ($lampiran_unit as $l):
                        // Tombol "Lihat" untuk PDF, gambar, Word (.docx), Excel, CSV, TXT (lihat LAMPIRAN_BISA_DILIHAT)
                        $bisa_dilihat = in_array(strtolower($l['ekstensi']), LAMPIRAN_BISA_DILIHAT, true); ?>
                        <div class="baris-penerima">
                            <div class="min-w-0">
                                <div class="nama text-truncate" title="<?= e($l['nama_file']); ?>"><?= e($l['nama_file']); ?></div>
                                <div class="kode">
                                    <?= formatUkuran((int) $l['ukuran']); ?> · <?= tglPendek($l['dibuat_tanggal']) . ' ' . date('H.i', strtotime($l['dibuat_tanggal'])); ?>
                                    <?= $l['diunggah_oleh'] ? '· ' . e($l['diunggah_oleh']) : ''; ?>
                                </div>
                                <?php if ($od_mode !== null || $l['onedrive_status'] !== null): ?>
                                <div class="od-status">
                                    <?php if ($l['onedrive_status'] === 'ok'): ?>
                                        <i class="fa-solid fa-cloud teks-hijau" aria-hidden="true"></i>
                                        <?= $l['onedrive_url'] ? '<a href="' . e($l['onedrive_url']) . '" target="_blank" rel="noopener">Tersimpan di OneDrive</a>' : 'Tersimpan di OneDrive'; ?>
                                    <?php elseif ($l['onedrive_status'] === 'telegram'): ?>
                                        <i class="fa-brands fa-telegram teks-hijau" aria-hidden="true"></i>
                                        <?= $l['onedrive_url'] ? '<a href="' . e($l['onedrive_url']) . '" target="_blank" rel="noopener" title="' . e((string) $l['onedrive_pesan']) . '">Diarsipkan ke grup Telegram</a>' : '<span title="' . e((string) $l['onedrive_pesan']) . '">Diarsipkan ke grup Telegram</span>'; ?>
                                    <?php elseif ($l['onedrive_status'] === 'email'): ?>
                                        <i class="fa-solid fa-paper-plane teks-hijau" aria-hidden="true"></i>
                                        <span title="<?= e((string) $l['onedrive_pesan']); ?>">Dikirim ke arsip OneDrive</span>
                                    <?php elseif ($l['onedrive_status'] === 'gagal'): ?>
                                        <i class="fa-solid fa-cloud teks-merah" aria-hidden="true"></i>
                                        <span class="teks-merah" title="<?= e((string) $l['onedrive_pesan']); ?>">Belum masuk arsip · dicoba lagi otomatis</span>
                                    <?php else: ?>
                                        <i class="fa-regular fa-clock redup" aria-hidden="true"></i> <?= $od_mode ? 'Belum diarsipkan' : 'Arsip otomatis belum aktif'; ?>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                            <div class="aksi">
                                <?php if ($bisa_dilihat): ?>
                                    <a href="lampiran.php?id=<?= (int) $l['id']; ?>&lihat=1" target="_blank" rel="noopener" class="btn btn-link btn-sm">Lihat</a>
                                <?php endif; ?>
                                <a href="lampiran.php?id=<?= (int) $l['id']; ?>" target="_blank" rel="noopener" class="btn btn-link btn-sm">Unduh</a>
                                <?php if (boleh('hapus_data')): ?>
                                <form method="POST" action="dashboard.php" onsubmit="return confirm('Hapus lampiran ini?')">
                                    <?= csrf_field(); ?>
                                    <input type="hidden" name="aksi" value="hapus_lampiran">
                                    <input type="hidden" name="id" value="<?= (int) $l['id']; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Hapus</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php if (boleh('kelola_unit')): ?>
                    <form method="POST" action="dashboard.php" enctype="multipart/form-data" class="form-tambah" data-upload="unit">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="aksi" value="upload_lampiran">
                        <input type="hidden" name="deadline_id" value="<?= (int) $row['id']; ?>">
                        <label class="form-label">Tambah lampiran</label>
                        <input type="file" name="lampiran[]" class="form-control mb-1" multiple required accept="<?= e($accept_lampiran); ?>">
                        <div class="form-text mb-2"><?= e($info_lampiran); ?></div>
                        <div class="progress mb-2 d-none" style="height: 6px;" data-progres><div class="progress-bar" role="progressbar" style="width: 0%"></div></div>
                        <div class="small redup mb-2 d-none" data-progres-teks></div>
                        <button type="submit" class="btn btn-primary w-100">Unggah</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($od_manual !== ''): ?>
                    <div class="od-manual">
                        <a href="<?= e($od_manual); ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary w-100">
                            <i class="fa-solid fa-folder-open" aria-hidden="true"></i> Buka folder <?= $od_manual_label; ?></a>
                        <?php if ($od_manual_tb): ?>
                        <div class="form-text">Link TeraBox hanya untuk melihat/mengunduh arsip. Untuk menambah file, pemilik akun login di <b>terabox.com</b>, buka folder ini, lalu klik <b>Unggah</b>.
                            Saran nama subfolder: <span class="mono od-subfolder"><?= e(namaAmanOneDrive($row['kode_unit'] . ' - ' . $row['nama_unit'])); ?></span></div>
                        <?php else: ?>
                        <div class="form-text">Unggah file secara manual di OneDrive (tombol <b>Unggah</b> atau seret file ke folder).
                            Saran nama subfolder: <span class="mono od-subfolder"><?= e(namaAmanOneDrive($row['kode_unit'] . ' - ' . $row['nama_unit'])); ?></span></div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
<?php endif; ?>

<?= skripBootstrap(); ?>
<script>
        // Popup "Kirim pengingat sekarang": isi unit dari tombol yang diklik; tombol Kirim aktif bila ada saluran dicentang
        const modalKirim = document.getElementById('modalKirim');
        if (modalKirim) {
            const formKirim = modalKirim.querySelector('form');
            const tombolKirim = formKirim.querySelector('[data-tombol-kirim]');
            const aturTombolKirim = () => { tombolKirim.disabled = !window.saluranValid(formKirim); };
            formKirim.addEventListener('change', aturTombolKirim);
            modalKirim.addEventListener('show.bs.modal', (ev) => {
                const tombol = ev.relatedTarget;
                if (!tombol) return;
                formKirim.elements['id'].value = tombol.dataset.id;
                modalKirim.querySelector('[data-unit]').textContent = tombol.dataset.unit;
                aturTombolKirim();
            });
            // Cegah klik ganda saat pesan sedang dikirim
            formKirim.addEventListener('submit', () => { tombolKirim.disabled = true; tombolKirim.textContent = 'Mengirim…'; });
        }

        // Akhiran @gmail.com disembunyikan bila pengguna mengetik alamat email lengkap
        document.querySelectorAll('.input-email').forEach((grup) => {
            const isian = grup.querySelector('input');
            const atur = () => grup.classList.toggle('lengkap', isian.value.includes('@'));
            isian.addEventListener('input', atur);
            atur();
        });

        // Buka kembali modal lampiran setelah upload / hapus
        <?php if ($buka_lampiran > 0): ?>
        document.addEventListener('DOMContentLoaded', () => {
            const el = document.getElementById('modalLampiran<?= $buka_lampiran; ?>');
            if (el) bootstrap.Modal.getOrCreateInstance(el).show();
        });
        <?php endif; ?>

        // ---------------------------------------------------------------
        // Upload lampiran per potongan (melewati batas 4,5 MB per request Vercel)
        // Alur: lampiran_mulai -> lampiran_bagian (berulang, 768 KB) -> lampiran_selesai
        // ---------------------------------------------------------------
        const CSRF_TOKEN = <?= json_encode(csrf_token()); ?>;
        let sedangUpload = false;
        window.addEventListener('beforeunload', (e) => { if (sedangUpload) { e.preventDefault(); e.returnValue = ''; } });

        // Buat FormData berisi token CSRF + penanda ajax + data yang diberikan
        function dataForm(isi) {
            const f = new FormData();
            f.append('csrf_token', CSRF_TOKEN);
            f.append('ajax', '1');
            Object.entries(isi).forEach(([k, v]) => f.append(k, v));
            return f;
        }

        // Kirim data ke dashboard.php dan baca balasan JSON; coba ulang s/d 3x bila jaringan putus
        async function kirim(form, ulang = 3) {
            for (let coba = 1; ; coba++) {
                try {
                    const res = await fetch('dashboard.php', { method: 'POST', body: form, credentials: 'same-origin' });
                    let json;
                    try { json = await res.json(); } catch (_) { throw new Error('Respon server tidak valid (HTTP ' + res.status + ')'); }
                    if (!json.ok) { const err = new Error(json.pesan || 'Gagal'); err.final = true; throw err; }
                    return json;
                } catch (err) {
                    if (err.final || coba >= ulang) throw err;
                    await new Promise((r) => setTimeout(r, 1000 * coba)); // jaringan putus: coba lagi
                }
            }
        }

        // Alamat halaman ini (filter & halaman tabel tetap) + parameter baru, tanpa pesan / popup lama
        function alamatKembali(tambah) {
            const u = new URL(window.location.href);
            ['status', 'lampiran'].forEach((k) => u.searchParams.delete(k));
            Object.entries(tambah).forEach(([k, v]) => u.searchParams.set(k, v));
            u.hash = '';
            return u.toString();
        }

        // Unggah 1 file: daftarkan -> kirim potongan satu per satu -> tandai selesai
        async function unggahLampiran(deadlineId, file, onProgres) {
            const mulai = await kirim(dataForm({ aksi: 'lampiran_mulai', deadline_id: deadlineId, nama: file.name, ukuran: file.size }));
            const ukuran = mulai.ukuran_bagian;
            const jumlah = Math.ceil(file.size / ukuran);
            for (let i = 0; i < jumlah; i++) {
                const f = dataForm({ aksi: 'lampiran_bagian', id: mulai.id, urutan: i });
                f.append('bagian', file.slice(i * ukuran, (i + 1) * ukuran), 'bagian.bin');
                await kirim(f);
                onProgres((i + 1) / jumlah);
            }
            await kirim(dataForm({ aksi: 'lampiran_selesai', id: mulai.id }));
        }

        // Unggah semua file yang dipilih secara berurutan sambil memperbarui progress bar
        async function unggahSemua(form, deadlineId, files) {
            const bar = form.querySelector('[data-progres]');
            const teks = form.querySelector('[data-progres-teks]');
            bar.classList.remove('d-none'); teks.classList.remove('d-none');
            const gagal = [];
            for (let n = 0; n < files.length; n++) {
                const file = files[n];
                try {
                    await unggahLampiran(deadlineId, file, (p) => {
                        const total = (n + p) / files.length;
                        bar.firstElementChild.style.width = Math.round(total * 100) + '%';
                        teks.textContent = `Mengunggah ${file.name} (${n + 1}/${files.length}) — ${Math.round(p * 100)}%`;
                    });
                } catch (err) {
                    gagal.push(err.message.includes(file.name) ? err.message : `${file.name}: ${err.message}`);
                }
            }
            return gagal;
        }

        // Form yang berisi lampiran diambil alih JavaScript (unit baru disimpan dulu, lalu file diunggah)
        document.querySelectorAll('form[data-upload]').forEach((form) => {
            form.addEventListener('submit', async (e) => {
                const input = form.querySelector('input[type=file][name="lampiran[]"]');
                const files = input ? [...input.files] : [];
                if (form.dataset.upload === 'unit-baru' && files.length === 0) return; // tanpa lampiran: kirim biasa
                e.preventDefault();

                const tombol = form.querySelector('button[type=submit]');
                tombol.disabled = true;
                sedangUpload = true;
                try {
                    let deadlineId, tujuan;
                    if (form.dataset.upload === 'unit-baru') {
                        const data = new FormData(form);
                        data.delete('lampiran[]');
                        data.append('ajax', '1');
                        deadlineId = (await kirim(data, 1)).id;
                        tujuan = alamatKembali({ status: 'success_add' });
                    } else {
                        deadlineId = form.querySelector('[name=deadline_id]').value;
                        tujuan = alamatKembali({ lampiran: deadlineId });
                    }
                    const gagal = await unggahSemua(form, deadlineId, files);
                    sedangUpload = false;
                    if (gagal.length) alert('Sebagian lampiran gagal diunggah:\n\n' + gagal.join('\n'));
                    window.location.href = tujuan;
                } catch (err) {
                    sedangUpload = false;
                    tombol.disabled = false;
                    alert(err.message);
                }
            });
        });

        // ---------------------------------------------------------------
        // Daftar file yang dipilih + tombol Lihat & ✕ SEBELUM data disimpan.
        // File belum dikirim ke server: pratinjau dibuka langsung dari laptop/HP user.
        // ---------------------------------------------------------------
        const MAKS_BYTE = <?= LAMPIRAN_MAKS_BYTE; ?>;
        const TIPE_BOLEH = <?= json_encode(array_keys(LAMPIRAN_TIPE)); ?>;
        const TIPE_LIHAT = <?= json_encode(LAMPIRAN_BISA_DILIHAT); ?>;
        const ekstensi = (nama) => (nama.includes('.') ? nama.split('.').pop() : '').toLowerCase();
        const ukuranTeks = (b) => b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';

        document.querySelectorAll('input[type=file][name="lampiran[]"]').forEach((input) => {
            let terpilih = [];   // file yang akan diunggah
            let dilewati = [];   // file yang ditolak (terlalu besar / tipe tidak diizinkan)
            const daftar = document.createElement('ul');
            daftar.className = 'list-group daftar-pilihan mt-2';
            input.insertAdjacentElement('afterend', daftar);

            // Samakan isi <input type=file> dengan daftar (dipakai saat tombol Simpan/Unggah ditekan)
            const sinkron = () => {
                const dt = new DataTransfer();
                terpilih.forEach((f) => dt.items.add(f));
                input.files = dt.files;
            };

            const gambar = () => {
                daftar.innerHTML = '';
                terpilih.forEach((file, i) => {
                    const li = document.createElement('li');
                    li.className = 'list-group-item d-flex align-items-center gap-2';
                    const nama = Object.assign(document.createElement('span'), { className: 'text-truncate flex-grow-1', textContent: file.name, title: file.name });
                    const ukuran = Object.assign(document.createElement('span'), { className: 'text-secondary small text-nowrap', textContent: ukuranTeks(file.size) });
                    li.append(nama, ukuran);
                    if (TIPE_LIHAT.includes(ekstensi(file.name))) {
                        const lihat = Object.assign(document.createElement('button'), { type: 'button', className: 'btn btn-sm btn-outline-success py-0', title: 'Lihat sebelum disimpan' });
                        lihat.innerHTML = '<i class="fa-solid fa-eye me-1"></i>Lihat';
                        lihat.onclick = () => bukaPratinjauLokal(file);
                        li.appendChild(lihat);
                    }
                    const hapus = Object.assign(document.createElement('button'), { type: 'button', className: 'btn btn-sm btn-outline-danger py-0', title: 'Batalkan file ini', textContent: '✕' });
                    hapus.onclick = () => { terpilih.splice(i, 1); sinkron(); gambar(); };
                    li.appendChild(hapus);
                    daftar.appendChild(li);
                });
                dilewati.forEach(([file, alasan]) => {
                    const li = Object.assign(document.createElement('li'), { className: 'list-group-item list-group-item-danger small' });
                    li.textContent = '✕ ' + file.name + ' — ' + alasan + ' (tidak ikut diunggah)';
                    daftar.appendChild(li);
                });
            };

            // Memilih file lagi = MENAMBAH ke daftar (bukan mengganti); file yang sama tidak dobel
            input.addEventListener('change', () => {
                dilewati = [];
                [...input.files].forEach((f) => {
                    if (!TIPE_BOLEH.includes(ekstensi(f.name))) dilewati.push([f, 'tipe file tidak diizinkan']);
                    else if (f.size > MAKS_BYTE) dilewati.push([f, 'melebihi <?= formatUkuran(LAMPIRAN_MAKS_BYTE); ?>']);
                    else if (f.size === 0) dilewati.push([f, 'file kosong']);
                    else if (!terpilih.some((t) => t.name === f.name && t.size === f.size)) terpilih.push(f);
                });
                sinkron();
                gambar();
            });

            // Form dikosongkan (reset) -> kosongkan juga daftarnya
            input.form && input.form.addEventListener('reset', () => { terpilih = []; dilewati = []; gambar(); });
        });

        // Popup pratinjau file lokal: PDF & gambar ditampilkan browser,
        // Word/Excel/CSV/TXT lewat vendor/pratinjau.html di iframe sandbox (sama seperti tombol Lihat lampiran)
        const popup = document.createElement('div');
        popup.id = 'pratinjauLokal';
        popup.innerHTML = '<div class="kotak"><div class="bilah"><strong class="text-truncate flex-grow-1"></strong>'
            + '<span class="badge bg-warning text-dark">Belum disimpan</span>'
            + '<button type="button" class="btn btn-sm btn-secondary">Tutup</button></div><div class="wadah"></div></div>';
        document.body.appendChild(popup);
        let urlLokal = null;
        const tutupPratinjau = () => {
            popup.classList.remove('tampil');
            popup.querySelector('.wadah').innerHTML = '';
            if (urlLokal) { URL.revokeObjectURL(urlLokal); urlLokal = null; }
        };
        popup.querySelector('.bilah button').onclick = tutupPratinjau;
        popup.addEventListener('click', (e) => { if (e.target === popup) tutupPratinjau(); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && popup.classList.contains('tampil')) { e.stopPropagation(); tutupPratinjau(); } }, true);

        function bukaPratinjauLokal(file) {
            tutupPratinjau();
            const ext = ekstensi(file.name);
            const wadah = popup.querySelector('.wadah');
            popup.querySelector('.bilah strong').textContent = file.name;
            if (['jpg', 'jpeg', 'png', 'webp'].includes(ext)) {
                urlLokal = URL.createObjectURL(file);
                wadah.appendChild(Object.assign(document.createElement('img'), { src: urlLokal, alt: file.name }));
            } else if (ext === 'pdf') {
                urlLokal = URL.createObjectURL(new Blob([file], { type: 'application/pdf' }));
                wadah.appendChild(Object.assign(document.createElement('iframe'), { src: urlLokal, title: file.name }));
            } else {
                const frame = document.createElement('iframe');
                frame.setAttribute('sandbox', 'allow-scripts allow-popups allow-popups-to-escape-sandbox');
                frame.title = file.name;
                frame.addEventListener('load', async () => {
                    const buf = await file.arrayBuffer();
                    frame.contentWindow.postMessage({ ext, buf }, '*', [buf]);
                }, { once: true });
                frame.src = 'vendor/pratinjau.html';
                wadah.appendChild(frame);
            }
            popup.classList.add('tampil');
        }

        // Daftarkan service worker (sw.js) agar aplikasi bisa di-"Install" seperti aplikasi HP (PWA)
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => navigator.serviceWorker.register('sw.js').catch(() => {}));
        }
    </script>
</body>
</html>
