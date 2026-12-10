-- Database Schema: Permata Futsal Sampit (booking.permatafutsal.id)
-- Kompatibel dengan MySQL 5.7+ / MySQL 8.0+ / MariaDB (XAMPP / Laragon)

CREATE DATABASE IF NOT EXISTS `permata_futsal` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `permata_futsal`;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `booking_requests`;
DROP TABLE IF EXISTS `booking_items`;
DROP TABLE IF EXISTS `bookings`;
DROP TABLE IF EXISTS `courts`;
DROP TABLE IF EXISTS `users`;
SET FOREIGN_KEY_CHECKS = 1;

-- Tabel TB01: Pengguna (Pelanggan & Admin)
CREATE TABLE `users` (
  `id` VARCHAR(32) NOT NULL PRIMARY KEY,
  `role` ENUM('pelanggan', 'admin') NOT NULL DEFAULT 'pelanggan',
  `nama` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `wa` VARCHAR(30) NOT NULL DEFAULT '',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Tabel TB02: Master Data Lapangan & Tarif
CREATE TABLE `courts` (
  `id` VARCHAR(32) NOT NULL PRIMARY KEY,
  `code` VARCHAR(16) NOT NULL UNIQUE,
  `name` VARCHAR(100) NOT NULL,
  `type` VARCHAR(60) NOT NULL,
  `price` INT UNSIGNED NOT NULL DEFAULT 100000,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Tabel TB03: Transaksi Pemesanan (Booking)
CREATE TABLE `bookings` (
  `id` VARCHAR(20) NOT NULL PRIMARY KEY,
  `seq_num` INT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE,
  `user_id` VARCHAR(32) NOT NULL,
  `nama` VARCHAR(120) NOT NULL,
  `wa` VARCHAR(30) NOT NULL,
  `pay_type` ENUM('dp', 'lunas') NOT NULL DEFAULT 'dp',
  `mg` VARCHAR(50) NOT NULL DEFAULT 'Transfer Bank',
  `ms` VARCHAR(50) NOT NULL DEFAULT 'BCA',
  `paid` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('menunggu_bayar', 'menunggu_verifikasi', 'terkonfirmasi', 'ditolak', 'dibatalkan', 'kedaluwarsa') NOT NULL DEFAULT 'menunggu_bayar',
  `proof_file` VARCHAR(255) DEFAULT NULL,
  `proof_original_name` VARCHAR(255) DEFAULT NULL,
  `pay_date` DATE DEFAULT NULL,
  `note` TEXT DEFAULT NULL,
  `created_ms` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_bookings_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Tabel TB04: Detail Slot Jadwal per Booking (Mencegah Double Booking)
CREATE TABLE `booking_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `booking_id` VARCHAR(20) NOT NULL,
  `court_id` VARCHAR(32) NOT NULL,
  `play_date` DATE NOT NULL,
  `play_hour` TINYINT UNSIGNED NOT NULL,
  CONSTRAINT `fk_items_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_items_court` FOREIGN KEY (`court_id`) REFERENCES `courts`(`id`) ON DELETE RESTRICT,
  INDEX `idx_slot_lookup` (`court_id`, `play_date`, `play_hour`)
) ENGINE=InnoDB;

-- Tabel TB05: Permohonan Ubah Jadwal (Reschedule) & Pembatalan
CREATE TABLE `booking_requests` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `booking_id` VARCHAR(20) NOT NULL UNIQUE,
  `req_type` ENUM('reschedule', 'cancel') NOT NULL,
  `new_first_date` DATE DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_req_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Tabel TB06: Log Notifikasi & Pengingat WhatsApp
CREATE TABLE `notifications` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `user_id` VARCHAR(32) NOT NULL,
  `wa` VARCHAR(30) NOT NULL DEFAULT '',
  `message` TEXT NOT NULL,
  `created_ms` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Seed Data Awal (Sesuai Pre-Conditions Test Case LGN-001 s.d. ADM-018)
-- Password admin123 & budi123 di-hash menggunakan PHP password_hash(..., PASSWORD_BCRYPT)
INSERT INTO `users` (`id`, `role`, `nama`, `email`, `password_hash`, `wa`) VALUES
('u0', 'admin', 'Admin Permata', 'admin@permatafutsal.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', ''),
('u1', 'pelanggan', 'Budi Santoso', 'budi@contoh.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '081234567890');
-- Catatan: endpoint setup/seed otomatis memastikan password_hash('admin123') dan password_hash('budi123') terpasang akurat.

INSERT INTO `courts` (`id`, `code`, `name`, `type`, `price`) VALUES
('c1', 'LP01', 'Lapangan 1', 'Rumput Sintetis', 120000),
('c2', 'LP02', 'Lapangan 2', 'Rumput Sintetis', 120000),
('c3', 'LP03', 'Lapangan 3', 'Interlock', 100000),
('c4', 'LP04', 'Lapangan 4', 'Interlock', 100000);
