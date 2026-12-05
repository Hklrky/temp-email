<?php
/**
 * Temp Email — API panel admin.
 *
 * Sesi aman (httponly, SameSite=Lax). Semua POST wajib header
 * X-CSRF-Token yang cocok dengan token sesi. Login dibatasi
 * laju + lockout sederhana. Kata sandi IMAP tidak pernah
 * dikirim utuh ke browser (dimask).
 */
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/imap.php';

tm_security_headers();
tm_admin_session_start();

$action = (string)($_GET['action'] ?? '');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$pdo = tm_pdo();
$settings = tm_settings($pdo);
$ipHash = tm_ip_hash();

/** Pastikan database tersedia. */
function tm_admin_require_db(?PDO $pdo): PDO
{
    if ($pdo === null) {
        tm_error('Database belum terhubung. Selesaikan instalasi terlebih dahulu.', 503, [
            'code' => 'not_installed',
        ]);
    }
    return $pdo;
}

/** Pastikan admin login; kembalikan data admin. */
function tm_admin_require_login(): array
{
    $admin = tm_current_admin();
    if ($admin === null) {
        tm_error('Silakan login terlebih dahulu.', 401, ['code' => 'unauthorized']);
    }
    return $admin;
}

/** Semua POST admin wajib CSRF yang valid. */
function tm_admin_require_csrf(string $method): void
{
    if ($method === 'POST' && !tm_csrf_check()) {
        tm_error('Token keamanan tidak cocok. Muat ulang halaman lalu coba lagi.', 403, [
            'code' => 'csrf',
        ]);
    }
}

/** Daftar kunci pengaturan yang boleh disimpan. */
function tm_admin_setting_keys(): array
{
    return array_keys(tm_default_settings());
}

/**
 * Saring + validasi nilai pengaturan dari body.
 * Kata sandi IMAP kosong / mask berarti tidak diubah.
 */
function tm_admin_clean_settings(array $input): array
{
    $clean = [];
    $intKeys = [
        'default_expiry_minutes' => [5, 10080],
        'max_expiry_minutes' => [5, 43200],
        'max_addresses_per_ip' => [0, 1000],
        'rate_create_per_hour' => [0, 10000],
        'rate_poll_per_minute' => [0, 10000],
        'imap_port' => [1, 65535],
        'cleanup_days' => [1, 365],
        'max_attachment_mb' => [1, 100],
    ];
    $boolKeys = ['allow_custom', 'maintenance', 'allow_attachments'];
    foreach (tm_admin_setting_keys() as $key) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $value = $input[$key];
        if ($key === 'imap_password') {
            $value = (string)$value;
            if ($value === '' || $value === '********') {
                continue; // Tidak diubah.
            }
            $clean[$key] = $value;
            continue;
        }
        if (isset($intKeys[$key])) {
            $num = (int)$value;
            $num = max($intKeys[$key][0], min($num, $intKeys[$key][1]));
            $clean[$key] = (string)$num;
            continue;
        }
        if (in_array($key, $boolKeys, true)) {
            $clean[$key] = ($value === true || $value === 1 || $value === '1') ? '1' : '0';
            continue;
        }
        if ($key === 'accent') {
            $value = trim((string)$value);
            $clean[$key] = preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : '#2563eb';
            continue;
        }
        if ($key === 'imap_encryption') {
            $value = strtolower(trim((string)$value));
            $clean[$key] = in_array($value, ['ssl', 'tls', 'none'], true) ? $value : 'ssl';
            continue;
        }
        // Teks bebas (termasuk kode iklan yang memang dipasang admin).
        $max = in_array($key, ['ad_header', 'ad_sidebar', 'ad_footer'], true) ? 20000 : 2000;
        $clean[$key] = mb_substr(trim((string)$value), 0, $max, 'UTF-8');
    }
    return $clean;
}

/** Pengaturan untuk ditampilkan ke admin (kata sandi dimask). */
function tm_admin_masked_settings(array $settings): array
{
    $out = $settings;
    $out['imap_password'] = ((string)($settings['imap_password'] ?? '') !== '') ? '********' : '';
    return $out;
}

