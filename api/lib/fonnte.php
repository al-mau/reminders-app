<?php
/**
 * Helper pengiriman notifikasi: WhatsApp (via Fonnte), Telegram Bot, dan/atau Email (lib/email.php).
 *  - NOTIF_VIA          : saluran yang dipakai, dipisah koma: "wa" (default), "telegram", "email",
 *                         contoh "wa,telegram,email" untuk ketiganya
 *  - TELEGRAM_BOT_TOKEN : token bot dari @BotFather
 *  - TELEGRAM_CHAT_ID   : chat id penerima (orang atau grup), bisa lebih dari 1 dipisah koma
 *  - FONNTE_TOKEN (Environment Variable) : token device dari dashboard fonnte.com
 *  - Nomor penerima diatur dari dashboard (tabel wa_penerima, bisa lebih dari 1 nomor).
 *    Jika belum ada nomor aktif di dashboard, dipakai WA_TARGET dari Environment Variables.
 */
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/skema.php';
require_once __DIR__ . '/setelan.php';   // setelan(): token & SMTP dari menu Pengaturan atau .env
require_once __DIR__ . '/email.php';

/**
 * Rapikan nomor WA ke format internasional tanpa simbol.
 * Contoh: "0812-3456-7890" -> "6281234567890". Bisa banyak nomor dipisah koma.
 */
function normalisasiNomorWa(string $nomor): string
{
    $hasil = [];
    foreach (explode(',', $nomor) as $n) {
        $n = preg_replace('/\D/', '', $n);
        if ($n === '') {
            continue;
        }
        if (substr($n, 0, 1) === '0') {
            $n = '62' . substr($n, 1);
        }
        $hasil[] = $n;
    }
    return implode(',', $hasil);
}

/** Validasi 1 nomor WA hasil normalisasi (62xxxxxxxxx, 10-15 digit) */
function nomorWaValid(string $nomor): bool
{
    return (bool) preg_match('/^62\d{8,13}$/', $nomor);
}

/**
 * Periksa nomor WA yang diketik admin saat menambah/mengedit penerima (aturan lebih ketat
 * dari nomorWaValid agar salah ketik tidak tersimpan; nomor lama tetap bisa dikirimi).
 * - Hanya angka, spasi, dan tanda + - ( ) . yang boleh; huruf ditolak, tidak dibuang diam-diam.
 * - Harus nomor HP Indonesia: 08 + 8-11 digit (10-13 digit), atau 628 + 8-11 digit.
 * @return array{0: ?string, 1: ?string} [nomor 62xxx, null] jika valid, atau [null, pesan kesalahan]
 */
function periksaNomorWaBaru(string $input): array
{
    $input = trim($input);
    if (preg_match('/[^\d\s+\-().]/', $input)) {
        return [null, 'Nomor WA hanya boleh berisi angka (boleh memakai spasi, tanda - atau +).'];
    }
    $nomor = normalisasiNomorWa($input);
    if (!preg_match('/^628\d{8,11}$/', $nomor)) {
        return [null, 'Nomor WA harus nomor HP Indonesia 10–13 digit yang diawali 08 (contoh: 081234567890).'];
    }
    return [$nomor, null];
}

/**
 * Daftar nomor penerima aktif: dari dashboard (tabel wa_penerima),
 * atau WA_TARGET jika belum ada nomor aktif.
 */
