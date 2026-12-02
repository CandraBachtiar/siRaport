<?php

namespace Tests\Feature\Guru;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Pengampu;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\RiwayatWaliKelas;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class WaliKelasDashboardTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
        $this->travelTo('2026-10-15 12:00:00');
    }

    public function test_dashboard_displays_only_the_authenticated_gurus_wali_classes(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $otherGuru = Guru::factory()->create();
        $ownClass = Kelas::factory()->create([
            'nama' => 'Wali Saya',
            'tingkat' => 'VIII',
            'wali_kelas_id' => $otherGuru->id,
        ]);
        Kelas::factory()->create([
            'nama' => 'Bukan Wali Saya',
            'tingkat' => 'IX',
            'wali_kelas_id' => $otherGuru->id,
        ]);
        $students = Siswa::factory()->count(3)->for($ownClass)->create();
        $year = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $this->authorizeClass($guru, $ownClass, $year, $students);

        $response = $this->actingAs($user)->get(route('guru.wali.dashboard'));

        $response->assertOk()
            ->assertSee('VIII Wali Saya')
            ->assertDontSee('IX Bukan Wali Saya')
            ->assertSee(route('guru.wali.rapor.index'), false)
            ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['classCount'] === 1 && $metrics['studentCount'] === 3);
    }

    public function test_dashboard_uses_only_active_school_year_assignments_for_wali_metrics(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $activeYear = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Ganjil',
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $inactiveYear = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Genap',
            'aktif' => false,
        ]);
        $activeSubject = MataPelajaran::factory()->create(['nama' => 'Bahasa Indonesia Aktif']);
        $inactiveSubject = MataPelajaran::factory()->create(['nama' => 'Sejarah Lama']);
        Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $activeYear->id,
            'mata_pelajaran_id' => $activeSubject->id,
        ]);
        Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $inactiveYear->id,
            'mata_pelajaran_id' => $inactiveSubject->id,
        ]);
        $this->authorizeClass($guru, $class, $activeYear);

        $response = $this->actingAs($user)->get(route('guru.wali.dashboard'));

        $response->assertOk()
            ->assertSee('2026/2027')
            ->assertSee('Periode Akademik Aktif')
            ->assertSee('Semester Ganjil')
            ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['teacherAssignmentCount'] === 1 && $metrics['subjectCount'] === 1);
    }

    public function test_dual_role_guru_sees_the_workspace_selector(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $this->authorizeClass($guru, $class, $year);
        Pengampu::factory()->for($guru)->create();

        $mapelResponse = $this->actingAs($user)->get(route('guru.mapel.dashboard'));
        $waliResponse = $this->actingAs($user)->get(route('guru.wali.dashboard'));

        $mapelResponse->assertOk()
            ->assertSee('Guru Mapel')
            ->assertSee('Wali Kelas');
        $waliResponse->assertOk()
            ->assertSee('Guru Mapel')
            ->assertSee('Wali Kelas');
    }

    /** @param iterable<int, Siswa> $students */
    private function authorizeClass(Guru $teacher, Kelas $class, TahunAjaran $period, iterable $students = []): void
    {
        $recorder = User::factory()->admin()->create();
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $teacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => $recorder->id,
            'alasan' => 'Penugasan fixture.',
            'referensi_bukti' => 'SK-DASHBOARD-001',
        ]);

        foreach ($students as $student) {
            RiwayatPenempatanSiswa::query()->create([
                'siswa_id' => $student->id,
                'kelas_id' => $class->id,
                'tahun_ajaran_id' => $period->id,
                'mulai_pada' => '2026-07-01',
            ]);
        }
    }
}
