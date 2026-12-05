# Fitur Temp Email

Semua fitur berikut benar-benar ada di kode.


## Alamat Sementara

1. Alamat acak dibuat otomatis saat halaman dibuka
2. Alamat aktif dipulihkan dari penyimpanan browser
3. Tombol ganti alamat acak baru
4. Alamat custom dengan username pilihan
5. Pilihan domain dari daftar domain aktif admin
6. Validasi format username custom
7. Kata terlarang username dari admin
8. Username custom harus unik
9. Nama custom kedaluwarsa lama bisa dipakai ulang
10. Pilihan masa berlaku saat membuat alamat
11. Salin alamat satu klik
12. Fallback salin bila clipboard ditolak
13. Toast konfirmasi salin
14. QR code alamat
15. Bagikan alamat lewat menu bagikan perangkat
16. Fallback bagikan menjadi salin
17. Hitung mundur masa berlaku langsung
18. Progress bar sisa masa berlaku
19. Perpanjang +10 menit
20. Perpanjang +30 menit
21. Perpanjang +60 menit
22. Batas perpanjangan maksimum dari admin
23. Alamat kedaluwarsa ditolak dengan pesan jelas
24. Perpanjang menghidupkan alamat yang baru kedaluwarsa
25. Token rahasia per alamat untuk akses inbox

## Inbox

26. Polling inbox otomatis tiap 10 detik
27. Polling jeda saat tab tersembunyi
28. Polling lanjut saat tab aktif lagi
29. Indikator memeriksa email baru
30. Tombol refresh manual
31. Daftar pengirim, subjek, dan preview
32. Waktu relatif Bahasa Indonesia
33. Badge email belum dibaca
34. Hitungan email belum dibaca
35. Ikon dan jumlah lampiran
36. Pencarian inbox dengan debounce
37. Filter semua email
38. Filter belum dibaca
39. Filter sudah dibaca
40. Filter ber-lampiran di API
41. Urut terbaru
42. Urut terlama
43. Avatar inisial pengirim
44. Skeleton loading inbox
45. Empty state inbox kontekstual
46. Notifikasi browser email baru opsional
47. Izin notifikasi diminta dari toggle
48. Bunyi email baru opsional
49. Sinkronisasi IMAP saat polling
50. Throttle sinkronisasi IMAP 15 detik
51. Dedupe email masuk berdasarkan uid

## Membaca Email dan Lampiran

52. Buka email di modal responsif
53. Tab tampilan HTML email
54. HTML email hanya di iframe sandbox kosong
55. Tab tampilan teks email
56. Sanitasi HTML email anti-XSS di server
57. Hapus script dari HTML email
58. Hapus iframe dan form dari HTML email
59. Hapus atribut on* dari HTML email
60. Blokir tautan javascript: di email
61. Paksa rel aman pada tautan email
62. Tandai email sudah dibaca saat dibuka
63. Tandai baca manual
64. Tandai belum dibaca
65. Tandai semua dibaca lewat API
66. Hapus satu email dengan konfirmasi
67. Hapus semua email dengan konfirmasi
68. Daftar lampiran dengan nama dan ukuran
69. Unduh lampiran lewat gateway token
70. Header unduhan lampiran aman
71. Batas ukuran lampiran dari admin
72. Lampiran bisa dimatikan admin
73. Parsing lampiran base64 dan quoted-printable

## Demo, Riwayat, Favorit, Statistik

74. Mode demo jelas ber-badge DEMO
75. Inbox contoh Bahasa Indonesia saat demo
76. Email demo bisa dibuka
77. Email demo bisa dihapus dan ditandai
78. Lampiran demo bisa diunduh sebagai teks
79. Domain contoh untuk mode demo
80. Riwayat alamat di localStorage
81. Klik riwayat untuk memakai alamat lagi
82. Hapus riwayat alamat
83. Favorit alamat dengan bintang
84. Seksi favorit tersendiri
85. Favorit tetap disimpan saat riwayat dihapus
86. Statistik pribadi alamat dibuat
87. Statistik pribadi email diterima unik
88. Statistik publik total alamat
89. Statistik publik total email
90. Statistik publik total domain
91. Halaman bantuan dan FAQ accordion
92. Halaman kebijakan privasi
93. Halaman syarat penggunaan

## Tampilan dan Pengalaman

94. Desain SaaS modern terang putih dan slate
95. Aksen indigo-violet lembut tanpa neon
96. Gradient halus pada hero
97. Kartu rounded besar
98. Bayangan lembut
99. Animasi masuk halus
100. Mode malam toggle bulan/matahari
101. Mode malam tersimpan di localStorage
102. Default tema mengikuti prefers-color-scheme
103. Anti-kedip tema saat halaman dimuat
104. Responsif HP tanpa overflow
105. Grid auto-fit aman layar kecil
106. Modal dibatasi viewport dan bisa scroll
107. Tabel scroll hanya di dalam wadah
108. Banner pengumuman dari admin
109. Slot iklan header dari admin
110. Slot iklan sidebar dari admin
111. Slot iklan footer dari admin
112. Banner mode maintenance
113. Nama situs dan tagline dari admin
114. Logo teks dari admin
115. Warna aksen situs dari admin
116. Footer dari admin
117. Tombol kembali ke atas
118. Toast notifikasi aksi
119. Manifest web app
120. Halaman bantuan, privasi, syarat desain sama

## Keamanan

