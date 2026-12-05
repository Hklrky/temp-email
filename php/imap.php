<?php
/**
 * Temp Email — Pengambilan pesan lewat IMAP (catch-all).
 *
 * Dua jalur:
 *   1. Ekstensi imap PHP bila tersedia (imap_open dsb).
 *   2. Klien socket IMAP sederhana bila ekstensi tidak ada
 *      (LOGIN, SELECT, SEARCH, FETCH RFC822).
 * Pesan mentah diurai parser MIME sederhana di file ini.
 * Semua kesalahan ditangkap: sinkronisasi tidak pernah fatal
 * bagi permintaan API.
 */
require_once __DIR__ . '/db.php';

/** True bila pengaturan IMAP sudah diisi lengkap. */
function tm_imap_configured(array $settings): bool
{
    return trim((string)($settings['imap_host'] ?? '')) !== ''
        && trim((string)($settings['imap_username'] ?? '')) !== ''
        && (string)($settings['imap_password'] ?? '') !== '';
}

/** String mailbox untuk ekstensi imap. */
function tm_imap_mailbox_string(array $settings): string
{
    $host = trim((string)$settings['imap_host']);
    $port = (int)($settings['imap_port'] ?? 993);
    $enc = strtolower(trim((string)($settings['imap_encryption'] ?? 'ssl')));
    $flags = '/imap';
    if ($enc === 'ssl') {
        $flags .= '/ssl';
    } elseif ($enc === 'tls') {
        $flags .= '/tls';
    } else {
        $flags .= '/notls';
    }
    $flags .= '/novalidate-cert';
    $box = trim((string)($settings['imap_mailbox'] ?? 'INBOX'));
    if ($box === '') {
        $box = 'INBOX';
    }
    return '{' . $host . ':' . $port . $flags . '}' . $box;
}

/**
 * Uji koneksi IMAP. Mengembalikan ['ok' => bool, 'message' => string]
 * dengan pesan berbahasa Indonesia.
 */
function tm_imap_test(array $settings): array
{
    if (!tm_imap_configured($settings)) {
        return ['ok' => false, 'message' => 'Pengaturan IMAP belum lengkap. Isi host, username, dan kata sandi.'];
    }
    try {
        if (function_exists('imap_open')) {
            $box = @imap_open(
                tm_imap_mailbox_string($settings),
                (string)$settings['imap_username'],
                (string)$settings['imap_password'],
                OP_READONLY,
                1,
                ['DISABLE_AUTHENTICATOR' => 'GSSAPI']
            );
            if ($box === false) {
                $err = function_exists('imap_last_error') ? (string)imap_last_error() : '';
                return ['ok' => false, 'message' => 'Koneksi IMAP gagal.' . ($err !== '' ? ' ' . $err : '')];
            }
            $info = @imap_check($box);
            $count = $info !== false ? (int)$info->Nmsgs : 0;
            @imap_close($box);
            return ['ok' => true, 'message' => 'Koneksi IMAP berhasil. Kotak surat berisi ' . $count . ' pesan.'];
        }
        $client = tm_imap_socket_connect($settings);
        if ($client === null) {
            return ['ok' => false, 'message' => 'Koneksi socket IMAP gagal. Periksa host, port, dan enkripsi.'];
        }
        $ok = tm_imap_socket_login($client, $settings);
        if (!$ok) {
            tm_imap_socket_close($client);
            return ['ok' => false, 'message' => 'Login IMAP ditolak. Periksa username dan kata sandi.'];
        }
        $select = tm_imap_socket_command($client, 'SELECT ' . tm_imap_quote((string)($settings['imap_mailbox'] ?? 'INBOX')));
        tm_imap_socket_close($client);
        if ($select === null) {
            return ['ok' => false, 'message' => 'Login berhasil, tetapi mailbox tidak dapat dibuka.'];
        }
        return ['ok' => true, 'message' => 'Koneksi IMAP berhasil (mode socket).'];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => 'Uji IMAP gagal: ' . $e->getMessage()];
    }
}

/**
 * Sinkronkan pesan untuk satu alamat sementara.
 * Mengembalikan jumlah pesan baru yang tersimpan.
 * Maksimal 50 pesan terakhir diperiksa per sinkronisasi.
 */
