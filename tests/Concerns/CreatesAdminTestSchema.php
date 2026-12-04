<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait CreatesAdminTestSchema
{
    protected function createAdminTestSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->enum('role', ['admin', 'guru'])->default('guru');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('guru', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique();
            $table->string('nip')->nullable()->unique();
            $table->string('nama');
            $table->string('no_hp')->nullable();
            $table->text('alamat')->nullable();
            $table->timestamps();
        });

        Schema::create('kelas', function (Blueprint $table): void {
            $table->id();
            $table->string('nama')->default('A');
            $table->string('tingkat')->default('VII');
            $table->foreignId('wali_kelas_id')->nullable();
            $table->timestamps();
        });

        Schema::create('tahun_ajaran', function (Blueprint $table): void {
            $table->id();
            $table->string('tahun');
            $table->enum('semester', ['Ganjil', 'Genap']);
            $table->boolean('aktif')->default(false);
            $table->date('mulai_pada')->nullable();
            $table->date('berakhir_pada')->nullable();
            $table->unique(['tahun', 'semester'], 'tahun_ajaran_tahun_semester_unique');
            $table->timestamps();
        });

        Schema::create('pengampu', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('guru_id');
            $table->foreignId('kelas_id')->nullable();
            $table->foreignId('mata_pelajaran_id')->nullable();
            $table->foreignId('tahun_ajaran_id')->nullable();
            $table->timestamps();
        });

        Schema::create('tujuan_pembelajaran', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pengampu_id')->constrained('pengampu')->restrictOnDelete();
            $table->unsignedSmallInteger('urutan');
            $table->text('tujuan');
            $table->decimal('kktp', 5, 2);
            $table->string('metode_rekap')->nullable();
            $table->timestamps();
            $table->unique(['pengampu_id', 'urutan']);
        });

        Schema::create('siswa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kelas_id');
            $table->string('nis')->unique();
            $table->string('nisn')->nullable()->unique();
            $table->string('nama');
            $table->enum('jenis_kelamin', ['L', 'P']);
            $table->date('tanggal_lahir')->nullable();
            $table->string('tempat_lahir')->nullable();
            $table->text('alamat')->nullable();
            $table->timestamps();
        });

        Schema::create('penilaian', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pengampu_id')->constrained('pengampu')->restrictOnDelete();
            $table->foreignId('tujuan_pembelajaran_id')->nullable()->constrained('tujuan_pembelajaran')->restrictOnDelete();
            $table->string('nama');
            $table->enum('jenis', ['tugas', 'ulangan_harian', 'uts', 'uas']);
            $table->string('kategori_asesmen')->nullable();
            $table->date('tanggal');
            $table->decimal('bobot', 5, 2)->nullable();
            $table->unsignedInteger('urutan');
            $table->timestamps();
        });

        Schema::create('nilai', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('penilaian_id')->constrained('penilaian')->restrictOnDelete();
            $table->decimal('nilai', 5, 2);
            $table->unique(['siswa_id', 'penilaian_id'], 'nilai_siswa_id_penilaian_id_unique');
            $table->timestamps();
        });

        Schema::create('deskripsi', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nilai_id')->nullable()->constrained('nilai')->restrictOnDelete();
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('pengampu_id')->nullable()->constrained('pengampu')->restrictOnDelete();
            $table->foreignId('dibuat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dikirim_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ditinjau_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dikembalikan_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('divalidasi_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('legacy_diperiksa_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->text('rekomendasi')->nullable();
            $table->text('deskripsi_akhir')->nullable();
            $table->enum('status', ['draft', 'menunggu_tinjauan', 'perlu_revisi', 'tervalidasi'])->default('draft');
            $table->string('status_lama', 32)->nullable();
            $table->text('catatan_revisi')->nullable();
            $table->timestamp('dikirim_pada')->nullable();
            $table->timestamp('ditinjau_pada')->nullable();
            $table->timestamp('dikembalikan_pada')->nullable();
            $table->timestamp('divalidasi_pada')->nullable();
            $table->json('legacy_source_ids')->nullable();
            $table->timestamp('legacy_diperiksa_pada')->nullable();
            $table->string('validasi_fingerprint', 64)->nullable();
            $table->string('fingerprint_akademik', 64)->nullable();
            $table->unique('nilai_id', 'deskripsi_nilai_id_unique');
            $table->unique(['siswa_id', 'pengampu_id'], 'deskripsi_siswa_pengampu_unique');
            $table->timestamps();
        });

        Schema::create('deskripsi_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deskripsi_id')->constrained('deskripsi')->restrictOnDelete();
            $table->foreignId('aktor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('aksi', 32);
            $table->string('status_sebelum', 32)->nullable();
            $table->string('status_sesudah', 32);
            $table->text('catatan')->nullable();
            $table->timestamps();
            $table->index(['deskripsi_id', 'created_at'], 'deskripsi_status_history_timeline_idx');
        });

        Schema::create('identitas_sekolah', function (Blueprint $table): void {
            $table->id();
            $table->string('nama_sekolah');
            $table->string('npsn')->nullable();
            $table->text('alamat')->nullable();
            $table->string('nama_kepala_sekolah')->nullable();
            $table->string('nip_kepala_sekolah')->nullable();
            $table->timestamps();
        });

        Schema::create('data_rapor_siswa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa');
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran');
            $table->unsignedSmallInteger('sakit')->nullable();
            $table->unsignedSmallInteger('izin')->nullable();
            $table->unsignedSmallInteger('tanpa_keterangan')->nullable();
            $table->text('catatan_wali_kelas')->nullable();
            $table->text('kokurikuler')->nullable();
            $table->enum('keputusan_kenaikan', ['naik', 'tidak_naik'])->nullable();
            $table->foreignId('keputusan_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['siswa_id', 'tahun_ajaran_id']);
        });

        Schema::create('ekstrakurikuler_siswa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa');
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran');
            $table->string('nama_kegiatan');
            $table->text('keterangan')->nullable();
            $table->timestamps();
            $table->unique(['siswa_id', 'tahun_ajaran_id', 'nama_kegiatan']);
        });

        Schema::create('mata_pelajaran', function (Blueprint $table): void {
            $table->id();
            $table->string('kode')->unique();
            $table->string('nama');
            $table->decimal('kkm', 5, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('riwayat_penempatan_siswa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('kelas_id')->constrained('kelas')->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->restrictOnDelete();
            $table->date('mulai_pada');
            $table->date('berakhir_pada')->nullable();
            $table->timestamps();
            $table->index(['siswa_id', 'tahun_ajaran_id', 'mulai_pada'], 'rps_siswa_tahun_mulai_idx');
            $table->index(['siswa_id', 'mulai_pada', 'berakhir_pada'], 'rps_siswa_rentang_idx');
            $table->index(['kelas_id', 'tahun_ajaran_id'], 'rps_kelas_periode_idx');
        });

        Schema::create('riwayat_wali_kelas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kelas_id');
            $table->foreignId('guru_id');
            $table->foreignId('tahun_ajaran_id');
            $table->date('mulai_pada');
            $table->date('berakhir_pada')->nullable();
            $table->foreignId('dicatat_oleh');
            $table->text('alasan');
            $table->string('referensi_bukti', 1000);
            $table->timestamps();
        });

        Schema::create('riwayat_wali_kelas_audit', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('riwayat_wali_kelas_id');
            $table->foreignId('user_id');
            $table->string('aksi', 20);
            $table->text('alasan');
            $table->string('referensi_bukti', 1000);
            $table->json('data_sebelum')->nullable();
            $table->json('data_sesudah')->nullable();
            $table->timestamps();
        });
    }
}