if ($action === 'login') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $db = tm_admin_require_db($pdo);
    if (tm_ip_blocked($db)) {
        tm_error('Akses dari jaringan Anda diblokir.', 403, ['code' => 'blocked']);
    }
    // Lockout: 5 kegagalan dalam 15 menit mengunci login sementara.
    if (tm_rate_count($db, 'admin_login_fail', 900, $ipHash) >= 5) {
        tm_error('Terlalu banyak percobaan login gagal. Tunggu 15 menit lalu coba lagi.', 429, [
            'code' => 'locked_out',
        ]);
    }
    if (!tm_rate_limit($db, 'admin_login', 30, 3600, $ipHash)) {
        tm_error('Terlalu banyak percobaan login. Coba lagi nanti.', 429, ['code' => 'rate_limited']);
    }
    $body = tm_body();
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');
    $stmt = $db->prepare('SELECT id, username, password_hash FROM tm_admins WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $admin = $stmt->fetch();
    if ($admin === false || !password_verify($password, (string)$admin['password_hash'])) {
        tm_rate_record($db, 'admin_login_fail', $ipHash);
        tm_log($db, 'admin_login_failed', $username, $ipHash);
        tm_error('Username atau kata sandi salah.', 401);
    }
    // Login berhasil: bersihkan catatan kegagalan.
    try {
        $del = $db->prepare('DELETE FROM tm_rate_limits WHERE ip_hash = ? AND action_name = ?');
        $del->execute([$ipHash, 'admin_login_fail']);
    } catch (PDOException $e) {
        error_log('Temp Email login cleanup: ' . $e->getMessage());
    }
    tm_admin_login($admin);
    tm_log($db, 'admin_login', (string)$admin['username'], $ipHash);
    tm_json([
        'ok' => true,
        'admin' => ['id' => (int)$admin['id'], 'username' => (string)$admin['username']],
        'csrf' => tm_csrf_token(),
    ]);
}

if ($action === 'logout') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    tm_admin_require_csrf($method);
    $admin = tm_current_admin();
    if ($admin !== null) {
        tm_log($pdo, 'admin_logout', $admin['username'], $ipHash);
    }
    tm_admin_logout();
    tm_json(['ok' => true]);
}

if ($action === 'me') {
    $admin = tm_current_admin();
    tm_json([
        'ok' => true,
        'admin' => $admin,
        'csrf' => $admin !== null ? tm_csrf_token() : null,
        'installed' => tm_is_installed(),
    ]);
}

// Semua aksi di bawah ini wajib login; POST wajib CSRF.
$admin = tm_admin_require_login();
tm_admin_require_csrf($method);
$db = tm_admin_require_db($pdo);
$body = $method === 'POST' ? tm_body() : [];

if ($action === 'settings_get') {
    tm_json(['ok' => true, 'settings' => tm_admin_masked_settings($settings)]);
}

if ($action === 'settings_save') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $input = isset($body['settings']) && is_array($body['settings']) ? $body['settings'] : $body;
    $clean = tm_admin_clean_settings($input);
    if ($clean === []) {
        tm_error('Tidak ada pengaturan yang diubah.', 400);
    }
    tm_save_settings($db, $clean);
    tm_log($db, 'settings_save', implode(',', array_keys($clean)), $ipHash);
    tm_json([
        'ok' => true,
        'message' => 'Pengaturan tersimpan.',
        'settings' => tm_admin_masked_settings(tm_settings($db)),
    ]);
}

if ($action === 'domains_list') {
    $stmt = $db->query(
        'SELECT d.id, d.domain, d.is_active, d.created_at,
                (SELECT COUNT(*) FROM tm_addresses a WHERE a.domain = d.domain) AS addresses
         FROM tm_domains d ORDER BY d.domain ASC'
    );
    $domains = [];
    foreach ($stmt->fetchAll() as $row) {
        $domains[] = [
            'id' => (int)$row['id'],
            'domain' => (string)$row['domain'],
            'is_active' => (int)$row['is_active'] === 1,
            'created_at' => (string)$row['created_at'],
            'addresses' => (int)$row['addresses'],
        ];
    }
    tm_json(['ok' => true, 'domains' => $domains]);
}