function tm_imap_sync(PDO $pdo, array $settings, array $addressRow): int
{
    if (!tm_imap_configured($settings)) {
        return 0;
    }
    try {
        $rawList = [];
        if (function_exists('imap_open')) {
            $rawList = tm_imap_fetch_via_extension($settings, 50);
        }
        if ($rawList === []) {
            $rawList = tm_imap_fetch_via_socket($settings, 50);
        }
        $inserted = 0;
        foreach ($rawList as $raw) {
            if (tm_imap_store_message($pdo, $settings, $addressRow, $raw)) {
                $inserted++;
            }
        }
        return $inserted;
    } catch (Throwable $e) {
        error_log('Temp Email imap sync: ' . $e->getMessage());
        return 0;
    }
}

/** Ambil pesan mentah terakhir lewat ekstensi imap. */
function tm_imap_fetch_via_extension(array $settings, int $limit): array
{
    $box = @imap_open(
        tm_imap_mailbox_string($settings),
        (string)$settings['imap_username'],
        (string)$settings['imap_password'],
        OP_READONLY,
        1,
        ['DISABLE_AUTHENTICATOR' => 'GSSAPI']
    );
    if ($box === false) {
        return [];
    }
    $out = [];
    try {
        $ids = @imap_search($box, 'ALL');
        if (!is_array($ids) || $ids === []) {
            @imap_close($box);
            return [];
        }
        $ids = array_slice($ids, -$limit);
        foreach ($ids as $num) {
            $header = @imap_fetchheader($box, (int)$num, FT_PEEK);
            $body = @imap_body($box, (int)$num, FT_PEEK);
            if (is_string($header) && is_string($body)) {
                $out[] = $header . $body;
            }
        }
    } catch (Throwable $e) {
        error_log('Temp Email imap ext: ' . $e->getMessage());
    }
    @imap_close($box);
    return $out;
}

/** Kutip string untuk perintah IMAP. */
function tm_imap_quote(string $value): string
{
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

/**
 * Buka koneksi socket IMAP. Mengembalikan array klien
 * ['fp' => resource, 'tag' => int] atau null bila gagal.
 */
function tm_imap_socket_connect(array $settings): ?array
{
    $host = trim((string)$settings['imap_host']);
    $port = (int)($settings['imap_port'] ?? 993);
    $enc = strtolower(trim((string)($settings['imap_encryption'] ?? 'ssl')));
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
        ],
    ]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if ($fp === false) {
        error_log('Temp Email imap socket: ' . $errstr . ' (' . $errno . ')');
        return null;
    }
    stream_set_timeout($fp, 20);
    $client = ['fp' => $fp, 'tag' => 0];
    $greeting = tm_imap_socket_read_line($client);
    if ($greeting === null || strpos($greeting, '* OK') !== 0) {
        // Sebagian server menyapa dengan PREAUTH; terima juga.
        if ($greeting === null || strpos($greeting, '* PREAUTH') !== 0) {
            fclose($fp);
            return null;
        }
    }
    if ($enc === 'tls') {
        $resp = tm_imap_socket_command($client, 'STARTTLS');
        if ($resp === null) {
            fclose($fp);
            return null;
        }
        $crypto = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($crypto !== true) {
            fclose($fp);
            return null;
        }
    }
    return $client;
}

/** Baca satu baris dari socket IMAP (tanpa CRLF). */
function tm_imap_socket_read_line(array &$client): ?string
{
    $line = fgets($client['fp'], 8192);
    if ($line === false) {
        return null;
    }
    return rtrim($line, "\r\n");
}

/**
 * Kirim perintah bertag dan kumpulkan respons untagged.
 * Literal {n} dibaca utuh dan digabung ke baris terkait.
 * Mengembalikan array baris, atau null bila server menolak.
 */
function tm_imap_socket_command(array &$client, string $command): ?array
{
    $client['tag']++;
    $tag = 'A' . $client['tag'];
    fwrite($client['fp'], $tag . ' ' . $command . "\r\n");
    $lines = [];
    while (true) {
        $line = tm_imap_socket_read_line($client);
        if ($line === null) {
            return null;
        }
        if (preg_match('/\{(\d+)\}$/', $line, $m)) {
            $need = (int)$m[1];
            $literal = '';
            while (strlen($literal) < $need) {
                $chunk = fread($client['fp'], min(8192, $need - strlen($literal)));
                if ($chunk === false || $chunk === '') {
                    return null;
                }
                $literal .= $chunk;
            }
            $line .= "\n" . $literal;
            // Sisa baris penutup setelah literal.
            $rest = tm_imap_socket_read_line($client);
            if ($rest !== null && $rest !== '') {
                $line .= "\n" . $rest;
                if (strpos($rest, $tag . ' ') === 0) {
                    if (strpos($rest, $tag . ' OK') === 0) {
                        $lines[] = $line;
                        return $lines;
                    }
                    return null;
                }
            }
            $lines[] = $line;
            continue;
        }
        if (strpos($line, $tag . ' ') === 0) {
            if (strpos($line, $tag . ' OK') === 0) {
                return $lines;
            }
            return null;
        }
        $lines[] = $line;
    }
}

