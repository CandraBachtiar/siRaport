<?php

namespace Tests\Feature\Guru;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Pengampu;
use App\Models\RiwayatWaliKelas;
use App\Models\TahunAjaran;
use App\Models\User;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class WorkspaceAccessTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
        $this->travelTo('2026-10-15 12:00:00');
    }

    public function test_guru_without_an_assignment_cannot_access_the_mapel_workspace_route(): void
    {
        $user = User::factory()->guru()->create();
        Guru::factory()->for($user)->create();

        $response = $this->actingAs($user)->get(route('guru.mapel.dashboard'));

        $response->assertForbidden();
    }

    public function test_guru_with_an_assignment_can_access_the_mapel_workspace_route(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        Pengampu::factory()->for($guru)->create();

        $response = $this->actingAs($user)->get(route('guru.mapel.dashboard'));

        $response->assertOk()
            ->assertSee('Dashboard Guru Mapel');
    }

    public function test_non_wali_guru_cannot_access_the_wali_workspace(): void
    {
        $user = User::factory()->guru()->create();
        Guru::factory()->for($user)->create();

        $response = $this->actingAs($user)->get(route('guru.wali.dashboard'));

        $response->assertOk()
            ->assertSee('Tidak ada penugasan wali kelas aktif')
            ->assertDontSee('Siswa Kelas');

        $this->actingAs($user)->get(route('guru.wali.siswa.index'))->assertForbidden();
    }

    public function test_wali_guru_can_access_the_wali_workspace(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => User::factory()->admin()->create()->id,
            'alasan' => 'Penugasan fixture.',
            'referensi_bukti' => 'SK-WORKSPACE-001',
        ]);

        $response = $this->actingAs($user)->get(route('guru.wali.dashboard'));

        $response->assertOk()
            ->assertSee('Dashboard Wali Kelas');
    }

    public function test_wali_only_guru_is_redirected_from_the_legacy_dashboard_to_the_wali_workspace(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);

        $response = $this->actingAs($user)->get(route('guru.dashboard'));

        $response->assertRedirectToRoute('guru.wali.dashboard');
    }

    public function test_current_assignment_overrides_a_stale_master_only_on_migrated_routes(): void
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $staleMaster = Guru::factory()->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $staleMaster->id, 'nama' => 'Kelas Riwayat Aktif']);
        $period = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $teacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => User::factory()->admin()->create()->id,
            'alasan' => 'Penugasan fixture.',
            'referensi_bukti' => 'SK-CURRENT-001',
        ]);

        $this->actingAs($user)->get(route('guru.wali.dashboard'))
            ->assertOk()
            ->assertSee('Kelas Riwayat Aktif');
        $this->actingAs($user)->get(route('guru.wali.siswa.index'))->assertOk();
        $this->actingAs($user)->get(route('guru.wali.rapor.index'))->assertOk();
    }

    public function test_future_assignment_does_not_unlock_current_wali_routes(): void
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id, 'nama' => 'Kelas Belum Mulai']);
        $period = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $teacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-10-16',
            'dicatat_oleh' => User::factory()->admin()->create()->id,
            'alasan' => 'Penugasan fixture.',
            'referensi_bukti' => 'SK-FUTURE-001',
        ]);

        $this->actingAs($user)->get(route('guru.wali.dashboard'))
            ->assertOk()
            ->assertDontSee('Kelas Belum Mulai');
        $this->actingAs($user)->get(route('guru.wali.siswa.index'))->assertForbidden();
        $this->actingAs($user)->get(route('guru.wali.rapor.index'))->assertForbidden();
        $this->actingAs($user)->get(route('guru.wali.deskripsi.index'))->assertForbidden();
    }
}
