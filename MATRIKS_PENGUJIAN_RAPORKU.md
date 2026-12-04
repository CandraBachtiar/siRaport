# Matriks Pengujian Aplikasi RaporKu

Matriks berikut berisi **37 skenario ringkasan** yang mewakili hasil uji R9–R12. Baris-baris PHPUnit tidak menggantikan daftar 518 test individual. Status metode dibedakan agar hasil PHPUnit/MySQL tidak disalahartikan sebagai hasil browser.

Status yang digunakan: **PASS** berarti hasil terlapor lulus pada metode yang dicantumkan; **NOT RUN** berarti metode atau lingkungan tersebut tidak diuji. Status browser untuk fitur utama tidak diasumsikan dari keberadaan Feature Test.

## Authentication

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| AUTH-01 | Authentication | Login Admin dan logout | Kredensial akun sintetis Admin; logout | Admin menuju dashboard Admin dan sesi berakhir setelah logout | Rute dashboard dan logout sesuai assertion | Cypress; PHPUnit Feature | PASS |
| AUTH-02 | Authentication | Login Guru dan logout | Kredensial akun sintetis Guru; logout | Guru menuju dashboard Guru dan sesi berakhir | Rute dashboard dan logout sesuai assertion | Cypress; PHPUnit Feature | PASS |
| AUTH-03 | Authentication | Kredensial salah dan akses guest | Login invalid; buka dashboard tanpa sesi | Pesan validasi tampil dan guest diarahkan ke login | Pesan invalid dan pengalihan terverifikasi | Cypress; PHPUnit Feature | PASS |

## Dashboard Admin dan Guru

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| DASH-01 | Dashboard Admin | Dashboard Admin menampilkan ringkasan | Login Admin lalu buka dashboard | Halaman dashboard dan ringkasan dapat diakses | Dashboard tampil pada browser uji; Feature Test juga tersedia | Cypress; PHPUnit Feature | PASS |
| DASH-02 | Dashboard Guru | Dashboard Guru dan navigasi | Login Guru, buka sidebar, periksa menu | Dashboard dan tautan workspace Guru tersedia | Dashboard dan menu tervalidasi di browser uji | Cypress; PHPUnit Feature | PASS |
| DASH-03 | Dashboard Admin dan Guru | Guru membuka halaman khusus Admin | Login Guru lalu akses dashboard Admin | Akses ditolak | Respons penolakan otorisasi terverifikasi | Cypress; PHPUnit Feature | PASS |

## Pengelolaan Data Akademik

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| AKA-01 | Pengelolaan data akademik | Kelola data Guru, siswa, dan kelas | Operasi formulir sesuai test pada data test | Validasi dan otorisasi diterapkan; data tersimpan sesuai relasi | Test controller Admin dan validasi terkait lulus | PHPUnit Feature | PASS; browser NOT RUN |
| AKA-02 | Pengelolaan data akademik | Kelola periode dan mata pelajaran | Buat/perbarui data melalui request test | Aturan input dan constraint unik ditegakkan | Test periode, mata pelajaran, dan struktur database lulus | PHPUnit Feature | PASS; browser NOT RUN |
| AKA-03 | Pengelolaan data akademik | Kelola penugasan Guru Mapel | Akses penugasan sesuai peran dan konteks | Assignment hanya dapat dikelola oleh pihak berwenang | Test controller dan policy/otorisasi lulus | PHPUnit Feature; MySQL probe | PASS; browser NOT RUN |
| AKA-04 | Pengelolaan data akademik | Impor data akademik | Unggah input valid/tidak valid pada test | Preview dan validasi menolak data keliru tanpa merusak data | Test impor Guru/siswa dan batas validasi lulus | PHPUnit Feature | PASS; browser NOT RUN |

## Input Nilai

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| NIL-01 | Input Nilai | Filter periode, mata pelajaran, kelas, dan penilaian | Pilih kombinasi fixture sintetis | Penilaian dan roster sesuai assignment | Roster sintetis tampil pada browser uji | Cypress; PHPUnit Feature | PASS |
| NIL-02 | Input Nilai | Batas bawah dan atas nilai | Masukkan nilai di bawah 0 dan di atas 100 | Validasi menolak nilai di luar rentang | Validitas input browser menunjukkan batas 0–100; validasi server diuji di Feature | Cypress; PHPUnit Feature | PASS |
| NIL-03 | Input Nilai | Simpan nilai dan pulihkan baseline | Simpan nilai sintetis lalu cleanup | Nilai tersimpan dan nilai asal dikembalikan | Simpan berhasil; cleanup mengembalikan nilai fixture | Cypress | PASS |

