# Temp Email

Website email sementara modern untuk cPanel: PHP + MySQL, desain SaaS terang
indigo-violet (tanpa neon), mode malam, inbox polling, lampiran, panel admin
tersembunyi yang mengatur segalanya, dan installer 6 langkah.

**261 fitur** — daftar lengkap di [FEATURES.md](FEATURES.md).
Panduan pasang di cPanel: [CPANEL.md](CPANEL.md).

## Cara kerja

1. Pengunjung mendapat alamat sementara acak (atau custom) di domain pilihan admin.
2. Email yang masuk ke mailbox **catch-all** domain itu dibaca lewat IMAP
   (pengaturan di panel admin) dan ditampilkan di inbox pengunjung.
3. Alamat kedaluwarsa sesuai masa berlaku; data lama dibersihkan otomatis/manual.

Bila IMAP/database belum dikonfigurasi, situs berjalan dalam **mode demo**
dengan inbox contoh yang jelas ditandai DEMO, jadi tampilan tetap bisa dicoba.

## Akses admin

Panel admin tersembunyi, tanpa link publik:

- `Ctrl+Shift+A`, atau
- tambahkan `#admin` di akhir URL, atau
- klik logo 5 kali.

Login bawaan: `admin` / `admin123` — **ganti segera** setelah install.

## Struktur

- `index.html`, `help.html`, `privacy.html`, `terms.html` — halaman publik
- `admin.html` + `js/admin.js` — panel admin
- `css/style.css`, `js/app.js`, `js/theme.js` — tampilan dan logika frontend
- `php/api.php` — API publik, `php/admin-api.php` — API admin
- `php/imap.php` — pembaca email masuk (ekstensi IMAP / socket fallback)
- `install/` — installer pertama kali
- `database/schema.sql` — skema MySQL

## Catatan jujur

Kode PHP belum dites runtime di mesin pembuat (tidak ada PHP di sana);
verifikasi yang dilakukan bersifat statis. Wajib tes sekali di cPanel:
jalankan installer, login admin, ganti password, isi IMAP, kirim email uji
ke alamat sementara, dan pastikan masuk ke inbox.
