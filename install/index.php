<?php
/**
 * Temp Email — Wizard installer (6 langkah, satu halaman).
 *
 * Langkah: syarat server, koneksi database, import SQL,
 * buat admin, pengaturan situs, selesai.
 *
 * Backend dalam berkas yang sama lewat POST:
 *   action=test_db  -> tes koneksi saja (JSON)
 *   action=install  -> jalankan instalasi penuh (JSON / multipart
 *                      bila ada unggahan berkas .sql)
 *
 * Setelah selesai: php/config.php tertulis (chmod 0600),
 * install.lock di root DAN php/installed.lock dibuat, lalu
 * ketiganya diverifikasi sebelum sukses ditampilkan.
 * Bila sudah terinstal, wizard tidak jalan: tampil halaman terkunci.
 */

// Status instalasi tidak boleh ter-cache browser / proxy.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');

$rootDir    = dirname(__DIR__);
$phpDir     = $rootDir . '/php';
$configPath = $phpDir . '/config.php';
$lockRoot   = $rootDir . '/install.lock';
$lockPhp    = $phpDir . '/installed.lock';
$schemaPath = $rootDir . '/database/schema.sql';

function tm_inst_is_installed($lockRoot, $lockPhp)
{
    return is_file($lockRoot) || is_file($lockPhp);
}

function tm_inst_json($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function tm_inst_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Validasi isian database. Mengembalikan [array $db, string $error]. */
function tm_inst_validate_db($in)
{
    $db = array(
        'host' => isset($in['host']) ? trim((string) $in['host']) : 'localhost',
        'port' => isset($in['port']) ? (int) $in['port'] : 3306,
        'name' => isset($in['name']) ? trim((string) $in['name']) : '',
        'user' => isset($in['user']) ? trim((string) $in['user']) : '',
        'pass' => isset($in['pass']) ? (string) $in['pass'] : '',
    );
    if ($db['host'] === '' || strlen($db['host']) > 255) {
        return array(null, 'Host database wajib diisi.');
    }
    if ($db['port'] < 1 || $db['port'] > 65535) {
        return array(null, 'Port database tidak valid.');
    }
    if ($db['name'] === '' || strlen($db['name']) > 128) {
        return array(null, 'Nama database wajib diisi.');
    }
    if ($db['user'] === '' || strlen($db['user']) > 128) {
        return array(null, 'Pengguna database wajib diisi.');
    }
    return array($db, '');
}

function tm_inst_connect($db)
{
    $dsn = 'mysql:host=' . $db['host']
        . ';port=' . $db['port']
        . ';dbname=' . $db['name']
        . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $db['user'], $db['pass'], array(
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 8,
    ));
    $pdo->exec("SET NAMES utf8mb4");
    return $pdo;
}

/**
 * Pecah berkas SQL menjadi statement-statement.
 * Aman terhadap tanda kutip tunggal/ganda/backtick, komentar
 * baris (-- dan #), komentar blok, dan perintah DELIMITER.
 */
function tm_inst_split_sql($sql)
{
    $statements = array();
    $delimiter  = ';';
    $buffer     = '';
    $len        = strlen($sql);
    $i          = 0;
    $inSingle   = false;
    $inDouble   = false;
    $inBacktick = false;
    $inLine     = false;
    $inBlock    = false;

    while ($i < $len) {
        $c    = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLine) {
            $buffer .= $c;
            if ($c === "\n") {
                $inLine = false;
            }
            $i++;
            continue;
        }
        if ($inBlock) {
            $buffer .= $c;
            if ($c === '*' && $next === '/') {
                $buffer .= $next;
                $i += 2;
                $inBlock = false;
                continue;
            }
            $i++;
            continue;
        }
        if ($inSingle || $inDouble || $inBacktick) {
            $quote = $inSingle ? "'" : ($inDouble ? '"' : '`');
            $buffer .= $c;
            if ($c === '\\' && !$inBacktick && $next !== '') {
                $buffer .= $next;
                $i += 2;
                continue;
            }
            if ($c === $quote) {
                if ($next === $quote) { // kutip ganda di dalam string
                    $buffer .= $next;
                    $i += 2;
                    continue;
                }
                $inSingle = $inDouble = $inBacktick = false;
            }
            $i++;
            continue;
        }

        // Perintah DELIMITER di awal baris.
        if (($i === 0 || $sql[$i - 1] === "\n")
            && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[ \t]*\r?\n/i', $sql, $m, 0, $i)) {
            $delimiter = $m[1];
            $i += strlen($m[0]);
            continue;
        }

        if ($c === '-' && $next === '-'
            && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
            $inLine = true;
            $buffer .= $c;
            $i++;
            continue;
        }
        if ($c === '#') {
            $inLine = true;
            $buffer .= $c;
            $i++;
            continue;
        }
        if ($c === '/' && $next === '*') {
            $inBlock = true;
            $buffer .= $c;
            $i++;
            continue;
        }
        if ($c === "'") { $inSingle = true;   $buffer .= $c; $i++; continue; }
        if ($c === '"') { $inDouble = true;   $buffer .= $c; $i++; continue; }
        if ($c === '`') { $inBacktick = true; $buffer .= $c; $i++; continue; }

        if (substr($sql, $i, strlen($delimiter)) === $delimiter) {
            $stmt = trim($buffer);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $buffer = '';
            $i += strlen($delimiter);
            continue;
        }

        $buffer .= $c;
        $i++;
    }

    $stmt = trim($buffer);
    if ($stmt !== '') {
        $statements[] = $stmt;
    }
    return $statements;
}

/** True bila statement hanya berisi komentar / kosong. */
function tm_inst_is_comment_only($stmt)
{
    $clean = preg_replace('/--[^\n]*(\n|$)/', "\n", $stmt);
    $clean = preg_replace('/#[^\n]*(\n|$)/', "\n", (string) $clean);
    $clean = preg_replace('#/\*.*?\*/#s', ' ', (string) $clean);
    return trim((string) $clean) === '';
}

