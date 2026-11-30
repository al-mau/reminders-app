<?php
/**
 * ARSIP LAMPIRAN (nama file tetap onedrive.php agar pemanggil lama tidak berubah)
 *
 * 1. Folder arsip manual: link folder OneDrive/SharePoint atau TeraBox yang ditempel di menu
 *    Penerima → Arsip Lampiran (cadangan ONEDRIVE_FOLDER_LINK). Aplikasi hanya menampilkan tombol
 *    "Buka folder" di jendela Lampiran; tidak ada file yang dikirim otomatis.
 * 2. Arsip ke grup Telegram (untuk demo / data contoh): bot pengingat (TELEGRAM_BOT_TOKEN) mengirim
 *    setiap lampiran baru sebagai file ke grup arsip (chat id di kartu atau TELEGRAM_ARSIP_CHAT_ID).
 *
 * Bila pengiriman ke grup gagal (jaringan), lampiran ditandai "gagal" dan dicoba lagi otomatis oleh
 * cron pengingat setiap pagi (maks. ONEDRIVE_MAKS_COBA kali). Status lama 'ok' / 'email' adalah riwayat
 * dari fitur salinan OneDrive langsung & arsip email yang sudah dihapus.
 */

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/skema.php';
require_once __DIR__ . '/setelan.php';   // ambilPengaturan(), simpanPengaturan(), setelan()
require_once __DIR__ . '/email.php';
require_once __DIR__ . '/fonnte.php';

const ONEDRIVE_MAKS_COBA = 5;

/** Cara arsip otomatis yang aktif: 'telegram' (grup arsip) atau null */
function onedriveMode(PDO $pdo): ?string
{
    return arsipTelegram($pdo) !== '' && setelan('TELEGRAM_BOT_TOKEN') ? 'telegram' : null;
}

/** Chat id grup Telegram arsip: pengaturan dashboard, cadangan TELEGRAM_ARSIP_CHAT_ID */
function arsipTelegram(PDO $pdo): string
{
    return trim((string) (ambilPengaturan($pdo, 'arsip_telegram') ?? env('TELEGRAM_ARSIP_CHAT_ID', '')));
}

/** Kata kerja hasil penyalinan per cara, untuk pesan di dashboard */
function labelArsip(?string $mode): string
{
    return $mode === 'telegram' ? 'diarsipkan ke grup Telegram' : 'diarsipkan';
}

/** Tautan pesan Telegram (hanya untuk supergroup/channel: chat id -100...; dibuka oleh anggota grup) */
function tautanPesanTelegram(string $chatId, int $pesanId): string
{
    return str_starts_with($chatId, '-100') && $pesanId > 0 ? 'https://t.me/c/' . substr($chatId, 4) . '/' . $pesanId : '';
}

/** Kirim satu file ke grup arsip Telegram; grup yang di-upgrade ke supergroup diikuti otomatis */
function kirimFileArsipTelegram(PDO $pdo, string $namaFile, string $isi, string $caption): array
{
    $chat  = arsipTelegram($pdo);
    $hasil = kirimDokumenTelegram($chat, $namaFile, $isi, $caption);
    if (!$hasil['ok'] && !empty($hasil['chat_baru'])) {
        $chat = $hasil['chat_baru'];
        simpanPengaturan($pdo, 'arsip_telegram', $chat);
        $hasil = kirimDokumenTelegram($chat, $namaFile, $isi, $caption);
    }
    $hasil['chat'] = $chat;
    return $hasil;
}

// -------------------------------------------------------------------
// Folder arsip manual (link OneDrive / SharePoint / TeraBox)
// -------------------------------------------------------------------

/** Pastikan link berasal dari OneDrive/SharePoint (https). @throws RuntimeException */
function periksaLinkOneDrive(string $link): string
{
    $link = trim($link);
    $host = strtolower((string) parse_url($link, PHP_URL_HOST));
    $dikenal = $host === '1drv.ms' || $host === 'onedrive.live.com'
        || str_ends_with($host, '.sharepoint.com') || str_ends_with($host, '.sharepoint.cn');
    if (!preg_match('#^https://#i', $link) || !$dikenal || strlen($link) > 2000) {
        throw new RuntimeException('Link tidak dikenali. Gunakan link folder dari OneDrive/SharePoint (Bagikan → Salin link).');
    }
    return $link;
}

