<?php
/**
 * Temp Email — API publik.
 *
 * Kontrak:
 *   GET  ?action=status
 *   POST ?action=create_address   {username?, domain?, expiry_minutes?}
 *   GET  ?action=inbox&address&token&q&filter&sort
 *   GET  ?action=message&id&address&token
 *   POST ?action=mark_read|delete_message|delete_all|extend
 *   GET  ?action=attachment&id&address&token
 *   GET  ?action=stats
 *
 * Token alamat hanya dikirim sekali saat pembuatan; di database
 * yang disimpan hanya hash SHA-256-nya. Pengaturan IMAP tidak
 * pernah bocor lewat API ini.
 */
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/imap.php';

tm_security_headers();

$action = (string)($_GET['action'] ?? '');
$pdo = tm_pdo();
$settings = tm_settings($pdo);
$installed = tm_is_installed();
$demo = !$installed || $pdo === null || !tm_imap_configured($settings);

/** Daftar domain aktif (atau contoh saat mode demo). */
function tm_api_domains(?PDO $pdo): array
{
    if ($pdo === null) {
        return [['id' => 0, 'domain' => 'tempmail.example.com']];
    }
    try {
        $stmt = $pdo->query(
            'SELECT id, domain FROM tm_domains WHERE is_active = 1 ORDER BY domain ASC'
        );
        $rows = $stmt->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int)$row['id'], 'domain' => (string)$row['domain']];
        }
        return $out;
    } catch (PDOException $e) {
        error_log('Temp Email domains: ' . $e->getMessage());
        return [];
    }
}

/**
 * Verifikasi alamat + token. Mengembalikan baris alamat.
 * Alamat kedaluwarsa ditolak kecuali $allowExpired (untuk extend).
 */
function tm_api_auth_address(PDO $pdo, string $address, string $token, bool $allowExpired = false): array
{
    $address = strtolower(trim($address));
    if ($address === '' || $token === '') {
        tm_error('Alamat dan token wajib diisi.', 400);
    }
    $stmt = $pdo->prepare('SELECT * FROM tm_addresses WHERE address = ? LIMIT 1');
    $stmt->execute([$address]);
    $row = $stmt->fetch();
    if ($row === false || !hash_equals((string)$row['token_hash'], hash('sha256', $token))) {
        tm_error('Alamat tidak ditemukan atau token tidak cocok.', 403);
    }
    $expired = strtotime((string)$row['expires_at'] . ' UTC') < time();
    if ($expired && !$allowExpired) {
        tm_error('Alamat ini sudah kedaluwarsa. Perpanjang masa aktif untuk membuka lagi.', 410, [
            'code' => 'expired',
            'expires_at' => (string)$row['expires_at'],
            'server_time' => tm_now(),
        ]);
    }
    return $row;
}

/** Pastikan database tersedia untuk aksi yang membutuhkannya. */
function tm_api_require_db(?PDO $pdo): PDO
{
    if ($pdo === null) {
        tm_error('Situs belum terinstal atau database belum terhubung. Selesaikan instalasi terlebih dahulu.', 503, [
            'code' => 'not_installed',
            'demo' => true,
        ]);
    }
    return $pdo;
}

if ($action === 'status') {
    tm_json([
        'ok' => true,
        'installed' => $installed,
        'demo' => $demo,
        'maintenance' => (string)($settings['maintenance'] ?? '0') === '1',
        'settings' => [
            'site_name' => (string)$settings['site_name'],
            'tagline' => (string)$settings['tagline'],
            'logo_text' => (string)$settings['logo_text'],
            'accent' => (string)$settings['accent'],
            'default_expiry_minutes' => (int)$settings['default_expiry_minutes'],
            'max_expiry_minutes' => (int)$settings['max_expiry_minutes'],
            'allow_custom' => (string)$settings['allow_custom'] === '1',
            'announcement' => (string)$settings['announcement'],
            'ad_header' => (string)$settings['ad_header'],
            'ad_sidebar' => (string)$settings['ad_sidebar'],
            'ad_footer' => (string)$settings['ad_footer'],
            'footer_text' => (string)$settings['footer_text'],
            'seo_title' => (string)$settings['seo_title'],
            'seo_description' => (string)$settings['seo_description'],
            'og_image' => (string)$settings['og_image'],
        ],
        'domains' => tm_api_domains($pdo),
        'server_time' => tm_now(),
    ]);
}

