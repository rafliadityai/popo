# Receiving & PO Matching (PHP native + MySQL + SAP B1 Service Layer)

Butuh: PHP 8.0+ (ekstensi pdo_mysql, curl, mbstring) dan MySQL/MariaDB. Tanpa Composer dan tanpa artisan.

## Setup
1. Import database:   mysql -u root -p < schema.sql
2. Edit config.php (DB dan SAP: base_url, company_db, username, password). Jangan di-commit.
3. Buat user:   php create_user.php admin passwordkuat "Admin" admin
                php create_user.php gudang1 passwordkuat "Operator Gudang" operator
4. Jalankan (uji lokal):   php -S 0.0.0.0:8080 -t public
   Produksi: arahkan document root Apache/Nginx ke folder `public/` saja.
5. Buka http://localhost:8080 lalu login.

## Alur
Cari PO -> Mulai Receiving -> scan barcode (Enter) -> hijau semua: Push ke SAP.
Ada selisih (kuning/merah): Ajukan Approval -> Supervisor approve + catatan -> Push (partial).
Barcode belum terdaftar: Supervisor petakan di menu Barcode.

## Struktur
public/   halaman web (login, index, start, scan, api, barcodes)
src/      bootstrap.php, Sap.php (Service Layer via cURL), Receiving.php (logika)
config.php, schema.sql, create_user.php  (di luar document root)

## Catatan
- Uji dulu di company DB test SAP. Cek BaseType=22 dan BaseLine = LineNum PO.
- Item dengan Batch/Serial belum ditangani di payload GRPO.
- Kalau push timeout tapi GRPO sudah terbentuk di SAP, cek dulu GRPO berisi receiving_no di Comments sebelum retry.
