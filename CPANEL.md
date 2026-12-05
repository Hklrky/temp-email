# Panduan cPanel — Temp Email

## 1. Siapkan subdomain dan database

1. cPanel → **Domains** → buat subdomain, misalnya `mail.domainmu.id`
   (atau pakai domain utama bila situs ini memang di root).
2. cPanel → **MySQL Databases** → buat database + user, beri **All Privileges**.
   Catat nama database, user, dan password-nya.

## 2. Upload file

Upload semua isi folder proyek ini ke document root subdomain tersebut
(biasanya `public_html/mail/`), lalu extract bila memakai ZIP.
Pastikan file tersembunyi `.htaccess` ikut ter-upload.

## 3. Jalankan installer

Buka `https://mail.domainmu.id/install/` dan ikuti 6 langkah:
syarat server → koneksi database → import SQL → buat admin →
pengaturan situs + domain email pertama → selesai.

Setelah selesai, website langsung bisa dibuka. **Hapus folder `install/`**
dari File Manager demi keamanan.

Login admin tersembunyi: `Ctrl+Shift+A` / `#admin` / klik logo 5 kali.
Bawaan `admin` / `admin123`, ganti segera di tab Keamanan.

## 4. Arahkan email masuk (MX + catch-all) — bagian terpenting

Temp email hanya bekerja bila semua email ke domainmu masuk ke satu mailbox:

1. cPanel → **Email Accounts** → buat mailbox, misalnya `catch@domainmu.id`,
   beri password kuat. Ini mailbox yang akan dibaca situs lewat IMAP.
2. cPanel → **Default Address** → pilih domainmu → **Forward to email address**
   → isi `catch@domainmu.id`. Inilah catch-all: email ke alamat apa pun
   yang tidak terdaftar (termasuk alamat sementara acak) masuk ke mailbox itu.
3. cPanel → **Zone Editor** → pastikan record **MX** domainmu menunjuk ke
   server hosting ini (biasanya sudah benar bila email cPanel dipakai).
   Bila domain email berbeda dari domain situs, MX domain email itulah yang
   harus menunjuk ke server ini.
4. Tunggu propagasi DNS (beberapa menit sampai beberapa jam).

Domain email yang dipakai alamat sementara harus domain yang catch-all-nya
diatur di atas. Tambahkan domain itu di panel admin → tab **Domain & IMAP**.

## 5. Isi IMAP di panel admin

Tab **Domain & IMAP**:

- Host: biasanya `mail.domainmu.id` (atau host yang tertera di
  Email Accounts → Connect Devices)
- Port: `993`, Enkripsi: `ssl`
- Username: `catch@domainmu.id`, Password: password mailbox tadi
- Mailbox: `INBOX`

Klik **Tes Koneksi**. Bila berhasil, badge DEMO hilang dan inbox membaca
email asli. Uji: buat alamat sementara di situs, kirim email ke alamat itu
dari email lain, tunggu polling (±10 detik) — email harus muncul.

## 6. Cron pembersihan (disarankan)

cPanel → **Cron Jobs** → tambah cron harian yang membuka endpoint cleanup
admin tidak bisa tanpa login, jadi gunakan tombol **Bersihkan Kedaluwarsa**
di tab Alamat & Batas secara berkala, atau jadwalkan penghapusan lewat
phpMyAdmin. Alamat kedaluwarsa tetap ditolak inbox-nya walau belum dibersihkan.

## Masalah umum

- **Badge DEMO masih tampil** → IMAP belum terisi/tes gagal, atau database
  belum terhubung. Cek tab Domain & IMAP.
- **Email uji tidak masuk** → catch-all belum diatur, MX belum propagasi,
  atau domain alamat sementara beda dengan domain catch-all.
- **Balik ke installer** → pastikan `install.lock` dan `php/installed.lock`
  ada; jangan timpa `php/config.php` hasil installer saat upload ulang.
- **Tes koneksi IMAP gagal** → coba port 143 + enkripsi tls, periksa host
  di Connect Devices, dan pastikan password mailbox benar.