if ($action === 'domains_add') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $domain = strtolower(trim((string)($body['domain'] ?? '')));
    if (!tm_valid_domain($domain)) {
        tm_error('Format domain tidak valid. Contoh: tempmail.contoh.com', 400);
    }
    try {
        $stmt = $db->prepare('INSERT INTO tm_domains (domain, is_active, created_at) VALUES (?, 1, ?)');
        $stmt->execute([$domain, tm_now()]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            tm_error('Domain tersebut sudah terdaftar.', 409);
        }
        tm_error('Domain gagal ditambahkan.', 500);
    }
    tm_log($db, 'domain_add', $domain, $ipHash);
    tm_json(['ok' => true, 'id' => (int)$db->lastInsertId(), 'domain' => $domain]);
}

if ($action === 'domains_delete') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $stmt = $db->prepare('SELECT domain FROM tm_domains WHERE id = ? LIMIT 1');
    $stmt->execute([(int)($body['id'] ?? 0)]);
    $row = $stmt->fetch();
    if ($row === false) {
        tm_error('Domain tidak ditemukan.', 404);
    }
    $del = $db->prepare('DELETE FROM tm_domains WHERE id = ?');
    $del->execute([(int)$body['id']]);
    tm_log($db, 'domain_delete', (string)$row['domain'], $ipHash);
    tm_json(['ok' => true, 'deleted' => 1]);
}

if ($action === 'domains_toggle') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $id = (int)($body['id'] ?? 0);
    if (isset($body['is_active'])) {
        $stmt = $db->prepare('UPDATE tm_domains SET is_active = ? WHERE id = ?');
        $stmt->execute([($body['is_active'] === true || $body['is_active'] === 1 || $body['is_active'] === '1') ? 1 : 0, $id]);
    } else {
        $stmt = $db->prepare('UPDATE tm_domains SET is_active = 1 - is_active WHERE id = ?');
        $stmt->execute([$id]);
    }
    if ($stmt->rowCount() < 1) {
        // rowCount bisa 0 bila nilai sama; pastikan domain ada.
        $check = $db->prepare('SELECT id FROM tm_domains WHERE id = ? LIMIT 1');
        $check->execute([$id]);
        if ($check->fetch() === false) {
            tm_error('Domain tidak ditemukan.', 404);
        }
    }
    $stmt = $db->prepare('SELECT id, domain, is_active FROM tm_domains WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    tm_log($db, 'domain_toggle', (string)$row['domain'], $ipHash);
    tm_json([
        'ok' => true,
        'domain' => [
            'id' => (int)$row['id'],
            'domain' => (string)$row['domain'],
            'is_active' => (int)$row['is_active'] === 1,
        ],
    ]);
}

if ($action === 'imap_test') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $override = isset($body['settings']) && is_array($body['settings']) ? $body['settings'] : $body;
    $test = $settings;
    foreach (['imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_mailbox'] as $key) {
        if (isset($override[$key]) && trim((string)$override[$key]) !== '') {
            $test[$key] = trim((string)$override[$key]);
        }
    }
    if (isset($override['imap_password'])
        && (string)$override['imap_password'] !== ''
        && (string)$override['imap_password'] !== '********') {
        $test['imap_password'] = (string)$override['imap_password'];
    }
    $result = tm_imap_test($test);
    tm_log($db, 'imap_test', $result['ok'] ? 'berhasil' : 'gagal', $ipHash);
    tm_json(['ok' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 400);
}