121. Prepared statement semua query
122. Password admin password_hash
123. Sesi admin httponly
124. Sesi admin SameSite Lax
125. CSRF token semua POST admin
126. Lockout login admin 5 gagal 15 menit
127. Rate limit login admin
128. Rate limit buat alamat per jam
129. Rate limit polling per menit
130. Batas alamat per IP
131. Blokir IP dari admin
132. IP tidak bisa memblokir dirinya sendiri
133. Hash IP dengan HMAC app_secret
134. Token alamat disimpan sebagai hash sha256
135. Header keamanan HTTP
136. Respons API no-store
137. Config PHP diblokir dari web
138. File SQL dan markdown diblokir dari web
139. Folder database diblokir dari web
140. Escape semua teks dari API di frontend
141. Validasi domain aktif saat buat alamat
142. Validasi rentang pengaturan admin
143. Password IMAP tidak pernah dikirim ke frontend
144. Password IMAP termask di panel admin
145. Export pengaturan memask password IMAP
146. Log aktivitas aksi penting admin

## Admin: Umum, Domain, IMAP

147. Panel admin tersembunyi tanpa link publik
148. Akses admin Ctrl+Shift+A
149. Akses admin hash #admin
150. Akses admin klik logo 5 kali
151. Login admin
152. Logout admin
153. Peringatan ganti password bawaan
154. Dashboard kartu statistik
155. Grafik batang 7 hari alamat vs pesan
156. Domain terpopuler di dashboard
157. Tombol muat ulang dashboard
158. Atur nama situs
159. Atur tagline
160. Atur logo teks
161. Color picker aksen dengan pratinjau
162. Atur pengumuman banner
163. Toggle mode maintenance
164. Atur footer
165. Tambah domain email
166. Hapus domain email
167. Aktif/nonaktif domain email
168. Atur host IMAP
169. Atur port IMAP
170. Atur enkripsi IMAP ssl/tls/none
171. Atur username dan password IMAP
172. Atur mailbox IMAP
173. Tes koneksi IMAP dari panel
174. Mode statis admin dengan badge demo
175. Pengaturan statis tersimpan localStorage dan berpengaruh ke situs

## Admin: Batas, SEO, Iklan, Keamanan, Backup

176. Atur masa berlaku default
177. Atur masa berlaku maksimum
178. Toggle alamat custom
179. Atur batas alamat per IP
180. Atur rate limit buat alamat
181. Atur rate limit polling
182. Atur kata terlarang username
183. Atur hari pembersihan kedaluwarsa
184. Toggle lampiran
185. Atur ukuran maksimum lampiran
186. Tombol bersihkan kedaluwarsa sekarang
187. Atur SEO title
188. Atur SEO meta description
189. Atur gambar Open Graph
190. Kode iklan header
191. Kode iklan sidebar
192. Kode iklan footer
193. Daftar IP terblokir
194. Tambah blokir IP dengan alasan
195. Hapus blokir IP
196. Ganti password sendiri wajib password lama
197. Tambah admin baru
198. Hapus admin lain
199. Admin terakhir tidak bisa dihapus
200. Status installer di panel
201. Kunci ulang installer dari panel
202. Buka kunci installer dengan konfirmasi ketik
203. Tabel log aktivitas
204. Export pengaturan JSON
205. Import pengaturan JSON upload
206. Import pengaturan JSON paste

## Installer cPanel

207. Installer 6 langkah satu halaman
208. Desain installer terang modern tanpa neon
209. Progress bar dan label langkah
210. Teks installer pendek to-the-point
211. Mode malam di installer
212. Responsif HP tanpa overflow
213. Cek syarat PHP 8.0+
214. Cek pdo_mysql, json, mbstring wajib
215. Ekstensi imap dan openssl opsional tidak memblokir
216. Tes koneksi database AJAX
217. Import SQL bawaan otomatis
218. Upload SQL sendiri maks 10 MB
219. Allowlist ekstensi file SQL
220. Split SQL aman kutip dan komentar
221. Buat admin dengan password_hash
222. Konfirmasi password admin
223. Pengaturan nama situs saat install
224. Domain email pertama saat install
225. Domain contoh dinonaktifkan setelah install
226. Masa berlaku default saat install
227. Tulis config.php chmod 0600
228. app_secret acak per instalasi
229. Penanda ganda install.lock dan php/installed.lock
230. Verifikasi config dan lock benar-benar tertulis
231. Invalidate opcache config setelah ditulis
232. Halaman terkunci setelah terinstal
233. Tombol Buka Website dan Buka Admin
234. Pengingat hapus folder install
235. Header no-store installer anti balik ke wizard

## Backend, API, Database

236. PHP dan MySQL untuk cPanel
237. 9 tabel InnoDB utf8mb4
238. Foreign key cascade pesan dan lampiran
239. Index rate limit dan pencarian
240. Seed 29 pengaturan default
241. Seed domain contoh aktif
242. Seed admin bawaan
243. API status situs
244. API buat alamat
245. API inbox dengan cari/filter/urut
246. API baca pesan
247. API tandai dan hapus pesan
248. API perpanjang alamat
249. API unduh lampiran
250. API statistik publik
251. API admin lengkap 24 action
252. IMAP ekstensi PHP bila tersedia
253. Fallback klien socket IMAP
254. STARTTLS pada socket IMAP
255. Parser MIME rekursif
256. Decode header dan charset email
257. Maks 50 pesan per sinkronisasi
258. Rewrite URL privasi/syarat/bantuan tanpa .html
259. Blokir folder install hanya bila lock ada
260. Fallback demo bila database belum siap
261. Pembersihan alamat kedaluwarsa beserta cascade

Total: 261 fitur.
