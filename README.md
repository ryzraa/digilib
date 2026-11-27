# DIGILIB — Distributed Digital Library

Starter project DIGILIB menggunakan PHP Native + MySQL (XAMPP) agar mudah dijalankan untuk tugas kuliah. Fitur inti: registrasi OTP email, login, katalog, CRUD buku/kategori, peminjaman 7 hari, pengembalian, rak buku, PDF reader terproteksi, dashboard admin, dan konfigurasi dua node melalui Docker + Nginx.

## 1. Kebutuhan
- PHP 8.1+ dengan ekstensi PDO, pdo_mysql, fileinfo
- XAMPP (Apache + MySQL)
- Composer (opsional, untuk PHPMailer)
- Browser modern

## 2. Menjalankan di XAMPP
1. Ekstrak folder `DIGILIB` ke `C:\xampp\htdocs\digilib`.
2. Jalankan Apache dan MySQL dari XAMPP Control Panel.
3. Buka `http://localhost/phpmyadmin`.
4. Import `database/schema.sql`.
5. Periksa `config.php`, sesuaikan DB_HOST, DB_USER, DB_PASS bila diperlukan.
6. Pastikan folder `storage/books` dapat ditulis oleh Apache.
7. Atur `upload_max_filesize=25M` dan `post_max_size=27M` di `php.ini` XAMPP, lalu restart Apache.
8. Buka `http://localhost/digilib/`.

## 3. Membuat akun admin
Buka terminal di folder project dan jalankan:
`php setup_admin.php admin@digilib.local ChangeMe123! Administrator`

Login admin:
- Email: `admin@digilib.local`
- Password: `ChangeMe123!`

Segera ganti password setelah login. Perintah setup_admin dapat digunakan ulang untuk mengganti password admin.

## 4. Mengaktifkan OTP email
1. Jalankan `composer install` di folder project.
2. Isi konfigurasi SMTP di `config.php` atau environment:
   - SMTP_HOST=smtp.gmail.com
   - SMTP_PORT=587
   - SMTP_USER=alamat Gmail
   - SMTP_PASS=Google App Password
   - SMTP_FROM=alamat Gmail
3. Untuk Gmail, gunakan App Password setelah mengaktifkan 2-Step Verification. Jangan gunakan password Gmail utama.
4. Jika SMTP belum diatur, aplikasi menampilkan OTP pengembangan lokal pada halaman verifikasi. Mode ini hanya untuk localhost, jangan dipakai di server publik.

## 5. PDF dan peminjaman
- Admin menambah buku dan mengunggah PDF.
- File tersimpan di `storage/books`, bukan di folder publik.
- Anggota meminjam buku selama 7 hari.
- Reader memeriksa status dan tanggal kedaluwarsa setiap kali file diminta.
- Tombol unduh tidak disediakan. Browser tetap tidak dapat dijamin bebas screenshot atau metode salin lainnya.

## 6. Auto-expire
Jalankan secara berkala melalui Windows Task Scheduler atau cron:
`php cron_expire.php`
Contoh Linux cron setiap 5 menit:
`*/5 * * * * php /path/to/DIGILIB/cron_expire.php`

Reader juga memeriksa expiry secara langsung sehingga akses ditolak walaupun scheduler belum berjalan.

## 7. Mode distribusi dengan Docker + Nginx
Mode ini menggunakan MySQL container tersendiri (bukan MySQL XAMPP), dua instance aplikasi yang sama, shared database dan shared file storage.
1. Pastikan Docker Desktop aktif.
2. Dari folder project jalankan: `docker compose up --build -d`
3. Buka `http://localhost:8080`.
4. Untuk membuat admin, jalankan:
   `docker compose exec app1 php setup_admin.php admin@digilib.local ChangeMe123! Administrator`
5. Untuk memeriksa node, endpoint aplikasi `/health` tersedia pada masing-masing container jika endpoint health sudah diaktifkan pada deployment. Halaman monitoring lokal akan mencoba `/node1/health` dan `/node2/health`; sesuaikan routing Nginx jika ingin menampilkan status live.

## 8. Catatan arsitektur dan batasan starter
- Dua container aplikasi menjalankan kode yang sama dan berbagi database MySQL serta folder storage. Nginx membagi request ke dua instance.
- Untuk tugas kuliah, dokumentasikan pengujian: tambah buku melalui satu node lalu baca dari node lain; peminjaman bersamaan untuk lisensi terakhir; matikan satu node dan amati layanan node lain.
- Konfigurasi Docker adalah contoh demonstrasi lokal. Untuk produksi online, ganti semua password, aktifkan HTTPS, batasi akses database, gunakan backup, dan konfigurasi SMTP.
- Jangan gunakan buku berhak cipta tanpa izin distribusi.
- Ini adalah starter project akademik yang perlu diuji di lingkunganmu sebelum presentasi. Tidak ada jaminan aplikasi sudah cocok dengan setiap konfigurasi XAMPP/hosting.