/* ------------------------------------------------------------------ */
/* Backend POST                                                       */
/* ------------------------------------------------------------------ */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (tm_inst_is_installed($lockRoot, $lockPhp)) {
        tm_inst_json(array(
            'ok'    => false,
            'error' => 'Installer sudah terkunci. Instalasi tidak bisa dijalankan ulang.',
        ), 403);
    }

    $action  = isset($_POST['action']) ? (string) $_POST['action'] : '';
    $payload = array();
    if (isset($_POST['payload'])) {
        $decoded = json_decode((string) $_POST['payload'], true);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    } else {
        $raw = file_get_contents('php://input');
        $decoded = json_decode((string) $raw, true);
        if (is_array($decoded)) {
            $payload = $decoded;
            if ($action === '' && isset($payload['action'])) {
                $action = (string) $payload['action'];
            }
        }
    }

    $dbIn = isset($payload['db']) && is_array($payload['db']) ? $payload['db'] : $payload;

    if ($action === 'test_db') {
        list($db, $error) = tm_inst_validate_db($dbIn);
        if ($error !== '') {
            tm_inst_json(array('ok' => false, 'error' => $error), 422);
        }
        try {
            $pdo = tm_inst_connect($db);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            tm_inst_json(array(
                'ok'      => true,
                'message' => 'Koneksi database berhasil.',
                'version' => $version,
            ));
        } catch (PDOException $e) {
            tm_inst_json(array(
                'ok'    => false,
                'error' => 'Koneksi gagal: ' . $e->getMessage(),
            ), 422);
        }
    }

    if ($action !== 'install') {
        tm_inst_json(array('ok' => false, 'error' => 'Tindakan tidak dikenal.'), 400);
    }

    /* ----- validasi isian instalasi ----- */
    list($db, $error) = tm_inst_validate_db($dbIn);
    if ($error !== '') {
        tm_inst_json(array('ok' => false, 'error' => $error), 422);
    }

    $adminIn = isset($payload['admin']) && is_array($payload['admin']) ? $payload['admin'] : array();
    $siteIn  = isset($payload['site']) && is_array($payload['site']) ? $payload['site'] : array();

    $adminUser = isset($adminIn['username']) ? trim((string) $adminIn['username']) : '';
    $adminPass = isset($adminIn['password']) ? (string) $adminIn['password'] : '';
    $adminPass2 = isset($adminIn['password_confirm']) ? (string) $adminIn['password_confirm'] : '';
    if (!preg_match('/^[A-Za-z0-9_.\-]{3,60}$/', $adminUser)) {
        tm_inst_json(array('ok' => false,
            'error' => 'Nama pengguna admin 3-60 karakter: huruf, angka, titik, strip, garis bawah.'), 422);
    }
    if (strlen($adminPass) < 8) {
        tm_inst_json(array('ok' => false,
            'error' => 'Kata sandi admin minimal 8 karakter.'), 422);
    }
    if ($adminPass !== $adminPass2) {
        tm_inst_json(array('ok' => false,
            'error' => 'Konfirmasi kata sandi tidak sama.'), 422);
    }

    $siteName = isset($siteIn['site_name']) ? trim((string) $siteIn['site_name']) : '';
    if ($siteName === '') {
        $siteName = 'Temp Email';
    }
    if (strlen($siteName) > 120) {
        $siteName = substr($siteName, 0, 120);
    }
    $firstDomain = isset($siteIn['first_domain'])
        ? strtolower(trim((string) $siteIn['first_domain'])) : '';
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $firstDomain)) {
        tm_inst_json(array('ok' => false,
            'error' => 'Domain email pertama tidak valid. Contoh: mail.domainanda.com'), 422);
    }
    $expiry = isset($siteIn['default_expiry_minutes'])
        ? (int) $siteIn['default_expiry_minutes'] : 60;
    if ($expiry < 5) {
        $expiry = 5;
    }
    if ($expiry > 43200) {
        $expiry = 43200;
    }

    /* ----- sumber SQL: unggahan atau bawaan ----- */
    $sqlSource = isset($payload['sql_source']) ? (string) $payload['sql_source'] : 'bundled';
    $sqlText = null;
    $hasUpload = isset($_FILES['sql_file'])
        && isset($_FILES['sql_file']['error'])
        && (int) $_FILES['sql_file']['error'] !== UPLOAD_ERR_NO_FILE;

    if ($hasUpload || $sqlSource === 'upload') {
        if (!$hasUpload) {
            tm_inst_json(array('ok' => false,
                'error' => 'Pilih berkas .sql yang akan diunggah.'), 422);
        }
        $file = $_FILES['sql_file'];
        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            tm_inst_json(array('ok' => false,
                'error' => 'Unggahan berkas SQL gagal (kode ' . (int) $file['error'] . ').'), 422);
        }
        if ((int) $file['size'] > 10 * 1024 * 1024) {
            tm_inst_json(array('ok' => false,
                'error' => 'Berkas SQL melebihi batas 10 MB.'), 422);
        }
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'sql') {
            tm_inst_json(array('ok' => false,
                'error' => 'Hanya berkas berekstensi .sql yang diterima.'), 422);
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            tm_inst_json(array('ok' => false,
                'error' => 'Berkas unggahan tidak valid.'), 422);
        }
        $sqlText = file_get_contents($file['tmp_name']);
    } else {
        if (!is_file($schemaPath)) {
            tm_inst_json(array('ok' => false,
                'error' => 'Berkas database/schema.sql tidak ditemukan. Unggah berkas .sql secara manual.'), 422);
        }
        $sqlText = file_get_contents($schemaPath);
    }
    if ($sqlText === false || trim((string) $sqlText) === '') {
        tm_inst_json(array('ok' => false, 'error' => 'Isi berkas SQL kosong.'), 422);
    }

    /* ----- jalankan instalasi ----- */
    try {
        $pdo = tm_inst_connect($db);
    } catch (PDOException $e) {
        tm_inst_json(array('ok' => false,
            'error' => 'Koneksi database gagal: ' . $e->getMessage()), 422);
    }

    $statements = tm_inst_split_sql((string) $sqlText);
    $executed = 0;
    foreach ($statements as $index => $stmt) {
        if (tm_inst_is_comment_only($stmt)) {
            continue;
        }
        try {
            $pdo->exec($stmt);
            $executed++;
        } catch (PDOException $e) {
            tm_inst_json(array('ok' => false,
                'error' => 'Import SQL gagal pada statement ke-' . ($index + 1)
                    . ': ' . $e->getMessage()), 422);
        }
    }
    if ($executed === 0) {
        tm_inst_json(array('ok' => false,
            'error' => 'Tidak ada statement SQL yang bisa dijalankan.'), 422);
    }

    try {
        // Pengaturan awal dari langkah 5.
        // Placeholder tidak dipakai dua kali: pola VALUES().
        $seed = array(
            'site_name'              => $siteName,
            'logo_text'              => $siteName,
            'seo_title'              => $siteName . ' — Alamat Email Sementara',
            'default_expiry_minutes' => (string) $expiry,
            'accent'                 => '#6366f1',
            'accent_color'           => '#6366f1',
        );
        $stmtSeed = $pdo->prepare(
            'INSERT INTO tm_settings (k, v) VALUES (:k, :v)'
            . ' ON DUPLICATE KEY UPDATE v = VALUES(v)'
        );
        foreach ($seed as $k => $v) {
            $stmtSeed->execute(array(':k' => $k, ':v' => $v));
        }

        // Domain email pertama aktif; domain contoh dinonaktifkan.
        $stmtDomain = $pdo->prepare(
            'INSERT INTO tm_domains (domain, is_active) VALUES (:domain, 1)'
            . ' ON DUPLICATE KEY UPDATE is_active = VALUES(is_active)'
        );
        $stmtDomain->execute(array(':domain' => $firstDomain));
        $stmtOff = $pdo->prepare(
            "UPDATE tm_domains SET is_active = 0"
            . " WHERE domain = 'tempmail.example.com' AND domain <> :domain"
        );
        $stmtOff->execute(array(':domain' => $firstDomain));

        // Admin dari langkah 4 (kata sandi di-hash).
        $stmtAdmin = $pdo->prepare(
            'INSERT INTO tm_admins (username, password_hash) VALUES (:u, :h)'
            . ' ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)'
        );
        $stmtAdmin->execute(array(
            ':u' => $adminUser,
            ':h' => password_hash($adminPass, PASSWORD_DEFAULT),
        ));

        try {
            $stmtLog = $pdo->prepare(
                "INSERT INTO tm_logs (action, detail) VALUES ('install', :detail)"
            );
            $stmtLog->execute(array(
                ':detail' => 'Instalasi selesai, admin: ' . $adminUser
                    . ', domain: ' . $firstDomain,
            ));
        } catch (PDOException $e) {
            // Log bersifat pelengkap; abaikan bila tabel belum ada.
        }
    } catch (PDOException $e) {
        tm_inst_json(array('ok' => false,
            'error' => 'Gagal menulis data awal: ' . $e->getMessage()
                . ' Pastikan berkas SQL membuat tabel tm_settings, tm_domains, tm_admins.'), 422);
    }

    /* ----- tulis config + kunci, lalu verifikasi ----- */
    if (!is_dir($phpDir)) {
        @mkdir($phpDir, 0755, true);
    }
    $secret = '';
    try {
        $secret = bin2hex(random_bytes(32));
    } catch (Exception $e) {
        $secret = hash('sha256', uniqid('', true) . mt_rand());
    }
    $configBody = "<?php\n"
        . "/**\n"
        . " * Temp Email — konfigurasi aktif.\n"
        . " * Ditulis otomatis oleh installer. Jangan dibagikan.\n"
        . " */\n\n"
        . "return [\n"
        . "    'installed'    => true,\n"
        . "    'db_host'      => " . var_export($db['host'], true) . ",\n"
        . "    'db_port'      => " . (int) $db['port'] . ",\n"
        . "    'db_name'      => " . var_export($db['name'], true) . ",\n"
        . "    'db_user'      => " . var_export($db['user'], true) . ",\n"
        . "    'db_pass'      => " . var_export($db['pass'], true) . ",\n"
        . "    'db_charset'   => 'utf8mb4',\n"
        . "    'session_name' => 'TEMPMAIL_ADMIN',\n"
        . "    'app_secret'   => " . var_export($secret, true) . ",\n"
        . "];\n";

    if (@file_put_contents($configPath, $configBody, LOCK_EX) === false) {
        tm_inst_json(array('ok' => false,
            'error' => 'Tidak bisa menulis php/config.php. Periksa izin folder php/ di cPanel (755).'), 500);
    }
    @chmod($configPath, 0600);

    $lockBody = 'Terinstal pada ' . date('Y-m-d H:i:s') . "\n";
    $lockRootOk = @file_put_contents($lockRoot, $lockBody, LOCK_EX) !== false;
    $lockPhpOk  = @file_put_contents($lockPhp, $lockBody, LOCK_EX) !== false;

    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($configPath, true);
    }

    $configOk = is_file($configPath)
        && strpos((string) @file_get_contents($configPath), "'installed'    => true") !== false;
    $checks = array(
        'config'    => $configOk,
        'lock_root' => $lockRootOk && is_file($lockRoot),
        'lock_php'  => $lockPhpOk && is_file($lockPhp),
    );
    if (!$checks['config'] || !$checks['lock_root'] || !$checks['lock_php']) {
        tm_inst_json(array(
            'ok'     => false,
            'error'  => 'Instalasi database selesai, tetapi berkas config/kunci belum '
                . 'tertulis sempurna. Periksa izin folder root dan php/, lalu coba lagi.',
            'checks' => $checks,
        ), 500);
    }

    tm_inst_json(array(
        'ok'         => true,
        'message'    => 'Instalasi selesai. Situs siap dipakai.',
        'statements' => $executed,
        'checks'     => $checks,
    ));
}

