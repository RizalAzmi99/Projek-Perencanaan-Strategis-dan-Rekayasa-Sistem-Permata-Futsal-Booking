<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Jakarta');

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function jsonResponse(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getJsonBody(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return $_POST ?: [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function currentUser(PDO $pdo): ?array {
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT id, role, nama, email, wa, is_active FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['user_id']]);
    $u = $stmt->fetch();
    if (!$u || !(int)$u['is_active']) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $u;
}

function requireAuth(PDO $pdo, ?string $role = null): array {
    $u = currentUser($pdo);
    if (!$u) {
        jsonResponse(['ok' => false, 'error' => 'Silakan login terlebih dahulu.'], 401);
    }
    if ($role !== null && $u['role'] !== $role) {
        jsonResponse(['ok' => false, 'error' => 'Akses ditolak untuk peran Anda.'], 403);
    }
    return $u;
}

function expireOldBookings(PDO $pdo): void {
    $cutoffMs = (int) round(microtime(true) * 1000) - (15 * 60 * 1000);
    $stmt = $pdo->prepare("UPDATE bookings SET status = 'kedaluwarsa' WHERE status = 'menunggu_bayar' AND created_ms < ?");
    $stmt->execute([$cutoffMs]);
}

function isSlotTaken(PDO $pdo, string $courtId, string $playDate, int $playHour, ?string $excludeBookingId = null): bool {
    $sql = "
        SELECT COUNT(*) FROM booking_items bi
        INNER JOIN bookings b ON b.id = bi.booking_id
        WHERE bi.court_id = ?
          AND bi.play_date = ?
          AND bi.play_hour = ?
          AND b.status IN ('menunggu_bayar', 'menunggu_verifikasi', 'terkonfirmasi')
    ";
    $params = [$courtId, $playDate, $playHour];
    if ($excludeBookingId !== null) {
        $sql .= " AND b.id != ?";
        $params[] = $excludeBookingId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn() > 0;
}

function sendNotification(PDO $pdo, string $userId, string $message): void {
    $stmtUser = $pdo->prepare("SELECT wa FROM users WHERE id = ? LIMIT 1");
    $stmtUser->execute([$userId]);
    $wa = (string) ($stmtUser->fetchColumn() ?: '');

    $nowMs = (int) round(microtime(true) * 1000);
    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, wa, message, created_ms) VALUES (?, ?, ?, ?)");
    $stmt->execute([$userId, $wa, $message, $nowMs]);

    // Integrasi WhatsApp Gateway Eksternal (jika dikonfigurasi di config/database.php)
    if (WA_API_URL !== '' && WA_API_TOKEN !== '' && $wa !== '') {
        $ch = curl_init(WA_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . WA_API_TOKEN],
            CURLOPT_POSTFIELDS     => ['target' => $wa, 'message' => $message],
        ]);
        @curl_exec($ch);
        @curl_close($ch);
    }
}

function formatBookingsForClient(PDO $pdo, array $bookingRows): array {
    if (empty($bookingRows)) {
        return [];
    }
    $ids = array_column($bookingRows, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    // Ambil items
    $stmtItems = $pdo->prepare("SELECT booking_id, court_id AS c, play_date AS d, play_hour AS h FROM booking_items WHERE booking_id IN ($placeholders) ORDER BY play_date ASC, play_hour ASC");
    $stmtItems->execute($ids);
    $itemsByBk = [];
    foreach ($stmtItems->fetchAll() as $row) {
        $itemsByBk[$row['booking_id']][] = [
            'c' => $row['c'],
            'd' => $row['d'],
            'h' => (int) $row['h'],
        ];
    }

    // Ambil requests
    $stmtReqs = $pdo->prepare("SELECT booking_id, req_type, new_first_date FROM booking_requests WHERE booking_id IN ($placeholders)");
    $stmtReqs->execute($ids);
    $reqsByBk = [];
    foreach ($stmtReqs->fetchAll() as $r) {
        $reqsByBk[$r['booking_id']] = [
            'type' => $r['req_type'],
            'date' => $r['new_first_date'],
        ];
    }

    $result = [];
    foreach ($bookingRows as $b) {
        $result[] = [
            'id'      => $b['id'],
            'userId'  => $b['user_id'],
            'nama'    => $b['nama'],
            'wa'      => $b['wa'],
            'items'   => $itemsByBk[$b['id']] ?? [],
            'payType' => $b['pay_type'],
            'mg'      => $b['mg'],
            'ms'      => $b['ms'],
            'paid'    => (int) $b['paid'],
            'status'  => $b['status'],
            'proof'   => $b['proof_original_name'] ?: $b['proof_file'],
            'proofUrl'=> $b['proof_file'] ? ('uploads/' . $b['proof_file']) : null,
            'paydate' => $b['pay_date'],
            'note'    => $b['note'],
            'created' => (int) $b['created_ms'],
            'req'     => $reqsByBk[$b['id']] ?? null,
        ];
    }
    return $result;
}