/** Domain resmi TeraBox (link berbagi: hanya untuk melihat/mengunduh, tidak bisa diunggahi lewat link) */
const DOMAIN_TERABOX = ['terabox.com', '1024terabox.com', '1024tera.com', 'teraboxapp.com', 'terabox.app',
    'freeterabox.com', 'teraboxshare.com', '4funbox.com', 'mirrobox.com', 'nephobox.com', 'momerybox.com', 'tibibox.com'];

/** Jenis link folder manual: 'terabox' atau 'onedrive' */
function jenisLinkFolder(string $link): string
{
    $host = strtolower((string) parse_url($link, PHP_URL_HOST));
    foreach (DOMAIN_TERABOX as $d) {
        if ($host === $d || str_ends_with($host, '.' . $d)) {
            return 'terabox';
        }
    }
    return 'onedrive';
}

/** Link folder untuk upload manual: OneDrive/SharePoint atau TeraBox (https). @throws RuntimeException */
function periksaLinkFolderManual(string $link): string
{
    $link = trim($link);
    if (preg_match('#^https://#i', $link) && strlen($link) <= 2000 && jenisLinkFolder($link) === 'terabox') {
        return $link;
    }
    try {
        return periksaLinkOneDrive($link);
    } catch (RuntimeException $e) {
        throw new RuntimeException('Link tidak dikenali. Gunakan link folder OneDrive/SharePoint (Bagikan → Salin link) atau link berbagi TeraBox.');
    }
}

/** Link folder untuk upload manual (tombol "Buka folder ..."); cadangan ONEDRIVE_FOLDER_LINK */
function linkFolderManual(PDO $pdo): string
{
    return trim((string) (ambilPengaturan($pdo, 'onedrive_link_manual') ?? env('ONEDRIVE_FOLDER_LINK', '')));
}

// -------------------------------------------------------------------
// Arsip lampiran ke grup Telegram
// -------------------------------------------------------------------

/** Nama file yang aman (tanpa " * : < > ? / \ | dan tanpa titik/spasi di ujung) */
function namaAmanOneDrive(string $nama): string
{
    $nama = trim(preg_replace('/["*:<>?\/\\\\|\x00-\x1F]+/u', '-', $nama), " .");
    return $nama !== '' ? potong($nama, 120) : 'lampiran';
}

