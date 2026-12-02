<?php

namespace Tests\Feature\Guru;

use App\Models\DataRaporSiswa;
use App\Models\Deskripsi;
use App\Models\EkstrakurikulerSiswa;
use App\Models\Guru;
use App\Models\IdentitasSekolah;
use App\Models\Kelas;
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
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class RaporSiswaControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdminTestSchema();
    }

    public function test_admin_can_create_and_update_school_identity(): void
    {
        $admin = User::factory()->admin()->create();
        $payload = ['nama_sekolah' => 'SD Contoh', 'npsn' => '12345678', 'alamat' => 'Jalan Sekolah', 'nama_kepala_sekolah' => 'Kepala Tercatat', 'nip_kepala_sekolah' => '001'];

        $this->actingAs($admin)->put(route('admin.identitas-sekolah.update'), $payload)->assertSessionHas('success');
        $this->actingAs($admin)->put(route('admin.identitas-sekolah.update'), [...$payload, 'nama_sekolah' => 'SD Diperbarui'])->assertSessionHas('success');
        $this->assertDatabaseCount('identitas_sekolah', 1);
        $this->assertDatabaseHas('identitas_sekolah', ['nama_sekolah' => 'SD Diperbarui']);
    }

    public function test_guru_cannot_manage_admin_only_school_identity_or_placement(): void
    {
        [$user, $student, $year] = $this->waliContext();

        $this->actingAs($user)->put(route('admin.identitas-sekolah.update'), ['nama_sekolah' => 'Tidak Diizinkan'])
            ->assertForbidden();
        $this->actingAs($user)->post(route('admin.keputusan-kenaikan.place'), [])
            ->assertForbidden();
        $this->assertDatabaseCount('identitas_sekolah', 0);
        $this->assertDatabaseCount('data_rapor_siswa', 0);
    }

    public function test_wali_can_record_promotion_decision_only_for_genap(): void
    {
        $this->travelTo('2027-05-15 12:00:00');
        [$user, $student, $year] = $this->waliContext('Genap');
        $year->update([
            'tahun' => '2026/2027',
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
        ])->assertRedirect();
        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
            'keputusan_oleh' => $user->id,
        ]);

        $ganjil = TahunAjaran::factory()->create(['semester' => 'Ganjil']);
        Pengampu::factory()->create(['kelas_id' => $student->kelas_id, 'tahun_ajaran_id' => $ganjil->id]);
        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $ganjil->id,
            'keputusan_kenaikan' => 'naik',
        ])->assertForbidden();
    }

    public function test_wali_cannot_record_a_promotion_decision_for_an_inactive_period(): void
    {
        [$user, $student, $year] = $this->waliContext('Genap');
        $year->update(['tahun' => '2025/2026', 'aktif' => false]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
        ])->assertForbidden();

        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
        ]);
    }

    public function test_mid_period_successor_with_stale_master_can_open_and_manage_current_report(): void
    {
        $this->travelTo('2026-12-02 12:00:00');
        $currentUser = User::factory()->guru()->create();
        $currentTeacher = Guru::factory()->for($currentUser)->create();
        $formerTeacher = Guru::factory()->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $formerTeacher->id]);
        $period = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Genap',
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $student = Siswa::factory()->for($class)->create();
        $adminId = User::factory()->admin()->create()->id;
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $formerTeacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-11-01',
            'dicatat_oleh' => $adminId,
            'alasan' => 'Riwayat pengujian wali sebelumnya.',
            'referensi_bukti' => 'SK-TEST-OLD',
        ]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $currentTeacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-11-02',
            'dicatat_oleh' => $adminId,
            'alasan' => 'Riwayat pengujian wali pengganti.',
            'referensi_bukti' => 'SK-TEST-NEW',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => null,
        ]);
        Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $period->id]);

        $this->actingAs($currentUser)->get(route('guru.wali.rapor.index'))
            ->assertOk()->assertSee($student->nama);
        $this->actingAs($currentUser)->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertOk()->assertSee($student->nama);
        $this->actingAs($currentUser)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'sakit' => 0,
            'catatan_wali_kelas' => 'Catatan dari wali pengganti aktif.',
        ])->assertSessionHas('success');
        $this->actingAs($currentUser)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'keputusan_kenaikan' => 'naik',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $period->id,
            'keputusan_kenaikan' => 'naik',
            'keputusan_oleh' => $currentUser->id,
        ]);

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $period->id,
            'sakit' => 0,
            'catatan_wali_kelas' => 'Catatan dari wali pengganti aktif.',
        ]);

        $this->actingAs($formerTeacher->user)->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertForbidden();
        $this->actingAs($formerTeacher->user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'catatan_wali_kelas' => 'Tidak boleh diubah oleh mantan wali.',
        ])->assertForbidden();
        $this->actingAs($formerTeacher->user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'keputusan_kenaikan' => 'tidak_naik',
        ])->assertForbidden();
        $this->actingAs($formerTeacher->user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertForbidden();
        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'catatan_wali_kelas' => 'Tidak boleh diubah oleh mantan wali.',
        ]);
    }

    public function test_partial_student_placement_cannot_open_or_change_whole_period_report_data(): void
    {
        $this->travelTo('2026-12-02 12:00:00');
        [$user, $student, $period] = $this->waliContext();
        $period->update([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-09-01',
        ]);

        $this->actingAs($user)->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertNotFound();
        $this->actingAs($user)->get(route('guru.wali.rapor.data.edit', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertOk()
            ->assertSee('Penempatan siswa hanya mencakup sebagian periode.')
            ->assertSee('Keputusan Kenaikan Kelas')
            ->assertDontSee('Catatan Wali Kelas');
        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'catatan_wali_kelas' => 'Tidak boleh mengubah agregat yang placement-nya parsial.',
        ])->assertForbidden();

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $period->id,
            'keputusan_kenaikan' => 'tidak_naik',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $period->id,
            'keputusan_kenaikan' => 'tidak_naik',
            'keputusan_oleh' => $user->id,
        ]);

        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $period->id,
            'catatan_wali_kelas' => 'Tidak boleh mengubah agregat yang placement-nya parsial.',
        ]);
    }

    public function test_non_wali_teacher_cannot_record_a_promotion_decision(): void
    {
        [$user, $student, $year] = $this->waliContext('Genap');
        $otherTeacher = User::factory()->guru()->create();
        $otherGuru = Guru::factory()->for($otherTeacher)->create();
        $otherClass = Kelas::factory()->create(['wali_kelas_id' => $otherGuru->id]);
        Siswa::factory()->for($otherClass)->create();

        $this->actingAs($otherTeacher)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
        ])->assertForbidden();

        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
        ]);
    }

    public function test_admin_cannot_record_a_promotion_decision(): void
    {
        [, $student, $year] = $this->waliContext('Genap');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
        ])->assertForbidden();

        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
        ]);
    }

    public function test_wali_cannot_change_a_promotion_decision_after_next_year_placement(): void
    {
        $this->travelTo('2027-05-15 12:00:00');
        [$user, $student, $year] = $this->waliContext('Genap');
        $year->update([
            'tahun' => '2026/2027',
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        DataRaporSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
            'keputusan_oleh' => $user->id,
            'sakit' => 2,
            'kokurikuler' => 'Data sebelum placement tetap tersimpan.',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $nextYear = TahunAjaran::factory()->create([
            'tahun' => '2027/2028',
            'semester' => 'Ganjil',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $nextYear->id,
            'mulai_pada' => '2027-07-01 00:00:00',
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'tidak_naik',
            'keputusan_oleh' => 999999,
            'sakit' => 99,
            'kokurikuler' => 'Percobaan perubahan parsial.',
        ])->assertSessionHasErrors([
            'keputusan_kenaikan' => 'Keputusan kenaikan kelas tidak dapat diubah karena periode atau riwayat penempatan siswa tidak memenuhi ketentuan.',
        ]);

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
            'keputusan_oleh' => $user->id,
            'sakit' => 2,
            'kokurikuler' => 'Data sebelum placement tetap tersimpan.',
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => '',
            'keputusan_oleh' => 999999,
            'sakit' => 99,
            'kokurikuler' => 'Percobaan clear parsial.',
        ])->assertSessionHasErrors([
            'keputusan_kenaikan' => 'Keputusan kenaikan kelas tidak dapat diubah karena periode atau riwayat penempatan siswa tidak memenuhi ketentuan.',
        ]);

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
            'keputusan_oleh' => $user->id,
            'sakit' => 2,
            'kokurikuler' => 'Data sebelum placement tetap tersimpan.',
        ]);
        $this->assertDatabaseHas('riwayat_penempatan_siswa', [
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01 00:00:00',
            'berakhir_pada' => '2027-06-30 00:00:00',
        ]);
        $this->assertDatabaseHas('riwayat_penempatan_siswa', [
            'siswa_id' => $student->id,
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $nextYear->id,
            'mulai_pada' => '2027-07-01 00:00:00',
            'berakhir_pada' => null,
        ]);
        $this->assertSame($student->kelas_id, $student->fresh()->kelas_id);
    }

    public function test_wali_can_save_period_data_and_extracurricular_only_for_own_class(): void
    {
        [$user, $student, $year] = $this->waliContext();
        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'sakit' => 2,
            'izin' => null,
            'tanpa_keterangan' => 0,
            'catatan_wali_kelas' => 'Catatan yang diisi wali kelas.',
            'ekstrakurikuler' => [
                ['nama_kegiatan' => 'Pramuka', 'keterangan' => 'Aktif'],
                ['nama_kegiatan' => '', 'keterangan' => ''],
            ],
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('data_rapor_siswa', ['siswa_id' => $student->id, 'tahun_ajaran_id' => $year->id, 'sakit' => 2, 'izin' => null]);
        $this->assertDatabaseHas('ekstrakurikuler_siswa', ['siswa_id' => $student->id, 'tahun_ajaran_id' => $year->id, 'nama_kegiatan' => 'Pramuka']);
        $this->assertSame(1, DataRaporSiswa::query()->count());
        $this->assertSame(1, EkstrakurikulerSiswa::query()->count());
    }

    public function test_wali_can_save_update_and_clear_optional_kokurikuler_for_student_and_period(): void
    {
        [$user, $student, $year] = $this->waliContext();
        $otherStudent = Siswa::factory()->for($student->kelas)->create();
        $otherYear = TahunAjaran::factory()->create(['semester' => 'Ganjil']);
        Pengampu::factory()->create([
            'kelas_id' => $student->kelas_id,
            'tahun_ajaran_id' => $otherYear->id,
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => 'Deskripsi awal kokurikuler.',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => 'Deskripsi awal kokurikuler.',
        ]);
        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $otherStudent->id,
            'tahun_ajaran_id' => $year->id,
        ]);
        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $otherYear->id,
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => 'Deskripsi kokurikuler yang diperbarui.',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => 'Deskripsi kokurikuler yang diperbarui.',
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => '',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => null,
        ]);
    }

    public function test_kokurikuler_accepts_3000_characters_and_rejects_longer_descriptions(): void
    {
        [$user, $student, $year] = $this->waliContext();
        $description = str_repeat('A', 3000);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => $description,
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => $description,
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => str_repeat('A', 3001),
        ])->assertSessionHasErrors('kokurikuler');

        $this->assertDatabaseHas('data_rapor_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'kokurikuler' => $description,
        ]);
    }

    public function test_partial_report_update_preserves_saved_extracurricular_activities(): void
    {
        [$user, $student, $year] = $this->waliContext();
        EkstrakurikulerSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'nama_kegiatan' => 'Pramuka',
            'keterangan' => 'Aktif',
        ]);

        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), [
            'tahun_ajaran_id' => $year->id,
            'sakit' => 1,
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('ekstrakurikuler_siswa', [
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'nama_kegiatan' => 'Pramuka',
            'keterangan' => 'Aktif',
        ]);
    }

    public function test_wali_cannot_save_negative_attendance_or_access_another_class(): void
    {
        [$user, $student, $year] = $this->waliContext();
        $payload = ['tahun_ajaran_id' => $year->id, 'sakit' => -1];
        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $student), $payload)->assertSessionHasErrors('sakit');

        $otherStudent = Siswa::factory()->create();
        $otherYear = TahunAjaran::factory()->create();
        $this->actingAs($user)->get(route('guru.wali.rapor.data.edit', ['siswa' => $otherStudent, 'tahun_ajaran_id' => $otherYear->id]))->assertNotFound();
        $this->actingAs($user)->put(route('guru.wali.rapor.data.update', $otherStudent), [
            'tahun_ajaran_id' => $otherYear->id,
            'kokurikuler' => 'Tidak berwenang.',
        ])->assertForbidden();

        $this->assertDatabaseMissing('data_rapor_siswa', [
            'siswa_id' => $otherStudent->id,
            'tahun_ajaran_id' => $otherYear->id,
        ]);
    }

    public function test_report_preview_displays_saved_school_and_student_period_data_without_fabricating_blanks(): void
    {
        [$user, $student, $year] = $this->waliContext();
        IdentitasSekolah::query()->create([
            'nama_sekolah' => 'SD Tersimpan',
            'npsn' => '12345678',
            'alamat' => 'Jl. Pendidikan',
            'nama_kepala_sekolah' => 'Kepala Sekolah Tercatat',
            'nip_kepala_sekolah' => 'NIP-001',
        ]);
        $assignment = Pengampu::query()->where('kelas_id', $student->kelas_id)->where('tahun_ajaran_id', $year->id)->firstOrFail();
        $goal = TujuanPembelajaran::factory()->for($assignment)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['tujuan_pembelajaran_id' => $goal->id]);
        $score = Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 88]);
        $longDescription = str_repeat('Capaian pembelajaran terverifikasi dan menunjukkan perkembangan yang konsisten. ', 22);
        $description = Deskripsi::factory()->for($score)->create(['status' => 'tervalidasi', 'deskripsi_akhir' => $longDescription]);
        $description->update(['validasi_fingerprint' => app(WaliKelasService::class)->subjectSummary($assignment, $student)['academicFingerprint']]);
        DataRaporSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'sakit' => 2,
            'catatan_wali_kelas' => 'Catatan periode ini.',
            'kokurikuler' => 'Siswa berkolaborasi dalam kegiatan kokurikuler.',
        ]);
        EkstrakurikulerSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'nama_kegiatan' => 'Pramuka',
            'keterangan' => 'Aktif',
        ]);
        $otherStudent = Siswa::factory()->for($student->kelas)->create();
        EkstrakurikulerSiswa::query()->create([
            'siswa_id' => $otherStudent->id,
            'tahun_ajaran_id' => $year->id,
            'nama_kegiatan' => 'Kegiatan Milik Siswa Lain',
        ]);
        $otherYear = TahunAjaran::factory()->create(['semester' => 'Ganjil']);
        Pengampu::factory()->create(['kelas_id' => $student->kelas_id, 'tahun_ajaran_id' => $otherYear->id]);
        EkstrakurikulerSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $otherYear->id,
            'nama_kegiatan' => 'Kegiatan Periode Lain',
        ]);

        $preview = $this->actingAs($user)->get(route('guru.wali.rapor.show', ['siswa' => $student, 'tahun_ajaran_id' => $year->id]));
        $preview
            ->assertOk()
            ->assertSee($student->nama)
            ->assertSee($student->nis)
            ->assertSee($student->kelas->nama)
            ->assertSee($year->tahun)
            ->assertSee($year->semester)
            ->assertSee($user->guru()->firstOrFail()->nama)
            ->assertSee($user->guru()->firstOrFail()->nip)
            ->assertSee('SD Tersimpan')
            ->assertSee('12345678')
            ->assertSee('Jl. Pendidikan')
            ->assertSee('Kepala Sekolah Tercatat')
            ->assertSee('NIP-001')
            ->assertSee($longDescription)
            ->assertSee('Pramuka')
            ->assertSee('Catatan periode ini.')
            ->assertSee('Siswa berkolaborasi dalam kegiatan kokurikuler.')
            ->assertSee('Nilai akhir mata pelajaran')
            ->assertSee('belum ditetapkan karena')
            ->assertSee('Cetak Lengkap')
            ->assertSee('Cetak Isi')
            ->assertDontSee('Kegiatan Milik Siswa Lain')
            ->assertDontSee('Kegiatan Periode Lain');
        $this->assertMatchesRegularExpression('/Sakit\s*<\/p>\s*<p[^>]*>\s*2\s*<span[^>]*>\s*hari/s', $preview->getContent());
        $this->assertMatchesRegularExpression('/Izin\s*<\/p>\s*<p[^>]*>\s*Belum diisi/s', $preview->getContent());
        $this->assertMatchesRegularExpression('/Tanpa Keterangan\s*<\/p>\s*<p[^>]*>\s*Belum diisi/s', $preview->getContent());

        $print = $this->actingAs($user)->get(route('guru.wali.rapor.print', ['siswa' => $student, 'tahun_ajaran_id' => $year->id, 'format' => 'lengkap']));
        $print->assertOk()
            ->assertSee('data-report-cover')
            ->assertSee($student->nis)
            ->assertSee($year->tahun)
            ->assertSee('Orang Tua/Wali,')
            ->assertSee('SD Tersimpan')
            ->assertSee('Pramuka')
            ->assertSee('Nilai Akhir')
            ->assertSee('Belum ditetapkan')
            ->assertSee('Siswa berkolaborasi dalam kegiatan kokurikuler.')
            ->assertSee($longDescription)
            ->assertDontSee('KKM')
            ->assertDontSee('KKTP')
            ->assertSee('Kepala Sekolah Tercatat')
            ->assertSee('NIP-001')
            ->assertDontSee('Kegiatan Milik Siswa Lain')
            ->assertDontSee('Kegiatan Periode Lain');
        $this->assertSame(1, preg_match_all('/<tr[^>]*>(?:(?!<tr).)*?Pramuka(?:(?!<tr).)*?Aktif(?:(?!<tr).)*?<\/tr>/s', $print->getContent()));

        $inside = $this->actingAs($user)->get(route('guru.wali.rapor.print', ['siswa' => $student, 'tahun_ajaran_id' => $year->id, 'format' => 'isi']));
        $inside->assertOk()
            ->assertDontSee('data-report-cover')
            ->assertSee($longDescription)
            ->assertSee('SD Tersimpan')
            ->assertSee('Pramuka')
            ->assertSee('Aktif')
            ->assertSee('Siswa berkolaborasi dalam kegiatan kokurikuler.')
            ->assertSee('Nilai Akhir')
            ->assertDontSee('KKM')
            ->assertDontSee('KKTP');
        $this->assertSame(1, preg_match_all('/<tr[^>]*>(?:(?!<tr).)*?Pramuka(?:(?!<tr).)*?Aktif(?:(?!<tr).)*?<\/tr>/s', $inside->getContent()));

        $this->assertSame(1, DataRaporSiswa::query()->count());
        $this->assertSame(3, EkstrakurikulerSiswa::query()->count());
    }

    public function test_report_preview_hides_promotion_decision_for_ganjil_even_if_legacy_data_has_one(): void
    {
        [$user, $student, $year] = $this->waliContext('Ganjil');
        DataRaporSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $year->id,
            'keputusan_kenaikan' => 'naik',
        ]);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.show', ['siswa' => $student, 'tahun_ajaran_id' => $year->id]));
        $response
            ->assertOk()
            ->assertDontSee('Keputusan Kenaikan Kelas')
            ->assertDontSee('Naik kelas');
    }

    public function test_wali_cannot_preview_or_print_student_outside_own_class(): void
    {
        [$user, , $year] = $this->waliContext();
        $otherStudent = Siswa::factory()->create();

        $this->actingAs($user)->get(route('guru.wali.rapor.show', ['siswa' => $otherStudent, 'tahun_ajaran_id' => $year->id]))
            ->assertNotFound();
        $this->actingAs($user)->get(route('guru.wali.rapor.print', ['siswa' => $otherStudent, 'tahun_ajaran_id' => $year->id]))
            ->assertNotFound();
    }

    public function test_print_rejects_unknown_format_parameter(): void
    {
        [$user, $student, $year] = $this->waliContext();

        $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $year->id,
            'format' => 'pdf-unduhan',
        ]))->assertRedirect()->assertSessionHasErrors('format');
    }

    public function test_preview_labels_unavailable_report_data_without_substituting_sample_values(): void
    {
        [$user, $student, $year] = $this->waliContext();

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.show', ['siswa' => $student, 'tahun_ajaran_id' => $year->id]));
        $response
            ->assertOk()
            ->assertSee('Belum tersedia')
            ->assertSee('Deskripsi kokurikuler belum diisi.')
            ->assertSee('Nama belum tersedia')
            ->assertDontSee('SD Tersimpan')
            ->assertDontSee('Nama Wali Contoh');
        $this->assertMatchesRegularExpression('/Sakit\s*<\/p>\s*<p[^>]*>\s*Belum diisi/s', $response->getContent());
        $this->assertMatchesRegularExpression('/Izin\s*<\/p>\s*<p[^>]*>\s*Belum diisi/s', $response->getContent());
    }

    /** @return array{User, Siswa, TahunAjaran} */
    private function waliContext(string $semester = 'Genap'): array
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $student = Siswa::factory()->for($class)->create();
        $year = TahunAjaran::factory()->create(['semester' => $semester, 'aktif' => true]);
        Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $year->id]);

        return [$user, $student, $year];
    }
}
