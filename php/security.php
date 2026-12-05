<?php
/**
 * Temp Email — Keamanan: header, IP klien, batas laju,
 * IP terblokir, validasi nama pengguna, sanitasi HTML email,
 * CSRF, dan sesi admin.
 */
require_once __DIR__ . '/db.php';

/** Header keamanan untuk semua respons API. */
function tm_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

/**
 * IP klien. Header proxy hanya dipercaya bila formatnya valid;
 * nilai pertama X-Forwarded-For dipakai (klien asli di balik
 * proxy hosting). Bila ragu, pakai REMOTE_ADDR.
 */
function tm_client_ip(): string
{
    $candidates = [];
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
        $candidates[] = trim($parts[0]);
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        $candidates[] = trim((string)$_SERVER['HTTP_X_REAL_IP']);
    }
    $candidates[] = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    foreach ($candidates as $ip) {
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
    }
    return '0.0.0.0';
}

/** Hash IP dengan rahasia instalasi (IP mentah tidak disimpan). */
function tm_ip_hash(?string $ip = null): string
{
    $cfg = tm_config();
    $secret = (string)($cfg['app_secret'] ?? '');
    if ($secret === '') {
        $secret = 'temp-email';
    }
    return hash_hmac('sha256', $ip ?? tm_client_ip(), $secret);
}

/** True bila IP klien ada di daftar blokir. */
function tm_ip_blocked(?PDO $pdo, ?string $ip = null): bool
{
    if ($pdo === null) {
        return false;
    }
    try {
        $stmt = $pdo->prepare('SELECT id FROM tm_blocked_ips WHERE ip = ? LIMIT 1');
        $stmt->execute([$ip ?? tm_client_ip()]);
        return $stmt->fetch() !== false;
    } catch (PDOException $e) {
        error_log('Temp Email blocked: ' . $e->getMessage());
        return false;
    }
}

/**
 * Batas laju berbasis tm_rate_limits.
 * Mengembalikan true bila aksi BOLEH jalan (dan mencatatnya),
 * false bila batas terlampaui. $limit <= 0 berarti tanpa batas.
 * Baris lama dibersihkan sesekali agar tabel tidak membengkak.
 */
function tm_rate_limit(?PDO $pdo, string $action, int $limit, int $windowSeconds, ?string $ipHash = null): bool
{
    if ($pdo === null || $limit <= 0) {
        return true;
    }
    $hash = $ipHash ?? tm_ip_hash();
    $since = tm_time(time() - $windowSeconds);
    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM tm_rate_limits
             WHERE ip_hash = ? AND action_name = ? AND created_at >= ?'
        );
        $stmt->execute([$hash, $action, $since]);
        if ((int)$stmt->fetchColumn() >= $limit) {
            return false;
        }
        $ins = $pdo->prepare(
            'INSERT INTO tm_rate_limits (ip_hash, action_name, created_at) VALUES (?, ?, ?)'
        );
        $ins->execute([$hash, $action, tm_now()]);
        if (random_int(1, 50) === 1) {
            $del = $pdo->prepare('DELETE FROM tm_rate_limits WHERE created_at < ?');
            $del->execute([tm_time(time() - 86400)]);
        }
        return true;
    } catch (PDOException $e) {
        error_log('Temp Email rate: ' . $e->getMessage());
        return true;
    }
}

/** Hitung percobaan tercatat (untuk lockout login, tanpa mencatat). */
function tm_rate_count(?PDO $pdo, string $action, int $windowSeconds, ?string $ipHash = null): int
{
    if ($pdo === null) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM tm_rate_limits
             WHERE ip_hash = ? AND action_name = ? AND created_at >= ?'
        );
        $stmt->execute([$ipHash ?? tm_ip_hash(), $action, tm_time(time() - $windowSeconds)]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/** Catat satu percobaan ke tm_rate_limits (untuk lockout login). */
function tm_rate_record(?PDO $pdo, string $action, ?string $ipHash = null): void
{
    if ($pdo === null) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO tm_rate_limits (ip_hash, action_name, created_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$ipHash ?? tm_ip_hash(), $action, tm_now()]);
    } catch (PDOException $e) {
        error_log('Temp Email rate record: ' . $e->getMessage());
    }
}

/**
 * Validasi nama pengguna pilihan (bagian sebelum @).
 * Mengembalikan pesan kesalahan, atau null bila valid.
 */
function tm_validate_username(string $username, array $settings): ?string
{
    $username = strtolower(trim($username));
    if (strlen($username) < 3 || strlen($username) > 30) {
        return 'Nama pengguna harus 3–30 karakter.';
    }
    if (!preg_match('/^[a-z0-9][a-z0-9._-]*[a-z0-9]$/', $username)) {
        return 'Nama pengguna hanya boleh huruf kecil, angka, titik, garis bawah, dan tanda hubung, serta diawali/diakhiri huruf atau angka.';
    }
    if (strpos($username, '..') !== false) {
        return 'Nama pengguna tidak boleh mengandung dua titik berurutan.';
    }
    $banned = array_filter(array_map('trim', explode(',', strtolower((string)($settings['banned_words'] ?? '')))));
    foreach ($banned as $word) {
        if ($word !== '' && strpos($username, $word) !== false) {
            return 'Nama pengguna tersebut tidak diperbolehkan.';
        }
    }
    return null;
}

/** Nama pengguna acak 10 karakter (huruf kecil + angka). */
function tm_random_username(int $length = 10): string
{
    $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $out = '';
    $max = strlen($alphabet) - 1;
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/** Validasi format domain sederhana. */
function tm_valid_domain(string $domain): bool
{
    $domain = strtolower(trim($domain));
    if ($domain === '' || strlen($domain) > 253) {
        return false;
    }
    return preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $domain) === 1;
}