if ($action === 'stats') {
    $db = tm_api_require_db($pdo);
    try {
        $addresses = (int)$db->query('SELECT COUNT(*) FROM tm_addresses')->fetchColumn();
        $messages = (int)$db->query('SELECT COUNT(*) FROM tm_messages')->fetchColumn();
        $domains = (int)$db->query('SELECT COUNT(*) FROM tm_domains WHERE is_active = 1')->fetchColumn();
    } catch (PDOException $e) {
        tm_error('Statistik belum dapat dimuat.', 500);
    }
    tm_json([
        'ok' => true,
        'demo' => $demo,
        'total_addresses' => $addresses,
        'total_messages' => $messages,
        'active_domains' => $domains,
    ]);
}

if ($action === 'create_address') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $db = tm_api_require_db($pdo);
    if ((string)($settings['maintenance'] ?? '0') === '1') {
        tm_error('Situs sedang dalam pemeliharaan. Coba lagi nanti.', 503, ['code' => 'maintenance']);
    }
    $ip = tm_client_ip();
    $ipHash = tm_ip_hash($ip);
    if (tm_ip_blocked($db, $ip)) {
        tm_error('Akses dari jaringan Anda diblokir.', 403, ['code' => 'blocked']);
    }
    $rateCreate = (int)($settings['rate_create_per_hour'] ?? 30);
    if (!tm_rate_limit($db, 'create_address', $rateCreate, 3600, $ipHash)) {
        tm_error('Terlalu banyak alamat dibuat dari jaringan Anda. Coba lagi dalam satu jam.', 429, ['code' => 'rate_limited']);
    }
    $body = tm_body();
    $domains = tm_api_domains($db);
    if ($domains === []) {
        tm_error('Belum ada domain aktif. Hubungi pengelola situs.', 503);
    }
    $domain = strtolower(trim((string)($body['domain'] ?? '')));
    if ($domain === '') {
        $domain = $domains[0]['domain'];
    }
    $domainOk = false;
    foreach ($domains as $item) {
        if ($item['domain'] === $domain) {
            $domainOk = true;
            break;
        }
    }
    if (!$domainOk) {
        tm_error('Domain tersebut tidak aktif atau tidak tersedia.', 400);
    }
    $maxPerIp = (int)($settings['max_addresses_per_ip'] ?? 20);
    if ($maxPerIp > 0) {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM tm_addresses WHERE ip_hash = ? AND expires_at > ?'
        );
        $stmt->execute([$ipHash, tm_now()]);
        if ((int)$stmt->fetchColumn() >= $maxPerIp) {
            tm_error('Batas alamat aktif dari jaringan Anda sudah tercapai.', 429, ['code' => 'ip_limit']);
        }
    }
    $username = strtolower(trim((string)($body['username'] ?? '')));
    if ($username !== '') {
        if ((string)($settings['allow_custom'] ?? '1') !== '1') {
            tm_error('Nama pengguna pilihan sedang dinonaktifkan.', 403);
        }
        $invalid = tm_validate_username($username, $settings);
        if ($invalid !== null) {
            tm_error($invalid, 400);
        }
    }
    $defaultExpiry = max(5, (int)($settings['default_expiry_minutes'] ?? 60));
    $maxExpiry = max($defaultExpiry, (int)($settings['max_expiry_minutes'] ?? 1440));
    $expiry = isset($body['expiry_minutes']) ? (int)$body['expiry_minutes'] : $defaultExpiry;
    $expiry = max(5, min($expiry, $maxExpiry));
    $expiresAt = tm_time(time() + $expiry * 60);
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);

    $created = null;
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $local = $username !== '' ? $username : tm_random_username(10);
        $address = $local . '@' . $domain;
        try {
            $stmt = $db->prepare(
                'INSERT INTO tm_addresses
                 (address, local_part, domain, token_hash, ip_hash, created_at, expires_at, last_seen_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NULL)'
            );
            $stmt->execute([$address, $local, $domain, $tokenHash, $ipHash, tm_now(), $expiresAt]);
            $created = $address;
            break;
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                if ($username !== '') {
                    // Nama pilihan sudah dipakai dan belum kedaluwarsa lama.
                    $check = $db->prepare('SELECT expires_at FROM tm_addresses WHERE address = ? LIMIT 1');
                    $check->execute([$address]);
                    $existing = $check->fetch();
                    $cleanupLimit = tm_time(time() - max(1, (int)($settings['cleanup_days'] ?? 7)) * 86400);
                    if ($existing !== false && (string)$existing['expires_at'] < $cleanupLimit) {
                        $del = $db->prepare('DELETE FROM tm_addresses WHERE address = ?');
                        $del->execute([$address]);
                        continue;
                    }
                    tm_error('Nama pengguna tersebut sudah dipakai. Pilih nama lain.', 409, ['code' => 'taken']);
                }
                continue; // Nama acak bentrok: coba nama lain.
            }
            error_log('Temp Email create: ' . $e->getMessage());
            tm_error('Alamat gagal dibuat. Coba lagi.', 500);
        }
    }
    if ($created === null) {
        tm_error('Alamat gagal dibuat. Coba lagi.', 500);
    }
    tm_log($db, 'create_address', $created, $ipHash);
    tm_json([
        'ok' => true,
        'address' => $created,
        'token' => $token,
        'expires_at' => $expiresAt,
        'server_time' => tm_now(),
        'demo' => $demo,
    ]);
}

