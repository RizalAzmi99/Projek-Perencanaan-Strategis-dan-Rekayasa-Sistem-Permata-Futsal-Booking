<?php
declare(strict_types=1);

// Konfigurasi Koneksi MySQL (Sesuaikan dengan XAMPP / Laragon / Server Anda)
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'permata_futsal');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');

// Opsional: Integrasi WhatsApp Gateway (Contoh: Fonnte / Wablas / Official API)
// Isi token jika ingin mengirim pesan WA sungguhan ke HP pelanggan.
define('WA_API_URL', getenv('WA_API_URL') ?: '');
define('WA_API_TOKEN', getenv('WA_API_TOKEN') ?: '');

function getDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        // Jika database belum dibuat, coba inisialisasi otomatis jika user memiliki hak CREATE DATABASE
        if (strpos($e->getMessage(), 'Unknown database') !== false) {
            $rootDsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', DB_HOST, DB_PORT);
            $tmp = new PDO($rootDsn, DB_USER, DB_PASS, $options);
            $tmp->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            initSchemaAndSeed($pdo);
        } else {
            throw $e;
        }
    }

    // Pastikan tabel sudah ada
    $check = $pdo->query("SHOW TABLES LIKE 'users'")->fetch();
    if (!$check) {
        initSchemaAndSeed($pdo);
    }

    return $pdo;
}

function initSchemaAndSeed(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `users` (
          `id` VARCHAR(32) NOT NULL PRIMARY KEY,
          `role` ENUM('pelanggan', 'admin') NOT NULL DEFAULT 'pelanggan',
          `nama` VARCHAR(120) NOT NULL,
          `email` VARCHAR(150) NOT NULL UNIQUE,
          `password_hash` VARCHAR(255) NOT NULL,
          `wa` VARCHAR(30) NOT NULL DEFAULT '',
          `is_active` TINYINT(1) NOT NULL DEFAULT 1,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB;

        CREATE TABLE IF NOT EXISTS `courts` (
          `id` VARCHAR(32) NOT NULL PRIMARY KEY,
          `code` VARCHAR(16) NOT NULL UNIQUE,
          `name` VARCHAR(100) NOT NULL,
          `type` VARCHAR(60) NOT NULL,
          `price` INT UNSIGNED NOT NULL DEFAULT 100000,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB;

        CREATE TABLE IF NOT EXISTS `bookings` (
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

        CREATE TABLE IF NOT EXISTS `booking_items` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `booking_id` VARCHAR(20) NOT NULL,
          `court_id` VARCHAR(32) NOT NULL,
          `play_date` DATE NOT NULL,
          `play_hour` TINYINT UNSIGNED NOT NULL,
          CONSTRAINT `fk_items_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings`(`id`) ON DELETE CASCADE,
          CONSTRAINT `fk_items_court` FOREIGN KEY (`court_id`) REFERENCES `courts`(`id`) ON DELETE RESTRICT,
          INDEX `idx_slot_lookup` (`court_id`, `play_date`, `play_hour`)
        ) ENGINE=InnoDB;

        CREATE TABLE IF NOT EXISTS `booking_requests` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `booking_id` VARCHAR(20) NOT NULL UNIQUE,
          `req_type` ENUM('reschedule', 'cancel') NOT NULL,
          `new_first_date` DATE DEFAULT NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          CONSTRAINT `fk_req_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB;

        CREATE TABLE IF NOT EXISTS `notifications` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `user_id` VARCHAR(32) NOT NULL,
          `wa` VARCHAR(30) NOT NULL DEFAULT '',
          `message` TEXT NOT NULL,
          `created_ms` BIGINT UNSIGNED NOT NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB;
    ");

    seedDemoData($pdo);
}

function seedDemoData(PDO $pdo): void {
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $pdo->exec("TRUNCATE TABLE `notifications`");
    $pdo->exec("TRUNCATE TABLE `booking_requests`");
    $pdo->exec("TRUNCATE TABLE `booking_items`");
    $pdo->exec("TRUNCATE TABLE `bookings`");
    $pdo->exec("TRUNCATE TABLE `courts`");
    $pdo->exec("TRUNCATE TABLE `users`");
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    $stmtUser = $pdo->prepare("INSERT INTO `users` (`id`, `role`, `nama`, `email`, `password_hash`, `wa`) VALUES (?, ?, ?, ?, ?, ?)");
    $stmtUser->execute(['u0', 'admin', 'Admin Permata', 'admin@permatafutsal.id', password_hash('admin123', PASSWORD_BCRYPT), '']);
    $stmtUser->execute(['u1', 'pelanggan', 'Budi Santoso', 'budi@contoh.id', password_hash('budi123', PASSWORD_BCRYPT), '081234567890']);

    $stmtCourt = $pdo->prepare("INSERT INTO `courts` (`id`, `code`, `name`, `type`, `price`) VALUES (?, ?, ?, ?, ?)");
    $stmtCourt->execute(['c1', 'LP01', 'Lapangan 1', 'Rumput Sintetis', 120000]);
    $stmtCourt->execute(['c2', 'LP02', 'Lapangan 2', 'Rumput Sintetis', 120000]);
    $stmtCourt->execute(['c3', 'LP03', 'Lapangan 3', 'Interlock', 100000]);
    $stmtCourt->execute(['c4', 'LP04', 'Lapangan 4', 'Interlock', 100000]);

    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $nowMs = (int) round(microtime(true) * 1000);

    $initialBookings = [
        ['BK-0001', 'c1', 19, 120000],
        ['BK-0002', 'c2', 18, 120000],
        ['BK-0003', 'c3', 16, 100000],
    ];

    $stmtBk = $pdo->prepare("INSERT INTO `bookings` (`id`, `user_id`, `nama`, `wa`, `pay_type`, `mg`, `ms`, `paid`, `status`, `created_ms`) VALUES (?, 'u1', 'Budi Santoso', '081234567890', 'lunas', 'QRIS', '', ?, 'terkonfirmasi', ?)");
    $stmtItem = $pdo->prepare("INSERT INTO `booking_items` (`booking_id`, `court_id`, `play_date`, `play_hour`) VALUES (?, ?, ?, ?)");

    foreach ($initialBookings as $b) {
        $stmtBk->execute([$b[0], $b[3], $nowMs]);
        $stmtItem->execute([$b[0], $b[1], $tomorrow, $b[2]]);
    }
}
