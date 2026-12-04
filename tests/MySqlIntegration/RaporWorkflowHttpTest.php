<?php

namespace Tests\MySqlIntegration;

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
use App\Models\TujuanPembelajaran;
use App\Models\User;
use App\Services\WaliKelasService;
use RuntimeException;

class RaporWorkflowHttpTest extends MySqlIntegrationTestCase
{
    public function test_active_homeroom_can_print_a_complete_report_using_saved_validated_description(): void
    {
        [$user, $student, $period, $assignment, $score] = $this->reportContext();
        $descriptionText = 'Capaian sintetis tervalidasi untuk pengujian MySQL.';
        $this->submitAndValidate($user, $assignment, $student, $descriptionText);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]));

        $response->assertOk()->assertSee($descriptionText);
    }

    public function test_report_print_is_blocked_when_scores_are_incomplete(): void
    {
        [$user, $student, $period] = $this->reportContext(withScore: false);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]));

        $response->assertRedirect()->assertSessionHas('error', 'Rapor belum dapat dicetak: nilai belum lengkap dan deskripsi belum divalidasi.');
    }

    public function test_score_change_stales_description_and_revalidation_restores_printing(): void
    {
        [$user, $student, $period, $assignment, $score] = $this->reportContext();
        $service = app(WaliKelasService::class);

        $this->submitAndValidate($user, $assignment, $student, 'Deskripsi sintetis sebelum perubahan nilai.');

        $score->penilaian->update(['tanggal' => '2026-08-02']);
        $this->assertFalse($service->subjectSummary($assignment, $student)['descriptionIsCurrent']);
        $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertRedirect()->assertSessionHas('error');

        $this->submitAndValidate($user, $assignment, $student, 'Deskripsi diperiksa setelah perubahan sumber asesmen.');

        $score->update(['nilai' => 91]);
        $this->assertFalse($service->subjectSummary($assignment, $student)['descriptionIsCurrent']);

        $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertRedirect()->assertSessionHas('error');

        $updatedDescription = 'Deskripsi sintetis setelah perubahan nilai dan validasi ulang.';
        $this->submitAndValidate($user, $assignment, $student, $updatedDescription);

        $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertOk()->assertSee($updatedDescription);
    }

    public function test_teacher_without_a_current_homeroom_workspace_cannot_print_a_report(): void
    {
        [, $student, $period] = $this->reportContext();
        $unauthorizedUser = User::factory()->guru()->create();
        Guru::factory()->for($unauthorizedUser)->create();

        $this->actingAs($unauthorizedUser)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertForbidden();
    }

    public function test_historical_homeroom_can_read_but_cannot_edit_or_print_a_report(): void
    {
        [$currentUser, $student, $period] = $this->reportContext();
        $formerUser = User::factory()->guru()->create();
        $formerTeacher = Guru::factory()->for($formerUser)->create();
        $admin = User::factory()->admin()->create();
        $history = RiwayatWaliKelas::query()->create([
            'kelas_id' => $student->kelas_id,
            'guru_id' => $formerTeacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-11-30',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Fixture riwayat sintetis untuk uji baca.',
            'referensi_bukti' => 'MYSQL-TEST-'.bin2hex(random_bytes(5)),
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-11-30',
        ]);

        $this->actingAs($formerUser)->get(route('guru.wali.riwayat.student', [$history, $student]))
            ->assertOk()
            ->assertSee('riwayat', false)
            ->assertDontSee('Cetak');

        $this->actingAs($formerUser)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'catatan_wali_kelas' => 'Perubahan yang tidak boleh tersimpan.',
        ])->assertForbidden();

        $this->actingAs($formerUser)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertForbidden();

        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $period->id,
            'catatan_wali_kelas' => 'Perubahan yang tidak boleh tersimpan.',
        ]);
    }

    /** @return array{User, Siswa, TahunAjaran, Pengampu, ?Nilai} */
    private function reportContext(bool $withScore = true): array
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $activePeriods = TahunAjaran::query()->where('aktif', true)->get();

        if ($activePeriods->count() !== 1) {
            throw new RuntimeException('MySQL integration fixture requires exactly one pre-existing active academic period.');
        }

        $period = $activePeriods->firstOrFail();
        $period->update([
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $student = Siswa::factory()->for($class)->create([
            'nama' => 'Fixture Sintetis '.bin2hex(random_bytes(5)),
            'nis' => bin2hex(random_bytes(6)),
            'nisn' => bin2hex(random_bytes(5)),
        ]);
        $subject = MataPelajaran::factory()->create();
        $assignment = Pengampu::factory()->create([
            'guru_id' => $teacher->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mata_pelajaran_id' => $subject->id,
        ]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create();
        $assessment = Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'tanggal' => '2026-08-01',
        ]);
        $score = $withScore ? Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 84,
        ]) : null;

        return [$user, $student, $period, $assignment, $score];
    }

    private function submitAndValidate(User $user, Pengampu $assignment, Siswa $student, string $description): void
    {
        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => $description,
            'aksi' => 'kirim',
        ])->assertSessionHas('success', 'Deskripsi berhasil dikirim kepada Wali Kelas.');

        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => $description,
            'aksi' => 'validasi',
        ])->assertSessionHas('success', 'Deskripsi rapor berhasil divalidasi.');
    }
}