if ($action === 'inbox') {
    $db = tm_api_require_db($pdo);
    $row = tm_api_auth_address($db, (string)($_GET['address'] ?? ''), (string)($_GET['token'] ?? ''));
    $ratePoll = (int)($settings['rate_poll_per_minute'] ?? 30);
    if (!tm_rate_limit($db, 'poll_inbox', $ratePoll, 60)) {
        tm_error('Terlalu sering memeriksa kotak masuk. Tunggu sebentar.', 429, ['code' => 'rate_limited']);
    }
    // Sinkronisasi IMAP maksimal 1x per 15 detik per alamat,
    // ditandai lewat last_seen_at.
    $lastSeen = $row['last_seen_at'] ? strtotime((string)$row['last_seen_at'] . ' UTC') : 0;
    if (tm_imap_configured($settings) && time() - (int)$lastSeen >= 15) {
        $upd = $db->prepare('UPDATE tm_addresses SET last_seen_at = ? WHERE id = ?');
        $upd->execute([tm_now(), (int)$row['id']]);
        tm_imap_sync($db, $settings, $row);
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $filter = strtolower(trim((string)($_GET['filter'] ?? 'all')));
    $sort = strtolower(trim((string)($_GET['sort'] ?? 'newest')));
    $where = ['address_id = ?'];
    $params = [(int)$row['id']];
    if ($filter === 'unread') {
        $where[] = 'is_read = 0';
    } elseif ($filter === 'read') {
        $where[] = 'is_read = 1';
    } elseif ($filter === 'attachment' || $filter === 'attachments') {
        $where[] = 'has_attachment = 1';
    }
    if ($q !== '') {
        $where[] = '(subject LIKE ? OR from_name LIKE ? OR from_email LIKE ? OR preview LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $order = $sort === 'oldest' || $sort === 'old' ? 'received_at ASC, id ASC' : 'received_at DESC, id DESC';
    $sql = 'SELECT id, from_name, from_email, subject, preview, received_at, is_read, has_attachment
            FROM tm_messages WHERE ' . implode(' AND ', $where)
        . ' ORDER BY ' . $order . ' LIMIT 200';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $messages = [];
    foreach ($stmt->fetchAll() as $msg) {
        $messages[] = [
            'id' => (int)$msg['id'],
            'from_name' => (string)$msg['from_name'],
            'from_email' => (string)$msg['from_email'],
            'subject' => (string)$msg['subject'],
            'preview' => (string)$msg['preview'],
            'received_at' => (string)$msg['received_at'],
            'is_read' => (int)$msg['is_read'] === 1,
            'has_attachment' => (int)$msg['has_attachment'] === 1,
        ];
    }
    $stmt = $db->prepare('SELECT COUNT(*) FROM tm_messages WHERE address_id = ? AND is_read = 0');
    $stmt->execute([(int)$row['id']]);
    tm_json([
        'ok' => true,
        'address' => (string)$row['address'],
        'messages' => $messages,
        'unread' => (int)$stmt->fetchColumn(),
        'expires_at' => (string)$row['expires_at'],
        'server_time' => tm_now(),
        'demo' => $demo,
    ]);
}

if ($action === 'message') {
    $db = tm_api_require_db($pdo);
    $row = tm_api_auth_address($db, (string)($_GET['address'] ?? ''), (string)($_GET['token'] ?? ''));
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare('SELECT * FROM tm_messages WHERE id = ? AND address_id = ? LIMIT 1');
    $stmt->execute([$id, (int)$row['id']]);
    $msg = $stmt->fetch();
    if ($msg === false) {
        tm_error('Pesan tidak ditemukan.', 404);
    }
    $upd = $db->prepare('UPDATE tm_messages SET is_read = 1 WHERE id = ?');
    $upd->execute([$id]);
    $stmt = $db->prepare(
        'SELECT id, filename, mime, size FROM tm_attachments WHERE message_id = ? ORDER BY id ASC'
    );
    $stmt->execute([$id]);
    $attachments = [];
    foreach ($stmt->fetchAll() as $att) {
        $attachments[] = [
            'id' => (int)$att['id'],
            'filename' => (string)$att['filename'],
            'mime' => (string)$att['mime'],
            'size' => (int)$att['size'],
        ];
    }
    tm_json([
        'ok' => true,
        'message' => [
            'id' => (int)$msg['id'],
            'from_name' => (string)$msg['from_name'],
            'from_email' => (string)$msg['from_email'],
            'subject' => (string)$msg['subject'],
            'preview' => (string)$msg['preview'],
            'body_text' => (string)($msg['body_text'] ?? ''),
            'body_html' => tm_sanitize_html((string)($msg['body_html'] ?? '')),
            'received_at' => (string)$msg['received_at'],
            'is_read' => true,
            'has_attachment' => (int)$msg['has_attachment'] === 1,
            'attachments' => $attachments,
        ],
        'expires_at' => (string)$row['expires_at'],
        'server_time' => tm_now(),
        'demo' => $demo,
    ]);
}

if (in_array($action, ['mark_read', 'delete_message', 'delete_all', 'extend'], true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $db = tm_api_require_db($pdo);
    $body = tm_body();
    $address = (string)($body['address'] ?? ($_GET['address'] ?? ''));
    $token = (string)($body['token'] ?? ($_GET['token'] ?? ''));
    // Extend boleh untuk alamat kedaluwarsa (menghidupkan lagi),
    // aksi lain tidak.
    $row = tm_api_auth_address($db, $address, $token, $action === 'extend');

    if ($action === 'mark_read') {
        $read = !isset($body['read']) || (bool)$body['read'];
        if (!empty($body['all'])) {
            $stmt = $db->prepare('UPDATE tm_messages SET is_read = ? WHERE address_id = ?');
            $stmt->execute([$read ? 1 : 0, (int)$row['id']]);
        } else {
            $stmt = $db->prepare('UPDATE tm_messages SET is_read = ? WHERE id = ? AND address_id = ?');
            $stmt->execute([$read ? 1 : 0, (int)($body['id'] ?? 0), (int)$row['id']]);
        }
        tm_json(['ok' => true, 'updated' => $stmt->rowCount()]);
    }
    if ($action === 'delete_message') {
        $stmt = $db->prepare('DELETE FROM tm_messages WHERE id = ? AND address_id = ?');
        $stmt->execute([(int)($body['id'] ?? 0), (int)$row['id']]);
        if ($stmt->rowCount() < 1) {
            tm_error('Pesan tidak ditemukan.', 404);
        }
        tm_json(['ok' => true, 'deleted' => 1]);
    }
    if ($action === 'delete_all') {
        $stmt = $db->prepare('DELETE FROM tm_messages WHERE address_id = ?');
        $stmt->execute([(int)$row['id']]);
        tm_json(['ok' => true, 'deleted' => $stmt->rowCount()]);
    }
    // extend
    $cleanupDays = max(1, (int)($settings['cleanup_days'] ?? 7));
    $expiredAt = strtotime((string)$row['expires_at'] . ' UTC');
    if ($expiredAt !== false && $expiredAt < time() - $cleanupDays * 86400) {
        tm_error('Alamat ini sudah terlalu lama kedaluwarsa dan tidak dapat dihidupkan lagi.', 410, [
            'code' => 'expired',
            'expires_at' => (string)$row['expires_at'],
        ]);
    }
    $defaultExpiry = max(5, (int)($settings['default_expiry_minutes'] ?? 60));
    $maxExpiry = max($defaultExpiry, (int)($settings['max_expiry_minutes'] ?? 1440));
    $minutes = isset($body['minutes']) ? (int)$body['minutes'] : $defaultExpiry;
    $minutes = max(5, min($minutes, $maxExpiry));
    $createdAt = strtotime((string)$row['created_at'] . ' UTC');
    $cap = ($createdAt === false ? time() : $createdAt) + $maxExpiry * 60;
    $base = max(time(), (int)$expiredAt);
    $newExpiry = min($base + $minutes * 60, $cap);
    if ($newExpiry <= time()) {
        tm_error('Masa aktif maksimum alamat ini sudah tercapai.', 400, [
            'code' => 'max_expiry',
            'expires_at' => (string)$row['expires_at'],
        ]);
    }
    $expiresAt = tm_time($newExpiry);
    $stmt = $db->prepare('UPDATE tm_addresses SET expires_at = ? WHERE id = ?');
    $stmt->execute([$expiresAt, (int)$row['id']]);
    tm_json([
        'ok' => true,
        'address' => (string)$row['address'],
        'expires_at' => $expiresAt,
        'server_time' => tm_now(),
    ]);
}

if ($action === 'attachment') {
    $db = tm_api_require_db($pdo);
    $row = tm_api_auth_address($db, (string)($_GET['address'] ?? ''), (string)($_GET['token'] ?? ''));
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare(
        'SELECT a.filename, a.mime, a.size, a.content
         FROM tm_attachments a
         INNER JOIN tm_messages m ON m.id = a.message_id
         WHERE a.id = ? AND m.address_id = ? LIMIT 1'
    );
    $stmt->execute([$id, (int)$row['id']]);
    $att = $stmt->fetch();
    if ($att === false) {
        tm_error('Lampiran tidak ditemukan.', 404);
    }
    $filename = basename((string)$att['filename']);
    $filename = (string)preg_replace('/[^\w.\- ]+/u', '_', $filename);
    if ($filename === '' || $filename === '.' || $filename === '..') {
        $filename = 'lampiran';
    }
    $mime = (string)$att['mime'];
    if (!preg_match('/^[a-z0-9.+-]+\/[a-z0-9.+-]+$/i', $mime)) {
        $mime = 'application/octet-stream';
    }
    $content = (string)($att['content'] ?? '');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($content));
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo $content;
    exit;
}

tm_error('Aksi tidak dikenal.', 400);