/** Login socket IMAP. */
function tm_imap_socket_login(array &$client, array $settings): bool
{
    $resp = tm_imap_socket_command(
        $client,
        'LOGIN ' . tm_imap_quote((string)$settings['imap_username'])
            . ' ' . tm_imap_quote((string)$settings['imap_password'])
    );
    return $resp !== null;
}

/** Tutup koneksi socket IMAP dengan sopan. */
function tm_imap_socket_close(array &$client): void
{
    try {
        tm_imap_socket_command($client, 'LOGOUT');
    } catch (Throwable $e) {
        // Abaikan: koneksi tetap ditutup di bawah.
    }
    if (is_resource($client['fp'])) {
        fclose($client['fp']);
    }
}

/** Ambil pesan mentah terakhir lewat socket IMAP. */
function tm_imap_fetch_via_socket(array $settings, int $limit): array
{
    $client = tm_imap_socket_connect($settings);
    if ($client === null) {
        return [];
    }
    $out = [];
    try {
        if (!tm_imap_socket_login($client, $settings)) {
            tm_imap_socket_close($client);
            return [];
        }
        $box = trim((string)($settings['imap_mailbox'] ?? 'INBOX'));
        if ($box === '') {
            $box = 'INBOX';
        }
        if (tm_imap_socket_command($client, 'SELECT ' . tm_imap_quote($box)) === null) {
            tm_imap_socket_close($client);
            return [];
        }
        $search = tm_imap_socket_command($client, 'SEARCH ALL');
        if ($search === null) {
            $search = tm_imap_socket_command($client, 'SEARCH RECENT');
        }
        $ids = [];
        if (is_array($search)) {
            foreach ($search as $line) {
                if (preg_match('/^\* SEARCH((?: \d+)+)\s*$/', trim($line), $m)) {
                    $ids = array_map('intval', explode(' ', trim($m[1])));
                }
            }
        }
        $ids = array_slice($ids, -$limit);
        foreach ($ids as $id) {
            $resp = tm_imap_socket_command($client, 'FETCH ' . $id . ' (BODY.PEEK[])');
            if (!is_array($resp)) {
                continue;
            }
            foreach ($resp as $line) {
                $pos = strpos($line, "\n");
                if ($pos !== false && strpos($line, '* ') === 0) {
                    $raw = substr($line, $pos + 1);
                    // Buang baris penutup ")" di akhir bila ada.
                    $raw = (string)preg_replace('/\n\)\s*$/', '', $raw);
                    if (trim($raw) !== '') {
                        $out[] = $raw;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Temp Email imap socket fetch: ' . $e->getMessage());
    }
    tm_imap_socket_close($client);
    return $out;
}

/**
 * Urai header mentah menjadi array nama => nilai
 * (nama huruf kecil, baris lanjutan digabung).
 */
function tm_parse_headers(string $rawHeaders): array
{
    $headers = [];
    $lines = preg_split('/\r\n|\n|\r/', $rawHeaders);
    if ($lines === false) {
        return $headers;
    }
    $current = null;
    foreach ($lines as $line) {
        if ($line === '') {
            continue;
        }
        if (($line[0] === ' ' || $line[0] === "\t") && $current !== null) {
            $headers[$current] .= ' ' . trim($line);
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) {
            $current = null;
            continue;
        }
        $current = strtolower(trim(substr($line, 0, $pos)));
        $headers[$current] = trim(substr($line, $pos + 1));
    }
    return $headers;
}

/** Dekode header berkode MIME (=?utf-8?...?=) menjadi UTF-8. */
function tm_decode_header(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (function_exists('mb_decode_mimeheader')) {
        $decoded = @mb_decode_mimeheader($value);
        if (is_string($decoded) && $decoded !== '') {
            return trim($decoded);
        }
    }
    if (function_exists('iconv_mime_decode')) {
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if (is_string($decoded) && $decoded !== '') {
            return trim($decoded);
        }
    }
    return $value;
}

/** Pisah "Nama <email@domain>" menjadi [nama, email]. */
function tm_parse_from(string $from): array
{
    $from = tm_decode_header($from);
    if (preg_match('/^(.*?)<\s*([^<>\s]+@[^<>\s]+)\s*>/', $from, $m)) {
        $name = trim(trim($m[1]), '"');
        return [$name, strtolower(trim($m[2]))];
    }
    if (preg_match('/([^\s<>]+@[^\s<>]+)/', $from, $m)) {
        return ['', strtolower(trim($m[1], '<>'))];
    }
    return [$from, ''];
}

/** Ambil parameter dari header Content-Type/Disposition. */
function tm_header_param(string $header, string $param): string
{
    if (preg_match('/' . preg_quote($param, '/') . '\s*=\s*"([^"]*)"/i', $header, $m)) {
        return $m[1];
    }
    if (preg_match('/' . preg_quote($param, '/') . '\s*=\s*([^;\s]+)/i', $header, $m)) {
        return trim($m[1], '"');
    }
    return '';
}

/** Dekode isi bagian MIME menurut Content-Transfer-Encoding. */
function tm_decode_part_body(string $body, string $encoding, string $charset): string
{
    $encoding = strtolower(trim($encoding));
    if ($encoding === 'base64') {
        $decoded = base64_decode((string)preg_replace('/\s+/', '', $body), true);
        $body = $decoded === false ? '' : $decoded;
    } elseif ($encoding === 'quoted-printable') {
        $body = quoted_printable_decode($body);
    }
    $charset = strtolower(trim($charset));
    if ($charset !== '' && $charset !== 'utf-8' && $charset !== 'us-ascii') {
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($body, 'UTF-8', $charset);
            if (is_string($converted)) {
                $body = $converted;
            }
        }
    }
    return $body;
}

/**
 * Urai satu bagian MIME secara rekursif.
 * Hasil diakumulasi ke $result: text, html, attachments[].
 */
function tm_parse_mime_part(array $headers, string $body, array &$result): void
{
    $type = strtolower(trim(explode(';', (string)($headers['content-type'] ?? 'text/plain'))[0]));
    $disposition = strtolower((string)($headers['content-disposition'] ?? ''));
    $filename = tm_header_param((string)($headers['content-disposition'] ?? ''), 'filename');
    if ($filename === '') {
        $filename = tm_header_param((string)($headers['content-type'] ?? ''), 'name');
    }
    $filename = tm_decode_header($filename);
    $encoding = (string)($headers['content-transfer-encoding'] ?? '');

    if (strpos($type, 'multipart/') === 0) {
        $boundary = tm_header_param((string)($headers['content-type'] ?? ''), 'boundary');
        if ($boundary === '') {
            return;
        }
        $parts = explode('--' . $boundary, $body);
        foreach ($parts as $part) {
            $part = ltrim($part, "\r\n");
            if ($part === '' || strpos($part, '--') === 0) {
                continue;
            }
            $split = preg_split('/\r\n\r\n|\n\n|\r\r/', $part, 2);
            if ($split === false || count($split) < 2) {
                continue;
            }
            tm_parse_mime_part(tm_parse_headers($split[0]), $split[1], $result);
        }
        return;
    }

    $isAttachment = strpos($disposition, 'attachment') !== false
        || ($filename !== '' && $type !== 'text/plain' && $type !== 'text/html');
    if ($isAttachment) {
        $content = tm_decode_part_body($body, $encoding, '');
        $result['attachments'][] = [
            'filename' => $filename !== '' ? basename($filename) : 'lampiran',
            'mime' => $type !== '' ? $type : 'application/octet-stream',
            'content' => $content,
        ];
        return;
    }
    $charset = tm_header_param((string)($headers['content-type'] ?? ''), 'charset');
    $decoded = tm_decode_part_body($body, $encoding, $charset);
    if ($type === 'text/html') {
        if ($result['html'] === '') {
            $result['html'] = $decoded;
        }
    } elseif ($type === 'text/plain' || $type === '') {
        if ($result['text'] === '') {
            $result['text'] = $decoded;
        }
    }
}

/**
 * Urai pesan mentah utuh.
 * Mengembalikan array: from_name, from_email, subject, date,
 * message_id, recipients (To+Cc gabungan), text, html, attachments.
 */
function tm_parse_message(string $raw): array
{
    $split = preg_split('/\r\n\r\n|\n\n|\r\r/', $raw, 2);
    $rawHeaders = $split[0] ?? '';
    $body = $split[1] ?? '';
    $headers = tm_parse_headers($rawHeaders);
    list($fromName, $fromEmail) = tm_parse_from((string)($headers['from'] ?? ''));
    $result = ['text' => '', 'html' => '', 'attachments' => []];
    tm_parse_mime_part($headers, $body, $result);
    $date = isset($headers['date']) ? strtotime((string)$headers['date']) : false;
    return [
        'from_name' => mb_substr($fromName, 0, 255, 'UTF-8'),
        'from_email' => mb_substr($fromEmail, 0, 320, 'UTF-8'),
        'subject' => mb_substr(tm_decode_header((string)($headers['subject'] ?? '')), 0, 500, 'UTF-8'),
        'date' => $date === false ? time() : $date,
        'message_id' => trim((string)($headers['message-id'] ?? ''), " \t<>"),
        'recipients' => strtolower((string)($headers['to'] ?? '') . ' ' . (string)($headers['cc'] ?? '')),
        'text' => $result['text'],
        'html' => $result['html'],
        'attachments' => $result['attachments'],
    ];
}

/**
 * Simpan satu pesan mentah bila ditujukan ke alamat target.
 * Dedupe lewat uid (Message-ID, atau hash isi bila tidak ada).
 * Mengembalikan true bila pesan baru tersimpan.
 */
function tm_imap_store_message(PDO $pdo, array $settings, array $addressRow, string $raw): bool
{
    $target = strtolower((string)$addressRow['address']);
    $parsed = tm_parse_message($raw);
    if (strpos($parsed['recipients'], $target) === false) {
        return false;
    }
    $uid = $parsed['message_id'] !== ''
        ? mb_substr($parsed['message_id'], 0, 255, 'UTF-8')
        : hash('sha256', $raw);
    $text = trim($parsed['text']);
    if ($text === '' && $parsed['html'] !== '') {
        $text = trim(html_entity_decode(strip_tags($parsed['html']), ENT_QUOTES, 'UTF-8'));
    }
    $allowAttachments = (string)($settings['allow_attachments'] ?? '1') === '1';
    $maxBytes = max(1, (int)($settings['max_attachment_mb'] ?? 10)) * 1024 * 1024;
    $attachments = [];
    if ($allowAttachments) {
        foreach ($parsed['attachments'] as $att) {
            if (strlen($att['content']) <= $maxBytes) {
                $attachments[] = $att;
            }
        }
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO tm_messages
             (address_id, uid, from_name, from_email, subject, preview,
              body_text, body_html, received_at, is_read, has_attachment)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
        );
        $stmt->execute([
            (int)$addressRow['id'],
            $uid,
            $parsed['from_name'],
            $parsed['from_email'],
            $parsed['subject'] !== '' ? $parsed['subject'] : '(tanpa subjek)',
            tm_preview($text !== '' ? $text : $parsed['subject']),
            $text,
            $parsed['html'],
            tm_time($parsed['date']),
            $attachments !== [] ? 1 : 0,
        ]);
        if ($stmt->rowCount() < 1) {
            return false; // Sudah pernah tersimpan (dedupe).
        }
        $messageId = (int)$pdo->lastInsertId();
        if ($attachments !== []) {
            $ins = $pdo->prepare(
                'INSERT INTO tm_attachments (message_id, filename, mime, size, content)
                 VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($attachments as $att) {
                $ins->bindValue(1, $messageId, PDO::PARAM_INT);
                $ins->bindValue(2, mb_substr($att['filename'], 0, 255, 'UTF-8'));
                $ins->bindValue(3, mb_substr($att['mime'], 0, 150, 'UTF-8'));
                $ins->bindValue(4, strlen($att['content']), PDO::PARAM_INT);
                $ins->bindValue(5, $att['content'], PDO::PARAM_LOB);
                $ins->execute();
            }
        }
        return true;
    } catch (PDOException $e) {
        error_log('Temp Email imap store: ' . $e->getMessage());
        return false;
    }
}