function daftarNomorPenerima(): array
{
    global $pdo;

    $nomor = [];
    try {
        pastikanTabelTambahan($pdo);
        $nomor = $pdo->query("SELECT nomor FROM wa_penerima WHERE aktif = 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        error_log('Gagal membaca wa_penerima: ' . $e->getMessage());
    }

    if (!$nomor) {
        $env   = normalisasiNomorWa((string) env('WA_TARGET', ''));
        $nomor = $env === '' ? [] : explode(',', $env);
    }

    return array_values(array_unique(array_filter($nomor, 'nomorWaValid')));
}

/** Saluran notifikasi yang aktif menurut NOTIF_VIA, contoh: ['wa'], ['wa', 'telegram'], ['wa', 'telegram', 'email'] */
function saluranNotifikasi(): array
{
    $pilihan = array_map('trim', preg_split('/[,;+ ]+/', strtolower((string) setelan('NOTIF_VIA', 'wa'))));
    $saluran = array_values(array_intersect(['wa', 'telegram', 'email'], $pilihan));
    return $saluran ?: ['wa'];
}

/** Saluran yang pengaturannya sudah lengkap (token / SMTP terisi) -> bisa dipilih di tombol kirim manual */
function saluranSiap(): array
{
    return array_keys(array_filter([
        'wa'       => (string) setelan('FONNTE_TOKEN', '') !== '',
        'telegram' => (string) setelan('TELEGRAM_BOT_TOKEN', '') !== '',
        'email'    => emailSiap(),
    ]));
}

/** Validasi chat id Telegram: angka; grup/channel diawali tanda minus (contoh -1001234567890) */
function chatIdTelegramValid(string $id): bool
{
    return (bool) preg_match('/^-?\d{3,20}$/', $id);
}

/**
 * Daftar chat id Telegram penerima aktif: dari dashboard (tabel telegram_penerima),
 * atau TELEGRAM_CHAT_ID jika belum ada chat aktif (sama seperti nomor WA & WA_TARGET).
 */
function daftarChatTelegram(): array
{
    global $pdo;

    $ids = [];
    try {
        pastikanTabelTambahan($pdo);
        $ids = $pdo->query("SELECT chat_id FROM telegram_penerima WHERE aktif = 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        error_log('Gagal membaca telegram_penerima: ' . $e->getMessage());
    }

    if (!$ids) {
        $ids = preg_split('/[\s,;]+/', (string) env('TELEGRAM_CHAT_ID', ''));
    }
    return array_values(array_unique(array_filter($ids, static fn($id) => chatIdTelegramValid((string) $id))));
}

/**
 * Cari chat yang baru mengirim pesan ke bot (Telegram getUpdates), untuk membantu mengisi chat id.
 * Orang/grup harus mengirim pesan ke bot dulu (klik Start, atau /start@nama_bot di grup).
 * @return array{ok: bool, pesan: string, chat: array<string, array{nama: string, jenis: string}>}
 */
function cariChatTelegram(): array
{
    $token = setelan('TELEGRAM_BOT_TOKEN');
    if (!$token) {
        return ['ok' => false, 'pesan' => 'TELEGRAM_BOT_TOKEN belum diatur (isi di menu Pengaturan).', 'chat' => []];
    }

    $url  = rtrim((string) env('TELEGRAM_API', 'https://api.telegram.org'), '/') . '/bot' . $token . '/getUpdates';
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
    ]);
    pasangSertifikatXampp($curl);
    $response = curl_exec($curl);
    curl_close($curl);

    $res = $response === false ? null : json_decode($response, true);
    if (empty($res['ok'])) {
        $alasan = $response === false ? 'Gagal menghubungi server Telegram.' : (string) ($res['description'] ?? 'Respon tidak valid');
        return ['ok' => false, 'pesan' => $alasan, 'chat' => []];
    }

    $chat = [];
    foreach ($res['result'] ?? [] as $update) {
        // Pesan biasa, pesan di channel, atau bot ditambahkan ke grup
        $c = $update['message']['chat'] ?? $update['channel_post']['chat'] ?? $update['my_chat_member']['chat'] ?? null;
        if (!$c || !isset($c['id'])) {
            continue;
        }
        $nama = trim((string) ($c['title'] ?? (($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''))));
        if ($nama === '' && !empty($c['username'])) {
            $nama = '@' . $c['username'];
        }
        $jenis = ['private' => 'Pribadi', 'group' => 'Grup', 'supergroup' => 'Grup', 'channel' => 'Channel'][$c['type'] ?? ''] ?? 'Chat';
        $chat[(string) $c['id']] = ['nama' => $nama !== '' ? $nama : 'Tanpa nama', 'jenis' => $jenis];
    }

    return ['ok' => true, 'pesan' => '', 'chat' => $chat];
}

