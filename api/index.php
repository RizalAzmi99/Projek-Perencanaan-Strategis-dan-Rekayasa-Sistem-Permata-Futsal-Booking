<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$pdo = getDB();
expireOldBookings($pdo);

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    switch ($action) {
        // ============================================================
        // 1. BOOTSTRAP / STATE SINKRONISASI REAL-TIME
        // ============================================================
        case 'bootstrap': {
            $u = currentUser($pdo);
            $courts = $pdo->query("SELECT id, code, name, type, price FROM courts ORDER BY code ASC")->fetchAll();
            foreach ($courts as &$c) {
                $c['price'] = (int) $c['price'];
            }

            if ($u && $u['role'] === 'admin') {
                $bkRows = $pdo->query("SELECT * FROM bookings ORDER BY seq_num ASC")->fetchAll();
                $notifs = $pdo->query("SELECT user_id AS uid, wa, message AS text, created_ms AS t FROM notifications ORDER BY id DESC LIMIT 100")->fetchAll();
            } else {
                // Pelanggan / Guest: lihat semua slot aktif untuk jadwal + detail pesanan milik sendiri
                $uid = $u ? $u['id'] : '';
                $stmt = $pdo->prepare("
                    SELECT * FROM bookings
                    WHERE user_id = ?
                       OR status IN ('menunggu_bayar', 'menunggu_verifikasi', 'terkonfirmasi')
                    ORDER BY seq_num ASC
                ");
                $stmt->execute([$uid]);
                $bkRows = $stmt->fetchAll();

                $notifs = [];
                if ($u) {
                    $stmtN = $pdo->prepare("SELECT user_id AS uid, wa, message AS text, created_ms AS t FROM notifications WHERE user_id = ? ORDER BY id DESC");
                    $stmtN->execute([$u['id']]);
                    $notifs = $stmtN->fetchAll();
                }
            }

            foreach ($notifs as &$n) {
                $n['t'] = (int) $n['t'];
            }

            jsonResponse([
                'ok'       => true,
                'user'     => $u,
                'courts'   => $courts,
                'bookings' => formatBookingsForClient($pdo, $bkRows),
                'notifs'   => $notifs,
                'serverTime' => (int) round(microtime(true) * 1000),
            ]);
        }

        // ============================================================
        // 2. AUTENTIKASI (LOGIN, REGISTER, LOGOUT)
        // ============================================================
        case 'login': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            $body = getJsonBody();
            $email = strtolower(trim((string) ($body['email'] ?? '')));
            $pw    = (string) ($body['password'] ?? '');

            $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1");
            $stmt->execute([$email]);
            $u = $stmt->fetch();

            if (!$u || !password_verify($pw, $u['password_hash'])) {
                jsonResponse(['ok' => false, 'error' => 'Email atau password salah.'], 401);
            }
            if (!(int)$u['is_active']) {
                jsonResponse(['ok' => false, 'error' => 'Akun dinonaktifkan oleh admin.'], 403);
            }

            session_regenerate_id(true);
            $_SESSION['user_id'] = $u['id'];

            jsonResponse([
                'ok'   => true,
                'user' => [
                    'id'    => $u['id'],
                    'role'  => $u['role'],
                    'nama'  => $u['nama'],
                    'email' => $u['email'],
                    'wa'    => $u['wa'],
                ]
            ]);
        }

        case 'register': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            $body  = getJsonBody();
            $nama  = trim((string) ($body['nama'] ?? ''));
            $wa    = trim((string) ($body['wa'] ?? ''));
            $email = strtolower(trim((string) ($body['email'] ?? '')));
            $pw    = (string) ($body['password'] ?? '');
            $rePw  = (string) ($body['rePassword'] ?? '');

            if ($nama === '' || $wa === '' || $email === '') {
                jsonResponse(['ok' => false, 'error' => 'Lengkapi semua data.'], 422);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                jsonResponse(['ok' => false, 'error' => 'Format email tidak valid.'], 422);
            }
            if (strlen($pw) < 6 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
                jsonResponse(['ok' => false, 'error' => 'Password minimal 6 karakter kombinasi angka dan huruf.'], 422);
            }
            if ($pw !== $rePw) {
                jsonResponse(['ok' => false, 'error' => 'Re-type password tidak sama.'], 422);
            }

            $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE LOWER(email) = ?");
            $chk->execute([$email]);
            if ((int) $chk->fetchColumn() > 0) {
                jsonResponse(['ok' => false, 'error' => 'Email sudah terdaftar. Satu email untuk satu akun.'], 409);
            }

            $id = 'u' . (int) round(microtime(true) * 1000) . random_int(10, 99);
            $hash = password_hash($pw, PASSWORD_BCRYPT);
            $stmt = $pdo->prepare("INSERT INTO users (id, role, nama, email, password_hash, wa) VALUES (?, 'pelanggan', ?, ?, ?, ?)");
            $stmt->execute([$id, $nama, $email, $hash, $wa]);

            session_regenerate_id(true);
            $_SESSION['user_id'] = $id;

            jsonResponse([
                'ok'   => true,
                'user' => [
                    'id'    => $id,
                    'role'  => 'pelanggan',
                    'nama'  => $nama,
                    'email' => $email,
                    'wa'    => $wa,
                ]
            ]);
        }

        case 'logout': {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
            }
            session_destroy();
            jsonResponse(['ok' => true]);
        }

        // ============================================================
        // 3. PEMESANAN / BOOKING (DENGAN TRANSACTION LOCK ANTI DOUBLE-BOOKING)
        // ============================================================
        case 'create_booking': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            $u = requireAuth($pdo, 'pelanggan');
            $body = getJsonBody();

            $nama  = trim((string) ($body['nama'] ?? ''));
            $wa    = trim((string) ($body['wa'] ?? ''));
            $items = $body['items'] ?? [];

            if ($nama === '' || $wa === '') {
                jsonResponse(['ok' => false, 'error' => 'Nama dan nomor WhatsApp wajib diisi.'], 422);
            }
            if (!is_array($items) || count($items) === 0) {
                jsonResponse(['ok' => false, 'error' => 'Belum ada slot yang dipilih.'], 422);
            }

            $pdo->beginTransaction();
            try {
                // Validasi ketersediaan tiap slot di dalam transaksi database
                $today = date('Y-m-d');
                $curHour = (int) date('G');

                foreach ($items as $it) {
                    $c = (string) ($it['c'] ?? '');
                    $d = (string) ($it['d'] ?? '');
                    $h = (int) ($it['h'] ?? 0);

                    if ($d < $today || ($d === $today && $h <= $curHour)) {
                        $pdo->rollBack();
                        jsonResponse(['ok' => false, 'error' => 'Ada slot yang sudah lewat waktunya.'], 409);
                    }
                    if (isSlotTaken($pdo, $c, $d, $h)) {
                        $pdo->rollBack();
                        jsonResponse(['ok' => false, 'error' => 'Ada slot yang baru saja dipesan orang lain. Hapus slot tersebut.'], 409);
                    }
                }

                // Generate ID berikutnya (BK-0004, dst.)
                $maxSeq = (int) $pdo->query("SELECT COALESCE(MAX(seq_num), 0) FROM bookings")->fetchColumn();
                $nextSeq = $maxSeq + 1;
                $bkId = 'BK-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
                $nowMs = (int) round(microtime(true) * 1000);

                $stmtBk = $pdo->prepare("
                    INSERT INTO bookings (id, seq_num, user_id, nama, wa, pay_type, mg, ms, paid, status, created_ms)
                    VALUES (?, ?, ?, ?, ?, 'dp', 'Transfer Bank', 'BCA', 0, 'menunggu_bayar', ?)
                ");
                $stmtBk->execute([$bkId, $nextSeq, $u['id'], $nama, $wa, $nowMs]);

                $stmtItem = $pdo->prepare("INSERT INTO booking_items (booking_id, court_id, play_date, play_hour) VALUES (?, ?, ?, ?)");
                foreach ($items as $it) {
                    $stmtItem->execute([$bkId, (string) $it['c'], (string) $it['d'], (int) $it['h']]);
                }

                $pdo->commit();
                jsonResponse(['ok' => true, 'bookingId' => $bkId]);
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $ex;
            }
        }

        // ============================================================
        // 4. UPDATE OPSI PEMBAYARAN & KONFIRMASI + UPLOAD BUKTI BAYAR
        // ============================================================
        case 'update_payment_option': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            $u = requireAuth($pdo, 'pelanggan');
            $body = getJsonBody();

            $bkId    = (string) ($body['id'] ?? '');
            $payType = in_array($body['payType'] ?? '', ['dp', 'lunas'], true) ? $body['payType'] : 'dp';
            $mg      = (string) ($body['mg'] ?? 'Transfer Bank');
            $ms      = (string) ($body['ms'] ?? '');

            $stmt = $pdo->prepare("UPDATE bookings SET pay_type = ?, mg = ?, ms = ? WHERE id = ? AND user_id = ? AND status = 'menunggu_bayar'");
            $stmt->execute([$payType, $mg, $ms, $bkId, $u['id']]);

            jsonResponse(['ok' => true]);
        }

        case 'confirm_payment': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            $u = requireAuth($pdo, 'pelanggan');

            $bkId    = trim((string) ($_POST['id'] ?? ''));
            $nama    = trim((string) ($_POST['nama'] ?? ''));
            $wa      = trim((string) ($_POST['wa'] ?? ''));
            $payDate = trim((string) ($_POST['paydate'] ?? date('Y-m-d')));
            $note    = trim((string) ($_POST['note'] ?? ''));

            $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$bkId, $u['id']]);
            $bk = $stmt->fetch();

            if (!$bk) {
                jsonResponse(['ok' => false, 'error' => 'Pesanan tidak ditemukan.'], 404);
            }
            if ($bk['status'] !== 'menunggu_bayar') {
                jsonResponse(['ok' => false, 'error' => 'Status pesanan sudah tidak dapat dikonfirmasi (kedaluwarsa atau sudah diproses).'], 409);
            }

            if (empty($_FILES['proof']) || $_FILES['proof']['error'] !== UPLOAD_ERR_OK) {
                jsonResponse(['ok' => false, 'error' => 'Unggah bukti pembayaran terlebih dahulu.'], 422);
            }

            $file = $_FILES['proof'];
            $origName = basename((string) $file['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'];

            if (!in_array($ext, $allowedExt, true)) {
                jsonResponse(['ok' => false, 'error' => 'Format file bukti bayar harus gambar (JPG/PNG/WEBP) atau PDF.'], 422);
            }
            if ($file['size'] > 5 * 1024 * 1024) {
                jsonResponse(['ok' => false, 'error' => 'Ukuran file maksimal 5MB.'], 422);
            }

            $savedName = $bkId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $uploadDir = __DIR__ . '/../uploads';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0775, true);
            }
            if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $savedName)) {
                jsonResponse(['ok' => false, 'error' => 'Gagal menyimpan file bukti pembayaran di server.'], 500);
            }

            // Hitung nominal yang harus dibayar (DP Rp50.000/slot atau Lunas)
            $stmtTotal = $pdo->prepare("
                SELECT COUNT(*) AS cnt, COALESCE(SUM(c.price), 0) AS total_price
                FROM booking_items bi
                INNER JOIN courts c ON c.id = bi.court_id
                WHERE bi.booking_id = ?
            ");
            $stmtTotal->execute([$bkId]);
            $rowTot = $stmtTotal->fetch();
            $slotCount = (int) $rowTot['cnt'];
            $totalPrice = (int) $rowTot['total_price'];
            $dueAmount = ($bk['pay_type'] === 'dp') ? min($totalPrice, 50000 * $slotCount) : $totalPrice;

            $finalNama = $nama !== '' ? $nama : $bk['nama'];
            $finalWa   = $wa !== '' ? $wa : $bk['wa'];
            $mthLabel  = $bk['mg'] === 'QRIS' ? 'QRIS' : ($bk['mg'] . ' (' . $bk['ms'] . ')');

            $upd = $pdo->prepare("
                UPDATE bookings
                SET nama = ?, wa = ?, proof_file = ?, proof_original_name = ?, pay_date = ?, note = ?, paid = ?, status = 'menunggu_verifikasi'
                WHERE id = ?
            ");
            $upd->execute([$finalNama, $finalWa, $savedName, $origName, $payDate ?: date('Y-m-d'), $note, $dueAmount, $bkId]);

            $rpFormatted = 'Rp' . number_format($dueAmount, 0, ',', '.');
            sendNotification($pdo, $u['id'], "Bukti pembayaran {$bkId} ({$rpFormatted}, {$mthLabel}) diterima. Menunggu verifikasi admin.");

            jsonResponse(['ok' => true]);
        }

        // ============================================================
        // 5. PERMOHONAN RESCHEDULE & PEMBATALAN OLEH PELANGGAN (MAKS H-1)
        // ============================================================
        case 'request_change': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            $u = requireAuth($pdo, 'pelanggan');
            $body = getJsonBody();

            $bkId    = (string) ($body['id'] ?? '');
            $reqType = (string) ($body['type'] ?? '');
            $newDate = (string) ($body['date'] ?? '');

            if (!in_array($reqType, ['reschedule', 'cancel'], true)) {
                jsonResponse(['ok' => false, 'error' => 'Jenis permohonan tidak valid.'], 422);
            }

            $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$bkId, $u['id']]);
            $bk = $stmt->fetch();

            if (!$bk || $bk['status'] !== 'terkonfirmasi') {
                jsonResponse(['ok' => false, 'error' => 'Pesanan tidak dapat diubah atau dibatalkan.'], 409);
            }

            $firstDate = $pdo->prepare("SELECT MIN(play_date) FROM booking_items WHERE booking_id = ?");
            $firstDate->execute([$bkId]);
            $minDate = (string) $firstDate->fetchColumn();

            $diffDays = (int) round((strtotime($minDate) - strtotime(date('Y-m-d'))) / 86400);
            if ($diffDays < 1) {
                jsonResponse(['ok' => false, 'error' => 'Ubah jadwal atau pembatalan hanya sampai H-1.'], 422);
            }

            $ins = $pdo->prepare("
                INSERT INTO booking_requests (booking_id, req_type, new_first_date)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE req_type = VALUES(req_type), new_first_date = VALUES(new_first_date)
            ");
            $ins->execute([$bkId, $reqType, $reqType === 'reschedule' ? $newDate : null]);

            jsonResponse(['ok' => true]);
        }

        // ============================================================
        // 6. AKSI ADMINISTRATOR
        // ============================================================
        case 'admin_verify_payment': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            requireAuth($pdo, 'admin');
            $body = getJsonBody();

            $bkId    = (string) ($body['id'] ?? '');
            $approve = (bool) ($body['approve'] ?? false);

            $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? LIMIT 1");
            $stmt->execute([$bkId]);
            $bk = $stmt->fetch();
            if (!$bk) jsonResponse(['ok' => false, 'error' => 'Booking tidak ditemukan.'], 404);

            if ($approve) {
                $pdo->prepare("UPDATE bookings SET status = 'terkonfirmasi' WHERE id = ?")->execute([$bkId]);

                $stmtItems = $pdo->prepare("
                    SELECT c.name, bi.play_date, bi.play_hour
                    FROM booking_items bi
                    INNER JOIN courts c ON c.id = bi.court_id
                    WHERE bi.booking_id = ?
                    ORDER BY bi.play_date ASC, bi.play_hour ASC
                ");
                $stmtItems->execute([$bkId]);
                $parts = [];
                foreach ($stmtItems->fetchAll() as $it) {
                    $h1 = str_pad((string)$it['play_hour'], 2, '0', STR_PAD_LEFT) . '.00';
                    $h2 = str_pad((string)((int)$it['play_hour'] + 1), 2, '0', STR_PAD_LEFT) . '.00';
                    $parts[] = "{$it['name']} {$it['play_date']} {$h1}–{$h2}";
                }
                $rpFormatted = 'Rp' . number_format((int)$bk['paid'], 0, ',', '.');
                sendNotification($pdo, $bk['user_id'], "Booking {$bkId} terkonfirmasi. Nota digital: " . implode('; ', $parts) . ". Dibayar {$rpFormatted}.");
            } else {
                $pdo->prepare("UPDATE bookings SET status = 'ditolak' WHERE id = ?")->execute([$bkId]);
                sendNotification($pdo, $bk['user_id'], "Pembayaran booking {$bkId} ditolak. Slot dilepas, silakan pesan ulang.");
            }

            jsonResponse(['ok' => true]);
        }

        case 'admin_handle_request': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            requireAuth($pdo, 'admin');
            $body = getJsonBody();

            $bkId    = (string) ($body['id'] ?? '');
            $approve = (bool) ($body['approve'] ?? false);

            $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? LIMIT 1");
            $stmt->execute([$bkId]);
            $bk = $stmt->fetch();
            if (!$bk) jsonResponse(['ok' => false, 'error' => 'Booking tidak ditemukan.'], 404);

            $stmtReq = $pdo->prepare("SELECT * FROM booking_requests WHERE booking_id = ? LIMIT 1");
            $stmtReq->execute([$bkId]);
            $req = $stmtReq->fetch();
            if (!$req) jsonResponse(['ok' => false, 'error' => 'Permohonan tidak ditemukan.'], 404);

            if (!$approve) {
                $pdo->prepare("DELETE FROM booking_requests WHERE booking_id = ?")->execute([$bkId]);
                sendNotification($pdo, $bk['user_id'], "Permohonan pada booking {$bkId} ditolak. Jadwal tetap.");
                jsonResponse(['ok' => true]);
            }

            if ($req['req_type'] === 'cancel') {
                $pdo->prepare("UPDATE bookings SET status = 'dibatalkan' WHERE id = ?")->execute([$bkId]);
                $pdo->prepare("DELETE FROM booking_requests WHERE booking_id = ?")->execute([$bkId]);
                sendNotification($pdo, $bk['user_id'], "Pembatalan booking {$bkId} disetujui.");
                jsonResponse(['ok' => true]);
            }

            // Reschedule: geser seluruh item sesuai selisih hari ke tanggal baru
            $pdo->beginTransaction();
            try {
                $stmtItems = $pdo->prepare("SELECT * FROM booking_items WHERE booking_id = ? ORDER BY play_date ASC, play_hour ASC");
                $stmtItems->execute([$bkId]);
                $items = $stmtItems->fetchAll();

                $firstOld = $items[0]['play_date'];
                $offsetDays = (int) round((strtotime($req['new_first_date']) - strtotime($firstOld)) / 86400);

                $newItems = [];
                foreach ($items as $it) {
                    $nd = date('Y-m-d', strtotime($it['play_date'] . " {$offsetDays} days"));
                    if (isSlotTaken($pdo, $it['court_id'], $nd, (int)$it['play_hour'], $bkId)) {
                        $pdo->rollBack();
                        jsonResponse(['ok' => false, 'error' => 'Slot tujuan sudah terisi.'], 409);
                    }
                    $newItems[] = ['id' => $it['id'], 'd' => $nd, 'h' => (int)$it['play_hour']];
                }

                $updItem = $pdo->prepare("UPDATE booking_items SET play_date = ? WHERE id = ?");
                $summary = [];
                foreach ($newItems as $ni) {
                    $updItem->execute([$ni['d'], $ni['id']]);
                    $h1 = str_pad((string)$ni['h'], 2, '0', STR_PAD_LEFT) . '.00';
                    $h2 = str_pad((string)($ni['h'] + 1), 2, '0', STR_PAD_LEFT) . '.00';
                    $summary[] = "{$ni['d']} {$h1}–{$h2}";
                }

                $pdo->prepare("DELETE FROM booking_requests WHERE booking_id = ?")->execute([$bkId]);
                sendNotification($pdo, $bk['user_id'], "Jadwal booking {$bkId} diubah: " . implode('; ', $summary) . ".");
                $pdo->commit();
                jsonResponse(['ok' => true]);
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $ex;
            }
        }

        case 'admin_save_courts': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            requireAuth($pdo, 'admin');
            $body = getJsonBody();
            $courts = $body['courts'] ?? [];

            $upd = $pdo->prepare("UPDATE courts SET name = ?, type = ?, price = ? WHERE id = ?");
            foreach ($courts as $c) {
                $name  = trim((string) ($c['name'] ?? ''));
                $type  = trim((string) ($c['type'] ?? ''));
                $price = max(0, (int) ($c['price'] ?? 0));
                if ($name !== '' && $type !== '') {
                    $upd->execute([$name, $type, $price, (string) $c['id']]);
                }
            }
            jsonResponse(['ok' => true]);
        }

        case 'admin_add_court': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            requireAuth($pdo, 'admin');

            $cnt = (int) $pdo->query("SELECT COUNT(*) FROM courts")->fetchColumn() + 1;
            $id = 'c' . (int) round(microtime(true) * 1000);
            $code = 'LP' . str_pad((string) $cnt, 2, '0', STR_PAD_LEFT);
            $name = 'Lapangan ' . $cnt;

            $stmt = $pdo->prepare("INSERT INTO courts (id, code, name, type, price) VALUES (?, ?, ?, 'Rumput Sintetis', 100000)");
            $stmt->execute([$id, $code, $name]);

            jsonResponse(['ok' => true]);
        }

        case 'admin_send_reminder': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            requireAuth($pdo, 'admin');
            $body = getJsonBody();
            $bkId = (string) ($body['id'] ?? '');

            $stmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? AND status = 'terkonfirmasi' LIMIT 1");
            $stmt->execute([$bkId]);
            $bk = $stmt->fetch();
            if (!$bk) jsonResponse(['ok' => false, 'error' => 'Pesanan tidak valid untuk pengingat.'], 404);

            $stmtItems = $pdo->prepare("
                SELECT c.name, bi.play_date, bi.play_hour
                FROM booking_items bi
                INNER JOIN courts c ON c.id = bi.court_id
                WHERE bi.booking_id = ?
                ORDER BY bi.play_date ASC, bi.play_hour ASC
            ");
            $stmtItems->execute([$bkId]);
            $parts = [];
            foreach ($stmtItems->fetchAll() as $it) {
                $h1 = str_pad((string)$it['play_hour'], 2, '0', STR_PAD_LEFT) . '.00';
                $h2 = str_pad((string)((int)$it['play_hour'] + 1), 2, '0', STR_PAD_LEFT) . '.00';
                $parts[] = "{$it['play_date']} {$h1}–{$h2} ({$it['name']})";
            }

            sendNotification($pdo, $bk['user_id'], "Pengingat: jadwal main " . implode('; ', $parts) . ".");
            jsonResponse(['ok' => true]);
        }

        // ============================================================
        // 7. RESET DATA DEMO (UNTUK PENGUJIAN TEST CASE)
        // ============================================================
        case 'reset_demo': {
            if ($method !== 'POST') jsonResponse(['ok' => false, 'error' => 'Method not allowed'], 405);
            seedDemoData($pdo);
            $_SESSION = [];
            jsonResponse(['ok' => true, 'message' => 'Data demo berhasil di-reset ke kondisi awal Test Case.']);
        }

        default:
            jsonResponse(['ok' => false, 'error' => 'Endpoint tidak dikenal.'], 404);
    }
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => 'Server error: ' . $e->getMessage()], 500);
}
