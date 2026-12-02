<?php

namespace Tests\Feature\Admin;

use App\Models\DataRaporSiswa;
use App\Models\Deskripsi;
use App\Models\Kelas;
use App\Models\Nilai;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class KenaikanKelasControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->createAdminTestSchema();

        $migration = require database_path(
            'migrations/2026_11_19_213932_create_riwayat_penempatan_siswa_audit_table.php'
        );
        $migration->up();
    }

    public function test_admin_cannot_place_student_without_a_promotion_decision(): void
    {
        [$student, $sourceClass, $targetClass, $year, $targetYear, $placement] = $this->placementContext(null);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.keputusan-kenaikan.place'), [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kelas_id' => $sourceClass->id,
            'tanggal_akhir' => '2026-06-30',
            'kelas_tujuan_id' => $targetClass->id,
            'mulai_pada' => '2026-07-01',
            'referensi_bukti' => 'BA-RAPAT-001',
            'konfirmasi' => '1',
        ])->assertSessionHasErrors('keputusan_kenaikan');

        $this->assertNull($placement->fresh()->berakhir_pada);
        $this->assertSame($sourceClass->id, $student->fresh()->kelas_id);
        $this->assertDatabaseMissing('riwayat_penempatan_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $targetYear->id,
        ]);
        $this->assertDatabaseCount('riwayat_penempatan_siswa_audit', 0);
    }

    public function test_admin_places_promoted_student_in_next_grade_and_preserves_period_records(): void
    {
        [$student, $sourceClass, $targetClass, $year, $targetYear, $placement] = $this->placementContext('naik');
        $admin = User::factory()->admin()->create();
        $report = DataRaporSiswa::query()
            ->where('siswa_id', $student->id)
            ->where('tahun_ajaran_id', $year->id)
            ->firstOrFail();
        $report->update([
            'kokurikuler' => 'Berkolaborasi dalam proyek kelas.',
        ]);
        $assignment = Pengampu::factory()->create([
            'kelas_id' => $sourceClass->id,
            'tahun_ajaran_id' => $year->id,
        ]);
        $assessment = Penilaian::factory()->for($assignment)->create([
            'tanggal' => '2026-06-29',
        ]);
        $score = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 0,
        ]);
        $description = Deskripsi::factory()->for($score)->create([
            'deskripsi_akhir' => 'Deskripsi rapor periode lama.',
            'status' => 'tervalidasi',
        ]);

        $payload = [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kelas_id' => $sourceClass->id,
            'tanggal_akhir' => '2026-06-30',
            'kelas_tujuan_id' => $targetClass->id,
            'mulai_pada' => '2026-07-01',
            'referensi_bukti' => 'BA-RAPAT-002',
            'konfirmasi' => '1',
        ];

        $this->actingAs($admin)->post(route('admin.keputusan-kenaikan.place'), $payload)
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame($targetClass->id, $student->fresh()->kelas_id);
        $this->assertSame('2026-06-30', $placement->fresh()->berakhir_pada->toDateString());
        $this->assertDatabaseHas('riwayat_penempatan_siswa', [
            'siswa_id' => $student->id,
            'kelas_id' => $targetClass->id,
            'tahun_ajaran_id' => $targetYear->id,
        ]);
        $nextPlacement = RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $student->id)
            ->where('tahun_ajaran_id', $targetYear->id)
            ->firstOrFail();
        $this->assertSame('2026-07-01', $nextPlacement->mulai_pada->toDateString());
        $this->assertDatabaseHas('data_rapor_siswa', [
            'id' => $report->id,
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => 'Berkolaborasi dalam proyek kelas.',
            'keputusan_kenaikan' => 'naik',
        ]);
        $this->assertSame(0.0, (float) $score->fresh()->nilai);
        $this->assertSame($assessment->id, $score->fresh()->penilaian_id);
        $this->assertSame($description->id, $score->fresh()->deskripsi->id);
        $this->assertSame('Deskripsi rapor periode lama.', $description->fresh()->deskripsi_akhir);
        $this->assertDatabaseCount('riwayat_penempatan_siswa', 2);
        $this->assertDatabaseCount('riwayat_penempatan_siswa_audit', 2);

        $this->actingAs($admin)->post(route('admin.keputusan-kenaikan.place'), $payload)
            ->assertSessionHasErrors('kelas_tujuan_id');

        $this->assertDatabaseCount('riwayat_penempatan_siswa', 2);
        $this->assertDatabaseCount('riwayat_penempatan_siswa_audit', 2);
        $this->assertSame($targetClass->id, $student->fresh()->kelas_id);
    }

    public function test_admin_places_student_who_repeats_in_the_same_grade(): void
    {
        [$student, $sourceClass, $targetClass, $year, $targetYear] = $this->placementContext(
            'tidak_naik',
            '2',
            '2'
        );
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.keputusan-kenaikan.place'), [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kelas_id' => $sourceClass->id,
            'tanggal_akhir' => '2026-06-30',
            'kelas_tujuan_id' => $targetClass->id,
            'mulai_pada' => '2026-07-01',
            'referensi_bukti' => 'BA-RAPAT-003',
            'konfirmasi' => '1',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame($targetClass->id, $student->fresh()->kelas_id);
        $this->assertDatabaseHas('riwayat_penempatan_siswa', [
            'siswa_id' => $student->id,
            'kelas_id' => $targetClass->id,
            'tahun_ajaran_id' => $targetYear->id,
        ]);
    }

    public function test_admin_can_place_student_who_transferred_during_source_period(): void
    {
        [$student, $sourceClass, $targetClass, $year, $targetYear, $placement] = $this->placementContext('naik');
        $formerClass = Kelas::factory()->create(['tingkat' => '1']);
        $formerPlacement = RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $formerClass->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-09-30',
        ]);
        $placement->update(['mulai_pada' => '2025-10-01']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.keputusan-kenaikan.place'), [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kelas_id' => $sourceClass->id,
            'tanggal_akhir' => '2026-06-30',
            'kelas_tujuan_id' => $targetClass->id,
            'mulai_pada' => '2026-07-01',
            'referensi_bukti' => 'BA-RAPAT-TRANSFER',
            'konfirmasi' => '1',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('2025-09-30', $formerPlacement->fresh()->berakhir_pada->toDateString());
        $this->assertSame('2026-06-30', $placement->fresh()->berakhir_pada->toDateString());
        $this->assertDatabaseHas('riwayat_penempatan_siswa', [
            'siswa_id' => $student->id,
            'kelas_id' => $targetClass->id,
            'tahun_ajaran_id' => $targetYear->id,
        ]);
        $this->assertSame($targetClass->id, $student->fresh()->kelas_id);
    }

    public function test_admin_cannot_place_promoted_student_at_the_same_or_lower_grade(): void
    {
        [$student, $sourceClass, $targetClass, $year, $targetYear, $placement] = $this->placementContext(
            'naik',
            '2',
            '1'
        );
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.keputusan-kenaikan.place'), [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kelas_id' => $sourceClass->id,
            'tanggal_akhir' => '2026-06-30',
            'kelas_tujuan_id' => $targetClass->id,
            'mulai_pada' => '2026-07-01',
            'referensi_bukti' => 'BA-RAPAT-004',
            'konfirmasi' => '1',
        ])->assertSessionHasErrors('kelas_tujuan_id');

        $this->assertNull($placement->fresh()->berakhir_pada);
        $this->assertSame($sourceClass->id, $student->fresh()->kelas_id);
        $this->assertDatabaseMissing('riwayat_penempatan_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $targetYear->id,
        ]);
        $this->assertDatabaseCount('riwayat_penempatan_siswa_audit', 0);
    }

    private function placementContext(
        ?string $decision,
        string $sourceLevel = '1',
        string $targetLevel = '2'
    ): array {
        $sourceClass = Kelas::factory()->create([
            'tingkat' => $sourceLevel,
        ]);
        $targetClass = Kelas::factory()->create([
            'tingkat' => $targetLevel,
        ]);
        $student = Siswa::factory()->for($sourceClass)->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Genap',
        ]);
        $targetYear = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Ganjil',
            'aktif' => true,
        ]);
        $placement = RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $sourceClass->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
        ]);

        if ($decision !== null) {
            DataRaporSiswa::query()->create([
                'siswa_id' => $student->id,
                'tahun_ajaran_id' => $year->id,
                'keputusan_kenaikan' => $decision,
            ]);
        }

        return [$student, $sourceClass, $targetClass, $year, $targetYear, $placement];
    }
}
