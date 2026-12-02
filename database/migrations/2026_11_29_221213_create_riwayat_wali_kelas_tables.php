<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('riwayat_wali_kelas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kelas_id')
                ->constrained('kelas')
                ->restrictOnDelete();
            $table->foreignId('guru_id')
                ->constrained('guru')
                ->restrictOnDelete();
            $table->foreignId('tahun_ajaran_id')
                ->constrained('tahun_ajaran')
                ->restrictOnDelete();
            $table->date('mulai_pada');
            $table->date('berakhir_pada')->nullable();
            $table->foreignId('dicatat_oleh')
                ->constrained('users')
                ->restrictOnDelete();
            $table->text('alasan');
            $table->string('referensi_bukti', 1000);
            $table->timestamps();

            $table->index(
                ['kelas_id', 'tahun_ajaran_id', 'mulai_pada', 'berakhir_pada'],
                'rwk_kelas_periode_rentang_idx'
            );
            $table->index(
                ['guru_id', 'tahun_ajaran_id', 'mulai_pada', 'berakhir_pada'],
                'rwk_guru_periode_rentang_idx'
            );
        });

        Schema::create('riwayat_wali_kelas_audit', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('riwayat_wali_kelas_id')
                ->constrained('riwayat_wali_kelas', 'id', 'rwk_audit_assignment_fk')
                ->restrictOnDelete();
            $table->foreignId('user_id')
                ->constrained('users', 'id', 'rwk_audit_user_fk')
                ->restrictOnDelete();
            $table->string('aksi', 20);
            $table->text('alasan');
            $table->string('referensi_bukti', 1000);
            $table->json('data_sebelum')->nullable();
            $table->json('data_sesudah')->nullable();
            $table->timestamps();

            $table->index(
                ['riwayat_wali_kelas_id', 'created_at'],
                'rwk_audit_assignment_created_idx'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (
            DB::table('riwayat_wali_kelas_audit')->exists()
            || DB::table('riwayat_wali_kelas')->exists()
        ) {
            throw new RuntimeException('Riwayat penugasan wali kelas tidak dapat dihapus melalui rollback.');
        }

        Schema::dropIfExists('riwayat_wali_kelas_audit');
        Schema::dropIfExists('riwayat_wali_kelas');
    }
};