/** Isi lengkap file lampiran (utuh atau gabungan potongan) */
function isiLampiran(PDO $pdo, array $lamp): string
{
    if ((int) $lamp['jumlah_bagian'] === 0) {
        $stmt = $pdo->prepare("SELECT isi FROM lampiran WHERE id = ?");
        $stmt->execute([(int) $lamp['id']]);
        return (string) $stmt->fetchColumn();
    }
    $stmt = $pdo->prepare("SELECT isi FROM lampiran_bagian WHERE lampiran_id = ? ORDER BY urutan");
    $stmt->execute([(int) $lamp['id']]);
    return implode('', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Arsipkan satu lampiran ke grup Telegram dan catat hasilnya di tabel lampiran.
 * Tidak pernah melempar error: hasil dikembalikan agar upload ke aplikasi tetap dianggap berhasil.
 * @return array{ok: bool, pesan: string}
 */
function onedriveUnggah(PDO $pdo, int $lampiranId): array
{
    $stmt = $pdo->prepare(
        "SELECT l.id, l.nama_file, l.ukuran, l.jumlah_bagian, l.diunggah_oleh, l.dibuat_tanggal, d.kode_unit, d.nama_unit, d.no_surat
         FROM lampiran l JOIN deadline d ON d.id = l.deadline_id WHERE l.id = ? AND l.selesai = 1"
    );
    $stmt->execute([$lampiranId]);
    $lamp = $stmt->fetch();
    if (!$lamp) {
        return ['ok' => false, 'pesan' => 'Lampiran tidak ditemukan'];
    }

    try {
        if (onedriveMode($pdo) !== 'telegram') {
            return ['ok' => false, 'pesan' => 'Arsip grup Telegram belum diatur'];
        }
        return arsipKirimTelegram($pdo, $lamp);
    } catch (Throwable $e) {
        $pesan = potong($e->getMessage(), 250);
        error_log("Arsip lampiran gagal (lampiran $lampiranId): $pesan");
        $pdo->prepare("UPDATE lampiran SET onedrive_status = 'gagal', onedrive_pesan = ?, onedrive_coba = onedrive_coba + 1 WHERE id = ?")
            ->execute([$pesan, $lampiranId]);
        return ['ok' => false, 'pesan' => $pesan];
    }
}

/** Kirim lampiran sebagai file ke grup arsip Telegram */
function arsipKirimTelegram(PDO $pdo, array $lamp): array
{
    $h = fn($t) => htmlspecialchars((string) $t, ENT_NOQUOTES, 'UTF-8');
    $tagar = '#' . trim(preg_replace('/[^\p{L}\p{N}_]+/u', '_', (string) $lamp['kode_unit']), '_');
    $caption = "📎 <b>Arsip lampiran</b> " . $h($tagar) . "\n"
        . 'Unit: ' . $h($lamp['kode_unit'] . ' - ' . $lamp['nama_unit']) . "\n"
        . 'No. surat: ' . $h($lamp['no_surat'] ?: '-') . "\n"
        . 'File: ' . $h($lamp['nama_file']) . "\n"
        . 'Diunggah: ' . date('d-m-Y H.i', strtotime((string) $lamp['dibuat_tanggal'])) . ($lamp['diunggah_oleh'] ? ' oleh ' . $h($lamp['diunggah_oleh']) : '');
    $hasil = kirimFileArsipTelegram($pdo, namaAmanOneDrive($lamp['nama_file']), isiLampiran($pdo, $lamp), $caption);
    if (!$hasil['ok']) {
        throw new RuntimeException('Telegram: ' . $hasil['pesan']);
    }
    $pdo->prepare("UPDATE lampiran SET onedrive_status = 'telegram', onedrive_url = ?, onedrive_pesan = ?, onedrive_coba = onedrive_coba + 1 WHERE id = ?")
        ->execute([tautanPesanTelegram($hasil['chat'], (int) ($hasil['message_id'] ?? 0)) ?: null,
            potong('Dikirim ke grup Telegram ' . $hasil['chat'] . ' pada ' . date('d-m-Y H.i'), 250), (int) $lamp['id']]);
    return ['ok' => true, 'pesan' => 'Diarsipkan ke grup Telegram'];
}

/** Arsipkan lampiran yang baru disimpan (dipanggil setelah upload di dashboard); diam bila arsip belum diatur */
function onedriveSalinBaru(PDO $pdo, array $lampiranIds): ?array
{
    if (!$lampiranIds || onedriveMode($pdo) === null) {
        return null;
    }
    $ok = 0;
    $alasan = '';
    foreach ($lampiranIds as $id) {
        $hasil = onedriveUnggah($pdo, (int) $id);
        if ($hasil['ok']) {
            $ok++;
        } else {
            $alasan = $hasil['pesan'];
        }
    }
    return ['ok' => $ok, 'gagal' => count($lampiranIds) - $ok, 'alasan' => $alasan];
}

/**
 * Coba lagi lampiran yang belum terarsip (belum pernah / gagal), terlama dulu.
 * Dipanggil cron pengingat setiap pagi dan tombol "Kirim lampiran yang belum diarsipkan".
 * @return array{ok: int, gagal: int}
 */
function onedriveSinkronTertunda(PDO $pdo, int $batas = 10, bool $termasukLama = false): array
{
    if (onedriveMode($pdo) === null) {
        return ['ok' => 0, 'gagal' => 0];
    }
    // Cron hanya mengulang yang gagal; lampiran lama (belum pernah dicoba) hanya lewat tombol di kartu Telegram
    $stmt = $pdo->prepare(
        "SELECT id FROM lampiran WHERE selesai = 1 AND (onedrive_status = 'gagal'" . ($termasukLama ? ' OR onedrive_status IS NULL' : '') . ")
           AND onedrive_coba < ? ORDER BY id LIMIT " . max(1, $batas)
    );
    $stmt->execute([ONEDRIVE_MAKS_COBA]);
    $hasil = ['ok' => 0, 'gagal' => 0];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $hasil[onedriveUnggah($pdo, (int) $id)['ok'] ? 'ok' : 'gagal']++;
    }
    return $hasil;
}

/** Jumlah lampiran per status arsip untuk kartu di menu Penerima ('ok' / 'email' = riwayat fitur yang sudah dihapus) */
function onedriveRingkasan(PDO $pdo): array
{
    $r = $pdo->query(
        "SELECT COALESCE(SUM(onedrive_status IN ('ok', 'email', 'telegram')), 0) AS ok,
                COALESCE(SUM(onedrive_status = 'gagal'), 0) AS gagal,
                COALESCE(SUM(onedrive_status IS NULL), 0) AS belum
         FROM lampiran WHERE selesai = 1"
    )->fetch();
    return array_map('intval', $r ?: ['ok' => 0, 'gagal' => 0, 'belum' => 0]);
}
