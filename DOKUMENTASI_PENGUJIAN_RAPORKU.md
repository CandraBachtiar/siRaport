# Dokumentasi Pengujian Aplikasi RaporKu

## 1. Pendahuluan

RaporKu (siRaport) merupakan aplikasi untuk membantu pengelolaan data akademik, nilai, analisis perkembangan, deskripsi, rekap, dan rapor siswa. Pengujian dilakukan bertahap pada R9 sampai R12 untuk memeriksa perilaku aplikasi, integrasi database, alur browser, dan kondisi server utama.

Dokumen ini merangkum hasil yang tersedia pada repository dan catatan tahap terkait. Dokumen tidak menyatakan bahwa setiap fitur telah diuji melalui browser. Metode dan status setiap kelompok pengujian dijelaskan pada [Matriks Pengujian](MATRIKS_PENGUJIAN_RAPORKU.md).

## 2. Tujuan Pengujian

Pengujian bertujuan untuk:

1. Memastikan validasi, otorisasi, dan alur utama aplikasi bekerja sesuai kebutuhan.
2. Memastikan integritas relasi dan transaksi database terjaga.
3. Memastikan perubahan nilai memengaruhi fingerprint dan status validasi deskripsi secara tepat.
4. Memastikan halaman utama dapat digunakan oleh Admin, Guru, dan Wali Kelas pada lingkungan browser uji.
5. Memeriksa bahwa database utama tetap berada pada baseline akademik yang terdokumentasi.

## 3. Metode Pengujian

Pengujian menggunakan pendekatan **Black-Box Testing** untuk memeriksa respons aplikasi dari input, aksi pengguna, dan hasil yang terlihat tanpa bergantung pada detail implementasi internal. Pendekatan ini diterapkan terutama pada PHPUnit Feature Test, pengujian HTTP, dan Cypress.

Pengujian integrasi dan unit melengkapi Black-Box Testing. Unit Test memeriksa perhitungan terisolasi; pengujian MySQL memeriksa constraint, transaksi, locking, dan interaksi database yang tidak dapat dibuktikan secara memadai hanya melalui SQLite. Audit R12 menggunakan query baca saja untuk memeriksa server dan retensi data.

## 4. Tools dan Lingkungan

| Komponen | Lingkungan atau konfigurasi |
|---|---|
| Framework aplikasi | Laravel 13 |
| PHP | 8.3.27 |
| PHPUnit | PHPUnit 12.5; suite Feature dan Unit terdaftar pada `phpunit.xml` |
| Database PHPUnit | SQLite in-memory (`:memory:`) |
| MySQL integrasi | MySQL Community Server 8.0.43, `127.0.0.1:3306` |
| Database integrasi R10/R10.1 | `raporku_v3_concurrency` |
| Cypress | Cypress 16.2.1, Electron headless |
| Server browser uji | `http://127.0.0.1:8001` |
| Database browser uji | `raporku_v3_browser` |
| Server utama yang diaudit | `127.0.0.1:8000`, repository `D:\PPL\siRaport` |
| Database utama | `rapor_digital` |

PHPUnit suite standar memakai SQLite in-memory. Pengujian MySQL terpisah mengunci target database yang telah ditentukan dan menolak target utama. Cypress menggunakan server 8001 dan akun/data sintetis pada database browser uji; runner memverifikasi target sebelum pengujian serta memulihkan kredensial akun sintetis setelah suite selesai.

## 5. Jenis Pengujian

### 5.1 PHPUnit Feature dan Unit — R9

Suite mencakup autentikasi, otorisasi, pengelolaan data akademik, input dan analisis nilai, deskripsi rapor, rekap, riwayat wali kelas, penempatan siswa, kenaikan kelas, dan struktur database. Suite Feature dan Unit dipisahkan tetapi dijalankan oleh perintah standar `php artisan test`.

Hasil run R9 yang menjadi sumber laporan: **512 Feature Test dan 6 Unit Test; total 518 test, 3.295 assertions, seluruhnya lulus**. Konfigurasi database test adalah SQLite in-memory, bukan `rapor_digital`.

### 5.2 Integritas dan Concurrency MySQL — R10

Dua belas probe C01–C12 pada harness V3D memakai worker dan koneksi MySQL terpisah pada database khusus `raporku_v3_concurrency`. Probe memeriksa persaingan perubahan wali kelas dan penempatan siswa, row locking, konflik periode, penghapusan relasi yang dilindungi, dan rollback transaksi audit. Catatan menyatakan **12 skenario/probe PASS**. C09 juga memiliki verifikasi MySQL terfokus untuk guard `promotionLocked`; hasil concurrency dan guard akhir dilaporkan PASS.

### 5.3 Integrasi HTTP MySQL — R10.1

`RaporWorkflowHttpTest` berisi lima test pada target MySQL tetap. Setiap test menggunakan transaksi untuk fixture sintetis dan memverifikasi rollback serta kesamaan jumlah baris setelah test. Hasil yang dilaporkan: **5 test lulus dan 52 assertions**. Skenario mencakup cetak rapor lengkap, pemblokiran ketika nilai belum lengkap, perubahan nilai/sumber asesmen yang membuat deskripsi stale, validasi ulang untuk memulihkan cetak, otorisasi wali aktif, guru tanpa kewenangan, dan akses historis read-only.

### 5.4 Browser Cypress — R11 dan R11.1

Empat spec mencakup 17 skenario pada server 8001 dan database sintetis `raporku_v3_browser`. R11 menemukan tujuh kegagalan yang berasal dari selector/ekspektasi test, kombinasi fixture yang tidak sesuai, representasi desimal, dan pergantian/cache sesi login. Spec serta helper diperbaiki tanpa perubahan production code. Pengujian fokus atas tiga spec terkait lulus 14/14; suite penuh setelah perbaikan lulus **17/17**.