if ($action === 'stats') {
    $today = gmdate('Y-m-d') . ' 00:00:00';
    $count = static function (PDO $db, string $sql, array $params = []): int {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    };
    $popular = [];
    $stmt = $db->query(
        'SELECT domain, COUNT(*) AS total FROM tm_addresses
         GROUP BY domain ORDER BY total DESC LIMIT 5'
    );
    foreach ($stmt->fetchAll() as $row) {
        $popular[] = ['domain' => (string)$row['domain'], 'total' => (int)$row['total']];
    }
    // Grafik 7 hari terakhir (alamat + pesan per hari, UTC).
    $chart = [];
    $addrByDay = [];
    $msgByDay = [];
    $since = gmdate('Y-m-d', time() - 6 * 86400) . ' 00:00:00';
    $stmt = $db->prepare(
        'SELECT DATE(created_at) AS day, COUNT(*) AS total FROM tm_addresses
         WHERE created_at >= ? GROUP BY DATE(created_at)'
    );
    $stmt->execute([$since]);
    foreach ($stmt->fetchAll() as $row) {
        $addrByDay[(string)$row['day']] = (int)$row['total'];
    }
    $stmt = $db->prepare(
        'SELECT DATE(received_at) AS day, COUNT(*) AS total FROM tm_messages
         WHERE received_at >= ? GROUP BY DATE(received_at)'
    );
    $stmt->execute([$since]);
    foreach ($stmt->fetchAll() as $row) {
        $msgByDay[(string)$row['day']] = (int)$row['total'];
    }
    for ($i = 6; $i >= 0; $i--) {
        $day = gmdate('Y-m-d', time() - $i * 86400);
        $chart[] = [
            'date' => $day,
            'addresses' => $addrByDay[$day] ?? 0,
            'messages' => $msgByDay[$day] ?? 0,
        ];
    }
    tm_json([
        'ok' => true,
        'total_addresses' => $count($db, 'SELECT COUNT(*) FROM tm_addresses'),
        'total_messages' => $count($db, 'SELECT COUNT(*) FROM tm_messages'),
        'total_domains' => $count($db, 'SELECT COUNT(*) FROM tm_domains'),
        'active_domains' => $count($db, 'SELECT COUNT(*) FROM tm_domains WHERE is_active = 1'),
        'total_admins' => $count($db, 'SELECT COUNT(*) FROM tm_admins'),
        'addresses_today' => $count($db, 'SELECT COUNT(*) FROM tm_addresses WHERE created_at >= ?', [$today]),
        'messages_today' => $count($db, 'SELECT COUNT(*) FROM tm_messages WHERE received_at >= ?', [$today]),
        'popular_domains' => $popular,
        'chart_7_days' => $chart,
    ]);
}

if ($action === 'logs') {
    $stmt = $db->query(
        'SELECT id, action, detail, created_at FROM tm_logs ORDER BY id DESC LIMIT 100'
    );
    $logs = [];
    foreach ($stmt->fetchAll() as $row) {
        $logs[] = [
            'id' => (int)$row['id'],
            'action' => (string)$row['action'],
            'detail' => (string)$row['detail'],
            'created_at' => (string)$row['created_at'],
        ];
    }
    tm_json(['ok' => true, 'logs' => $logs]);
}

if ($action === 'admins_list') {
    $stmt = $db->query('SELECT id, username, created_at FROM tm_admins ORDER BY id ASC');
    $admins = [];
    foreach ($stmt->fetchAll() as $row) {
        $admins[] = [
            'id' => (int)$row['id'],
            'username' => (string)$row['username'],
            'created_at' => (string)$row['created_at'],
            'is_self' => (int)$row['id'] === $admin['id'],
        ];
    }
    tm_json(['ok' => true, 'admins' => $admins]);
}

if ($action === 'admins_add') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
        tm_error('Username admin harus 3–60 karakter huruf, angka, titik, garis bawah, atau tanda hubung.', 400);
    }
    if (strlen($password) < 8) {
        tm_error('Kata sandi admin minimal 8 karakter.', 400);
    }
    try {
        $stmt = $db->prepare(
            'INSERT INTO tm_admins (username, password_hash, created_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$username, password_hash($password, PASSWORD_BCRYPT), tm_now()]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            tm_error('Username admin tersebut sudah dipakai.', 409);
        }
        tm_error('Admin gagal ditambahkan.', 500);
    }
    tm_log($db, 'admin_add', $username, $ipHash);
    tm_json(['ok' => true, 'id' => (int)$db->lastInsertId(), 'username' => $username]);
}

