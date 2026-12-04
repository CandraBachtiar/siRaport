<?php

namespace Tests\Feature\Guru;

use App\Models\Deskripsi;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Nilai;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\Siswa;
use App\Models\TujuanPembelajaran;
use App\Models\User;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class InputNilaiControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
    }

    public function test_input_page_displays_students_existing_scores_and_status(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create(['nama' => 'Tugas Tampilan']);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Siswa Tampilan']);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 65]);

        $response = $this->actingAs($user)->get(route('guru.nilai.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $assessment->id,
        ]));

        $response->assertOk()
            ->assertSee('Periode Akademik')
            ->assertSee('Tugas Tampilan')
            ->assertSee('Siswa Tampilan')
            ->assertSee('65.00')
            ->assertSee('Nilai tersimpan')
            ->assertSee('Riwayat Belum Tersedia')
            ->assertSee('Ringkasan pemeriksaan penempatan berdasarkan tanggal penilaian.')
            ->assertDontSee('Kembali ke Analisis Nilai')
            ->assertDontSee('KKM');
    }

    public function test_input_page_returns_to_class_or_student_analysis_context_for_each_assessment(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $students = Siswa::factory()->count(3)->for($class)->create();
        $assessments = collect(range(1, 3))->map(fn (int $order): Penilaian => Penilaian::factory()->for($assignment)->create([
            'nama' => 'Asesmen Navigasi '.$order,
            'urutan' => $order,
        ]));

        foreach ($assessments as $assessment) {
            $inputUrl = route('guru.nilai.index', [
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
                'kelas_id' => $assignment->kelas_id,
                'penilaian_id' => $assessment->id,
                'return_to' => 'analysis',
            ]);
            $classReturnUrl = route('guru.analisis.index', [
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
                'kelas_id' => $assignment->kelas_id,
                'analysis_penilaian_id' => $assessment->id,
            ]).'#analisis-grafik';
            $classResponse = $this->actingAs($user)->get($inputUrl);

            $classResponse->assertOk()
                ->assertSee('Kembali ke Analisis Nilai')
                ->assertViewHas('selectedAssessment.id', $assessment->id)
                ->assertViewHas('analysisReturnUrl', $classReturnUrl);

            $studentInputUrl = route('guru.nilai.index', [
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
                'kelas_id' => $assignment->kelas_id,
                'penilaian_id' => $assessment->id,
                'return_to' => 'analysis',
                'analysis_siswa_id' => $students[1]->id,
            ]);
            $studentReturnUrl = route('guru.analisis.index', [
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
                'kelas_id' => $assignment->kelas_id,
                'analysis_penilaian_id' => $assessment->id,
                'siswa_id' => $students[1]->id,
            ]).'#analisis-grafik';

            $this->actingAs($user)->get($studentInputUrl)
                ->assertOk()
                ->assertSee('Kembali ke Analisis Nilai')
                ->assertViewHas('analysisReturnUrl', $studentReturnUrl)
                ->assertViewHas('analysisReturnStudentId', $students[1]->id);
        }
    }

    public function test_analysis_return_marker_cannot_redirect_to_an_external_url_and_direct_sidebar_access_has_no_return_link(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create();

        $filters = [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $assessment->id,
        ];

        $this->actingAs($user)->get(route('guru.nilai.index', $filters + ['return_to' => 'https://evil.example']))
            ->assertOk()
            ->assertDontSee('Kembali ke Analisis Nilai')
            ->assertViewHas('analysisReturnUrl', null);

        $this->actingAs($user)->get(route('guru.nilai.index', $filters))
            ->assertOk()
            ->assertDontSee('Kembali ke Analisis Nilai')
            ->assertViewHas('analysisReturnUrl', null);
    }

    public function test_saving_scores_preserves_a_valid_analysis_return_context(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $student = Siswa::factory()->for($class)->create();
        $assessment = Penilaian::factory()->for($assignment)->create();
        $inputUrl = route('guru.nilai.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $assessment->id,
            'return_to' => 'analysis',
            'analysis_penilaian_id' => $assessment->id,
            'analysis_siswa_id' => $student->id,
        ]);
        $redirectUrl = route('guru.nilai.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $assessment->id,
            'return_to' => 'analysis',
            'analysis_penilaian_id' => $assessment->id,
            'analysis_siswa_id' => $student->id,
        ]);

        $this->actingAs($user)->get($inputUrl)->assertOk()->assertSee('Kembali ke Analisis Nilai');

        $this->actingAs($user)->put(route('guru.nilai.update', $assessment), [
            'return_to' => 'analysis',
            'analysis_siswa_id' => $student->id,
            'nilai' => [$student->id => 82],
        ])->assertRedirect($redirectUrl)
            ->assertSessionHas('success', 'Nilai berhasil disimpan.');

        $this->assertDatabaseHas('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 82]);

        $this->actingAs($user)->get($redirectUrl)
            ->assertOk()
            ->assertSee('Kembali ke Analisis Nilai')
            ->assertViewHas('analysisReturnStudentId', $student->id);
    }

    public function test_input_page_shows_verified_placement_without_changing_roster_or_score(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-03-15']);
        $student = Siswa::factory()->for($class)->create();
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mulai_pada' => '2026-03-15',
            'berakhir_pada' => '2026-03-15',
        ]);
        $score = Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 71]);

        $this->actingAs($user)->get(route('guru.nilai.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $assessment->id,
        ]))->assertOk()->assertSee('Sesuai Penempatan')->assertSee($student->nama);

        $this->assertSame($class->id, $student->fresh()->kelas_id);
        $this->assertSame(71.0, (float) $score->fresh()->nilai);
    }

    public function test_verified_historical_student_and_existing_score_remain_editable_after_transfer(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $formerClass = Kelas::factory()->create();
        $currentClass = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $formerClass->id]);
        $assessment = Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-11-10']);
        $student = Siswa::factory()->for($currentClass)->create();
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $formerClass->id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 71]);

        $this->actingAs($user)->get(route('guru.nilai.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $assessment->id,
        ]))->assertOk()->assertSee($student->nama)->assertSee('71.00');

        $this->actingAs($user)->put(route('guru.nilai.update', $assessment), ['nilai' => [$student->id => 82]])
            ->assertRedirect()
            ->assertSessionHas('success', 'Nilai berhasil disimpan.');

        $this->assertDatabaseHas('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 82]);

        $this->actingAs($user)->get(route('guru.rekap-nilai.index', ['pengampu_id' => $assignment->id]))
            ->assertOk()
            ->assertViewHas('simulations', fn ($simulations): bool => $simulations->has($student->id));
    }

    public function test_conflicting_history_cannot_be_used_to_save_a_score(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-11-10']);
        $student = Siswa::factory()->for($class)->create();

        foreach ([['2026-01-01', '2026-11-10'], ['2026-06-01', null]] as [$start, $end]) {
            RiwayatPenempatanSiswa::factory()->create([
                'siswa_id' => $student->id,
                'kelas_id' => $class->id,
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mulai_pada' => $start,
                'berakhir_pada' => $end,
            ]);
        }

        $this->actingAs($user)->put(route('guru.nilai.update', $assessment), ['nilai' => [$student->id => 82]])
            ->assertSessionHasErrors(['nilai.'.$student->id => 'Siswa tidak termasuk dalam kelas pengampu penilaian ini.']);

        $this->assertDatabaseMissing('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $assessment->id]);
    }

    public function test_non_integer_student_key_is_rejected(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $assignment = Pengampu::factory()->for($guru)->create();
        $assessment = Penilaian::factory()->for($assignment)->create();

        $this->actingAs($user)->put(route('guru.nilai.update', $assessment), ['nilai' => ['01' => 80]])
            ->assertSessionHasErrors(['nilai.01' => 'ID siswa tidak valid.']);
    }

    public function test_guru_can_save_scores_for_students_in_own_assignment_class(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create();
        $students = Siswa::factory()->count(2)->for($class)->create();

        $response = $this->actingAs($user)->put(route('guru.nilai.update', $assessment), [
            'nilai' => [
                $students[0]->id => 0,
                $students[1]->id => 100,
            ],
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success', 'Nilai berhasil disimpan.');
        $this->assertDatabaseHas('nilai', ['siswa_id' => $students[0]->id, 'penilaian_id' => $assessment->id, 'nilai' => 0]);
        $this->assertDatabaseHas('nilai', ['siswa_id' => $students[1]->id, 'penilaian_id' => $assessment->id, 'nilai' => 100]);
    }

    public function test_guru_can_update_a_score_without_changing_an_unsubmitted_students_score(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create([
            'metode_rekap' => TujuanPembelajaran::METODE_RATA_RATA,
        ]);
        $assessment = Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
        ]);
        $students = Siswa::factory()->count(2)->for($class)->create();
        Nilai::factory()->create(['siswa_id' => $students[0]->id, 'penilaian_id' => $assessment->id, 'nilai' => 85]);
        Nilai::factory()->create(['siswa_id' => $students[1]->id, 'penilaian_id' => $assessment->id, 'nilai' => 70]);

        $response = $this->actingAs($user)->put(route('guru.nilai.update', $assessment), [
            'nilai' => [$students[0]->id => 90],
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success', 'Nilai berhasil disimpan.');
        $this->assertDatabaseHas('nilai', ['siswa_id' => $students[0]->id, 'penilaian_id' => $assessment->id, 'nilai' => 90]);
        $this->assertDatabaseHas('nilai', ['siswa_id' => $students[1]->id, 'penilaian_id' => $assessment->id, 'nilai' => 70]);

        $recap = $this->actingAs($user)->get(route('guru.rekap-nilai.index', [
            'pengampu_id' => $assignment->id,
            'metode_simulasi' => 'rata_rata',
        ]));

        $recap->assertOk()
            ->assertViewHas('simulations', fn ($simulations): bool => $simulations[$students[0]->id]['nilai'] === 90.0
                && $simulations[$students[1]->id]['nilai'] === 70.0);
    }

    public function test_clearing_a_score_removes_it_from_recap_and_keeps_other_scores(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['tujuan_pembelajaran_id' => $goal->id, 'urutan' => 1]);
        $laterAssessment = Penilaian::factory()->for($assignment)->create(['tujuan_pembelajaran_id' => $goal->id, 'urutan' => 2]);
        $students = Siswa::factory()->count(2)->for($class)->create();
        $clearedScore = Nilai::factory()->create(['siswa_id' => $students[0]->id, 'penilaian_id' => $assessment->id, 'nilai' => 85]);
        $description = Deskripsi::factory()->for($clearedScore)->create();
        Nilai::factory()->create(['siswa_id' => $students[0]->id, 'penilaian_id' => $laterAssessment->id, 'nilai' => 70]);
        Nilai::factory()->create(['siswa_id' => $students[1]->id, 'penilaian_id' => $assessment->id, 'nilai' => 65]);

        $response = $this->actingAs($user)->put(route('guru.nilai.update', $assessment), [
            'nilai' => [$students[0]->id => ''],
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success', 'Nilai berhasil disimpan.');
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $students[0]->id, 'penilaian_id' => $assessment->id]);
        $this->assertDatabaseMissing('deskripsi', ['nilai_id' => $clearedScore->id]);
        $this->assertDatabaseHas('deskripsi', [
            'siswa_id' => $students[0]->id,
            'pengampu_id' => $assignment->id,
            'deskripsi_akhir' => $description->deskripsi_akhir,
        ]);
        $this->assertDatabaseHas('nilai', ['siswa_id' => $students[0]->id, 'penilaian_id' => $laterAssessment->id, 'nilai' => 70]);
        $this->assertDatabaseHas('nilai', ['siswa_id' => $students[1]->id, 'penilaian_id' => $assessment->id, 'nilai' => 65]);

        $recap = $this->actingAs($user)->get(route('guru.rekap-nilai.index', ['pengampu_id' => $assignment->id]));

        $recap->assertOk()
            ->assertSee('70,00')
            ->assertSee('Nilai belum lengkap')
            ->assertDontSee('85,00');
    }

    public function test_clearing_a_score_is_blocked_when_legacy_description_identity_is_ambiguous(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create();
        $student = Siswa::factory()->for($class)->create();
        $score = Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 85]);
        $legacyDescription = Deskripsi::query()->create([
            'nilai_id' => $score->id,
            'deskripsi_akhir' => 'Deskripsi lama yang identitas periode dan penugasannya belum dipastikan.',
        ]);

        $response = $this->actingAs($user)->put(route('guru.nilai.update', $assessment), [
            'nilai' => [$student->id => ''],
        ]);

        $response->assertRedirect()->assertSessionHasErrors('nilai');
        $this->assertDatabaseHas('nilai', ['id' => $score->id, 'nilai' => 85]);
        $this->assertDatabaseHas('deskripsi', ['id' => $legacyDescription->id, 'nilai_id' => $score->id]);
    }

    public function test_unexpected_student_key_is_rejected_when_saving_scores(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $otherClass = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create();
        $ownStudent = Siswa::factory()->for($class)->create();
        $otherStudent = Siswa::factory()->for($otherClass)->create();

        $response = $this->actingAs($user)
            ->from(route('guru.nilai.index'))
            ->put(route('guru.nilai.update', $assessment), [
                'nilai' => [
                    $ownStudent->id => 90,
                    $otherStudent->id => 100,
                ],
            ]);

        $response->assertRedirect(route('guru.nilai.index'))
            ->assertSessionHasErrors([
                'nilai.'.$otherStudent->id => 'Siswa tidak termasuk dalam kelas pengampu penilaian ini.',
            ]);
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $ownStudent->id, 'penilaian_id' => $assessment->id]);
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $otherStudent->id, 'penilaian_id' => $assessment->id]);
    }

    public function test_score_above_one_hundred_is_rejected(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assessment = Penilaian::factory()->for(Pengampu::factory()->for($guru)->state(['kelas_id' => $class->id]))->create();
        $student = Siswa::factory()->for($class)->create();

        $response = $this->actingAs($user)
            ->from(route('guru.nilai.index'))
            ->put(route('guru.nilai.update', $assessment), ['nilai' => [$student->id => 101]]);

        $response->assertRedirect(route('guru.nilai.index'))
            ->assertSessionHasErrors(['nilai.'.$student->id => 'Nilai siswa maksimal 100.']);
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $assessment->id]);
    }

    public function test_score_below_zero_is_rejected(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assessment = Penilaian::factory()->for(Pengampu::factory()->for($guru)->state(['kelas_id' => $class->id]))->create();
        $student = Siswa::factory()->for($class)->create();

        $response = $this->actingAs($user)
            ->from(route('guru.nilai.index'))
            ->put(route('guru.nilai.update', $assessment), ['nilai' => [$student->id => -1]]);

        $response->assertRedirect(route('guru.nilai.index'))
            ->assertSessionHasErrors(['nilai.'.$student->id => 'Nilai siswa minimal 0.']);
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $assessment->id]);
    }

    public function test_invalid_score_is_shown_beside_the_related_student_input(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create();
        $student = Siswa::factory()->for($class)->create(['nama' => 'Siswa Invalid']);

        $inputUrl = route('guru.nilai.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $assessment->id,
        ]);

        $response = $this->actingAs($user)
            ->from($inputUrl)
            ->followingRedirects()
            ->put(route('guru.nilai.update', $assessment), [
                'nilai' => [$student->id => 101],
            ]);

        $response->assertOk()
            ->assertSee('Nilai siswa maksimal 100.')
            ->assertSee('aria-invalid="true"', false)
            ->assertSee('aria-describedby="score-error-'.$student->id.'"', false);
    }

    public function test_guru_cannot_update_scores_for_another_gurus_assessment(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        Pengampu::factory()->for($guru)->create();
        $otherAssessment = Penilaian::factory()->create();
        $student = Siswa::factory()->create();

        $response = $this->actingAs($user)->put(route('guru.nilai.update', $otherAssessment), [
            'nilai' => [$student->id => 88],
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $otherAssessment->id]);
    }

    public function test_input_page_rejects_another_gurus_assessment_filter(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $ownAssignment = Pengampu::factory()->for($guru)->create();
        $otherAssessment = Penilaian::factory()->create([
            'pengampu_id' => Pengampu::factory()->create([
                'tahun_ajaran_id' => $ownAssignment->tahun_ajaran_id,
                'mata_pelajaran_id' => $ownAssignment->mata_pelajaran_id,
                'kelas_id' => $ownAssignment->kelas_id,
            ])->id,
        ]);

        $response = $this->actingAs($user)->get(route('guru.nilai.index', [
            'tahun_ajaran_id' => $ownAssignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $ownAssignment->mata_pelajaran_id,
            'kelas_id' => $ownAssignment->kelas_id,
            'penilaian_id' => $otherAssessment->id,
        ]));

        $response->assertNotFound();
    }
}