/**
 * Kirim notifikasi ke semua saluran aktif (WhatsApp, Telegram, dan/atau Email), lalu catat di riwayat (log_pengiriman).
 * Nama fungsi tetap "kirimWhatsApp" agar pemanggil lama (cron & dashboard) tidak perlu diubah.
 * @param string $jenis     'otomatis' (cron) atau 'manual' (tombol di dashboard)
 * @param string $ringkasan Daftar unit yang diingatkan, untuk riwayat
 * @param array|null $saluran daftar saluran ('wa', 'telegram', 'email'); null = ikut NOTIF_VIA
 *                            (dipakai tombol kirim manual yang memilih saluran sendiri)
 * @param array|null $pilihan penerima terpilih per saluran, contoh ['wa' => ['6281..'], 'email' => ['a@b.c']];
 *                            saluran yang tidak ada di sini dikirim ke semua penerima aktif. Nilai yang bukan
 *                            penerima aktif diabaikan (dicocokkan lagi dengan daftar penerima).
 * @return array{ok: bool, pesan: string}  ok = minimal satu saluran berhasil
 */
function kirimWhatsApp(string $pesan, string $jenis = 'manual', string $ringkasan = '', ?array $saluran = null, ?array $pilihan = null): array
{
    global $pdo;

    $ringkasan = $ringkasan !== '' ? $ringkasan : '-';
    $saluran   = $saluran ?: saluranNotifikasi();
    $semua     = [];

    $catatan   = [];

    if (in_array('wa', $saluran, true)) {
        $target = implode(',', saringPilihan(daftarNomorPenerima(), $pilihan['wa'] ?? null));
        $hasil  = kirimKeFonnte($pesan, $target);
        $catatan[] = ['saluran' => 'wa', 'penerima' => $target !== '' ? $target : '-'] + $hasil;
        $semua['WhatsApp'] = $hasil;
    }

    if (in_array('telegram', $saluran, true)) {
        $chat  = saringPilihan(daftarChatTelegram(), $pilihan['telegram'] ?? null);
        $hasil = kirimKeTelegram($pesan, $chat);
        // Penerima Telegram dicatat dengan awalan "tg:" agar riwayat bisa membedakannya dari nomor WA
        $catatan[] = ['saluran' => 'telegram', 'penerima' => $chat ? 'tg:' . implode(',tg:', $chat) : '-'] + $hasil;
        $semua['Telegram'] = $hasil;
    }

    if (in_array('email', $saluran, true)) {
        $alamat = saringPilihan(daftarEmailPenerima(), $pilihan['email'] ?? null);
        $hasil  = kirimKeEmail($pesan, $alamat, subjekEmail($ringkasan));
        // Penerima Email dicatat dengan awalan "em:" agar riwayat bisa membedakannya dari nomor WA
        $catatan[] = ['saluran' => 'email', 'penerima' => $alamat ? 'em:' . implode(',em:', $alamat) : '-'] + $hasil;
        $semua['Email'] = $hasil;
    }

    // Semua saluran dari satu pengiriman dicatat sebagai satu baris riwayat
    catatPengiriman($pdo, $jenis, $ringkasan, $catatan);

    if (count($semua) === 1) {
        return reset($semua);
    }
    $ok    = (bool) array_filter($semua, static fn($h) => $h['ok']);
    $pesan = implode('; ', array_map(static fn($nama, $h) => "$nama: {$h['pesan']}", array_keys($semua), $semua));
    return ['ok' => $ok, 'pesan' => $pesan];
}

/**
 * XAMPP / Laragon / Laravel Herd (Windows) kadang belum mengatur sertifikat HTTPS untuk cURL
 * -> pakai file sertifikat bawaan PHP/XAMPP yang ditemukan.
 */
function pasangSertifikatXampp($curl): void
{
    if (ini_get('curl.cainfo')) {
        return;
    }
    $ca = fileSertifikatCa();
    if ($ca !== '') {
        curl_setopt($curl, CURLOPT_CAINFO, $ca);
    }
}