if ($action === 'admins_delete') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $id = (int)($body['id'] ?? 0);
    if ($id === $admin['id']) {
        tm_error('Anda tidak dapat menghapus akun sendiri.', 400);
    }
    $total = (int)$db->query('SELECT COUNT(*) FROM tm_admins')->fetchColumn();
    if ($total <= 1) {
        tm_error('Admin terakhir tidak dapat dihapus.', 400);
    }
    $stmt = $db->prepare('SELECT username FROM tm_admins WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if ($row === false) {
        tm_error('Admin tidak ditemukan.', 404);
    }
    $del = $db->prepare('DELETE FROM tm_admins WHERE id = ?');
    $del->execute([$id]);
    tm_log($db, 'admin_delete', (string)$row['username'], $ipHash);
    tm_json(['ok' => true, 'deleted' => 1]);
}

if ($action === 'change_password') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $targetId = isset($body['id']) ? (int)$body['id'] : $admin['id'];
    $newPassword = (string)($body['new_password'] ?? ($body['password'] ?? ''));
    if (strlen($newPassword) < 8) {
        tm_error('Kata sandi baru minimal 8 karakter.', 400);
    }
    if ($targetId === $admin['id']) {
        $current = (string)($body['current_password'] ?? '');
        $stmt = $db->prepare('SELECT password_hash FROM tm_admins WHERE id = ? LIMIT 1');
        $stmt->execute([$admin['id']]);
        $row = $stmt->fetch();
        if ($row === false || !password_verify($current, (string)$row['password_hash'])) {
            tm_error('Kata sandi saat ini salah.', 401);
        }
    }
    $stmt = $db->prepare('UPDATE tm_admins SET password_hash = ? WHERE id = ?');
    $stmt->execute([password_hash($newPassword, PASSWORD_BCRYPT), $targetId]);
    if ($stmt->rowCount() < 1) {
        $check = $db->prepare('SELECT id FROM tm_admins WHERE id = ? LIMIT 1');
        $check->execute([$targetId]);
        if ($check->fetch() === false) {
            tm_error('Admin tidak ditemukan.', 404);
        }
    }
    tm_log($db, 'admin_change_password', 'id ' . $targetId, $ipHash);
    tm_json(['ok' => true, 'message' => 'Kata sandi berhasil diganti.']);
}

if ($action === 'blocked_list') {
    $stmt = $db->query('SELECT id, ip, reason, created_at FROM tm_blocked_ips ORDER BY id DESC');
    $blocked = [];
    foreach ($stmt->fetchAll() as $row) {
        $blocked[] = [
            'id' => (int)$row['id'],
            'ip' => (string)$row['ip'],
            'reason' => (string)$row['reason'],
            'created_at' => (string)$row['created_at'],
        ];
    }
    tm_json(['ok' => true, 'blocked' => $blocked]);
}

if ($action === 'blocked_add') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $ip = trim((string)($body['ip'] ?? ''));
    $reason = mb_substr(trim((string)($body['reason'] ?? '')), 0, 255, 'UTF-8');
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        tm_error('Alamat IP tidak valid.', 400);
    }
    if ($ip === tm_client_ip()) {
        tm_error('Anda tidak dapat memblokir IP sendiri.', 400);
    }
    try {
        $stmt = $db->prepare(
            'INSERT INTO tm_blocked_ips (ip, reason, created_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason)'
        );
        $stmt->execute([$ip, $reason, tm_now()]);
    } catch (PDOException $e) {
        tm_error('IP gagal diblokir.', 500);
    }
    tm_log($db, 'blocked_add', $ip, $ipHash);
    tm_json(['ok' => true, 'ip' => $ip]);
}

if ($action === 'blocked_delete') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    if (isset($body['id'])) {
        $stmt = $db->prepare('DELETE FROM tm_blocked_ips WHERE id = ?');
        $stmt->execute([(int)$body['id']]);
    } else {
        $stmt = $db->prepare('DELETE FROM tm_blocked_ips WHERE ip = ?');
        $stmt->execute([trim((string)($body['ip'] ?? ''))]);
    }
    if ($stmt->rowCount() < 1) {
        tm_error('Data blokir tidak ditemukan.', 404);
    }
    tm_log($db, 'blocked_delete', (string)($body['ip'] ?? $body['id'] ?? ''), $ipHash);
    tm_json(['ok' => true, 'deleted' => 1]);
}