## Analisis Nilai

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| ANA-01 | Analisis Nilai | Analisis tingkat kelas | Pilih periode, mapel, dan kelas | Statistik kelas, grafik, distribusi sesuai nilai tersedia | Analisis kelas dan grafik tampil | Cypress; PHPUnit Feature | PASS |
| ANA-02 | Analisis Nilai | Analisis siswa individual | Pilih beberapa siswa satu per satu | Statistik, seri, dan distribusi mengikuti siswa yang dipilih | Pergantian V3F Siswa 1–3 terverifikasi | Cypress; PHPUnit Feature | PASS |
| ANA-03 | Analisis Nilai | Buka rincian dan kembali ke analisis | Buka rincian penilaian dari grafik | Konteks filter analisis dipertahankan saat kembali | Filter periode, mapel, dan kelas terverifikasi kembali | Cypress; PHPUnit Feature | PASS |

## Siswa Perlu Perhatian

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| SPA-01 | Siswa Perlu Perhatian | Identifikasi siswa berdasarkan hasil belajar | Gunakan nilai dan batas capaian pada fixture test | Siswa yang memenuhi aturan ditampilkan secara konsisten | Test service/controller terkait dilaporkan lulus | PHPUnit Feature | PASS; browser NOT RUN |
| SPA-02 | Siswa Perlu Perhatian | Filter dan otorisasi daftar perhatian | Minta data dalam assignment/peran berbeda | Data dibatasi sesuai konteks dan hak akses | Coverage Feature terkait service dan workspace lulus | PHPUnit Feature | PASS; browser NOT RUN |

## Rekap Nilai

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| REK-01 | Rekap Nilai | Rekap hasil per tujuan pembelajaran | Buka rekap assignment Guru | Ringkasan nilai sesuai penilaian dan tujuan | Rekap Matematika fixture tampil pada browser uji | Cypress; PHPUnit Feature | PASS |
| REK-02 | Rekap Nilai | Kelengkapan dan agregasi nilai | Evaluasi data bernilai dan belum bernilai | Nilai kosong tidak diperlakukan sebagai nilai 0 | Aturan agregasi diuji pada Feature dan alur analisis terkait | PHPUnit Feature | PASS; browser parsial |
| REK-03 | Rekap Nilai | Hak akses rekap | Guru mengakses assignment milik pihak lain | Akses dibatasi sesuai otorisasi | Test akses lintas assignment lulus | PHPUnit Feature | PASS; browser NOT RUN untuk lintas akun |

## Deskripsi Rapor

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| DES-01 | Deskripsi Rapor | Simpan deskripsi dan status validasi | Tulis dan validasi deskripsi pada fixture | Teks tersimpan dengan status validasi yang tepat | Test controller dan workflow HTTP lulus; browser hanya memeriksa workspace/status | PHPUnit Feature; MySQL HTTP; Cypress parsial | PASS; browser edit/validasi NOT RUN |
| DES-02 | Deskripsi Rapor | Perubahan nilai atau sumber asesmen mengubah fingerprint | Ubah skor/tanggal sumber pada transaksi test | Deskripsi lama ditandai stale | Fingerprint stale terverifikasi pada PHPUnit dan MySQL HTTP | PHPUnit Feature; MySQL HTTP | PASS; browser NOT RUN |
| DES-03 | Deskripsi Rapor | Validasi ulang setelah perubahan akademik | Perbarui deskripsi dan validasi kembali | Fingerprint diperbarui dan status kembali valid | Validasi ulang dan hasil cetak setelahnya terverifikasi | MySQL HTTP; PHPUnit Feature | PASS; browser NOT RUN |

## Preview dan Cetak Rapor

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| CET-01 | Preview dan cetak rapor | Preview rapor dan status kesiapan | Buka preview wali kelas | Preview menunjukkan status isi/cetak | Preview tampil di Cypress; route/controller diuji di Feature | Cypress; PHPUnit Feature | PASS |
| CET-02 | Preview dan cetak rapor | Cetak saat nilai lengkap dan deskripsi valid | Request cetak dengan fixture sintetis lengkap | Cetak berhasil memakai deskripsi tersimpan | HTTP response OK dan deskripsi tersimpan tampil | MySQL HTTP; PHPUnit Feature | PASS; browser cetak aktual NOT RUN |
| CET-03 | Preview dan cetak rapor | Cetak saat nilai tidak lengkap atau fingerprint stale | Request cetak pada kondisi tidak siap | Cetak diblokir dengan status/pesan yang sesuai | Kondisi tidak lengkap dan stale ditolak; revalidasi memulihkan cetak | MySQL HTTP; PHPUnit Feature | PASS |

