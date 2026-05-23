-- ============================================================
-- init.sql — Inisialisasi database untuk Sapaklien
-- Jalankan otomatis saat container MySQL pertama kali dibuat
-- ============================================================

-- Tabel sesi GramJS Telegram (user account, bukan bot)
CREATE TABLE IF NOT EXISTS `tg_user_sessions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(100) NOT NULL,
  `api_id` varchar(20) NOT NULL,
  `api_hash` varchar(100) NOT NULL,
  `session_string` text NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `display_name` varchar(200) DEFAULT NULL,
  `is_connected` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tambahkan tabel lain di sini jika ada migrasi tambahan
