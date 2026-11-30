-- =====================================================================
-- Database Reminders App untuk XAMPP (MySQL/MariaDB lokal)
-- Cara pakai: lihat CARA_PAKAI.txt di folder ini.
-- Aman dijalankan berulang kali (tidak menghapus data yang sudah ada).
-- =====================================================================

CREATE DATABASE IF NOT EXISTS reminders_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE reminders_db;

-- Tabel akun login
CREATE TABLE IF NOT EXISTS users (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    username       VARCHAR(50)  NOT NULL UNIQUE,
    password       VARCHAR(255) NOT NULL,
    nama_lengkap   VARCHAR(100) NOT NULL,
    peran          VARCHAR(20)  NOT NULL DEFAULT 'nonaktif',
    dibuat_tanggal DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabel data unit & deadline
CREATE TABLE IF NOT EXISTS deadline (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    kode_unit        VARCHAR(50)  NOT NULL,
    nama_unit        VARCHAR(150) NOT NULL,
    tanggal_awal     DATE         NOT NULL,
    tanggal_akhir    DATE         NOT NULL,
    pengingat        VARCHAR(20)  NOT NULL DEFAULT 'pending',
    terakhir_dikirim DATE         NULL,
    selesai_tanggal  DATETIME     NULL,  -- diisi saat unit ditandai selesai di dashboard
    selesai_oleh     VARCHAR(100) NULL,
    keterangan       VARCHAR(100) NULL,  -- keterangan unit, mis. "Menggantikan SPV Operasional" (opsional)
    email            VARCHAR(150) NULL,
    no_hp            VARCHAR(20)  NULL,
    no_surat         VARCHAR(100) NULL,  -- nomor surat, ditulis di pesan pengingat
    INDEX idx_tanggal_akhir (tanggal_akhir)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabel sesi login (session disimpan di database)
CREATE TABLE IF NOT EXISTS sessions (
    id            VARCHAR(128) NOT NULL PRIMARY KEY,
    data          MEDIUMTEXT   NOT NULL,
    last_accessed INT UNSIGNED NOT NULL,
    INDEX idx_last_accessed (last_accessed)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daftar nomor penerima notifikasi WA (dikelola dari dashboard)
CREATE TABLE IF NOT EXISTS wa_penerima (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    nama           VARCHAR(100) NOT NULL,
    nomor          VARCHAR(20)  NOT NULL UNIQUE,
    aktif          TINYINT(1)   NOT NULL DEFAULT 1,
    dibuat_tanggal DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daftar chat Telegram penerima notifikasi (dikelola dari dashboard).
-- chat_id: angka dari Telegram; grup diawali tanda minus (contoh -1001234567890)
CREATE TABLE IF NOT EXISTS telegram_penerima (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    nama           VARCHAR(100) NOT NULL,
    chat_id        VARCHAR(25)  NOT NULL UNIQUE,
    aktif          TINYINT(1)   NOT NULL DEFAULT 1,
    dibuat_tanggal DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daftar alamat email penerima notifikasi (dikelola dari dashboard)
CREATE TABLE IF NOT EXISTS email_penerima (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    nama           VARCHAR(100) NOT NULL,
    email          VARCHAR(150) NOT NULL UNIQUE,
    aktif          TINYINT(1)   NOT NULL DEFAULT 1,
    dibuat_tanggal DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lampiran dokumen per unit (file disimpan di database, maks 5 MB per file)
CREATE TABLE IF NOT EXISTS lampiran (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    deadline_id    INT          NOT NULL,
    nama_file      VARCHAR(255) NOT NULL,
    ekstensi       VARCHAR(10)  NOT NULL,
    ukuran         INT UNSIGNED NOT NULL,
    isi            MEDIUMBLOB   NOT NULL,
    jumlah_bagian  INT          NOT NULL DEFAULT 0,
    selesai        TINYINT(1)   NOT NULL DEFAULT 1,
    diunggah_oleh  VARCHAR(50)  NULL,
    dibuat_tanggal DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    onedrive_status VARCHAR(10)  NULL,               -- arsip lampiran: NULL belum, telegram, gagal (ok/email = riwayat lama)
    onedrive_url    VARCHAR(1000) NULL,
    onedrive_pesan  VARCHAR(255) NULL,
    onedrive_coba   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    INDEX idx_deadline_id (deadline_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Potongan isi lampiran (file besar disimpan per 768 KB)
CREATE TABLE IF NOT EXISTS lampiran_bagian (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    lampiran_id INT        NOT NULL,
    urutan      INT        NOT NULL,
    isi         MEDIUMBLOB NOT NULL,
    UNIQUE KEY uk_lampiran_urutan (lampiran_id, urutan)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Riwayat pengiriman WhatsApp/Telegram/Email (dulu bernama wa_log)
CREATE TABLE IF NOT EXISTS log_pengiriman (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    waktu      DATETIME     NOT NULL,
    jenis      VARCHAR(10)  NOT NULL,
    ringkasan  VARCHAR(500) NOT NULL,
    penerima   VARCHAR(500) NOT NULL,
    status     VARCHAR(10)  NOT NULL,
    keterangan VARCHAR(255) NULL,
    detail     VARCHAR(1000) NULL,  -- hasil per saluran (JSON), jika dikirim lewat WA & Telegram sekaligus
    INDEX idx_waktu (waktu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengaturan aplikasi (kunci-nilai): arsip lampiran dan Environment Variable
-- yang diisi Akses Penuh di menu User (rahasia disimpan terenkripsi)
CREATE TABLE IF NOT EXISTS pengaturan (
    kunci       VARCHAR(50)  NOT NULL PRIMARY KEY,
    nilai       TEXT         NULL,
    diubah      DATETIME     NOT NULL,
    diubah_oleh VARCHAR(50)  NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Percobaan login gagal (pembatasan brute force)
CREATE TABLE IF NOT EXISTS login_gagal (
    id       INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    ip       VARCHAR(45) NOT NULL,
    waktu    DATETIME    NOT NULL,
    INDEX idx_ip_waktu (ip, waktu),
    INDEX idx_user_waktu (username, waktu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Contoh data unit (hanya ditambahkan jika tabel deadline masih kosong)
INSERT INTO deadline (kode_unit, nama_unit, tanggal_awal, tanggal_akhir, pengingat)
SELECT * FROM (
    SELECT '01' AS kode_unit, 'Contoh Unit A' AS nama_unit, CURDATE() - INTERVAL 7 DAY AS tanggal_awal, CURDATE()                  AS tanggal_akhir, 'pending' AS pengingat
    UNION ALL
    SELECT '02', 'Contoh Unit B', CURDATE() - INTERVAL 7 DAY, CURDATE() + INTERVAL 1 DAY,  'pending'
    UNION ALL
    SELECT '03', 'Contoh Unit C', CURDATE() - INTERVAL 7 DAY, CURDATE() + INTERVAL 10 DAY, 'pending'
) AS contoh
WHERE NOT EXISTS (SELECT 1 FROM deadline);