/** File sertifikat CA bawaan PHP/XAMPP/Laragon yang ditemukan ('' jika tidak ada). Dipakai cURL & SMTP. */
function fileSertifikatCa(): string
{
    $kandidat = [
        ini_get('openssl.cafile') ?: '',
        dirname(PHP_BINARY, 2) . '/apache/bin/curl-ca-bundle.crt',
        dirname(PHP_BINARY, 2) . '/php/extras/ssl/cacert.pem',
        dirname(PHP_BINARY) . '/extras/ssl/cacert.pem',
        // Laragon: laragon\bin\php\php-8.x\php.exe -> laragon\etc\ssl\cacert.pem
        dirname(PHP_BINARY, 4) . '/etc/ssl/cacert.pem',
        // Herd memakai PHP sendiri; jika XAMPP juga terpasang, pinjam sertifikatnya
        'C:/xampp/apache/bin/curl-ca-bundle.crt',
        'D:/xampp/apache/bin/curl-ca-bundle.crt',
    ];
    foreach ($kandidat as $ca) {
        if ($ca !== '' && is_file($ca)) {
            return $ca;
        }
    }
    return '';
}

/**
 * Ubah format pesan WhatsApp ke HTML Telegram: *tebal* -> <b>tebal</b>.
 * Teks lain di-escape agar karakter seperti < & > di nama unit tidak merusak pesan.
 */
function pesanKeHtmlTelegram(string $pesan): string
{
    $html = htmlspecialchars($pesan, ENT_NOQUOTES, 'UTF-8');
    return preg_replace('/\*([^*\n]+)\*/u', '<b>$1</b>', $html);
}

/**
 * Kirim pesan ke Telegram Bot (gratis, tanpa kuota untuk pemakaian seperti ini).
 * Satu permintaan per chat id; berhasil jika minimal satu chat menerima.
 * @return array{ok: bool, pesan: string}
 */
function kirimKeTelegram(string $pesan, array $chatIds): array
{
    $token = setelan('TELEGRAM_BOT_TOKEN');
    if (!$token) {
        return ['ok' => false, 'pesan' => 'TELEGRAM_BOT_TOKEN belum diatur (isi di menu Pengaturan).'];
    }
    if (!$chatIds) {
        return ['ok' => false, 'pesan' => 'Belum ada chat Telegram penerima (tambahkan di dashboard atau isi TELEGRAM_CHAT_ID).'];
    }

    $url      = rtrim((string) env('TELEGRAM_API', 'https://api.telegram.org'), '/') . '/bot' . $token . '/sendMessage';
    $html     = pesanKeHtmlTelegram($pesan);
    $berhasil = 0;
    $alasan   = '';

    foreach ($chatIds as $chatId) {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_POSTFIELDS     => [
                'chat_id'                  => $chatId,
                'text'                     => $html,
                'parse_mode'               => 'HTML',
                'disable_web_page_preview' => 'true',
            ],
        ]);
        pasangSertifikatXampp($curl);
        $response = curl_exec($curl);
        $error    = curl_error($curl);
        curl_close($curl);

        // Telegram membalas {"ok": true, ...} atau {"ok": false, "description": "..."}
        $res = $response === false ? null : json_decode($response, true);
        if (!empty($res['ok'])) {
            $berhasil++;
        } else {
            $alasan = $response === false ? 'Gagal menghubungi server Telegram.' : (string) ($res['description'] ?? 'Respon tidak valid');
            error_log("Telegram gagal ($chatId): " . ($response === false ? $error : $response));
        }
    }

    if ($berhasil === 0) {
        return ['ok' => false, 'pesan' => $alasan];
    }
    $pesanHasil = "Terkirim ke $berhasil chat Telegram";
    if ($berhasil < count($chatIds)) {
        $pesanHasil .= ' (' . (count($chatIds) - $berhasil) . ' gagal: ' . $alasan . ')';
    }
    return ['ok' => true, 'pesan' => $pesanHasil];
}