Skenario browser meliputi login Admin/Guru, autentikasi publik, dashboard dan akses menu, input nilai termasuk rentang dan pemulihan nilai, analisis kelas/individual, navigasi kembali dari rincian, rekap, preview/status rapor, deskripsi, serta pembatasan akses dan riwayat wali kelas.

### 5.5 Audit server utama — R12

Audit R12 bersifat read-only. Port 8000 dan 8001 aktif; aplikasi utama berasal dari repository `D:\PPL\siRaport`. Database utama teridentifikasi sebagai MySQL 8.0.43, `rapor_digital`, dengan **30 migration Ran dan 0 Pending**. Fingerprint 12 tabel akademik cocok dengan baseline V3E.

Pemeriksaan visual/browser pada server utama tidak dilakukan. `.env` menunjukkan `SESSION_DRIVER=database`, sehingga GET halaman dapat membuat atau memperbarui baris sesi pada database utama dan tidak sesuai dengan batasan audit read-only.

## 6. Prosedur Pengujian

1. Menjalankan suite standar PHPUnit dengan `php artisan test`; koneksi test diarahkan ke SQLite in-memory melalui `phpunit.xml`.
2. Menjalankan suite MySQL terpisah dengan konfigurasi tetap pada `phpunit.mysql.xml`; precondition memverifikasi host, port, versi MySQL, schema, migration, dan periode aktif.
3. Menjalankan probe concurrency pada `raporku_v3_concurrency`, memverifikasi koneksi dan lock wait dari worker berbeda.
4. Menjalankan test HTTP MySQL dengan transaksi fixture; teardown melakukan rollback dan membandingkan jumlah baris serta tanggal periode.
5. Menyiapkan akun browser sintetis secara lokal, menjalankan preflight untuk server dan database 8001, lalu menjalankan seluruh spec Cypress. Runner memulihkan hash akun dan menghapus environment variable serta berkas pemulihan.
6. Memeriksa server utama dengan identifikasi proses, `migrate:status`, query baca saja atas jumlah baris dan fingerprint, serta pemeriksaan route/source. Tidak mengirim request browser yang berisiko menulis sesi database.

Perintah utama yang terdokumentasi:

```powershell
php artisan test
vendor/bin/phpunit -c phpunit.mysql.xml
npm.cmd run test:browser:prepare
npm.cmd run test:browser
```

Untuk Cypress, jalankan dari root repository. Gunakan runner pemulihan akun bila proses terhenti sebelum cleanup dan verifikasi target tetap database browser sebelum menjalankan ulang. R10 concurrency dijalankan melalui harness terisolasi yang terdokumentasi pada `PROGRESS_V3D.local.md`.

## 7. Hasil Pengujian

| Tahap | Cakupan | Hasil yang dilaporkan |
|---|---|---|
| R9 | PHPUnit Feature dan Unit | 518 test; 3.295 assertions; seluruhnya PASS |
| R10 | Integritas/locking/concurrency MySQL | 12 skenario/probe PASS |
| R10.1 | Integrasi HTTP MySQL | 5 test; 52 assertions; seluruhnya PASS |
| R11.1 | Cypress pada database browser uji | 17 PASS; 0 FAIL; 0 NOT RUN |
| R12 | Audit read-only server/database utama | 30 Ran; 0 Pending; fingerprint akademik cocok; selisih satu row `sessions` |

Angka test dari lapisan berbeda tidak dijumlahkan menjadi satu jumlah test unik. Audit R12 adalah verifikasi operasional, bukan test suite tambahan.

## 8. Kesimpulan dan Keterbatasan

Bukti R9–R11.1 menunjukkan suite otomatis lulus pada target test masing-masing: SQLite in-memory, MySQL terisolasi, dan server browser uji. R12 memastikan database utama berada pada versi migration yang diharapkan dan data akademik cocok dengan baseline V3E.

Ada satu tambahan row pada tabel `sessions` dibanding baseline V3E (saat audit: 2; baseline: 1). Asal perbedaan tersebut belum diketahui. Fingerprint akademik tetap cocok. Pemeriksaan visual halaman server utama 8000 belum dilakukan karena konfigurasi sesi menggunakan database dan akses browser dapat menulis ke database utama. R13 dan R14 tidak dijalankan sebagai tahap terpisah; dokumen ini merangkum bukti aktual R9–R12, bukan hasil pengujian baru.

Angka agregat R9 dan R10.1 pada dokumen ini mengikuti hasil tahap yang diberikan sebagai sumber. File log mentah PHPUnit untuk angka assertions tersebut tidak ditemukan dalam artefak repository, sehingga angka assertions tidak dihitung ulang pada finalisasi dokumentasi. Jumlah test PHPUnit dapat dicocokkan dengan konfigurasi dan struktur test; bukti kelulusan tetap merujuk pada laporan run tahap terkait.

## 9. Referensi Artefak

- Konfigurasi PHPUnit: `phpunit.xml` dan `phpunit.mysql.xml`.
- Test HTTP MySQL: `tests/MySqlIntegration/RaporWorkflowHttpTest.php`.
- Harness concurrency: `tests/Concurrency/V3DConcurrencyHarness.php` dan `PROGRESS_V3D.local.md`.
- Panduan MySQL: `MYSQL_INTEGRATION_TESTING.local.md`.
- Panduan Cypress: `R11_BROWSER_TESTING.local.md`.
- Checkpoint migration utama: `PROGRESS_V3E.local.md`.
- Screenshot dan video browser: `cypress/screenshots/` dan `cypress/videos/`.
