<?php

namespace Tests\Feature\Guru;

use App\Models\DataRaporSiswa;
use App\Models\Deskripsi;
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
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class RiwayatWaliKelasHistoryControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdminTestSchema();
        $this->travelTo('2026-12-02 12:00:00');
    }

    public function test_history_shows_only_students_placed_during_owned_assignment(): void
    {
        [$user, , $admin, $class, $period, $assignment] = $this->historyContext('2026-07-01', '2026-09-30');
        $currentClass = Kelas::factory()->create();
        $duringAssignment = Siswa::factory()->for($currentClass)->create(['nama' => 'Siswa Masuk Agustus']);
        $afterAssignment = Siswa::factory()->for($currentClass)->create(['nama' => 'Siswa Masuk Oktober']);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $duringAssignment->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-08-01',
            'berakhir_pada' => '2026-09-30',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $afterAssignment->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-10-01',
        ]);

        $this->actingAs($user)->get(route('guru.wali.riwayat.index'))
            ->assertOk()->assertSee('Riwayat Wali Kelas');
        $this->actingAs($user)->get(route('guru.wali.riwayat.show', $assignment))
            ->assertOk()->assertSee('Siswa Masuk Agustus')->assertDontSee('Siswa Masuk Oktober');
        $this->actingAs($user)->get(route('guru.wali.siswa.index'))->assertForbidden();

        $unknownStudent = Siswa::factory()->create();
        $this->actingAs($user)->get(route('guru.wali.riwayat.student', [$assignment, $unknownStudent]))
            ->assertNotFound();

        $conflictedStudent = Siswa::factory()->create();
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $conflictedStudent->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-08-10',
            'berakhir_pada' => '2026-09-30',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $conflictedStudent->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-08-10',
            'berakhir_pada' => '2026-09-15',
        ]);
        $this->actingAs($user)->get(route('guru.wali.riwayat.student', [$assignment, $conflictedStudent]))
            ->assertNotFound();

        $otherTeacher = Guru::factory()->create();
        $otherAssignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => Kelas::factory()->create()->id,
            'guru_id' => $otherTeacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-09-30',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Riwayat guru lain.',
            'referensi_bukti' => 'SK-OTHER-TEST',
        ]);
        $this->actingAs($user)->get(route('guru.wali.riwayat.show', $otherAssignment))->assertNotFound();
    }

    public function test_dated_academic_access_excludes_records_outside_assignment_and_grants_no_edit_or_print(): void
    {
        [$user, , , $class, $period, $assignment] = $this->historyContext('2026-07-01', '2026-09-30');
        $student = Siswa::factory()->create(['nama' => 'Siswa Pindah']);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-08-01',
            'berakhir_pada' => '2026-09-30',
        ]);
        $pengampu = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create()->id,
        ]);
        $inside = Penilaian::factory()->for($pengampu)->create(['nama' => 'Penilaian Dalam Masa Tugas', 'tanggal' => '2026-09-15']);
        $score = Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $inside->id, 'nilai' => 87]);
        Deskripsi::factory()->for($score)->create(['deskripsi_akhir' => 'Deskripsi September yang sah.']);
        $outside = Penilaian::factory()->for($pengampu)->create(['nama' => 'Penilaian Di Luar Masa Tugas', 'tanggal' => '2026-10-15']);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $outside->id, 'nilai' => 99]);

        $this->actingAs($user)->get(route('guru.wali.riwayat.student', [$assignment, $student]))
            ->assertOk()
            ->assertSee('Penilaian Dalam Masa Tugas')
            ->assertSee('Deskripsi September yang sah.')
            ->assertDontSee('Penilaian Di Luar Masa Tugas')
            ->assertDontSee('Cetak');
        $this->actingAs($user)->get(route('guru.wali.riwayat.preview', [$assignment, $student]))->assertNotFound();
        $this->actingAs($user)->get(route('guru.wali.rapor.print', ['siswa' => $student, 'tahun_ajaran_id' => $period->id]))->assertForbidden();
        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'catatan_wali_kelas' => 'Perubahan historis tidak sah.',
        ])->assertForbidden();
    }

    public function test_full_period_preview_is_a_reconstruction_without_print_or_write_controls(): void
    {
        [$user, , , $class, $period, $assignment] = $this->historyContext('2026-07-01', '2027-06-30');
        $student = Siswa::factory()->for($class)->create(['nama' => 'Siswa Cakupan Penuh']);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
        ]);
        DataRaporSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $period->id,
            'catatan_wali_kelas' => 'Catatan periode tersimpan.',
        ]);

        $this->actingAs($user)->get(route('guru.wali.riwayat.student', [$assignment, $student]))
            ->assertOk()->assertSee('Preview rapor rekonstruksi');
        $this->actingAs($user)->get(route('guru.wali.riwayat.preview', [$assignment, $student]))
            ->assertOk()->assertSee('Catatan periode tersimpan.')
            ->assertSee('rekonstruksi')->assertDontSee('Cetak')
            ->assertDontSee('name="keputusan_kenaikan"', false);
    }

    public function test_future_assignment_hides_students_until_assignment_date(): void
    {
        [$user, , , $class, $period, $assignment] = $this->historyContext('2026-12-10', '2027-06-30', true);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Belum Boleh Terlihat']);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
        ]);

        $this->actingAs($user)->get(route('guru.wali.riwayat.show', $assignment))
            ->assertOk()->assertSee('Belum berlaku')
            ->assertSee('baru tersedia setelah tanggal mulai penugasan')
            ->assertDontSee('Belum Boleh Terlihat');
        $this->actingAs($user)->get(route('guru.wali.siswa.index'))->assertForbidden();

        $this->travelTo('2026-12-10 00:01:00');
        $this->actingAs($user)->get(route('guru.wali.siswa.index'))
            ->assertOk()->assertSee('Belum Boleh Terlihat');
    }

    public function test_history_filter_is_limited_to_the_teachers_assignments_and_ignores_dates(): void
    {
        [$user, , , , $period] = $this->historyContext('2026-07-01', '2026-09-30');
        $anotherClass = Kelas::factory()->create();
        $otherPeriod = TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Genap']);

        $this->actingAs($user)->get(route('guru.wali.riwayat.index', [
            'kelas_id' => $anotherClass->id,
            'tahun_ajaran_id' => $otherPeriod->id,
        ]))->assertOk()->assertSee('Belum ada riwayat yang sesuai');
        $this->actingAs($user)->get(route('guru.wali.riwayat.index', ['tanggal' => '1900-01-01']))
            ->assertOk()->assertSee($period->tahun);
    }

    public function test_teacher_without_assignment_history_sees_empty_state_without_history_navigation(): void
    {
        $user = User::factory()->guru()->create();
        Guru::factory()->for($user)->create();

        $this->actingAs($user)->get(route('guru.wali.riwayat.index'))->assertForbidden();
    }

    /** @return array{User, Guru, User, Kelas, TahunAjaran, RiwayatWaliKelas} */
    private function historyContext(string $start, string $end, bool $active = false): array
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $admin = User::factory()->admin()->create();
        $class = Kelas::factory()->create();
        $period = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Ganjil',
            'aktif' => $active,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $assignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $teacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => $start,
            'berakhir_pada' => $end,
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan wali uji historis.',
            'referensi_bukti' => 'SK-HISTORY-TEST',
        ]);

        return [$user, $teacher, $admin, $class, $period, $assignment];
    }
}