/**
 * Sanitasi HTML email sebelum ditampilkan (anti-XSS):
 * buang script/iframe/object/embed/form dan sejenisnya,
 * buang atribut on*, buang href/src javascript: dan data:,
 * paksa tautan membuka tab baru dengan rel aman.
 * Memakai DOMDocument bila tersedia, jika tidak fallback
 * strip_tags dengan daftar tag yang diizinkan.
 */
function tm_sanitize_html(string $html): string
{
    if (trim($html) === '') {
        return '';
    }
    if (!class_exists('DOMDocument')) {
        $allowed = '<p><br><div><span><a><b><strong><i><em><u><ul><ol><li>'
            . '<table><thead><tbody><tr><td><th><h1><h2><h3><h4><blockquote><pre><code><img><hr>';
        $clean = strip_tags($html, $allowed);
        $clean = (string)preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
        $clean = (string)preg_replace('/(href|src)\s*=\s*("|\')\s*(javascript|data|vbscript):[^"\']*\2/i', '$1="#"', $clean);
        return $clean;
    }
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'
        . $html . '</body></html>';
    $loaded = $doc->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        return tm_sanitize_html_fallback($html);
    }
    $removeTags = ['script', 'iframe', 'object', 'embed', 'form', 'input',
        'button', 'textarea', 'select', 'link', 'meta', 'base', 'title',
        'frame', 'frameset', 'applet', 'audio', 'video', 'source', 'svg', 'math'];
    foreach ($removeTags as $tag) {
        $nodes = $doc->getElementsByTagName($tag);
        while ($nodes->length > 0) {
            $node = $nodes->item(0);
            if ($node !== null && $node->parentNode !== null) {
                $node->parentNode->removeChild($node);
            } else {
                break;
            }
        }
    }
    $xpath = new DOMXPath($doc);
    $elements = $xpath->query('//*');
    if ($elements !== false) {
        foreach ($elements as $element) {
            if (!($element instanceof DOMElement)) {
                continue;
            }
            $drop = [];
            foreach ($element->attributes as $attr) {
                $name = strtolower($attr->name);
                $value = trim($attr->value);
                if (strpos($name, 'on') === 0 || $name === 'formaction' || $name === 'xlink:href') {
                    $drop[] = $attr->name;
                    continue;
                }
                if (in_array($name, ['href', 'src', 'action', 'background'], true)) {
                    $probe = strtolower((string)preg_replace('/[\x00-\x20]+/', '', $value));
                    if (strpos($probe, 'javascript:') === 0
                        || strpos($probe, 'vbscript:') === 0
                        || strpos($probe, 'data:text/html') === 0) {
                        $drop[] = $attr->name;
                    }
                }
                if ($name === 'style' && preg_match('/expression\s*\(|javascript:/i', $value)) {
                    $drop[] = $attr->name;
                }
            }
            foreach ($drop as $name) {
                $element->removeAttribute($name);
            }
            if (strtolower($element->tagName) === 'a' && $element->hasAttribute('href')) {
                $element->setAttribute('target', '_blank');
                $element->setAttribute('rel', 'noopener noreferrer nofollow');
            }
            if (strtolower($element->tagName) === 'img') {
                $element->setAttribute('referrerpolicy', 'no-referrer');
                $element->setAttribute('loading', 'lazy');
            }
        }
    }
    $body = $doc->getElementsByTagName('body')->item(0);
    if ($body === null) {
        return '';
    }
    $out = '';
    foreach ($body->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return $out;
}

/** Fallback sanitasi bila DOMDocument gagal memuat HTML. */
function tm_sanitize_html_fallback(string $html): string
{
    $clean = strip_tags($html, '<p><br><div><span><a><b><strong><i><em><u><ul><ol><li><table><tr><td><th><blockquote><pre><code><hr>');
    $clean = (string)preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
    $clean = (string)preg_replace('/(href|src)\s*=\s*("|\')\s*(javascript|data|vbscript):[^"\']*\2/i', '$1="#"', $clean);
    return $clean;
}

/** Mulai sesi admin yang aman (httponly, SameSite=Lax). */
function tm_admin_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $cfg = tm_config();
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name((string)($cfg['session_name'] ?? 'TEMPMAIL_ADMIN'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/** Token CSRF sesi saat ini (dibuat bila belum ada). */
function tm_csrf_token(): string
{
    tm_admin_session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}

/** Periksa header X-CSRF-Token terhadap token sesi. */
function tm_csrf_check(): bool
{
    tm_admin_session_start();
    $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $known = (string)($_SESSION['csrf_token'] ?? '');
    return $sent !== '' && $known !== '' && hash_equals($known, $sent);
}

/** Data admin yang sedang login, atau null. */
function tm_current_admin(): ?array
{
    tm_admin_session_start();
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    return [
        'id' => (int)$_SESSION['admin_id'],
        'username' => (string)($_SESSION['admin_username'] ?? ''),
    ];
}

/** Tandai sesi sebagai login admin (ID sesi diganti). */
function tm_admin_login(array $admin): void
{
    tm_admin_session_start();
    session_regenerate_id(true);
    $_SESSION['admin_id'] = (int)$admin['id'];
    $_SESSION['admin_username'] = (string)$admin['username'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/** Akhiri sesi admin sepenuhnya. */
function tm_admin_logout(): void
{
    tm_admin_session_start();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?? '/',
            'domain' => $params['domain'] ?? '',
            'secure' => !empty($params['secure']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}
