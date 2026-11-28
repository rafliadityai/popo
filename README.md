# Receiving & PO Matching (PHP native + MySQL + SAP B1 Service Layer)

Butuh: PHP 8.0+ (ekstensi pdo_mysql, curl, mbstring) dan MySQL/MariaDB. Tanpa Composer dan tanpa artisan.

## Setup
1. Import database:   mysql -u root -p < schema.sql
2. Edit config.php untuk koneksi database.
3. Buat user:   php create_user.php admin passwordkuat "Admin" admin
                php create_user.php gudang1 passwordkuat "Operator Gudang" operator
4. Jalankan (uji lokal):   php -S 0.0.0.0:8080 -t .
   Produksi: arahkan document root Apache/Nginx ke folder proyek.
5. Buka http://localhost:8080 lalu login.

## Mode Demo dan SAP
- Aplikasi berjalan dalam `demo` mode secara default: PO `100001` berisi data contoh, tiap item memiliki qty 1, dan ItemCode bisa dipakai sebagai barcode.
- Tombol push hanya membuat simulasi lokal; tidak ada request yang dikirim ke SAP. Header menampilkan `MODE DEMO · SAP NONAKTIF`.
- Untuk beralih ke SAP, ubah `sap.mode` di `config.php` menjadi `sap`, lalu isi host, company DB, username, dan password Service Layer yang benar. Jangan commit kredensial.

## Akses dari HP / Tablet
- Pastikan server dan perangkat berada pada jaringan Wi-Fi yang sama.
- Live scan membutuhkan HTTPS yang dipercaya browser dan izin kamera. HTTPS lokal memakai sertifikat self-signed; instal `assets/receiving-lan.cer` pada perangkat dan percayai sertifikat tersebut sebelum membuka `https://192.168.1.5/popo`.
- Di iPhone: buka file sertifikat untuk memasang profile, lalu **Settings > General > About > Certificate Trust Settings** dan aktifkan kepercayaan penuh untuk sertifikat receiving. Setelah itu buka alamat HTTPS di Safari dan izinkan kamera.
- Di Android, instal sertifikat CA dari pengaturan keamanan bila browser menolak akses kamera karena sertifikat lokal.
- Tekan **Scan Kamera** untuk live scan berkelanjutan. ZXing berjalan lokal; gambar kamera tidak dikirim ke layanan luar. Scanner USB/Bluetooth tetap didukung.

## Alur
Cari PO -> Mulai Receiving -> scan barcode (Enter) -> hijau semua: Push ke SAP.
Ada selisih (kuning/merah): Ajukan Approval -> Supervisor approve + catatan -> Push (partial).
Barcode belum terdaftar: Supervisor petakan di menu Barcode.

## Struktur
root     halaman web (login, index, start, scan, api, barcodes)
src/      bootstrap.php, Sap.php (Service Layer via cURL), Receiving.php (logika)
config.php, schema.sql, create_user.php  (di luar document root)

## Catatan
- Uji dulu di company DB test SAP. Cek BaseType=22 dan BaseLine = LineNum PO.
- Item dengan Batch/Serial belum ditangani di payload GRPO.
- Kalau push timeout tapi GRPO sudah terbentuk di SAP, cek dulu GRPO berisi receiving_no di Comments sebelum retry.
