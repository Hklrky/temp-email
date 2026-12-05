-- Temp Email — Skema database MySQL (InnoDB, utf8mb4)
-- Import lewat phpMyAdmin atau wizard installer.
-- Semua tabel memakai awalan tm_ agar tidak bentrok dengan
-- aplikasi lain di database yang sama.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS tm_settings (
  k VARCHAR(100) NOT NULL,
  v TEXT NULL,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_domains (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  domain VARCHAR(255) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_domains_domain (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_addresses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  address VARCHAR(320) NOT NULL,
  local_part VARCHAR(100) NOT NULL,
  domain VARCHAR(255) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  ip_hash CHAR(64) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  last_seen_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_addresses_address (address),
  KEY idx_tm_addresses_ip (ip_hash),
  KEY idx_tm_addresses_expires (expires_at),
  KEY idx_tm_addresses_domain (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  address_id BIGINT UNSIGNED NOT NULL,
  uid VARCHAR(255) NOT NULL,
  from_name VARCHAR(255) NOT NULL DEFAULT '',
  from_email VARCHAR(320) NOT NULL DEFAULT '',
  subject VARCHAR(500) NOT NULL DEFAULT '',
  preview VARCHAR(300) NOT NULL DEFAULT '',
  body_text MEDIUMTEXT NULL,
  body_html MEDIUMTEXT NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  has_attachment TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_messages_addr_uid (address_id, uid),
  KEY idx_tm_messages_received (received_at),
  CONSTRAINT fk_tm_messages_address
    FOREIGN KEY (address_id) REFERENCES tm_addresses (id)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_attachments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  message_id BIGINT UNSIGNED NOT NULL,
  filename VARCHAR(255) NOT NULL DEFAULT 'lampiran',
  mime VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream',
  size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  content LONGBLOB NULL,
  PRIMARY KEY (id),
  KEY idx_tm_attachments_message (message_id),
  CONSTRAINT fk_tm_attachments_message
    FOREIGN KEY (message_id) REFERENCES tm_messages (id)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_admins (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(60) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_admins_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  action VARCHAR(80) NOT NULL,
  detail VARCHAR(500) NOT NULL DEFAULT '',
  ip_hash CHAR(64) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_tm_logs_created (created_at),
  KEY idx_tm_logs_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_blocked_ips (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip VARCHAR(45) NOT NULL,
  reason VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_blocked_ip (ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_rate_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip_hash CHAR(64) NOT NULL,
  action_name VARCHAR(60) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_tm_rate_lookup (ip_hash, action_name, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengaturan awal (lengkap). Nilai dapat diubah dari panel admin.
INSERT INTO tm_settings (k, v) VALUES
  ('site_name', 'Temp Email'),
  ('tagline', 'Alamat email sementara, tanpa daftar'),
  ('logo_text', 'Temp Email'),
  ('accent', '#6366f1'),
  ('default_expiry_minutes', '60'),
  ('max_expiry_minutes', '1440'),
  ('allow_custom', '1'),
  ('max_addresses_per_ip', '20'),
  ('rate_create_per_hour', '30'),
  ('rate_poll_per_minute', '30'),
  ('banned_words', 'admin,administrator,root,support,webmaster,postmaster,abuse,noreply,no-reply,info,office,security,billing'),
  ('announcement', ''),
  ('maintenance', '0'),
  ('ad_header', ''),
  ('ad_sidebar', ''),
  ('ad_footer', ''),
  ('footer_text', 'Temp Email — alamat sementara untuk keperluan sekali pakai.'),
  ('seo_title', 'Temp Email — Alamat Email Sementara'),
  ('seo_description', 'Buat alamat email sementara dalam hitungan detik. Terima pesan tanpa mendaftar, alamat kedaluwarsa otomatis.'),
  ('og_image', ''),
  ('imap_host', ''),
  ('imap_port', '993'),
  ('imap_encryption', 'ssl'),
  ('imap_username', ''),
  ('imap_password', ''),
  ('imap_mailbox', 'INBOX'),
  ('cleanup_days', '7'),
  ('allow_attachments', '1'),
  ('max_attachment_mb', '10')
ON DUPLICATE KEY UPDATE v = VALUES(v);

-- Domain contoh. Ganti dengan domain catch-all Anda dari panel admin,
-- lalu hapus atau nonaktifkan baris contoh ini.
INSERT INTO tm_domains (domain, is_active) VALUES
  ('tempmail.example.com', 1)
ON DUPLICATE KEY UPDATE is_active = VALUES(is_active);

-- Admin awal: username "admin", kata sandi "admin123".
-- SEGERA ganti kata sandi ini setelah login pertama.
INSERT INTO tm_admins (username, password_hash) VALUES
  ('admin', '$2y$10$Q8wqb9sdJM9tl0RDbZsVPulsdC5aQyystD/Dh1QVEYXAMoiHKFkj6')
ON DUPLICATE KEY UPDATE username = VALUES(username);
