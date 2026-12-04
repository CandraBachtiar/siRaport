<?php

namespace Tests\Feature;

use App\Models\Deskripsi;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Nilai;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\TujuanPembelajaran;
use App\Models\User;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class DeskripsiWorkflowControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdminTestSchema();
        $this->travelTo('2026-12-04 12:00:00');
    }

    public function test_mapel_teacher_can_save_draft_and_submit_it_for_homeroom_review(): void
    {
        [$user, $student, $assignment] = $this->workflowContext();

        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa memahami konsep dan menerapkan pengetahuan dengan baik.',
            'aksi' => 'simpan_draf',
        ])->assertRedirect(route('guru.mapel.deskripsi.index', ['pengampu_id' => $assignment->id, 'siswa_id' => $student->id]));

        $draft = Deskripsi::query()->where('siswa_id', $student->id)->where('pengampu_id', $assignment->id)->firstOrFail();
        $this->assertSame(Deskripsi::STATUS_DRAF, $draft->status);
        $this->assertSame($user->id, $draft->dibuat_oleh);
        $this->assertDatabaseHas('deskripsi_status_histories', ['deskripsi_id' => $draft->id, 'aksi' => 'simpan_draf']);

        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa memahami konsep dan menerapkan pengetahuan dengan baik.',
            'aksi' => 'kirim',
        ])->assertSessionHas('success', 'Deskripsi berhasil dikirim kepada Wali Kelas.');

        $this->assertDatabaseHas('deskripsi', [
            'id' => $draft->id,
            'status' => Deskripsi::STATUS_MENUNGGU_TINJAUAN,
            'dikirim_oleh' => $user->id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]);
        $this->assertDatabaseHas('deskripsi_status_histories', ['deskripsi_id' => $draft->id, 'aksi' => 'dikirim']);
    }

    public function test_mapel_teacher_cannot_validate_or_edit_an_assignment_owned_by_another_teacher(): void
    {
        [$user, $student, $assignment] = $this->workflowContext();
        $otherTeacher = User::factory()->guru()->create();
        $otherGuru = Guru::factory()->for($otherTeacher)->create();
        $otherAssignment = Pengampu::factory()->create([
            'guru_id' => $otherGuru->id,
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
        ]);

        $this->actingAs($user)->get(route('guru.mapel.deskripsi.index', ['pengampu_id' => $otherAssignment->id]))->assertNotFound();

        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa memahami konsep dan menerapkan pengetahuan dengan baik.',
            'aksi' => 'tervalidasi',
        ])->assertSessionHasErrors('aksi');

        $otherStudent = Siswa::factory()->create();
        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $otherStudent]), [
            'deskripsi_akhir' => 'Siswa memahami konsep dan menerapkan pengetahuan dengan baik.',
            'aksi' => 'kirim',
        ])->assertForbidden();

        $this->assertDatabaseCount('deskripsi', 0);
    }

    public function test_homeroom_can_correct_return_and_validate_a_submitted_description(): void
    {
        [$user, $student, $assignment] = $this->workflowContext();
        $this->submitDescription($user, $student, $assignment);
        $description = Deskripsi::query()->where('siswa_id', $student->id)->where('pengampu_id', $assignment->id)->firstOrFail();

        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa memahami konsep dengan baik dan menunjukkan perkembangan.',
            'aksi' => 'koreksi',
        ])->assertSessionHas('success', 'Koreksi deskripsi berhasil disimpan.');
        $this->assertSame(Deskripsi::STATUS_MENUNGGU_TINJAUAN, $description->fresh()->status);

        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa memahami konsep dengan baik dan menunjukkan perkembangan.',
            'aksi' => 'kembalikan',
            'catatan_revisi' => 'Tambahkan contoh capaian yang lebih spesifik.',
        ])->assertSessionHas('success', 'Deskripsi berhasil dikembalikan kepada Guru Mapel.');
        $this->assertDatabaseHas('deskripsi', [
            'id' => $description->id,
            'status' => Deskripsi::STATUS_PERLU_REVISI,
            'catatan_revisi' => 'Tambahkan contoh capaian yang lebih spesifik.',
            'dikembalikan_oleh' => $user->id,
        ]);

        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa memahami konsep, menyelesaikan latihan, dan menerapkan strategi dengan baik.',
            'aksi' => 'kirim',
        ])->assertSessionHas('success', 'Deskripsi berhasil dikirim kepada Wali Kelas.');

        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa memahami konsep, menyelesaikan latihan, dan menerapkan strategi dengan baik.',
            'aksi' => 'validasi',
        ])->assertSessionHas('success', 'Deskripsi rapor berhasil divalidasi.');

        $this->assertDatabaseHas('deskripsi', [
            'id' => $description->id,
            'status' => Deskripsi::STATUS_TERVALIDASI,
            'divalidasi_oleh' => $user->id,
        ]);
        $this->assertDatabaseHas('deskripsi_status_histories', ['deskripsi_id' => $description->id, 'aksi' => 'koreksi']);
        $this->assertDatabaseHas('deskripsi_status_histories', ['deskripsi_id' => $description->id, 'aksi' => 'kembalikan']);
        $this->assertDatabaseHas('deskripsi_status_histories', ['deskripsi_id' => $description->id, 'aksi' => 'validasi']);
    }

    public function test_print_uses_only_a_current_validated_description_and_requires_revalidation_after_score_change(): void
    {
        [$user, $student, $assignment, $score] = $this->workflowContext();
        $this->submitDescription($user, $student, $assignment);
        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Deskripsi tervalidasi untuk hasil belajar saat ini.',
            'aksi' => 'validasi',
        ])->assertSessionHas('success');

        $this->actingAs($user)->get(route('guru.wali.rapor.print', ['siswa' => $student, 'tahun_ajaran_id' => $assignment->tahun_ajaran_id]))
            ->assertOk()
            ->assertSee('Deskripsi tervalidasi untuk hasil belajar saat ini.');

        $score->update(['nilai' => 61]);
        $this->actingAs($user)->get(route('guru.wali.rapor.show', ['siswa' => $student, 'tahun_ajaran_id' => $assignment->tahun_ajaran_id]))
            ->assertOk()
            ->assertDontSee('Deskripsi tervalidasi untuk hasil belajar saat ini.')
            ->assertSee('Deskripsi belum tervalidasi untuk data akademik saat ini.');
        $this->actingAs($user)->get(route('guru.wali.rapor.print', ['siswa' => $student, 'tahun_ajaran_id' => $assignment->tahun_ajaran_id]))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Deskripsi ditinjau kembali setelah perubahan hasil belajar.',
            'aksi' => 'validasi',
        ])->assertSessionHas('success');

        $this->actingAs($user)->get(route('guru.wali.rapor.print', ['siswa' => $student, 'tahun_ajaran_id' => $assignment->tahun_ajaran_id]))
            ->assertOk()
            ->assertSee('Deskripsi ditinjau kembali setelah perubahan hasil belajar.');
    }

    public function test_two_workspace_teacher_keeps_password_settings_workspace_after_update(): void
    {
        [$user] = $this->workflowContext();

        $this->actingAs($user)->get(route('akun.password.edit', ['workspace' => 'mapel']))
            ->assertOk()
            ->assertViewHas('workspace', 'mapel')
            ->assertSee('name="workspace" value="mapel"', false);

        $this->actingAs($user)->put(route('akun.password.update'), [
            'workspace' => 'mapel',
            'current_password' => 'password',
            'password' => 'Password-Nouveau-2026',
            'password_confirmation' => 'Password-Nouveau-2026',
        ])->assertRedirect(route('akun.password.edit', ['workspace' => 'mapel']));

        $this->actingAs($user)->get(route('akun.password.edit', ['workspace' => 'wali']))
            ->assertOk()
            ->assertViewHas('workspace', 'wali')
            ->assertSee('name="workspace" value="wali"', false);

        $this->actingAs($user)->put(route('akun.password.update'), [
            'workspace' => 'wali',
            'current_password' => 'Password-Nouveau-2026',
            'password' => 'Password-Nouveau-2027',
            'password_confirmation' => 'Password-Nouveau-2027',
        ])->assertRedirect(route('akun.password.edit', ['workspace' => 'wali']));
    }

    /** @return array{User, Siswa, Pengampu, Nilai} */
    private function workflowContext(): array
    {
        $user = User::factory()->guru()->create(['password' => 'password']);
        $teacher = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $student = Siswa::factory()->for($class)->create();
        $subject = MataPelajaran::factory()->create();
        $assignment = Pengampu::factory()->create([
            'guru_id' => $teacher->id,
            'kelas_id' => $class->id,
            'mata_pelajaran_id' => $subject->id,
            'tahun_ajaran_id' => $period->id,
        ]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create([
            'metode_rekap' => TujuanPembelajaran::METODE_RATA_RATA,
            'kktp' => 70,
        ]);
        $assessment = Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'tanggal' => '2026-10-10',
        ]);
        $score = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 88,
        ]);

        return [$user, $student, $assignment, $score];
    }

    private function submitDescription(User $user, Siswa $student, Pengampu $assignment): void
    {
        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Siswa menunjukkan pemahaman yang baik pada materi yang dipelajari.',
            'aksi' => 'kirim',
        ])->assertSessionHas('success');
    }
}
