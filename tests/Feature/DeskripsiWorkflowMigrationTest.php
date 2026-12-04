<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DeskripsiWorkflowMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $this->createLegacySchema();
    }

    public function test_migration_links_only_unambiguous_legacy_rows_and_keeps_all_candidates(): void
    {
        DB::table('users')->insert(['id' => 1, 'name' => 'Guru sintetis']);
        DB::table('kelas')->insert(['id' => 1, 'nama' => 'A']);
        DB::table('tahun_ajaran')->insert(['id' => 1, 'tahun' => '2026/2027']);
        DB::table('mata_pelajaran')->insert(['id' => 1, 'nama' => 'Matematika']);
        DB::table('guru')->insert(['id' => 1]);
        DB::table('siswa')->insert([
            ['id' => 1, 'kelas_id' => 1, 'nama' => 'Siswa satu'],
            ['id' => 2, 'kelas_id' => 1, 'nama' => 'Siswa dua'],
        ]);
        DB::table('pengampu')->insert(['id' => 1, 'guru_id' => 1, 'kelas_id' => 1, 'mata_pelajaran_id' => 1, 'tahun_ajaran_id' => 1]);
        DB::table('penilaian')->insert([
            ['id' => 1, 'pengampu_id' => 1, 'nama' => 'Tugas 1'],
            ['id' => 2, 'pengampu_id' => 1, 'nama' => 'Tugas 2'],
        ]);
        DB::table('nilai')->insert([
            ['id' => 1, 'siswa_id' => 1, 'penilaian_id' => 1],
            ['id' => 2, 'siswa_id' => 1, 'penilaian_id' => 2],
            ['id' => 3, 'siswa_id' => 2, 'penilaian_id' => 1],
        ]);
        DB::table('deskripsi')->insert([
            ['id' => 1, 'nilai_id' => 1, 'deskripsi_akhir' => 'Kandidat lama satu.', 'status' => 'draft', 'validasi_fingerprint' => null],
            ['id' => 2, 'nilai_id' => 2, 'deskripsi_akhir' => 'Kandidat lama dua.', 'status' => 'tervalidasi', 'validasi_fingerprint' => str_repeat('a', 64)],
            ['id' => 3, 'nilai_id' => 3, 'deskripsi_akhir' => 'Deskripsi lama tunggal.', 'status' => 'tervalidasi', 'validasi_fingerprint' => str_repeat('b', 64)],
        ]);

        $migration = require base_path('database/migrations/2026_12_04_110200_add_workflow_metadata_to_deskripsi_table.php');
        $migration->up();

        $this->assertDatabaseCount('deskripsi', 3);
        $this->assertDatabaseHas('deskripsi', [
            'id' => 3,
            'nilai_id' => 3,
            'siswa_id' => 2,
            'pengampu_id' => 1,
            'status' => 'draft',
            'status_lama' => 'tervalidasi',
            'validasi_fingerprint' => str_repeat('b', 64),
            'fingerprint_akademik' => str_repeat('b', 64),
            'deskripsi_akhir' => 'Deskripsi lama tunggal.',
        ]);
        $this->assertDatabaseHas('deskripsi', ['id' => 1, 'siswa_id' => null, 'pengampu_id' => null, 'deskripsi_akhir' => 'Kandidat lama satu.']);
        $this->assertDatabaseHas('deskripsi', ['id' => 2, 'siswa_id' => null, 'pengampu_id' => null, 'deskripsi_akhir' => 'Kandidat lama dua.']);
        $this->assertTrue(Schema::hasTable('deskripsi_status_histories'));
        $this->assertContains('deskripsi_siswa_pengampu_unique', collect(Schema::getIndexes('deskripsi'))->pluck('name'));
    }

    private function createLegacySchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('kelas', function (Blueprint $table): void {
            $table->id();
            $table->string('nama');
        });
        Schema::create('tahun_ajaran', function (Blueprint $table): void {
            $table->id();
            $table->string('tahun');
        });
        Schema::create('mata_pelajaran', function (Blueprint $table): void {
            $table->id();
            $table->string('nama');
        });
        Schema::create('guru', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('siswa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kelas_id')->constrained('kelas');
            $table->string('nama');
        });
        Schema::create('pengampu', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('guru_id')->constrained('guru');
            $table->foreignId('kelas_id')->constrained('kelas');
            $table->foreignId('mata_pelajaran_id')->constrained('mata_pelajaran');
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran');
        });
        Schema::create('penilaian', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pengampu_id')->constrained('pengampu');
            $table->string('nama');
        });
        Schema::create('nilai', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('siswa_id')->constrained('siswa');
            $table->foreignId('penilaian_id')->constrained('penilaian');
        });
        Schema::create('deskripsi', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nilai_id')->unique()->constrained('nilai');
            $table->text('rekomendasi')->nullable();
            $table->text('deskripsi_akhir')->nullable();
            $table->enum('status', ['draft', 'tervalidasi'])->default('draft');
            $table->char('validasi_fingerprint', 64)->nullable();
            $table->timestamps();
        });
    }
}
