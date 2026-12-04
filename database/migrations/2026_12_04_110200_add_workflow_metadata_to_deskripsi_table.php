<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deskripsi', function (Blueprint $table): void {
            $table->foreignId('siswa_id')->nullable()->after('nilai_id')->constrained('siswa')->restrictOnDelete();
            $table->foreignId('pengampu_id')->nullable()->after('siswa_id')->constrained('pengampu')->restrictOnDelete();
            $table->foreignId('dibuat_oleh')->nullable()->after('pengampu_id')->constrained('users')->nullOnDelete();
            $table->foreignId('dikirim_oleh')->nullable()->after('dibuat_oleh')->constrained('users')->nullOnDelete();
            $table->foreignId('ditinjau_oleh')->nullable()->after('dikirim_oleh')->constrained('users')->nullOnDelete();
            $table->foreignId('dikembalikan_oleh')->nullable()->after('ditinjau_oleh')->constrained('users')->nullOnDelete();
            $table->foreignId('divalidasi_oleh')->nullable()->after('dikembalikan_oleh')->constrained('users')->nullOnDelete();
            $table->timestamp('dikirim_pada')->nullable();
            $table->timestamp('ditinjau_pada')->nullable();
            $table->timestamp('dikembalikan_pada')->nullable();
            $table->timestamp('divalidasi_pada')->nullable();
            $table->text('catatan_revisi')->nullable();
            $table->string('status_lama', 32)->nullable();
            $table->json('legacy_source_ids')->nullable();
            $table->foreignId('legacy_diperiksa_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('legacy_diperiksa_pada')->nullable();
            $table->char('fingerprint_akademik', 64)->nullable();
        });

        Schema::table('deskripsi', function (Blueprint $table): void {
            $table->unsignedBigInteger('nilai_id')->nullable()->change();
            $table->enum('status', ['draft', 'menunggu_tinjauan', 'perlu_revisi', 'tervalidasi'])->default('draft')->change();
            $table->unique(['siswa_id', 'pengampu_id'], 'deskripsi_siswa_pengampu_unique');
        });

        $legacyDescriptions = DB::table('deskripsi as d')
            ->join('nilai as n', 'n.id', '=', 'd.nilai_id')
            ->join('penilaian as p', 'p.id', '=', 'n.penilaian_id')
            ->select(['d.id', 'd.status', 'n.siswa_id', 'p.pengampu_id'])
            ->orderBy('d.id')
            ->get()
            ->groupBy(fn (object $description): string => $description->siswa_id.':'.$description->pengampu_id);

        foreach ($legacyDescriptions as $descriptions) {
            if ($descriptions->count() !== 1) {
                continue;
            }

            $description = $descriptions->first();

            DB::table('deskripsi')->where('id', $description->id)->update([
                'siswa_id' => $description->siswa_id,
                'pengampu_id' => $description->pengampu_id,
                'status_lama' => $description->status,
                'status' => 'draft',
                'fingerprint_akademik' => DB::table('deskripsi')->where('id', $description->id)->value('validasi_fingerprint'),
            ]);
        }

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
    }

    public function down(): void
    {
        if (Schema::hasTable('deskripsi_status_histories') && DB::table('deskripsi_status_histories')->exists()) {
            throw new RuntimeException('Rollback dihentikan: riwayat alur deskripsi sudah tercatat dan tidak boleh dihapus otomatis.');
        }

        if (DB::table('deskripsi')->whereNull('nilai_id')->whereNotNull('pengampu_id')->exists()) {
            throw new RuntimeException('Rollback dihentikan: terdapat deskripsi alur baru yang tidak terikat pada nilai lama.');
        }

        DB::table('deskripsi')->whereNotNull('status_lama')->update([
            'status' => DB::raw('status_lama'),
        ]);

        Schema::dropIfExists('deskripsi_status_histories');

        Schema::table('deskripsi', function (Blueprint $table): void {
            $table->dropUnique('deskripsi_siswa_pengampu_unique');
            $table->dropConstrainedForeignId('siswa_id');
            $table->dropConstrainedForeignId('pengampu_id');
            $table->dropConstrainedForeignId('dibuat_oleh');
            $table->dropConstrainedForeignId('dikirim_oleh');
            $table->dropConstrainedForeignId('ditinjau_oleh');
            $table->dropConstrainedForeignId('dikembalikan_oleh');
            $table->dropConstrainedForeignId('divalidasi_oleh');
            $table->dropConstrainedForeignId('legacy_diperiksa_oleh');
            $table->dropColumn([
                'dikirim_pada',
                'ditinjau_pada',
                'dikembalikan_pada',
                'divalidasi_pada',
                'catatan_revisi',
                'status_lama',
                'legacy_source_ids',
                'legacy_diperiksa_pada',
                'fingerprint_akademik',
            ]);
        });

        Schema::table('deskripsi', function (Blueprint $table): void {
            $table->unsignedBigInteger('nilai_id')->nullable(false)->change();
            $table->enum('status', ['draft', 'tervalidasi'])->default('draft')->change();
        });
    }
};
