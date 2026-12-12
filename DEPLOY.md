# Panduan Deploy CampusOps

## 1. Kebutuhan server
- PHP 8.1+ dengan ekstensi `pdo_mysql`, `fileinfo`, `mbstring`
- MySQL 5.7+ / MariaDB 10.4+ (tabel harus **InnoDB**)
- Apache (mod_rewrite) atau Nginx + PHP-FPM
- HTTPS sangat disarankan (cookie sesi otomatis diberi flag `Secure` bila HTTPS)

## 2. Upload kode
Arahkan **document root ke folder `public/`**. Jika hosting hanya bisa menunjuk ke folder proyek
(XAMPP `htdocs/campusops`, `public_html`), file `.htaccess` di root sudah memblokir `config/`, `includes/`,
`database/`, `.git`, `.env` dan meneruskan semua request ke `public/`.

**Nginx** (tidak membaca `.htaccess`), contoh minimal:
```nginx
root /var/www/campusops/public;
index index.php;
client_max_body_size 64M;
location ~ ^/uploads/.*\.(php|phtml|phar)$ { deny all; }
location ~ /\. { deny all; }
location ~ \.php$ { include fastcgi_params; fastcgi_pass unix:/run/php/php8.3-fpm.sock;
                    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; }
```

## 3. Database
```bash
mysql -u root -p -e "CREATE DATABASE campusops_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p campusops_db < database/schema.sql
```
Di shared hosting: buat database lewat panel (cPanel/Plesk), lalu import `schema.sql` lewat phpMyAdmin
(pilih database-nya dulu).

**Sudah punya database lama (versi sebelum perbaikan)?** Jalankan sekali (aman diulang):
```bash
php database/migrate.php
```
Script ini memperbaiki kolom `file_type` → `media_type`, mengubah tabel ke InnoDB, membuang data lampiran yatim,
dan membuat ulang foreign key `ON DELETE CASCADE`.

## 4. Konfigurasi `.env`
```bash
cp .env.example .env
```
```ini
APP_ENV=production
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=campusops_db
DB_USERNAME=user_db_anda
DB_PASSWORD=password_db_anda
```
Semua yang mendaftar sendiri otomatis menjadi **Reporter** (tidak ada pilihan role) di semua environment. Role pengguna tidak bisa diubah dari halaman Profile; hanya Facilities Staff yang
bisa mengubahnya lewat **Manage users**.
Jika hosting tidak mengizinkan file `.env`, set variabel yang sama lewat panel environment hosting.

## 5. Akun Facilities Staff (administrator) & akun staf
Facilities Staff adalah satu-satunya role administrator (tidak ada role `admin` terpisah).
```bash
php database/create_admin.php "Nama Staff" staff@kampus.ac.id "PasswordKuat123"
```
Perintah yang sama dipakai untuk me-reset password Facilities Staff yang lupa (fitur Lupa Password tidak berlaku untuk Facilities Staff).
Login sebagai Facilities Staff → menu **Manage users** → form **Add User** untuk membuat akun Facilities Staff /
Field Technician dengan password sementara. Pengguna wajib mengganti password itu saat pertama login.
Role akun yang sudah ada juga bisa diubah dari tabel di halaman yang sama.
(Tanpa akses CLI: daftar sebagai Reporter lalu ubah rolenya lewat SQL:
`UPDATE users SET role='facilities_staff' WHERE email='...';`)

## 6. Izin folder upload
```bash
chown -R www-data:www-data public/uploads      # sesuaikan user web server
chmod -R 775 public/uploads
```
Jika folder tidak bisa ditulis, aplikasi menampilkan pesan jelas dan mencatat error ke log PHP.

## 7. Batas upload PHP
Aplikasi mengizinkan 3 foto (maks 8 MB/foto) + 1 video (maks 25 MB). Batas ini sudah diset otomatis oleh
`public/.htaccess` (mod_php) dan `public/.user.ini` (PHP-FPM/cPanel). Jika tetap kena batas 2 MB/8 MB,
ubah di `php.ini`: `upload_max_filesize = 30M`, `post_max_size = 64M`, lalu restart PHP-FPM/Apache.

## 8. Checklist setelah deploy
- [ ] Buka `/login.php` → tampil normal, bukan pesan "Koneksi database gagal"
- [ ] `https://domain/.env`, `/config/db.php`, `/database/schema.sql` → **403/404**
- [ ] Daftar akun Reporter → buat laporan + 1 foto → kode `TCK-YYYYMMDD-0001` muncul
- [ ] Login Facilities Staff → Facilities console, Technician tasks & Manage users tampil
- [ ] Buka `/health.php` → `{"status":"ok",...}`
- [ ] Halaman Profile menampilkan Role sebagai kolom read-only (tidak bisa diganti)
- [ ] Backup rutin database dan folder `public/uploads/`