if ($action === 'export_settings') {
    // Kata sandi IMAP dimask: file ekspor aman dibagikan/disimpan.
    $data = [
        'ok' => true,
        'exported_at' => tm_now(),
        'settings' => tm_admin_masked_settings($settings),
    ];
    tm_log($db, 'export_settings', '', $ipHash);
    header('Content-Disposition: attachment; filename="temp-email-settings.json"');
    tm_json($data);
}

if ($action === 'import_settings') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $input = isset($body['settings']) && is_array($body['settings']) ? $body['settings'] : $body;
    $clean = tm_admin_clean_settings($input);
    if ($clean === []) {
        tm_error('Tidak ada pengaturan valid di dalam data impor.', 400);
    }
    tm_save_settings($db, $clean);
    tm_log($db, 'import_settings', implode(',', array_keys($clean)), $ipHash);
    tm_json([
        'ok' => true,
        'message' => 'Pengaturan berhasil diimpor.',
        'imported' => array_keys($clean),
        'settings' => tm_admin_masked_settings(tm_settings($db)),
    ]);
}

if ($action === 'cleanup') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $days = max(1, (int)($settings['cleanup_days'] ?? 7));
    $limit = tm_time(time() - $days * 86400);
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM tm_messages m
         INNER JOIN tm_addresses a ON a.id = m.address_id
         WHERE a.expires_at < ?'
    );
    $stmt->execute([$limit]);
    $messagesDeleted = (int)$stmt->fetchColumn();
    // Pesan + lampiran ikut terhapus lewat ON DELETE CASCADE.
    $del = $db->prepare('DELETE FROM tm_addresses WHERE expires_at < ?');
    $del->execute([$limit]);
    $addressesDeleted = $del->rowCount();
    $prune = $db->prepare('DELETE FROM tm_rate_limits WHERE created_at < ?');
    $prune->execute([tm_time(time() - 86400)]);
    tm_log($db, 'cleanup', $addressesDeleted . ' alamat, ' . $messagesDeleted . ' pesan', $ipHash);
    tm_json([
        'ok' => true,
        'addresses_deleted' => $addressesDeleted,
        'messages_deleted' => $messagesDeleted,
        'cleanup_days' => $days,
    ]);
}

if ($action === 'installer_status') {
    tm_json([
        'ok' => true,
        'installed' => tm_is_installed(),
        'root_lock' => is_file(dirname(__DIR__) . '/install.lock'),
        'php_lock' => is_file(__DIR__ . '/installed.lock'),
        'config_exists' => is_file(__DIR__ . '/config.php'),
    ]);
}

if ($action === 'installer_relock') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $stamp = "Temp Email terinstal pada " . tm_now() . " UTC\n";
    $rootOk = @file_put_contents(dirname(__DIR__) . '/install.lock', $stamp) !== false;
    $phpOk = @file_put_contents(__DIR__ . '/installed.lock', $stamp) !== false;
    if (!$rootOk && !$phpOk) {
        tm_error('File kunci installer gagal ditulis. Periksa izin folder.', 500);
    }
    tm_log($db, 'installer_relock', '', $ipHash);
    tm_json([
        'ok' => true,
        'message' => 'Installer dikunci kembali.',
        'root_lock' => $rootOk,
        'php_lock' => $phpOk,
    ]);
}

if ($action === 'installer_unlock') {
    if ($method !== 'POST') {
        tm_error('Metode tidak diizinkan.', 405);
    }
    $confirm = $body['confirm'] ?? null;
    if ($confirm !== true && $confirm !== 'BUKA' && $confirm !== 'unlock') {
        tm_error('Pembukaan kunci installer wajib konfirmasi. Kirim confirm: "BUKA".', 400, [
            'code' => 'confirm_required',
        ]);
    }
    $rootLock = dirname(__DIR__) . '/install.lock';
    $phpLock = __DIR__ . '/installed.lock';
    if (is_file($rootLock)) {
        @unlink($rootLock);
    }
    if (is_file($phpLock)) {
        @unlink($phpLock);
    }
    tm_log($db, 'installer_unlock', '', $ipHash);
    tm_json([
        'ok' => true,
        'message' => 'Kunci installer dibuka. Segera kunci kembali setelah selesai.',
        'root_lock' => is_file($rootLock),
        'php_lock' => is_file($phpLock),
    ]);
}

tm_error('Aksi tidak dikenal.', 400);
