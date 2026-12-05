<?php
/**
 * Temp Email — Contoh konfigurasi (TEMPLATE, bukan config aktif).
 *
 * File aktif adalah php/config.php — file itu DITULIS OTOMATIS oleh
 * wizard installer saat instalasi pertama. Formatnya sama persis
 * dengan file ini: satu array yang di-return.
 *
 * Instalasi manual (tanpa wizard):
 *   1. Salin file ini menjadi php/config.php
 *   2. Isi 'installed' => true dan kredensial database di bawah
 *   3. Import database/schema.sql lewat phpMyAdmin
 *   4. Buat install.lock di root + php/installed.lock
 *
 * Di cPanel: buat database + user di menu "MySQL Databases",
 * lalu isi db_name, db_user, db_pass sesuai yang dibuat di sana.
 *
 * JANGAN pernah menampilkan isi config.php ke pengunjung.
 * Akses langsung ke file ini diblokir oleh .htaccess.
 */

return [
    // Tandai true hanya bila instalasi sudah selesai.
    'installed' => false,

    // Kredensial database MySQL.
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => '',
    'db_user' => '',
    'db_pass' => '',
    'db_charset' => 'utf8mb4',

    // Nama cookie sesi panel admin.
    'session_name' => 'TEMPMAIL_ADMIN',

    // Kunci rahasia per instalasi (diisi acak oleh installer).
    // Dipakai untuk hash IP dan token sesi. Jangan dibagikan.
    'app_secret' => '',
];
