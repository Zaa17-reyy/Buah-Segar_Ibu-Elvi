# Buah Segar Ibu Elvi — PHP + MySQL + Midtrans Sandbox

## Persiapan XAMPP
1. Salin folder `buah-segar-ibu-elvi-php` ke `C:\xampp\htdocs\`.
2. Jalankan Apache dan MySQL dari XAMPP Control Panel.
3. Buka `http://localhost/phpmyadmin`.
4. Pilih tab Import, lalu import `database/schema.sql` dan setelah itu `database/seed.sql`.
5. Buka `config.php`, sesuaikan DB jika password MySQL root Anda tidak kosong.
6. Isi `midtrans.server_key` dan `midtrans.client_key` dengan kredensial **Sandbox** dari dashboard Midtrans.
7. Pastikan ekstensi PHP `curl` dan `pdo_mysql` aktif di XAMPP.
8. Buka `http://localhost/buah-segar-ibu-elvi-php/`.

## Endpoint
- `GET /api/config` — mengirim Client Key untuk Snap.js.
- `POST /api/pay` — menyimpan order dan membuat transaksi Snap.
- `POST /api/check/{orderCode}` — mengambil status transaksi dari Midtrans dan memperbarui database.
- `POST /api/notification` — webhook notifikasi Midtrans (untuk lingkungan yang dapat diakses Midtrans).
- `GET /api/orders` — daftar pesanan untuk integrasi panel admin.

## Penting
- Server Key hanya disimpan di `config.php` (lokal). Jangan pernah taruh Server Key di `app.js`.
- Sandbox tetap menggunakan `https://app.sandbox.midtrans.com` dan `https://api.sandbox.midtrans.com`.
- Callback browser bukan bukti pembayaran final; status diverifikasi lagi ke API status Midtrans.
- Untuk webhook dari Midtrans, localhost tidak dapat diakses langsung. Gunakan URL publik HTTPS saat pengujian webhook; selama lokal, frontend memanggil endpoint check setelah callback Snap.
- Tampilan HTML, CSS, dan JavaScript toko dipertahankan dari file sumber. Integrasi lama yang mengarah ke endpoint Node.js sekarang diarahkan ke route PHP melalui `.htaccess`.
- Panel admin yang sudah tertanam pada tampilan asli masih menggunakan penyimpanan browser untuk pengaturan/katalog; pesanan checkout disimpan di MySQL. Endpoint daftar pesanan tersedia untuk tahap penyambungan panel admin.
