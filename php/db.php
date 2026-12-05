<?php
/**
 * Temp Email — Konfigurasi, koneksi database (PDO, MySQL),
 * pengaturan situs, dan helper umum.
 *
 * Selalu pakai prepared statement. Jangan pernah menempel nilai
 * dari pengguna langsung ke dalam string SQL. Placeholder bernama
 * TIDAK boleh dipakai dua kali dalam satu query (error HY093);
 * untuk ON DUPLICATE KEY UPDATE pakai pola VALUES().
 */

/**
 * Baca konfigurasi: php/config.php bila ada, jika tidak ada
 * pakai php/config.example.php (mode belum terinstal).
 * Keduanya me-return satu array.
 */
function tm_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $defaults = [
        'installed' => false,
        'db_host' => 'localhost',
        'db_port' => 3306,
        'db_name' => '',
        'db_user' => '',
        'db_pass' => '',
        'db_charset' => 'utf8mb4',
        'session_name' => 'TEMPMAIL_ADMIN',
        'app_secret' => '',
    ];
    $path = __DIR__ . '/config.php';
    if (!is_file($path)) {
        $path = __DIR__ . '/config.example.php';
    }
    $loaded = [];
    if (is_file($path)) {
        $result = require $path;
        if (is_array($result)) {
            $loaded = $result;
        }
    }
    $config = array_merge($defaults, $loaded);
    return $config;
}

/**
 * True bila instalasi sudah selesai: ada install.lock di root,
 * php/installed.lock, ATAU config berisi 'installed' => true.
 * Dua penanda file membuat status tidak kembali "belum terinstal"
 * hanya karena config template tertimpa saat update.
 */
function tm_is_installed(): bool
{
    if (is_file(dirname(__DIR__) . '/install.lock') || is_file(__DIR__ . '/installed.lock')) {
        return true;
    }
    $cfg = tm_config();
    return !empty($cfg['installed']);
}

/**
 * Koneksi PDO bersama. Null bila belum terinstal atau koneksi
 * gagal — pemanggil wajib menangani null (mode demo / pesan
 * kesalahan yang jelas), bukan menganggapnya fatal.
 */
function tm_pdo(): ?PDO
{
    static $pdo = null;
    static $failed = false;
    if ($pdo !== null) {
        return $pdo;
    }
    if ($failed) {
        return null;
    }
    $cfg = tm_config();
    if (empty($cfg['db_name']) || empty($cfg['db_user'])) {
        $failed = true;
        return null;
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $cfg['db_host'],
        (int)($cfg['db_port'] ?? 3306),
        $cfg['db_name'],
        $cfg['db_charset'] ?? 'utf8mb4'
    );
    try {
        $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Semua waktu disimpan UTC; tampilan menyesuaikan di frontend.
        $pdo->exec("SET time_zone = '+00:00'");
    } catch (PDOException $e) {
        error_log('Temp Email DB: ' . $e->getMessage());
        $failed = true;
        return null;
    }
    return $pdo;
}

/** Nilai awal semua pengaturan (sama dengan seed schema.sql). */
function tm_default_settings(): array
{
    return [
        'site_name' => 'Temp Email',
        'tagline' => 'Alamat email sementara, tanpa daftar',
        'logo_text' => 'Temp Email',
        'accent' => '#6366f1',
        'default_expiry_minutes' => '60',
        'max_expiry_minutes' => '1440',
        'allow_custom' => '1',
        'max_addresses_per_ip' => '20',
        'rate_create_per_hour' => '30',
        'rate_poll_per_minute' => '30',
        'banned_words' => 'admin,administrator,root,support,webmaster,postmaster,abuse,noreply,no-reply,info,office,security,billing',
        'announcement' => '',
        'maintenance' => '0',
        'ad_header' => '',
        'ad_sidebar' => '',
        'ad_footer' => '',
        'footer_text' => 'Temp Email — alamat sementara untuk keperluan sekali pakai.',
        'seo_title' => 'Temp Email — Alamat Email Sementara',
        'seo_description' => 'Buat alamat email sementara dalam hitungan detik. Terima pesan tanpa mendaftar, alamat kedaluwarsa otomatis.',
        'og_image' => '',
        'imap_host' => '',
        'imap_port' => '993',
        'imap_encryption' => 'ssl',
        'imap_username' => '',
        'imap_password' => '',
        'imap_mailbox' => 'INBOX',
        'cleanup_days' => '7',
        'allow_attachments' => '1',
        'max_attachment_mb' => '10',
    ];
}

/**
 * Pengaturan dari database digabung dengan nilai awal.
 * Bila database belum tersedia, kembalikan nilai awal saja.
 */
function tm_settings(?PDO $pdo = null): array
{
    $settings = tm_default_settings();
    if ($pdo === null) {
        $pdo = tm_pdo();
    }
    if ($pdo === null) {
        return $settings;
    }
    try {
        $stmt = $pdo->query('SELECT k, v FROM tm_settings');
        foreach ($stmt->fetchAll() as $row) {
            $settings[$row['k']] = $row['v'] === null ? '' : (string)$row['v'];
        }
    } catch (PDOException $e) {
        error_log('Temp Email settings: ' . $e->getMessage());
    }
    return $settings;
}

/**
 * Simpan beberapa pengaturan sekaligus (whitelist di pemanggil).
 * Pola VALUES() menghindari placeholder ganda (HY093).
 */
function tm_save_settings(PDO $pdo, array $values): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO tm_settings (k, v) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE v = VALUES(v)'
    );
    foreach ($values as $key => $value) {
        $stmt->execute([(string)$key, (string)$value]);
    }
}

/** Waktu sekarang UTC dalam format MySQL DATETIME. */
function tm_now(): string
{
    return gmdate('Y-m-d H:i:s');
}

/** Waktu UTC dari timestamp, format MySQL DATETIME. */
function tm_time(int $timestamp): string
{
    return gmdate('Y-m-d H:i:s', $timestamp);
}

/**
 * Kirim respons JSON lalu berhenti. Respons API tidak boleh
 * di-cache browser/proxy: cache lama membuat status instalasi
 * dan isi kotak masuk terlihat basi.
 */
function tm_json($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Respons kesalahan JSON berbahasa Indonesia. */
function tm_error(string $message, int $status = 400, array $extra = []): void
{
    tm_json(array_merge(['ok' => false, 'error' => $message], $extra), $status);
}

/** Baca body JSON permintaan POST (array kosong bila tidak valid). */
function tm_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/** Catat aktivitas penting ke tm_logs. Tidak pernah fatal. */
function tm_log(?PDO $pdo, string $action, string $detail = '', string $ipHash = ''): void
{
    if ($pdo === null) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO tm_logs (action, detail, ip_hash, created_at) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            mb_substr($action, 0, 80, 'UTF-8'),
            mb_substr($detail, 0, 500, 'UTF-8'),
            $ipHash,
            tm_now(),
        ]);
    } catch (PDOException $e) {
        error_log('Temp Email log: ' . $e->getMessage());
    }
}

/** Potong teks bersih untuk pratinjau pesan. */
function tm_preview(string $text, int $max = 180): string
{
    $text = trim((string)preg_replace('/\s+/u', ' ', strip_tags($text)));
    if (mb_strlen($text, 'UTF-8') > $max) {
        $text = mb_substr($text, 0, $max, 'UTF-8') . '…';
    }
    return $text;
}
