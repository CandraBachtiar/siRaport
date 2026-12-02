<?php

namespace Tests\Feature\Admin;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Nilai;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\RiwayatWaliKelas;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class TahunAjaranControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdminTestSchema();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.tahun-ajaran.index'))->assertRedirectToRoute('login');
    }

    public function test_guru_is_forbidden_from_data_tahun_ajaran(): void
    {
        $this->actingAs(User::factory()->guru()->create())->get(route('admin.tahun-ajaran.index'))->assertForbidden();
    }

    public function test_guru_cannot_update_period_dates(): void
    {
        $year = TahunAjaran::factory()->create([
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);

        $this->actingAs(User::factory()->guru()->create())
            ->put(route('admin.tahun-ajaran.update', $year), [
                'tahun' => $year->tahun,
                'semester' => $year->semester,
                'aktif' => '0',
                'mulai_pada' => '2025-07-15',
                'berakhir_pada' => '2025-12-31',
            ])
            ->assertForbidden();

        $this->assertSame('2025-07-01', $year->fresh()->mulai_pada->toDateString());
    }

    public function test_admin_can_view_tahun_ajaran_list(): void
    {
        $admin = User::factory()->admin()->create();
        TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Ganjil', 'aktif' => true]);

        $this->actingAs($admin)->get(route('admin.tahun-ajaran.index'))
            ->assertOk()->assertSee('2025/2026')->assertSee('Ganjil')->assertSee('Aktif')
            ->assertSee('Satu periode akademik terdiri dari tahun ajaran dan semester');
    }

    public function test_year_list_shows_period_dates_and_marks_legacy_periods_without_dates(): void
    {
        $admin = User::factory()->admin()->create();
        TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);
        TahunAjaran::factory()->create([
            'tahun' => '2024/2025',
            'semester' => 'Genap',
            'mulai_pada' => null,
            'berakhir_pada' => null,
        ]);

        $this->actingAs($admin)->get(route('admin.tahun-ajaran.index'))
            ->assertOk()
            ->assertSee('01/07/2025 – 31/12/2025')
            ->assertSee('Periode belum dilengkapi');
    }

    public function test_admin_can_open_create_form(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.tahun-ajaran.create'))
            ->assertOk()->assertSee('Tambah Tahun Ajaran')->assertSee('Semester')
            ->assertSee('Tanggal Mulai Periode')->assertSee('Tanggal Berakhir Periode')
            ->assertSee('Jadikan periode akademik aktif')
            ->assertSee('menonaktifkan periode aktif sebelumnya');
    }

    public function test_admin_can_create_tahun_ajaran(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.tahun-ajaran.store'), [
            'tahun' => '2025/2026', 'semester' => 'Ganjil', 'aktif' => '1',
            'mulai_pada' => '2025-07-01', 'berakhir_pada' => '2025-12-31',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index')
            ->assertSessionHas('success', 'Data tahun ajaran berhasil ditambahkan.');

        $savedYear = TahunAjaran::query()->where('tahun', '2025/2026')->firstOrFail();
        $this->assertTrue($savedYear->aktif);
        $this->assertSame('2025-07-01', $savedYear->mulai_pada->toDateString());
        $this->assertSame('2025-12-31', $savedYear->berakhir_pada->toDateString());
    }

    public function test_creating_active_tahun_ajaran_deactivates_previous_one(): void
    {
        $admin = User::factory()->admin()->create();
        $previous = TahunAjaran::factory()->create(['tahun' => '2024/2025', 'semester' => 'Ganjil', 'aktif' => true]);

        $this->actingAs($admin)->post(route('admin.tahun-ajaran.store'), [
            'tahun' => '2025/2026', 'semester' => 'Genap', 'aktif' => '1',
            'mulai_pada' => '2026-01-01', 'berakhir_pada' => '2026-06-30',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertDatabaseHas('tahun_ajaran', ['id' => $previous->id, 'aktif' => false]);
        $this->assertDatabaseHas('tahun_ajaran', ['tahun' => '2025/2026', 'semester' => 'Genap', 'aktif' => true]);
    }

    public function test_creating_inactive_tahun_ajaran_preserves_active_one(): void
    {
        $admin = User::factory()->admin()->create();
        $active = TahunAjaran::factory()->create(['tahun' => '2024/2025', 'semester' => 'Ganjil', 'aktif' => true]);

        $this->actingAs($admin)->post(route('admin.tahun-ajaran.store'), [
            'tahun' => '2025/2026', 'semester' => 'Genap', 'aktif' => '0',
            'mulai_pada' => '2026-01-01', 'berakhir_pada' => '2026-06-30',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertDatabaseHas('tahun_ajaran', ['id' => $active->id, 'aktif' => true]);
    }

    public function test_create_tahun_ajaran_requires_database_fields(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.tahun-ajaran.create'))->post(route('admin.tahun-ajaran.store'), [])
            ->assertRedirect(route('admin.tahun-ajaran.create'))
            ->assertSessionHasErrors(['tahun' => 'Tahun ajaran wajib diisi.', 'semester' => 'Semester wajib dipilih.']);
    }

    public function test_new_tahun_ajaran_requires_both_official_period_dates(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.tahun-ajaran.create'))
            ->post(route('admin.tahun-ajaran.store'), [
                'tahun' => '2025/2026',
                'semester' => 'Ganjil',
                'mulai_pada' => '2025-07-01',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.create'))
            ->assertSessionHasErrors([
                'berakhir_pada' => 'Tanggal berakhir periode wajib diisi berdasarkan kalender akademik resmi.',
            ]);
    }

    public function test_new_tahun_ajaran_rejects_invalid_dates_and_end_before_start(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.create'))
            ->post(route('admin.tahun-ajaran.store'), [
                'tahun' => '2025/2026',
                'semester' => 'Ganjil',
                'mulai_pada' => 'not-a-date',
                'berakhir_pada' => '2025-07-01',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.create'))
            ->assertSessionHasErrors('mulai_pada');

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.create'))
            ->post(route('admin.tahun-ajaran.store'), [
                'tahun' => '2025/2026',
                'semester' => 'Ganjil',
                'mulai_pada' => '2025-12-31',
                'berakhir_pada' => '2025-07-01',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.create'))
            ->assertSessionHasErrors([
                'berakhir_pada' => 'Tanggal berakhir periode tidak boleh mendahului tanggal mulai.',
            ]);
    }

    public function test_create_tahun_ajaran_rejects_invalid_format(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.tahun-ajaran.create'))
            ->post(route('admin.tahun-ajaran.store'), ['tahun' => '2025', 'semester' => 'Ganjil'])
            ->assertRedirect(route('admin.tahun-ajaran.create'))
            ->assertSessionHasErrors(['tahun' => 'Format tahun ajaran harus seperti 2025/2026.']);
    }

    public function test_duplicate_tahun_ajaran_and_semester_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Ganjil']);

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.create'))
            ->post(route('admin.tahun-ajaran.store'), ['tahun' => '2025/2026', 'semester' => 'Ganjil'])
            ->assertRedirect(route('admin.tahun-ajaran.create'))
            ->assertSessionHasErrors(['tahun' => 'Tahun ajaran dan semester tersebut sudah digunakan.']);
    }

    public function test_same_tahun_with_different_semester_is_allowed(): void
    {
        $admin = User::factory()->admin()->create();
        TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Ganjil']);

        $this->actingAs($admin)->post(route('admin.tahun-ajaran.store'), [
            'tahun' => '2025/2026', 'semester' => 'Genap', 'aktif' => '0',
            'mulai_pada' => '2026-01-01', 'berakhir_pada' => '2026-06-30',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertDatabaseHas('tahun_ajaran', ['tahun' => '2025/2026', 'semester' => 'Genap']);
    }

    public function test_database_unique_constraint_protects_tahun_and_semester(): void
    {
        TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Ganjil']);

        $this->expectException(QueryException::class);
        DB::table('tahun_ajaran')->insert([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'aktif' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_admin_can_update_tahun_ajaran_without_self_duplicate_error(): void
    {
        $admin = User::factory()->admin()->create();
        $tahunAjaran = TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Ganjil']);

        $this->actingAs($admin)->put(route('admin.tahun-ajaran.update', $tahunAjaran), [
            'tahun' => '2025/2026', 'semester' => 'Ganjil', 'aktif' => '1',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertDatabaseHas('tahun_ajaran', ['id' => $tahunAjaran->id, 'aktif' => true]);
    }

    public function test_admin_can_complete_legacy_period_dates(): void
    {
        $admin = User::factory()->admin()->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'mulai_pada' => null,
            'berakhir_pada' => null,
        ]);

        $this->actingAs($admin)->put(route('admin.tahun-ajaran.update', $year), [
            'tahun' => $year->tahun,
            'semester' => $year->semester,
            'aktif' => '0',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertSame('2025-07-01', $year->fresh()->mulai_pada->toDateString());
        $this->assertSame('2025-12-31', $year->fresh()->berakhir_pada->toDateString());
    }

    public function test_admin_can_update_a_period_date_range(): void
    {
        $admin = User::factory()->admin()->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);

        $this->actingAs($admin)->put(route('admin.tahun-ajaran.update', $year), [
            'tahun' => $year->tahun,
            'semester' => $year->semester,
            'aktif' => '0',
            'mulai_pada' => '2025-07-15',
            'berakhir_pada' => '2026-01-15',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertSame('2025-07-15', $year->fresh()->mulai_pada->toDateString());
        $this->assertSame('2026-01-15', $year->fresh()->berakhir_pada->toDateString());
    }

    public function test_activating_period_synchronizes_wali_from_history_and_preserves_untracked_legacy_value(): void
    {
        $this->travelTo('2026-12-02 12:00:00');
        $admin = User::factory()->admin()->create();
        $previousTeacher = Guru::factory()->create();
        $currentTeacher = Guru::factory()->create();
        $legacyTeacher = Guru::factory()->create();
        $previousPeriod = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Ganjil',
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);
        $newPeriod = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Genap',
            'aktif' => false,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);
        $classWithHistory = Kelas::factory()->create(['wali_kelas_id' => $previousTeacher->id]);
        $legacyClass = Kelas::factory()->create(['wali_kelas_id' => $legacyTeacher->id]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $classWithHistory->id,
            'guru_id' => $previousTeacher->id,
            'tahun_ajaran_id' => $previousPeriod->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan semester ganjil.',
            'referensi_bukti' => 'SK-TAHUN-AKTIF-1',
        ]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $classWithHistory->id,
            'guru_id' => $currentTeacher->id,
            'tahun_ajaran_id' => $newPeriod->id,
            'mulai_pada' => '2026-12-02',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan semester genap.',
            'referensi_bukti' => 'SK-TAHUN-AKTIF-2',
        ]);

        $this->actingAs($admin)->put(route('admin.tahun-ajaran.update', $newPeriod), [
            'tahun' => $newPeriod->tahun,
            'semester' => $newPeriod->semester,
            'aktif' => '1',
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertSame($currentTeacher->id, $classWithHistory->fresh()->wali_kelas_id);
        $this->assertSame($legacyTeacher->id, $legacyClass->fresh()->wali_kelas_id);
        $this->assertFalse($previousPeriod->fresh()->aktif);
        $this->assertTrue($newPeriod->fresh()->aktif);
    }

    public function test_period_update_rejects_unpaired_and_invalid_date_values(): void
    {
        $admin = User::factory()->admin()->create();
        $year = TahunAjaran::factory()->create();

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.edit', $year))
            ->put(route('admin.tahun-ajaran.update', $year), [
                'tahun' => $year->tahun,
                'semester' => $year->semester,
                'aktif' => '0',
                'mulai_pada' => '2025-07-01',
                'berakhir_pada' => '',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.edit', $year))
            ->assertSessionHasErrors('berakhir_pada');

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.edit', $year))
            ->put(route('admin.tahun-ajaran.update', $year), [
                'tahun' => $year->tahun,
                'semester' => $year->semester,
                'aktif' => '0',
                'mulai_pada' => '2025-07-01',
                'berakhir_pada' => 'not-a-date',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.edit', $year))
            ->assertSessionHasErrors('berakhir_pada');
    }

    public function test_admin_cannot_clear_saved_period_dates(): void
    {
        $admin = User::factory()->admin()->create();
        $year = TahunAjaran::factory()->create([
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.edit', $year))
            ->put(route('admin.tahun-ajaran.update', $year), [
                'tahun' => $year->tahun,
                'semester' => $year->semester,
                'aktif' => '0',
                'mulai_pada' => '',
                'berakhir_pada' => '',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.edit', $year))
            ->assertSessionHasErrors('mulai_pada');

        $this->assertSame('2025-07-01', $year->fresh()->mulai_pada->toDateString());
        $this->assertSame('2025-12-31', $year->fresh()->berakhir_pada->toDateString());
    }

    public function test_period_date_change_cannot_exclude_existing_homeroom_history(): void
    {
        $admin = User::factory()->admin()->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);
        $class = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan berdasarkan SK.',
            'referensi_bukti' => 'SK-PERIODE-001',
        ]);

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.edit', $year))
            ->put(route('admin.tahun-ajaran.update', $year), [
                'tahun' => $year->tahun,
                'semester' => $year->semester,
                'aktif' => '0',
                'mulai_pada' => '2025-08-01',
                'berakhir_pada' => '2025-12-31',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.edit', $year))
            ->assertSessionHasErrors('mulai_pada');

        $this->assertSame('2025-07-01', $year->fresh()->mulai_pada->toDateString());
        $this->assertDatabaseCount('riwayat_wali_kelas', 1);
    }

    public function test_period_date_change_cannot_exclude_existing_student_placement_history(): void
    {
        $admin = User::factory()->admin()->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);
        $student = Siswa::factory()->create();
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);

        $this->actingAs($admin)->from(route('admin.tahun-ajaran.edit', $year))
            ->put(route('admin.tahun-ajaran.update', $year), [
                'tahun' => $year->tahun,
                'semester' => $year->semester,
                'aktif' => '0',
                'mulai_pada' => '2025-08-01',
                'berakhir_pada' => '2025-12-31',
            ])
            ->assertRedirect(route('admin.tahun-ajaran.edit', $year))
            ->assertSessionHasErrors('mulai_pada');

        $this->assertSame('2025-07-01', $year->fresh()->mulai_pada->toDateString());
        $this->assertDatabaseHas('riwayat_penempatan_siswa', [
            'tahun_ajaran_id' => $year->id,
            'siswa_id' => $student->id,
        ]);
    }

    public function test_changing_tahun_ajaran_identity_preserves_existing_score_and_changes_its_period_context(): void
    {
        $admin = User::factory()->admin()->create();
        $schoolYear = TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Ganjil']);
        $assignment = Pengampu::factory()->create([
            'guru_id' => Guru::factory(),
            'kelas_id' => Kelas::factory(),
            'mata_pelajaran_id' => MataPelajaran::factory(),
            'tahun_ajaran_id' => $schoolYear->id,
        ]);
        $assessment = Penilaian::factory()->for($assignment)->create();
        $score = Nilai::factory()->create([
            'siswa_id' => Siswa::factory(),
            'penilaian_id' => $assessment->id,
            'nilai' => 86,
        ]);

        $this->actingAs($admin)->put(route('admin.tahun-ajaran.update', $schoolYear), [
            'tahun' => '2026/2027',
            'semester' => 'Genap',
            'aktif' => '0',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');

        $this->assertDatabaseHas('tahun_ajaran', [
            'id' => $schoolYear->id,
            'tahun' => '2026/2027',
            'semester' => 'Genap',
        ]);
        $this->assertDatabaseHas('nilai', [
            'id' => $score->id,
            'siswa_id' => $score->siswa_id,
            'penilaian_id' => $assessment->id,
            'nilai' => 86,
        ]);
        $this->assertSame('2026/2027', $assignment->fresh()->tahunAjaran->tahun);
        $this->assertSame('Genap', $assignment->fresh()->tahunAjaran->semester);
    }

    public function test_activating_new_tahun_ajaran_deactivates_previous_one(): void
    {
        $admin = User::factory()->admin()->create();
        $previous = TahunAjaran::factory()->create(['tahun' => '2024/2025', 'aktif' => true]);
        $new = TahunAjaran::factory()->create(['tahun' => '2025/2026', 'aktif' => false]);

        $this->actingAs($admin)->put(route('admin.tahun-ajaran.update', $new), [
            'tahun' => $new->tahun, 'semester' => $new->semester, 'aktif' => '1',
        ]);

        $this->assertDatabaseHas('tahun_ajaran', ['id' => $previous->id, 'aktif' => false]);
        $this->assertDatabaseHas('tahun_ajaran', ['id' => $new->id, 'aktif' => true]);
    }

    public function test_admin_can_delete_unused_inactive_tahun_ajaran(): void
    {
        $admin = User::factory()->admin()->create();
        $tahunAjaran = TahunAjaran::factory()->create(['aktif' => false]);

        $this->actingAs($admin)->delete(route('admin.tahun-ajaran.destroy', $tahunAjaran))
            ->assertRedirectToRoute('admin.tahun-ajaran.index')
            ->assertSessionHas('success', 'Data tahun ajaran berhasil dihapus.');

        $this->assertModelMissing($tahunAjaran);
    }

    public function test_active_tahun_ajaran_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $tahunAjaran = TahunAjaran::factory()->create(['aktif' => true]);

        $this->actingAs($admin)->delete(route('admin.tahun-ajaran.destroy', $tahunAjaran))
            ->assertSessionHas('error', 'Tahun ajaran aktif tidak dapat dihapus.');

        $this->assertModelExists($tahunAjaran);
    }

    public function test_tahun_ajaran_used_by_pengampu_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $tahunAjaran = TahunAjaran::factory()->create(['aktif' => false]);
        DB::table('pengampu')->insert(['guru_id' => 1, 'tahun_ajaran_id' => $tahunAjaran->id]);

        $this->actingAs($admin)->delete(route('admin.tahun-ajaran.destroy', $tahunAjaran))
            ->assertSessionHas('error', 'Tahun ajaran tidak dapat dihapus karena masih digunakan pada data lain.');

        $this->assertModelExists($tahunAjaran);
    }

    public function test_tahun_ajaran_with_placement_history_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $schoolYear = TahunAjaran::factory()->create(['aktif' => false]);
        $student = Siswa::factory()->create();
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $schoolYear->id,
        ]);

        $this->actingAs($admin)->delete(route('admin.tahun-ajaran.destroy', $schoolYear))
            ->assertRedirectToRoute('admin.tahun-ajaran.index')
            ->assertSessionHas('error', 'Tahun ajaran tidak dapat dihapus karena tercatat dalam riwayat penempatan siswa.');

        $this->assertModelExists($schoolYear);
        $this->assertDatabaseHas('riwayat_penempatan_siswa', ['tahun_ajaran_id' => $schoolYear->id]);
    }

    public function test_tahun_ajaran_referenced_by_homeroom_history_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $schoolYear = TahunAjaran::factory()->create(['aktif' => false]);
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $schoolYear->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan pada periode ini.',
            'referensi_bukti' => 'SK-TAHUN-RESTRICT',
        ]);

        $this->actingAs($admin)->delete(route('admin.tahun-ajaran.destroy', $schoolYear))
            ->assertRedirectToRoute('admin.tahun-ajaran.index')
            ->assertSessionHas('error', 'Tahun ajaran tidak dapat dihapus karena tercatat dalam riwayat wali kelas.');

        $this->assertModelExists($schoolYear);
        $this->assertDatabaseHas('riwayat_wali_kelas', ['tahun_ajaran_id' => $schoolYear->id]);
    }
}
