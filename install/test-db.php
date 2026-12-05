<?php
/**
 * Temp Email — Endpoint tes koneksi database untuk wizard installer.
 *
 * POST JSON: {host, port, name, user, pass}
 * Balasan JSON: {ok:true, message, version} atau {ok:false, error}.
 *
 * Hanya tes koneksi: tidak menulis apa pun. Bila situs sudah
 * terinstal (berkas kunci ada), endpoint menolak permintaan.
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function tm_test_db_json($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    tm_test_db_json(array('ok' => false, 'error' => 'Metode tidak diizinkan.'), 405);
}

$rootDir = dirname(__DIR__);
if (is_file($rootDir . '/install.lock') || is_file($rootDir . '/php/installed.lock')) {
    tm_test_db_json(array(
        'ok'    => false,
        'error' => 'Situs sudah terinstal. Endpoint tes ditutup.',
    ), 403);
}

$raw = file_get_contents('php://input');
$in = json_decode((string) $raw, true);
if (!is_array($in)) {
    $in = $_POST;
}
if (isset($in['db']) && is_array($in['db'])) {
    $in = $in['db'];
}

$host = isset($in['host']) ? trim((string) $in['host']) : 'localhost';
$port = isset($in['port']) ? (int) $in['port'] : 3306;
$name = isset($in['name']) ? trim((string) $in['name']) : '';
$user = isset($in['user']) ? trim((string) $in['user']) : '';
$pass = isset($in['pass']) ? (string) $in['pass'] : '';

if ($host === '' || strlen($host) > 255) {
    tm_test_db_json(array('ok' => false, 'error' => 'Host database wajib diisi.'), 422);
}
if ($port < 1 || $port > 65535) {
    tm_test_db_json(array('ok' => false, 'error' => 'Port database tidak valid.'), 422);
}
if ($name === '' || strlen($name) > 128) {
    tm_test_db_json(array('ok' => false, 'error' => 'Nama database wajib diisi.'), 422);
}
if ($user === '' || strlen($user) > 128) {
    tm_test_db_json(array('ok' => false, 'error' => 'Pengguna database wajib diisi.'), 422);
}

try {
    $dsn = 'mysql:host=' . $host
        . ';port=' . $port
        . ';dbname=' . $name
        . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $user, $pass, array(
        PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT          => 8,
    ));
    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    tm_test_db_json(array(
        'ok'      => true,
        'message' => 'Koneksi database berhasil.',
        'version' => $version,
    ));
} catch (PDOException $e) {
    tm_test_db_json(array(
        'ok'    => false,
        'error' => 'Koneksi gagal: ' . $e->getMessage(),
    ), 422);
}
