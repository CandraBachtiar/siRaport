# Ringkasan Hasil Pengujian RaporKu

Dokumen ini merangkum hasil R9–R12 menurut lapisan pengujian. Angka dari lapisan berbeda **tidak dijumlahkan** menjadi satu jumlah test unik karena sebagian skenario menguji perilaku yang sama melalui mekanisme berbeda.

## Rekapitulasi

| Tahap | Hasil | Status |
|---|---|---|
| R9 — PHPUnit | 512 Feature Test + 6 Unit Test = 518 test; 3.295 assertions | Seluruhnya lulus |
| R10 — Integritas/locking MySQL | 12 skenario/probe | 12 PASS |
| R10.1 — Integrasi HTTP MySQL | 5 test; 52 assertions | 5 PASS |
| R11.1 — Cypress Browser Testing | 17 skenario | 17 PASS; 0 FAIL; 0 NOT RUN |
| R12 — Audit server/database utama | Server, migration, source, dan fingerprint akademik | 30 Ran; 0 Pending; fingerprint 12 tabel cocok |

R12 merupakan audit operasional read-only, bukan suite test tambahan. Pengujian pada tahap berbeda menggunakan database yang berbeda dan tidak mencerminkan satu kumpulan test unik.

## Ringkasan Hasil per Tahap

### R9 — PHPUnit

- **512 Feature Test** dan **6 Unit Test** terdaftar pada suite standar.
- Total **518 test** dan **3.295 assertions**.
- Seluruhnya lulus.
- Database test standar: SQLite in-memory (`:memory:`), diatur pada `phpunit.xml`.

### R10 — Integritas MySQL

- **12 skenario/probe PASS**, mencakup constraint/relasi, transaksi dan audit, row locking, konflik concurrency, penempatan, perubahan periode, dan guard promosi.
- Target khusus: `raporku_v3_concurrency`, MySQL 8.0.43 pada `127.0.0.1:3306`.
- Harness memverifikasi target dan koneksi pekerja; fixture skenario dijalankan terpisah dari database utama.

### R10.1 — Integrasi HTTP MySQL

- **5 test lulus, 52 assertions**.
- Test mencakup cetak rapor lengkap, blokir cetak saat nilai tidak lengkap, invalidasi fingerprint setelah perubahan nilai/sumber asesmen, validasi ulang, dan otorisasi wali aktif/historis.
- Fixture menggunakan transaksi dan teardown memverifikasi pemulihan jumlah baris dan tanggal periode.

### R11 dan R11.1 — Cypress

- **17 skenario: 17 PASS, 0 FAIL, 0 NOT RUN** pada run final R11.1.
- Tujuh kegagalan awal ditemukan berasal dari ekspektasi/selector, pilihan fixture, normalisasi decimal, dan perpindahan/cache sesi. Perbaikan dilakukan pada spec/helper Cypress tanpa mengubah production code.
- Target browser: server `127.0.0.1:8001`, database sintetis `raporku_v3_browser`.
- Runner memulihkan hash akun sintetis dan membersihkan enam environment variable serta berkas pemulihan setelah test. Nilai sintetis yang diubah dipulihkan oleh cleanup test.

### R12 — Audit server utama

- Server **8000** aktif, PID 1124; server **8001** aktif, PID 19136. Repository yang digunakan adalah `D:\PPL\siRaport`.
- Database utama teridentifikasi sebagai `rapor_digital`, MySQL **8.0.43**.
- Migration: **30 Ran, 0 Pending**.
- Fingerprint **12 tabel akademik** cocok dengan baseline V3E.
- Baseline V3E memiliki 1 row `sessions`; audit mencatat 2 row, sehingga terdapat **satu tambahan row**. Asal perbedaan belum diketahui. Data akademik lain yang diperiksa cocok dengan baseline.
- Pemeriksaan visual halaman pada server utama 8000 **belum dilakukan**. `SESSION_DRIVER=database`; GET dapat menulis sesi ke database utama dan tidak dilakukan dalam audit read-only.

## Bukti Screenshot dan Video Cypress

Screenshot tersimpan di `cypress/screenshots/`:

- `cypress/screenshots/authentication.cy.js/admin-dashboard.png`
- `cypress/screenshots/authentication.cy.js/guru-dashboard.png`
- `cypress/screenshots/public-access.cy.js/login-page.png`
- `cypress/screenshots/guru-workspace.cy.js/input-nilai-synthetic-roster.png`
- `cypress/screenshots/guru-workspace.cy.js/input-nilai-save-success.png`
- `cypress/screenshots/guru-workspace.cy.js/analysis-individual-student.png`
- `cypress/screenshots/report-workspace.cy.js/report-completeness.png`

Video per spec tersimpan di `cypress/videos/`:

- `cypress/videos/authentication.cy.js.mp4`
- `cypress/videos/guru-workspace.cy.js.mp4`
- `cypress/videos/public-access.cy.js.mp4`
- `cypress/videos/report-workspace.cy.js.mp4`

Artefak tetap berada di lokasi asalnya; tidak dipindah atau dihapus.

## Keterbatasan dan Status Pengujian

1. Browser automated testing memakai port 8001 dan database `raporku_v3_browser`, bukan server/database utama.
2. Pemeriksaan visual browser pada server utama 8000 belum dilakukan karena konfigurasi database session dapat menulis saat halaman diakses.
3. Satu row tambahan pada tabel `sessions` dibanding baseline V3E tercatat; asalnya belum diketahui.
4. R13 dan R14 tidak dijalankan sebagai tahap terpisah. Ringkasan ini menggambarkan hasil aktual R9–R12, bukan test baru.
5. Jangan menyimpulkan seluruh operasi akademik diuji melalui Cypress. Banyak skenario pengelolaan, audit, constraint, dan integritas diuji melalui PHPUnit atau MySQL integration.
6. Angka agregat R9 dan jumlah assertions R10.1 mengikuti hasil tahap yang tersedia sebagai sumber; log mentah assertions tidak ditemukan sebagai artefak repository dan tidak dihitung ulang saat finalisasi dokumen.

## Referensi

- Hasil PHPUnit dan konfigurasi: `phpunit.xml`, `tests/Feature/`, `tests/Unit/`.
- Integrasi MySQL: `phpunit.mysql.xml`, `tests/MySqlIntegration/RaporWorkflowHttpTest.php`, `MYSQL_INTEGRATION_TESTING.local.md`.
- Probe concurrency: `tests/Concurrency/V3DConcurrencyHarness.php`, `PROGRESS_V3D.local.md`.
- Cypress: `R11_BROWSER_TESTING.local.md`, `cypress/e2e/`, `cypress/screenshots/`, `cypress/videos/`.
- Migration dan baseline utama: `PROGRESS_V3E.local.md`.
- Matriks skenario terperinci: `MATRIKS_PENGUJIAN_RAPORKU.md`.