/**
 * Kirim satu file ke chat/grup Telegram (sendDocument, maks. 50 MB per file untuk bot).
 * @return array{ok: bool, pesan: string, message_id?: int, chat_baru?: string}
 *   chat_baru terisi bila grup sudah di-upgrade menjadi supergroup (chat id berubah).
 */
function kirimDokumenTelegram(string $chatId, string $namaFile, string $isi, string $captionHtml): array
{
    $token = setelan('TELEGRAM_BOT_TOKEN');
    if (!$token) {
        return ['ok' => false, 'pesan' => 'TELEGRAM_BOT_TOKEN belum diatur (isi di menu Pengaturan).'];
    }
    $url = rtrim((string) env('TELEGRAM_API', 'https://api.telegram.org'), '/') . '/bot' . $token . '/sendDocument';

    // PHP 8.1+: kirim langsung dari memori; versi lama lewat file sementara
    $sementara = null;
    if (class_exists('CURLStringFile')) {
        $file = new CURLStringFile($isi, $namaFile, 'application/octet-stream');
    } else {
        $sementara = tempnam(sys_get_temp_dir(), 'tg');
        file_put_contents($sementara, $isi);
        $file = new CURLFile($sementara, 'application/octet-stream', $namaFile);
    }

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_POSTFIELDS     => [
            'chat_id'    => $chatId,
            'document'   => $file,
            'caption'    => potong($captionHtml, 1000),
            'parse_mode' => 'HTML',
        ],
    ]);
    pasangSertifikatXampp($curl);
    $response = curl_exec($curl);
    $error    = curl_error($curl);
    curl_close($curl);
    if ($sementara) {
        @unlink($sementara);
    }

    $res = $response === false ? null : json_decode((string) $response, true);
    if (!empty($res['ok'])) {
        return ['ok' => true, 'pesan' => 'Terkirim', 'message_id' => (int) ($res['result']['message_id'] ?? 0)];
    }
    if (!empty($res['parameters']['migrate_to_chat_id'])) {
        return ['ok' => false, 'pesan' => 'Grup di-upgrade Telegram', 'chat_baru' => (string) $res['parameters']['migrate_to_chat_id']];
    }
    error_log("Telegram dokumen gagal ($chatId): " . ($response === false ? $error : $response));
    return ['ok' => false, 'pesan' => $response === false ? 'Gagal menghubungi server Telegram: ' . $error : (string) ($res['description'] ?? 'Respon tidak valid')];
}

/**
 * Kirim pesan langsung ke API Fonnte (dipanggil oleh kirimWhatsApp).
 * $target berisi satu atau beberapa nomor dipisah koma; Fonnte mengirim ke semuanya.
 * Pesan dikirim dari HP/nomor yang terhubung (device) di dashboard fonnte.com.
 * @return array{ok: bool, pesan: string}
 */
function kirimKeFonnte(string $pesan, string $target): array
{
    $token = setelan('FONNTE_TOKEN');

    if (!$token) {
        return ['ok' => false, 'pesan' => 'FONNTE_TOKEN belum diatur (isi di menu Pengaturan).'];
    }
    if ($target === '') {
        return ['ok' => false, 'pesan' => 'Belum ada nomor penerima WA yang aktif. Tambahkan di dashboard.'];
    }

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL            => env('FONNTE_URL', 'https://api.fonnte.com/send'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        // Batas waktu agar halaman/cron tidak menggantung bila Fonnte lambat
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_POSTFIELDS     => [
            'target'      => $target,
            'message'     => $pesan,
            'countryCode' => '62',
        ],
        CURLOPT_HTTPHEADER     => ['Authorization: ' . $token],
    ]);

    pasangSertifikatXampp($curl);

    $response = curl_exec($curl);
    $error    = curl_error($curl);
    curl_close($curl);

    if ($response === false) {
        error_log('Fonnte cURL error: ' . $error);
        return ['ok' => false, 'pesan' => 'Gagal menghubungi server Fonnte.'];
    }

    // Fonnte membalas JSON: {"status": true, ...} jika berhasil,
    // atau {"status": false, "reason": "..."} jika gagal (token salah, device offline, dll)
    $res = json_decode($response, true);
    if (!empty($res['status'])) {
        return ['ok' => true, 'pesan' => 'Terkirim ke ' . count(explode(',', $target)) . ' nomor'];
    }

    $alasan = is_array($res) ? ($res['reason'] ?? $res['detail'] ?? 'Tidak diketahui') : 'Respon tidak valid';
    error_log('Fonnte gagal: ' . $response);
    return ['ok' => false, 'pesan' => (string) $alasan];
}