/* ------------------------------------------------------------------ */
/* Halaman (GET)                                                      */
/* ------------------------------------------------------------------ */
$installed = tm_inst_is_installed($lockRoot, $lockPhp);

$requirements = array(
    array('label' => 'PHP versi 8.0 atau lebih baru',
          'detail' => 'Versi saat ini: ' . PHP_VERSION,
          'state' => version_compare(PHP_VERSION, '8.0.0', '>=') ? 'ok' : 'bad',
          'required' => true),
    array('label' => 'Ekstensi pdo_mysql',
          'detail' => 'Untuk koneksi database MySQL.',
          'state' => extension_loaded('pdo_mysql') ? 'ok' : 'bad',
          'required' => true),
    array('label' => 'Ekstensi json',
          'detail' => 'Untuk data pengaturan dan respons.',
          'state' => extension_loaded('json') ? 'ok' : 'bad',
          'required' => true),
    array('label' => 'Ekstensi mbstring',
          'detail' => 'Untuk teks multibyte (subjek dan isi pesan).',
          'state' => extension_loaded('mbstring') ? 'ok' : 'bad',
          'required' => true),
    array('label' => 'Ekstensi imap (opsional)',
          'detail' => 'Membantu membaca kotak surat. Tanpa ini, situs tetap jalan dengan cara cadangan.',
          'state' => extension_loaded('imap') ? 'ok' : 'warn',
          'required' => false),
    array('label' => 'Ekstensi openssl (opsional)',
          'detail' => 'Untuk koneksi IMAP terenkripsi SSL/TLS.',
          'state' => extension_loaded('openssl') ? 'ok' : 'warn',
          'required' => false),
);
$requirementsOk = true;
foreach ($requirements as $req) {
    if ($req['required'] && $req['state'] !== 'ok') {
        $requirementsOk = false;
    }
}
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Installer — Temp Email</title>
<script>
(function () {
  var theme = null;
  try { theme = localStorage.getItem('tempemail_theme'); } catch (e) { theme = null; }
  if (theme !== 'dark' && theme !== 'light') {
    theme = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)
      ? 'dark' : 'light';
  }
  document.documentElement.setAttribute('data-theme', theme);
  document.documentElement.style.colorScheme = theme;
})();
</script>
<style>
  *,*::before,*::after{box-sizing:border-box}
  :root{
    --bg:#f5f6fb;--surface:#ffffff;--surface2:#eef0f8;--text:#0f172a;--muted:#64748b;
    --border:#e2e8f0;--accent:#6366f1;--accent2:#8b5cf6;--danger:#e11d48;
    --ok:#059669;--warn:#d97706;--radius:20px;
    --shadow:0 18px 45px rgba(15,23,42,.10);--shadow-sm:0 2px 10px rgba(15,23,42,.06);
  }
  [data-theme="dark"]{
    --bg:#0b1020;--surface:#141b31;--surface2:#1c2542;--text:#e8ecf8;--muted:#9aa7c7;
    --border:#263154;--shadow:0 18px 45px rgba(0,0,0,.5);--shadow-sm:0 2px 10px rgba(0,0,0,.35);
  }
  html,body{margin:0;padding:0}
  body{background:var(--bg);color:var(--text);line-height:1.55;-webkit-text-size-adjust:100%;
    font-family:"Inter",system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
  body::before{content:"";position:fixed;inset:0 0 auto 0;height:380px;pointer-events:none;
    background:radial-gradient(640px 280px at 15% 0%,rgba(99,102,241,.16),transparent 65%),
               radial-gradient(640px 280px at 85% 0%,rgba(139,92,246,.14),transparent 65%)}
  button,input,select,textarea{font:inherit;color:inherit;min-width:0}
  .wrap{position:relative;width:min(760px,100%);margin:0 auto;padding:28px 16px 60px}
  .head{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-bottom:22px}
  .logo-mark{width:52px;height:52px;border-radius:16px;flex:0 0 auto;display:flex;align-items:center;
    justify-content:center;background:linear-gradient(135deg,var(--accent),var(--accent2));
    color:#fff;font-weight:800;font-size:23px;box-shadow:0 10px 24px rgba(99,102,241,.35)}
  .head h1{margin:0;font-size:25px;letter-spacing:-.02em;overflow-wrap:anywhere}
  .head p{margin:2px 0 0;color:var(--muted);font-size:14px}
  .head-text{flex:1 1 auto;min-width:0}
  .icon-btn{width:44px;height:44px;border-radius:13px;border:1px solid var(--border);background:var(--surface);
    cursor:pointer;font-size:18px;flex:0 0 auto}
  .icon-btn:hover{background:var(--surface2)}
  .card{background:var(--surface);border:1px solid var(--border);border-radius:24px;
    box-shadow:var(--shadow);padding:30px;min-width:0}
  .progress{height:10px;background:var(--surface2);border-radius:999px;overflow:hidden;margin-bottom:14px}
  .progress-bar{height:100%;width:16.66%;border-radius:999px;
    background:linear-gradient(90deg,var(--accent),var(--accent2));transition:width .4s ease}
  .steps-label{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:26px}
  .steps-label span{font-size:12.5px;font-weight:700;color:var(--muted);background:var(--surface2);
    border-radius:999px;padding:4px 12px}
  .steps-label span.active{background:linear-gradient(135deg,rgba(99,102,241,.16),rgba(139,92,246,.16));color:var(--accent)}
  .steps-label span.done{color:var(--ok)}
  .step{display:none}
  .step.active{display:block;animation:fade .3s ease}
  @keyframes fade{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
  .step h2{margin:0 0 6px;font-size:21px;letter-spacing:-.01em}
  .step .sub{color:var(--muted);margin:0 0 22px;font-size:14.5px}
  .field{margin-bottom:16px;min-width:0}
  .field label{display:block;font-weight:600;font-size:14px;margin-bottom:6px}
  .hint{color:var(--muted);font-size:12.5px;margin-top:5px}
  .input,.select{width:100%;max-width:100%;background:var(--surface);border:1px solid var(--border);
    border-radius:13px;padding:12px 15px;font-size:15px;outline:none;transition:border-color .15s,box-shadow .15s}
  .input:focus,.select:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(99,102,241,.18)}
  .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(220px,100%),1fr));gap:0 18px}
  .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:1px solid transparent;
    border-radius:13px;padding:12px 22px;font-weight:700;font-size:15px;cursor:pointer;text-decoration:none;
    max-width:100%;overflow-wrap:anywhere;transition:transform .12s,box-shadow .12s,background .15s}
  .btn:active{transform:scale(.98)}
  .btn[disabled]{opacity:.55;cursor:not-allowed}
  .btn-primary{background:linear-gradient(135deg,var(--accent),var(--accent2));color:#fff;
    box-shadow:0 8px 20px rgba(99,102,241,.35)}
  .btn-ghost{background:var(--surface);border-color:var(--border);color:var(--text)}
  .btn-ghost:hover{background:var(--surface2)}
  .nav{display:flex;gap:10px;flex-wrap:wrap;justify-content:space-between;margin-top:26px}
  .nav .right{display:flex;gap:10px;flex-wrap:wrap;margin-left:auto}
  .req-list{list-style:none;margin:0;padding:0;display:grid;gap:10px}
  .req-list li{display:flex;gap:12px;align-items:flex-start;background:var(--surface2);
    border-radius:14px;padding:13px 16px;flex-wrap:wrap}
  .req-list .req-text{flex:1 1 200px;min-width:0}
  .req-list .req-label{font-weight:700;font-size:14.5px;overflow-wrap:anywhere}
  .req-list .req-detail{color:var(--muted);font-size:13px;overflow-wrap:anywhere}
  .pill{flex:0 0 auto;border-radius:999px;padding:3px 12px;font-size:12px;font-weight:800}
  .pill-ok{background:rgba(5,150,105,.14);color:var(--ok)}
  .pill-warn{background:rgba(217,119,6,.15);color:var(--warn)}
  .pill-bad{background:rgba(225,29,72,.13);color:var(--danger)}
  .alert{display:none;border-radius:14px;padding:13px 16px;font-size:14.5px;margin-bottom:18px;overflow-wrap:anywhere}
  .alert.show{display:block}
  .alert-err{background:rgba(225,29,72,.1);border:1px solid rgba(225,29,72,.4);color:var(--danger)}
  .alert-ok{background:rgba(5,150,105,.1);border:1px solid rgba(5,150,105,.4);color:var(--ok)}
  .alert-info{background:rgba(99,102,241,.1);border:1px solid rgba(99,102,241,.4);color:var(--text)}
  .choice{display:flex;gap:12px;align-items:flex-start;border:1.5px solid var(--border);border-radius:16px;
    padding:16px;margin-bottom:12px;cursor:pointer;flex-wrap:wrap}
  .choice:hover{border-color:var(--accent)}
  .choice input{width:20px;height:20px;accent-color:var(--accent);flex:0 0 auto;margin-top:2px}
  .choice .choice-text{flex:1 1 220px;min-width:0}
  .choice .choice-title{font-weight:700;overflow-wrap:anywhere}
  .choice .choice-sub{color:var(--muted);font-size:13.5px;overflow-wrap:anywhere}
  .summary{background:var(--surface2);border-radius:16px;padding:18px;margin-bottom:18px}
  .summary dl{margin:0;display:grid;gap:9px}
  .summary .row{display:flex;gap:12px;flex-wrap:wrap;font-size:14.5px}
  .summary dt{color:var(--muted);font-weight:600;flex:0 0 170px;max-width:100%}
  .summary dd{margin:0;font-weight:700;overflow-wrap:anywhere;min-width:0;flex:1 1 180px}
  .done-icon{width:76px;height:76px;border-radius:50%;margin:6px auto 18px;display:flex;align-items:center;
    justify-content:center;font-size:36px;color:#fff;background:linear-gradient(135deg,var(--accent),var(--accent2));
    box-shadow:0 14px 30px rgba(99,102,241,.4)}
  .center{text-align:center}
  .done-actions{display:flex;gap:12px;flex-wrap:wrap;justify-content:center;margin-top:24px}
  .spinner{display:inline-block;width:18px;height:18px;border-radius:50%;flex:0 0 auto;
    border:3px solid rgba(255,255,255,.4);border-top-color:#fff;animation:spin .7s linear infinite}
  @keyframes spin{to{transform:rotate(360deg)}}
  @media (max-width:560px){
    .card{padding:22px 18px;border-radius:20px}
    .wrap{padding:18px 12px 44px}
    .summary dt{flex-basis:100%}
    .nav .btn{flex:1 1 auto}
    .nav .right{flex:1 1 auto}
  }
</style>
</head>
<body>
<div class="wrap">
  <div class="head">
    <div class="logo-mark" aria-hidden="true">@</div>
    <div class="head-text">
      <h1>Installer Temp Email</h1>
      <p>Enam langkah singkat, situs langsung siap.</p>
    </div>
    <button class="icon-btn" type="button" id="themeToggle" aria-label="Aktifkan mode malam" title="Mode terang / malam">◐</button>
  </div>

<?php if ($installed): ?>
  <div class="card center">
    <div class="done-icon" aria-hidden="true">✓</div>
    <h2 style="margin:0 0 8px;font-size:23px">Sudah terinstal</h2>
    <p style="color:var(--muted);margin:0 auto;max-width:460px">
      Installer terkunci agar situs tidak bisa diinstal ulang orang lain.
      Untuk keamanan, hapus folder <b>install/</b> dari server Anda.
    </p>
    <div class="done-actions">
      <a class="btn btn-primary" href="../">Buka Website</a>
      <a class="btn btn-ghost" href="../admin.html">Buka Admin</a>
    </div>
  </div>
<?php else: ?>
  <div class="card">
    <div class="progress" aria-hidden="true"><div class="progress-bar" id="progressBar"></div></div>
    <div class="steps-label" id="stepsLabel">
      <span data-label="1" class="active">1. Syarat</span>
      <span data-label="2">2. Database</span>
      <span data-label="3">3. Import SQL</span>
      <span data-label="4">4. Admin</span>
      <span data-label="5">5. Situs</span>
      <span data-label="6">6. Selesai</span>
    </div>
    <div class="alert alert-err" id="wizardError" role="alert"></div>

    <!-- Langkah 1: syarat server -->
    <section class="step active" data-step="1">
      <h2>Syarat server</h2>
      <p class="sub">Pastikan syarat wajib terpenuhi. Yang opsional hanya peringatan, tidak memblokir.</p>
      <ul class="req-list">
<?php foreach ($requirements as $req): ?>
        <li>
          <div class="req-text">
            <div class="req-label"><?php echo tm_inst_e($req['label']); ?></div>
            <div class="req-detail"><?php echo tm_inst_e($req['detail']); ?></div>
          </div>
<?php if ($req['state'] === 'ok'): ?>
          <span class="pill pill-ok">Terpenuhi</span>
<?php elseif ($req['state'] === 'warn'): ?>
          <span class="pill pill-warn">Peringatan</span>
<?php else: ?>
          <span class="pill pill-bad">Belum ada</span>
<?php endif; ?>
        </li>
<?php endforeach; ?>
      </ul>
<?php if (!$requirementsOk): ?>
      <div class="alert alert-err show" style="margin-top:18px">
        Ada syarat wajib yang belum terpenuhi. Aktifkan ekstensi tersebut di cPanel
        (menu <b>Select PHP Version</b>), lalu muat ulang halaman ini.
      </div>
<?php endif; ?>
      <div class="nav">
        <span></span>
        <div class="right">
          <button class="btn btn-primary" type="button" data-next<?php echo $requirementsOk ? '' : ' disabled'; ?>>Lanjut</button>
        </div>
      </div>
    </section>

    <!-- Langkah 2: koneksi database -->
    <section class="step" data-step="2">
      <h2>Koneksi database</h2>
      <p class="sub">Buat database dan pengguna di cPanel (menu MySQL Databases), lalu isi di sini.</p>
      <div class="grid">
        <div class="field">
          <label for="dbHost">Host database</label>
          <input class="input" id="dbHost" type="text" value="localhost" autocomplete="off">
        </div>
        <div class="field">
          <label for="dbPort">Port</label>
          <input class="input" id="dbPort" type="number" value="3306" min="1" max="65535">
        </div>
        <div class="field">
          <label for="dbName">Nama database</label>
          <input class="input" id="dbName" type="text" placeholder="contoh: user_tempemail" autocomplete="off">
        </div>
        <div class="field">
          <label for="dbUser">Pengguna database</label>
          <input class="input" id="dbUser" type="text" placeholder="contoh: user_tempemail" autocomplete="off">
        </div>
      </div>
      <div class="field">
        <label for="dbPass">Kata sandi database</label>
        <input class="input" id="dbPass" type="password" autocomplete="new-password">
      </div>
      <div class="alert" id="dbTestResult" role="status"></div>
      <div class="nav">
        <button class="btn btn-ghost" type="button" data-prev>Kembali</button>
        <div class="right">
          <button class="btn btn-ghost" type="button" id="dbTestBtn">Tes koneksi</button>
          <button class="btn btn-primary" type="button" data-next>Lanjut</button>
        </div>
      </div>
    </section>

    <!-- Langkah 3: import SQL -->
    <section class="step" data-step="3">
      <h2>Import SQL</h2>
      <p class="sub">Pilih sumber struktur tabel. Bawaan sudah lengkap untuk kebanyakan kebutuhan.</p>
      <label class="choice">
        <input type="radio" name="sqlSource" value="bundled" checked>
        <span class="choice-text">
          <span class="choice-title">Pakai SQL bawaan</span><br>
          <span class="choice-sub">Berkas database/schema.sql yang disertakan paket ini diimport otomatis.</span>
        </span>
      </label>
      <label class="choice">
        <input type="radio" name="sqlSource" value="upload">
        <span class="choice-text">
          <span class="choice-title">Unggah berkas .sql sendiri</span><br>
          <span class="choice-sub">Untuk skema khusus. Hanya ekstensi .sql, ukuran maksimum 10 MB.</span>
        </span>
      </label>
      <div class="field hidden" id="sqlUploadField" style="display:none">
        <label for="sqlFile">Berkas SQL</label>
        <input class="input" id="sqlFile" type="file" accept=".sql">
        <div class="hint">Tabel yang dibutuhkan: tm_settings, tm_domains, tm_admins.</div>
      </div>
      <div class="nav">
        <button class="btn btn-ghost" type="button" data-prev>Kembali</button>
        <div class="right">
          <button class="btn btn-primary" type="button" data-next>Lanjut</button>
        </div>
      </div>
    </section>

    <!-- Langkah 4: buat admin -->
    <section class="step" data-step="4">
      <h2>Buat admin</h2>
      <p class="sub">Akun ini dipakai masuk panel admin. Pakai kata sandi kuat, jangan admin123.</p>
      <div class="field">
        <label for="adminUser">Nama pengguna</label>
        <input class="input" id="adminUser" type="text" value="admin" autocomplete="off">
      </div>
      <div class="grid">
        <div class="field">
          <label for="adminPass">Kata sandi</label>
          <input class="input" id="adminPass" type="password" autocomplete="new-password">
          <div class="hint">Minimal 8 karakter.</div>
        </div>
        <div class="field">
          <label for="adminPass2">Ulangi kata sandi</label>
          <input class="input" id="adminPass2" type="password" autocomplete="new-password">
        </div>
      </div>
      <div class="nav">
        <button class="btn btn-ghost" type="button" data-prev>Kembali</button>
        <div class="right">
          <button class="btn btn-primary" type="button" data-next>Lanjut</button>
        </div>
      </div>
    </section>

    <!-- Langkah 5: pengaturan situs -->
    <section class="step" data-step="5">
      <h2>Pengaturan situs</h2>
      <p class="sub">Bisa diubah lagi kapan pun dari panel admin.</p>
      <div class="field">
        <label for="siteName">Nama situs</label>
        <input class="input" id="siteName" type="text" value="Temp Email" maxlength="120">
      </div>
      <div class="field">
        <label for="firstDomain">Domain email pertama</label>
        <input class="input" id="firstDomain" type="text" placeholder="contoh: mail.domainanda.com" autocomplete="off">
        <div class="hint">Domain untuk alamat sementara. Arahkan DNS catch-all domain ini ke kotak surat Anda.</div>
      </div>
      <div class="field">
        <label for="expiry">Masa berlaku alamat bawaan</label>
        <select class="select" id="expiry">
          <option value="10">10 menit</option>
          <option value="30">30 menit</option>
          <option value="60" selected>1 jam</option>
          <option value="360">6 jam</option>
          <option value="1440">24 jam</option>
        </select>
      </div>
      <div class="nav">
        <button class="btn btn-ghost" type="button" data-prev>Kembali</button>
        <div class="right">
          <button class="btn btn-primary" type="button" data-next>Lihat ringkasan</button>
        </div>
      </div>
    </section>

    <!-- Langkah 6: selesai -->
    <section class="step" data-step="6">
      <div id="installReview">
        <h2>Siap dipasang</h2>
        <p class="sub">Periksa ringkasan, lalu tekan tombol pasang. Prosesnya beberapa detik.</p>
        <div class="summary">
          <dl>
            <div class="row"><dt>Database</dt><dd id="sumDb">—</dd></div>
            <div class="row"><dt>Sumber SQL</dt><dd id="sumSql">—</dd></div>
            <div class="row"><dt>Admin</dt><dd id="sumAdmin">—</dd></div>
            <div class="row"><dt>Nama situs</dt><dd id="sumSite">—</dd></div>
            <div class="row"><dt>Domain email</dt><dd id="sumDomain">—</dd></div>
            <div class="row"><dt>Masa berlaku</dt><dd id="sumExpiry">—</dd></div>
          </dl>
        </div>
        <div class="alert alert-info show">
          Setelah berhasil, installer terkunci otomatis. Demi keamanan,
          <b>hapus folder install/</b> dari server setelah selesai.
        </div>
        <div class="nav">
          <button class="btn btn-ghost" type="button" data-prev id="reviewPrevBtn">Kembali</button>
          <div class="right">
            <button class="btn btn-primary" type="button" id="installBtn">Pasang sekarang</button>
          </div>
        </div>
      </div>
      <div id="installDone" style="display:none">
        <div class="center">
          <div class="done-icon" aria-hidden="true">✓</div>
          <h2>Instalasi selesai</h2>
          <p class="sub" id="doneMessage">Situs siap dipakai.</p>
        </div>
        <div class="alert alert-info show">
          Langkah terakhir: <b>hapus folder install/</b> dari server,
          lalu masuk panel admin untuk mengatur domain dan IMAP.
        </div>
        <div class="done-actions">
          <a class="btn btn-primary" href="../">Buka Website</a>
          <a class="btn btn-ghost" href="../admin.html">Buka Admin</a>
        </div>
      </div>
    </section>
  </div>
<?php endif; ?>
</div>
<script>
(function () {
  'use strict';

  /* Mode malam: tersimpan, mengikuti sistem bila belum dipilih. */
  var toggle = document.getElementById('themeToggle');
  function syncToggle() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (toggle) {
      toggle.setAttribute('aria-label', dark ? 'Aktifkan mode terang' : 'Aktifkan mode malam');
      toggle.setAttribute('aria-pressed', dark ? 'true' : 'false');
    }
  }
  if (toggle) {
    toggle.addEventListener('click', function () {
      var dark = document.documentElement.getAttribute('data-theme') === 'dark';
      var next = dark ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      document.documentElement.style.colorScheme = next;
      try { localStorage.setItem('tempemail_theme', next); } catch (e) { /* abaikan */ }
      syncToggle();
    });
    syncToggle();
  }
  try {
    var media = window.matchMedia('(prefers-color-scheme: dark)');
    var onChange = function (event) {
      var stored = null;
      try { stored = localStorage.getItem('tempemail_theme'); } catch (e) { stored = null; }
      if (!stored) {
        document.documentElement.setAttribute('data-theme', event.matches ? 'dark' : 'light');
        syncToggle();
      }
    };
    if (media.addEventListener) media.addEventListener('change', onChange);
    else if (media.addListener) media.addListener(onChange);
  } catch (e) { /* abaikan */ }

  var steps = document.querySelectorAll('.step');
  if (!steps.length) return; // halaman terkunci

  var current = 1;
  var errorBox = document.getElementById('wizardError');

  function $(id) { return document.getElementById(id); }
  function showError(msg) {
    errorBox.textContent = msg;
    errorBox.classList.add('show');
    errorBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  function clearError() {
    errorBox.textContent = '';
    errorBox.classList.remove('show');
  }
  function goTo(step) {
    current = Math.max(1, Math.min(6, step));
    steps.forEach(function (el) {
      el.classList.toggle('active', Number(el.getAttribute('data-step')) === current);
    });
    document.querySelectorAll('#stepsLabel span').forEach(function (el) {
      var n = Number(el.getAttribute('data-label'));
      el.classList.toggle('active', n === current);
      el.classList.toggle('done', n < current);
    });
    $('progressBar').style.width = (current / 6 * 100) + '%';
    clearError();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  function dbValues() {
    return {
      host: $('dbHost').value.trim() || 'localhost',
      port: parseInt($('dbPort').value, 10) || 3306,
      name: $('dbName').value.trim(),
      user: $('dbUser').value.trim(),
      pass: $('dbPass').value
    };
  }
  function sqlSource() {
    var checked = document.querySelector('input[name="sqlSource"]:checked');
    return checked ? checked.value : 'bundled';
  }

  function validateStep(step) {
    if (step === 2) {
      var db = dbValues();
      if (!db.name) return 'Nama database wajib diisi.';
      if (!db.user) return 'Pengguna database wajib diisi.';
    }
    if (step === 3 && sqlSource() === 'upload') {
      var file = $('sqlFile').files && $('sqlFile').files[0];
      if (!file) return 'Pilih berkas .sql dulu, atau pakai SQL bawaan.';
      if (!/\.sql$/i.test(file.name)) return 'Hanya berkas berekstensi .sql yang diterima.';
      if (file.size > 10 * 1024 * 1024) return 'Berkas SQL melebihi batas 10 MB.';
    }
    if (step === 4) {
      var user = $('adminUser').value.trim();
      if (!/^[A-Za-z0-9_.\-]{3,60}$/.test(user)) {
        return 'Nama pengguna admin 3-60 karakter: huruf, angka, titik, strip, garis bawah.';
      }
      if ($('adminPass').value.length < 8) return 'Kata sandi admin minimal 8 karakter.';
      if ($('adminPass').value !== $('adminPass2').value) {
        return 'Konfirmasi kata sandi tidak sama.';
      }
    }
    if (step === 5) {
      if (!$('siteName').value.trim()) return 'Nama situs wajib diisi.';
      var domain = $('firstDomain').value.trim().toLowerCase();
      if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test(domain)) {
        return 'Domain email pertama tidak valid. Contoh: mail.domainanda.com';
      }
    }
    return '';
  }

  function fillSummary() {
    var db = dbValues();
    $('sumDb').textContent = db.name + ' @ ' + db.host + ':' + db.port
      + ' (pengguna ' + db.user + ')';
    if (sqlSource() === 'upload') {
      var file = $('sqlFile').files && $('sqlFile').files[0];
      $('sumSql').textContent = file ? 'Unggahan: ' + file.name : 'Unggahan .sql';
    } else {
      $('sumSql').textContent = 'Bawaan (database/schema.sql)';
    }
    $('sumAdmin').textContent = $('adminUser').value.trim();
    $('sumSite').textContent = $('siteName').value.trim();
    $('sumDomain').textContent = $('firstDomain').value.trim().toLowerCase();
    var expirySelect = $('expiry');
    $('sumExpiry').textContent = expirySelect.options[expirySelect.selectedIndex].text;
  }

  document.querySelectorAll('[data-next]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var problem = validateStep(current);
      if (problem) { showError(problem); return; }
      if (current === 5) fillSummary();
      goTo(current + 1);
    });
  });
  document.querySelectorAll('[data-prev]').forEach(function (btn) {
    btn.addEventListener('click', function () { goTo(current - 1); });
  });

  document.querySelectorAll('input[name="sqlSource"]').forEach(function (radio) {
    radio.addEventListener('change', function () {
      $('sqlUploadField').style.display = sqlSource() === 'upload' ? '' : 'none';
    });
  });

  /* Tes koneksi database lewat endpoint khusus. */
  $('dbTestBtn').addEventListener('click', function () {
    var btn = this;
    var result = $('dbTestResult');
    var db = dbValues();
    if (!db.name || !db.user) {
      showError('Isi nama database dan pengguna database dulu.');
      return;
    }
    clearError();
    btn.disabled = true;
    btn.textContent = 'Menghubungi…';
    result.className = 'alert alert-info show';
    result.textContent = 'Menghubungi server database…';
    fetch('test-db.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(db)
    }).then(function (res) { return res.json(); })
      .then(function (data) {
        if (data && data.ok) {
          result.className = 'alert alert-ok show';
          result.textContent = (data.message || 'Koneksi database berhasil.')
            + (data.version ? ' Versi MySQL: ' + data.version : '');
        } else {
          result.className = 'alert alert-err show';
          result.textContent = (data && data.error) || 'Koneksi database gagal.';
        }
      })
      .catch(function () {
        result.className = 'alert alert-err show';
        result.textContent = 'Tidak bisa menghubungi server. Periksa koneksi dan coba lagi.';
      })
      .then(function () {
        btn.disabled = false;
        btn.textContent = 'Tes koneksi';
      });
  });

  /* Jalankan instalasi penuh. */
  $('installBtn').addEventListener('click', function () {
    for (var s = 2; s <= 5; s++) {
      var problem = validateStep(s);
      if (problem) { goTo(s); showError(problem); return; }
    }
    var btn = this;
    clearError();
    btn.disabled = true;
    $('reviewPrevBtn').disabled = true;
    btn.innerHTML = '<span class="spinner" aria-hidden="true"></span> Memasang…';

    var payload = {
      db: dbValues(),
      sql_source: sqlSource(),
      admin: {
        username: $('adminUser').value.trim(),
        password: $('adminPass').value,
        password_confirm: $('adminPass2').value
      },
      site: {
        site_name: $('siteName').value.trim(),
        first_domain: $('firstDomain').value.trim().toLowerCase(),
        default_expiry_minutes: parseInt($('expiry').value, 10) || 60
      }
    };
    var form = new FormData();
    form.append('action', 'install');
    form.append('payload', JSON.stringify(payload));
    if (sqlSource() === 'upload') {
      var file = $('sqlFile').files && $('sqlFile').files[0];
      if (file) form.append('sql_file', file);
    }

    fetch('index.php', { method: 'POST', body: form })
      .then(function (res) {
        return res.text().then(function (text) {
          var data = null;
          try { data = JSON.parse(text); } catch (e) { data = null; }
          if (!data) throw new Error('Server memberi respons tidak valid.');
          return data;
        });
      })
      .then(function (data) {
        if (data.ok) {
          $('installReview').style.display = 'none';
          $('installDone').style.display = '';
          if (data.message) $('doneMessage').textContent = data.message;
          document.querySelectorAll('#stepsLabel span').forEach(function (el) {
            el.classList.remove('active');
            el.classList.add('done');
          });
          $('progressBar').style.width = '100%';
          window.scrollTo({ top: 0, behavior: 'smooth' });
        } else {
          btn.disabled = false;
          $('reviewPrevBtn').disabled = false;
          btn.textContent = 'Coba pasang lagi';
          showError(data.error || 'Instalasi gagal. Periksa isian lalu coba lagi.');
        }
      })
      .catch(function (err) {
        btn.disabled = false;
        $('reviewPrevBtn').disabled = false;
        btn.textContent = 'Coba pasang lagi';
        showError('Instalasi gagal: ' + err.message);
      });
  });
})();
</script>
</body>
</html>