## Riwayat Wali Kelas

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| RWK-01 | Riwayat Wali Kelas | Riwayat dan audit tercatat melalui layanan | Jalankan operasi pada fixture test | Perubahan assignment memiliki jejak audit konsisten | Test layanan/controller dan transaksi lulus | PHPUnit Feature; MySQL probe | PASS; browser write NOT RUN |
| RWK-02 | Riwayat Wali Kelas | Wali historis membaca data terbatas | Akun historis membuka riwayat siswa | Akses baca diizinkan sesuai periode; kontrol tulis/cetak tidak diberikan | HTTP MySQL dan browser read-only subset lulus | MySQL HTTP; Cypress | PASS |
| RWK-03 | Riwayat Wali Kelas | Wali historis tidak dapat mengubah atau mencetak | Kirim update/cetak sebagai wali historis | Operasi ditolak | PUT dan cetak ditolak; browser tidak menampilkan kontrol simpan/cetak | MySQL HTTP; Cypress | PASS |

## Penempatan dan Kenaikan Kelas

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| PLK-01 | Penempatan siswa | Catat perpindahan dan pertahankan relasi nilai historis | Tempatkan fixture pada periode/kelas berbeda | Riwayat berurutan tersimpan; nilai lama tetap terkait asesmen asal | Feature test reader/manager dan probe MySQL lulus | PHPUnit Feature; MySQL probe | PASS; browser NOT RUN |
| PLK-02 | Kenaikan kelas | Tolak keputusan/penempatan yang tidak sah | Gunakan keputusan, tingkat, atau periode yang tidak sesuai | Validasi menolak dan data tetap konsisten | Test kenaikan kelas dan guard promosi lulus | PHPUnit Feature; MySQL probe | PASS; browser NOT RUN |
| PLK-03 | Penempatan dan kenaikan kelas | Dua worker bersaing pada assignment/placement | Jalankan dua proses dengan koneksi berbeda | Lock menyerialkan perubahan dan mencegah duplikasi | Probe C01–C12 lulus; lock wait dan invariant diperiksa | Harness concurrency MySQL | PASS |

## Otorisasi dan Keamanan

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| AUT-01 | Otorisasi | Guru hanya mengakses assignment yang menjadi kewenangannya | Request assignment milik Guru lain | Akses ditolak | Feature dan HTTP integration test memverifikasi penolakan | PHPUnit Feature; MySQL HTTP | PASS; browser terbatas |
| AUT-02 | Otorisasi | Wali aktif, Guru non-wali, dan Wali historis memperoleh hak berbeda | Akses workspace rapor/riwayat dengan peran terkait | Wali aktif dapat mengelola sesuai hak; non-wali ditolak; historis hanya baca | Cypress dan MySQL HTTP menguji kasus role yang tersedia | Cypress; MySQL HTTP; PHPUnit Feature | PASS |
| AUT-03 | Keamanan | Database runner dan sesi test terisolasi dari database utama | Jalankan preflight/runner dengan konfigurasi tetap | Operasi test menolak target utama dan tidak menggunakan server utama | Guard MySQL/Cypress terverifikasi; source utama tidak dijalankan dalam runner browser | Pemeriksaan konfigurasi dan preflight | PASS untuk guard; browser server utama NOT RUN |

## Audit Visual Server Utama

| ID pengujian | Fitur | Skenario pengujian | Input atau tindakan | Hasil yang diharapkan | Hasil aktual | Metode pengujian | Status |
|---|---|---|---|---|---|---|---|
| AUD-01 | Login dan halaman server utama 8000 | Periksa Login, dashboard Admin/Guru, Input Nilai, Analisis, dan Rekap melalui browser | GET halaman tanpa perubahan data | Halaman dapat diamati tanpa menulis database | Tidak dijalankan karena `SESSION_DRIVER=database`; request dapat menulis baris sesi pada database utama | Browser pada server utama | NOT RUN |