/**
 * Teks "Sisa Waktu" untuk pesan WA (dipakai pesan otomatis & manual), contoh:
 * "Hari Ini", "Besok / H-1", "5 hari lagi", "Sudah Expired (Lewat 2 hari)".
 */
function keteranganSisaHari(int $sisa): string
{
    if ($sisa === 0) {
        return 'Hari Ini';
    }
    if ($sisa === 1) {
        return 'Besok / H-1';
    }
    if ($sisa > 1) {
        return "$sisa hari lagi";
    }
    return 'Sudah Expired (Lewat ' . abs($sisa) . ' hari)';
}

/**
 * Hitung selisih hari dari hari ini ke tanggal target.
 * Contoh: 0 = hari ini, 1 = besok (H-1), negatif = sudah lewat.
 */
function hitungSisaHari(?string $tanggal_akhir): int
{
    if (empty($tanggal_akhir)) {
        return 0;
    }

    $today  = new DateTime('today');
    $target = new DateTime($tanggal_akhir);
    $target->setTime(0, 0, 0);

    $diff = $today->diff($target);

    return ($diff->invert == 1) ? -$diff->days : $diff->days;
}

/**
 * Baris detail satu unit di pesan pengingat (dipakai pesan otomatis/cron & kirim manual):
 * Nomor Surat, Kode Unit, Nama Unit, Keterangan, Tanggal Awal, Tanggal Akhir, Sisa Waktu.
 * Baris No. Surat & Keterangan dilewati bila kosong; email & No HP unit sengaja tidak ditulis.
 */
function detailUnitPesan(array $unit): string
{
    $teks = '';
    if (trim((string) ($unit['no_surat'] ?? '')) !== '') {
        $teks .= "*Berdasarkan Nomor Surat:* " . trim($unit['no_surat']) . "\n";
    }
    $teks .= "*Kode Unit:* " . $unit['kode_unit'] . "\n";
    $teks .= "*Nama Unit:* " . $unit['nama_unit'] . "\n";
    if (trim((string) ($unit['keterangan'] ?? '')) !== '') {
        $teks .= "*Keterangan:* " . trim($unit['keterangan']) . "\n";
    }
    $teks .= "*Tanggal Awal:* " . date('d-m-Y', strtotime($unit['tanggal_awal'])) . "\n";
    $teks .= "*Tanggal Akhir:* " . date('d-m-Y', strtotime($unit['tanggal_akhir'])) . "\n";
    $teks .= "*Sisa Waktu:* " . keteranganSisaHari(hitungSisaHari($unit['tanggal_akhir'])) . "\n";
    return $teks;
}


/**
 * Unit yang masuk jangka pengingat otomatis: tanggal akhir HARI INI atau BESOK dan belum ditandai selesai,
 * diurutkan hari ini dulu lalu besok (lalu kode unit). Dipakai cron_wa_reminder.php dan tombol
 * "Kirim pengingat jatuh tempo" di dashboard.
 * @param bool $lewatiTerkirimHariIni true = lewati unit yang sudah dikirim hari ini (aturan pengingat otomatis)
 */
