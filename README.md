# Permata Futsal Sampit (`booking.permatafutsal.id`) — Fullstack PHP + MySQL

Aplikasi web pemesanan lapangan futsal real-time berbasis **PHP 8+ & MySQL** yang dibangun sesuai dokumen SKPL dan seluruh 83 Test Case (`LGN-001` s.d. `ADM-018`).

## Struktur Folder
```text
permata-futsal-app/
├── index.php              # Antarmuka Pengguna (Pelanggan & Admin)
├── api/
│   ├── index.php          # REST API Backend (Auth, Booking, Pembayaran, Admin)
│   └── helpers.php        # Session, Validasi Slot Anti-Bentrok, & Notifikasi
├── config/
│   └── database.php       # Koneksi PDO MySQL + Auto-Migration & Seeding
├── database/
│   └── schema.sql         # Skema SQL manual (opsional jika ingin import lewat phpMyAdmin)
├── uploads/               # Penyimpanan file bukti pembayaran (JPG/PNG/WEBP/PDF)
└── README.md
```

## Cara Menjalankan di Windows (XAMPP / Laragon)
1. Ekstrak folder `permata-futsal-app` ke dalam folder web server Anda:
   - **XAMPP:** `C:\xampp\htdocs\permata-futsal-app`
   - **Laragon:** `C:\laragon\www\permata-futsal-app`
2. Jalankan layanan **Apache** dan **MySQL** dari Control Panel XAMPP/Laragon.
3. Buka browser dan akses:
   - `http://localhost/permata-futsal-app/`
4. Database `permata_futsal` beserta tabel dan data awal demo akan **otomatis dibuat** saat pertama kali dibuka. (Jika user MySQL Anda memakai password selain kosong, ubah `DB_PASS` di `config/database.php`).

## Akun Demo (Sesuai Test Case)
- **Admin:** `admin@permatafutsal.id` / `admin123`
- **Pelanggan:** `budi@contoh.id` / `budi123`

## Reset Data Demo untuk Pengujian Ulang Test Case
Jika Anda selesai menjalankan pengujian dan ingin mengembalikan database ke kondisi awal (`BK-0001` s.d. `BK-0003`, 4 lapangan, 2 akun), jalankan perintah POST ke `api/index.php?action=reset_demo` atau jalankan di Console browser:
```js
fetch('api/index.php?action=reset_demo', { method: 'POST' }).then(r => r.json()).then(console.log);
```