function unitJatuhTempo(PDO $pdo, bool $lewatiTerkirimHariIni = true): array
{
    $hari_ini = date('Y-m-d');
    $besok    = date('Y-m-d', strtotime('+1 day'));
    $sql = "SELECT * FROM deadline WHERE tanggal_akhir IN (?, ?) AND selesai_tanggal IS NULL";
    $param = [$besok, $hari_ini];
    if ($lewatiTerkirimHariIni) {
        $sql .= " AND (terakhir_dikirim IS NULL OR terakhir_dikirim <> ?)";
        $param[] = $hari_ini;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($param);
    $rows = $stmt->fetchAll();
    usort($rows, static fn($a, $b) => [$a['tanggal_akhir'], $a['kode_unit']] <=> [$b['tanggal_akhir'], $b['kode_unit']]);
    return $rows;
}

/** Isi pesan pengingat gabungan (semua unit dalam 1 pesan, sama untuk otomatis & tombol jatuh tempo) */
function pesanPengingatGabungan(array $rows): string
{
    $hari_ini = date('Y-m-d');
    $besok    = date('Y-m-d', strtotime('+1 day'));
    $adaHariIni = $adaBesok = false;
    foreach ($rows as $row) {
        $row['tanggal_akhir'] === $hari_ini ? $adaHariIni = true : $adaBesok = true;
    }

    // Susun isi pesan WA (*teks* = huruf tebal di WhatsApp).
    $pesan  = "*PENGINGAT DEADLINE UNIT*\n";
    $pesan .= "Halo Admin, berikut " . count($rows) . " unit yang perlu segera di-update:\n";
    foreach ($rows as $row) {
        $pesan .= "\n" . detailUnitPesan($row);
    }
    // Kalimat penutup berisi tanggal akhir. Jika pesan berisi unit HARI INI dan BESOK
    // sekaligus, kedua tanggal disebutkan agar tidak membingungkan.
    $tglHariIni = date('d-m-Y', strtotime($hari_ini));
    $tglBesok   = date('d-m-Y', strtotime($besok));
    if ($adaHariIni && $adaBesok) {
        $batas = "$tglHariIni (unit HARI INI) dan $tglBesok (unit BESOK)";
    } else {
        $batas = $adaHariIni ? $tglHariIni : $tglBesok;
    }
    return $pesan . "\nMohon segera update kembali usernya sebelum tanggal $batas";
}

/** Ringkasan unit untuk Riwayat Kirim: "(kode) nama", satu unit per baris */
function ringkasanUnit(array $rows): string
{
    return implode("\n", array_map(static fn($r) => '(' . $r['kode_unit'] . ') ' . $r['nama_unit'], $rows));
}

/** Tandai unit sudah diingatkan hari ini, agar pengingat otomatis tidak mengirim ulang di hari yang sama */
function tandaiTerkirimHariIni(PDO $pdo, array $rows): void
{
    $ids = array_map(static fn($r) => (int) $r['id'], $rows);
    if ($ids) {
        $pdo->prepare("UPDATE deadline SET pengingat = 'sent', terakhir_dikirim = ? WHERE id IN (" . implode(',', $ids) . ")")
            ->execute([date('Y-m-d')]);
    }
}

/** Penerima aktif yang dipilih: $dipilih null = semua penerima aktif; selain itu hanya yang ada di keduanya */
function saringPilihan(array $aktif, ?array $dipilih): array
{
    return $dipilih === null ? $aktif : array_values(array_intersect($aktif, array_map('strval', $dipilih)));
}

/**
 * Penerima aktif per saluran dari menu Penerima, untuk pilihan penerima di popup kirim manual.
 * @return array{wa: list<array{id:int,nama:string,nilai:string}>, telegram: list<array>, email: list<array>}
 */
function penerimaAktifPerSaluran(PDO $pdo): array
{
    $sumber = ['wa' => ['wa_penerima', 'nomor'], 'telegram' => ['telegram_penerima', 'chat_id'], 'email' => ['email_penerima', 'email']];
    $hasil  = [];
    foreach ($sumber as $saluran => [$tabel, $kolom]) {
        $hasil[$saluran] = $pdo->query("SELECT id, nama, $kolom AS nilai FROM $tabel WHERE aktif = 1 ORDER BY id")->fetchAll();
    }
    return $hasil;
}
