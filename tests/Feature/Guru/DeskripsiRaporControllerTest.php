<?php

namespace Tests\Feature\Guru;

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
use App\Models\TujuanPembelajaran;
use App\Models\User;
use App\Services\ScoreTrendService;
use App\Services\WaliKelasService;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class DeskripsiRaporControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
    }

    public function test_wali_can_save_a_draft_description_for_a_student_in_own_class(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();

        $response = $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Menunjukkan perkembangan yang baik dan perlu terus dipertahankan.',
            'aksi' => 'simpan_draf',
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success', 'Draf deskripsi berhasil disimpan.');
        $this->assertDatabaseHas('deskripsi', [
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
            'deskripsi_akhir' => 'Menunjukkan perkembangan yang baik dan perlu terus dipertahankan.',
            'status' => 'draft',
        ]);
    }

    public function test_description_page_displays_a_transparent_system_suggestion(): void
    {
        [$user, $student, $assignment] = $this->descriptionContext();

        $response = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));

        $response->assertOk()
            ->assertSee('Rekomendasi sistem')
            ->assertSee('Ananda telah memenuhi kriteria yang ditetapkan')
            ->assertSee('Jumlah nilai valid belum cukup untuk menyimpulkan perkembangan belajar.')
            ->assertSee('84,00');
    }

    public function test_rising_trend_does_not_claim_kktp_attainment_when_scores_remain_below_it(): void
    {
        [$user, $student, $assignment, $firstScore] = $this->descriptionContext();
        $firstScore->update(['nilai' => 60]);
        $firstAssessment = $firstScore->penilaian;
        $firstAssessment->update(['tanggal' => '2026-10-01']);

        foreach ([65, 70, 74] as $index => $value) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $firstAssessment->tujuan_pembelajaran_id,
                'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
                'urutan' => $index + 2,
                'tanggal' => '2026-10-'.str_pad((string) ($index + 2), 2, '0', STR_PAD_LEFT),
            ]);
            Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $assessment->id,
                'nilai' => $value,
            ]);
        }

        $response = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));

        $response->assertSee('Nilai pada penilaian yang tersedia menunjukkan peningkatan.')
            ->assertSee('Kompetensi yang masih perlu diperkuat berdasarkan hasil penilaian: “Memahami konsep pecahan”.')
            ->assertDontSee('telah memenuhi kriteria yang ditetapkan pada kompetensi');
    }

    public function test_rising_trend_and_attained_competency_are_both_described_separately(): void
    {
        $this->assertSuggestionForScorePattern(
            [84, 86, 90, 92],
            'Nilai pada penilaian yang tersedia menunjukkan peningkatan.',
            ['Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi: “Memahami konsep pecahan”.'],
        );
    }

    public function test_stable_high_scores_can_still_meet_the_competency_criteria(): void
    {
        $this->assertSuggestionForScorePattern(
            [78, 79, 78, 80],
            'Nilai pada penilaian yang tersedia relatif konsisten.',
            ['Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi: “Memahami konsep pecahan”.'],
        );
    }

    public function test_stable_low_scores_are_described_as_an_area_to_strengthen(): void
    {
        $this->assertSuggestionForScorePattern(
            [58, 59, 58, 60],
            'Nilai pada penilaian yang tersedia relatif konsisten.',
            ['Kompetensi yang masih perlu diperkuat berdasarkan hasil penilaian: “Memahami konsep pecahan”.'],
            ['Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi'],
        );
    }

    public function test_zero_is_used_as_a_valid_score_and_can_support_an_area_to_strengthen(): void
    {
        $this->assertSuggestionForScorePattern(
            [0],
            'Jumlah nilai valid belum cukup untuk menyimpulkan perkembangan belajar.',
            ['Kompetensi yang masih perlu diperkuat berdasarkan hasil penilaian: “Memahami konsep pecahan”.'],
            ['Nilai dari 1 penilaian belum tersedia'],
        );
    }

    public function test_incomplete_competency_results_are_not_described_as_attained_or_unattained(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $assessment = $score->penilaian;
        $assessment->update(['tanggal' => '2026-10-01']);
        Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $assessment->tujuan_pembelajaran_id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'urutan' => 2,
            'tanggal' => '2026-10-02',
        ]);

        $response = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));

        $response->assertSee('Hasil penilaian pada kompetensi “Memahami konsep pecahan” belum lengkap')
            ->assertDontSee('Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi')
            ->assertDontSee('Kompetensi yang masih perlu diperkuat berdasarkan hasil penilaian');
    }

    public function test_partial_competency_evidence_is_not_repeated_as_a_generic_incomplete_claim(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $goalId = $score->penilaian->tujuan_pembelajaran_id;
        Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goalId,
            'kategori_asesmen' => Penilaian::KATEGORI_PTS,
            'urutan' => 2,
            'tanggal' => '2026-10-02',
        ]);

        $response = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));

        $response->assertSee('Pada kompetensi “Memahami konsep pecahan”, sebagian hasil penilaian telah memenuhi kriteria, tetapi hasil lainnya belum lengkap sehingga capaian keseluruhan belum dapat disimpulkan.')
            ->assertDontSee('Hasil penilaian pada kompetensi “Memahami konsep pecahan” belum lengkap atau kriterianya belum dapat ditentukan');
    }

    public function test_empty_scores_produce_no_competency_claim(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $score->delete();

        $response = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));

        $response->assertSee('Belum tersedia nilai valid untuk menggambarkan perkembangan belajar.')
            ->assertSee('Hasil penilaian pada kompetensi “Memahami konsep pecahan” belum lengkap')
            ->assertDontSee('memenuhi kriteria yang ditetapkan pada kompetensi: “Memahami konsep pecahan”');
    }

    public function test_descriptions_personalize_distinct_competencies_and_report_mixed_evidence(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $firstAssessment = $score->penilaian;
        $firstAssessment->update(['tanggal' => '2026-10-01']);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create([
            'urutan' => 2,
            'tujuan' => 'Menerapkan operasi pecahan pada soal cerita',
            'kktp' => 75,
        ]);
        $assessment = Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'urutan' => 2,
            'tanggal' => '2026-10-02',
        ]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 65]);

        $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]))->assertSee('Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi: “Memahami konsep pecahan”.')
            ->assertSee('Kompetensi yang masih perlu diperkuat berdasarkan hasil penilaian: “Menerapkan operasi pecahan pada soal cerita”.');
    }

    public function test_students_with_different_score_patterns_receive_evidence_matched_suggestions(): void
    {
        [$user, $student, $assignment, $firstScore] = $this->descriptionContext();
        $secondStudent = Siswa::factory()->for($student->kelas)->create(['nama' => 'Bima Sintetis']);
        $firstAssessment = $firstScore->penilaian;
        $firstAssessment->update(['tanggal' => '2026-10-01']);
        $firstScore->update(['nilai' => 60]);
        Nilai::factory()->create(['siswa_id' => $secondStudent->id, 'penilaian_id' => $firstAssessment->id, 'nilai' => 60]);

        foreach ([[65, 90], [70, 65], [74, 88]] as $index => [$firstStudentScore, $secondStudentScore]) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $firstAssessment->tujuan_pembelajaran_id,
                'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
                'urutan' => $index + 2,
                'tanggal' => '2026-10-'.str_pad((string) ($index + 2), 2, '0', STR_PAD_LEFT),
            ]);
            Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => $firstStudentScore]);
            Nilai::factory()->create(['siswa_id' => $secondStudent->id, 'penilaian_id' => $assessment->id, 'nilai' => $secondStudentScore]);
        }

        $firstStudentResponse = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));
        $secondStudentResponse = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $secondStudent->id,
            'pengampu_id' => $assignment->id,
        ]));

        $firstStudentResponse->assertSee('Nilai pada penilaian yang tersedia menunjukkan peningkatan.')
            ->assertSee('Kompetensi yang masih perlu diperkuat berdasarkan hasil penilaian');
        $secondStudentResponse->assertSee('Nilai berubah naik dan turun pada beberapa penilaian')
            ->assertSee('Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi');
    }

    public function test_trend_can_be_described_when_no_sumative_competency_result_exists(): void
    {
        [$user, $student, $assignment, $firstScore] = $this->descriptionContext();
        $firstScore->update(['nilai' => 60]);
        $firstAssessment = $firstScore->penilaian;
        $firstAssessment->update([
            'kategori_asesmen' => Penilaian::KATEGORI_FORMATIF,
            'tanggal' => '2026-10-01',
        ]);

        foreach ([65, 70, 75] as $index => $value) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $firstAssessment->tujuan_pembelajaran_id,
                'kategori_asesmen' => Penilaian::KATEGORI_FORMATIF,
                'urutan' => $index + 2,
                'tanggal' => '2026-10-'.str_pad((string) ($index + 2), 2, '0', STR_PAD_LEFT),
            ]);
            Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => $value]);
        }

        $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]))->assertSee('Belum tersedia hasil penilaian kompetensi yang cukup untuk merangkum capaian.')
            ->assertSee('Nilai pada penilaian yang tersedia menunjukkan peningkatan.')
            ->assertDontSee('Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi');
    }

    public function test_description_suggestion_makes_no_trend_claim_with_insufficient_data(): void
    {
        [$user, $student, $assignment] = $this->descriptionContext();

        $response = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));

        $response->assertDontSee('Tren nilai tugas meningkat')
            ->assertDontSee('Tren nilai tugas menurun')
            ->assertDontSee('relatif konsisten')
            ->assertSee('Jumlah nilai valid belum cukup untuk menyimpulkan perkembangan belajar.');
    }

    public function test_description_makes_no_directional_claim_when_trend_data_cannot_be_compared(): void
    {
        [$user, $student, $assignment] = $this->descriptionContext();
        $this->mock(ScoreTrendService::class)
            ->shouldReceive('summarize')
            ->once()
            ->andReturn([
                'status' => 'not_comparable',
                'label' => 'Tidak dapat dibandingkan',
                'scoreCount' => 4,
                'assessmentCount' => 4,
                'missingScoreCount' => 0,
                'firstScore' => null,
                'latestScore' => null,
                'average' => null,
                'change' => null,
                'difference' => null,
                'dataQuality' => 'terbatas',
                'explanation' => 'Data tren tidak dapat dibandingkan.',
            ]);

        $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]))->assertSee('Perkembangan belajar belum dapat disimpulkan karena tanggal atau cakupan data tidak dapat dibandingkan secara konsisten.')
            ->assertDontSee('menunjukkan peningkatan')
            ->assertDontSee('cenderung lebih rendah');
    }

    public function test_description_suggestion_describes_fluctuating_values_without_calling_them_stable(): void
    {
        $this->assertSuggestionForScorePattern(
            [60, 90, 65, 88],
            'Nilai berubah naik dan turun pada beberapa penilaian, sehingga belum menunjukkan arah yang konsisten.',
        );
    }

    public function test_description_suggestion_describes_recovery_after_decline(): void
    {
        $this->assertSuggestionForScorePattern(
            [90, 75, 60, 78, 95],
            'Setelah sempat menurun, nilai pada penilaian berikutnya kembali meningkat.',
        );
    }

    public function test_description_suggestion_describes_decline_after_increase(): void
    {
        $this->assertSuggestionForScorePattern(
            [60, 75, 90, 78, 65],
            'Setelah meningkat, nilai pada penilaian berikutnya menurun dan perlu dipantau.',
        );
    }

    public function test_declining_trend_remains_separate_from_kktp_attainment(): void
    {
        [$user, $student, $assignment, $firstScore] = $this->descriptionContext();
        $scores = [95, 90, 85, 80];
        $firstScore->update(['nilai' => $scores[0]]);
        $firstAssessment = $firstScore->penilaian;
        $firstAssessment->update(['tanggal' => '2026-10-01']);

        foreach (array_slice($scores, 1) as $index => $value) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $firstAssessment->tujuan_pembelajaran_id,
                'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
                'urutan' => $index + 2,
                'tanggal' => '2026-10-'.str_pad((string) ($index + 2), 2, '0', STR_PAD_LEFT),
            ]);
            Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $assessment->id,
                'nilai' => $value,
            ]);
        }

        $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]))->assertSee('Nilai pada penilaian terbaru cenderung lebih rendah dibandingkan nilai awal.')
            ->assertSee('Ananda telah memenuhi kriteria yang ditetapkan');
    }

    public function test_wali_can_validate_a_description_when_all_scores_are_complete(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $this->submitForReview($user, $assignment, $student, 'Capaian pembelajaran sudah baik dan konsisten sepanjang semester.');

        $response = $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Capaian pembelajaran sudah baik dan konsisten sepanjang semester.',
            'aksi' => 'validasi',
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success', 'Deskripsi rapor berhasil divalidasi.');
        $this->assertDatabaseHas('deskripsi', [
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
            'status' => 'tervalidasi',
            'validasi_fingerprint' => app(WaliKelasService::class)->subjectSummary($assignment, $student)['academicFingerprint'],
        ]);
    }

    public function test_mid_period_successor_can_validate_but_former_master_wali_cannot(): void
    {
        $this->travelTo('2026-12-02 12:00:00');
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $currentTeacher = $user->guru()->firstOrFail();
        $formerTeacher = Guru::factory()->create();
        $class = $student->kelas;
        $period = $assignment->tahunAjaran;
        $class->update(['wali_kelas_id' => $formerTeacher->id]);
        $period->update([
            'tahun' => '2026/2027',
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
        $adminId = User::factory()->admin()->create()->id;

        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $formerTeacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-11-01',
            'dicatat_oleh' => $adminId,
            'alasan' => 'Riwayat wali lama untuk test.',
            'referensi_bukti' => 'SK-DESC-OLD',
        ]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $currentTeacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-11-02',
            'dicatat_oleh' => $adminId,
            'alasan' => 'Riwayat wali pengganti untuk test.',
            'referensi_bukti' => 'SK-DESC-NEW',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-07-01',
        ]);

        $this->submitForReview($user, $assignment, $student, 'Capaian semester dapat divalidasi wali pengganti aktif.');

        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Capaian semester dapat divalidasi wali pengganti aktif.',
            'aksi' => 'validasi',
        ])->assertSessionHas('success', 'Deskripsi rapor berhasil divalidasi.');

        $this->actingAs($formerTeacher->user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Mantan wali tidak boleh memvalidasi deskripsi ini.',
            'aksi' => 'validasi',
        ])->assertForbidden();
        $this->assertDatabaseHas('deskripsi', [
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
            'status' => 'tervalidasi',
            'deskripsi_akhir' => 'Capaian semester dapat divalidasi wali pengganti aktif.',
        ]);
    }

    public function test_changed_score_invalidates_validation_and_keeps_saved_text(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $this->submitForReview($user, $assignment, $student, 'Deskripsi lama yang tetap dipertahankan untuk ditinjau kembali.');
        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Deskripsi lama yang tetap dipertahankan untuk ditinjau kembali.',
            'aksi' => 'validasi',
        ]);

        $score->update(['nilai' => 60]);
        $this->actingAs($user)->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
        ]))->assertOk()
            ->assertSee('Deskripsi belum tervalidasi untuk data akademik saat ini.')
            ->assertDontSee('Deskripsi lama yang tetap dipertahankan untuk ditinjau kembali.');

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
        ]));

        $response->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('deskripsi', [
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
            'status' => 'tervalidasi',
            'deskripsi_akhir' => 'Deskripsi lama yang tetap dipertahankan untuk ditinjau kembali.',
        ]);
    }

    public function test_unrelated_assessment_name_change_does_not_invalidate_fingerprint(): void
    {
        [$user, $student, $assignment, $score, $goal] = $this->validatedDescription();
        $assessment = $score->penilaian;
        $assessment->update(['nama' => 'Nama tugas diperbarui']);

        $summary = app(WaliKelasService::class)->subjectSummary($assignment, $student);

        $this->assertTrue($summary['descriptionIsCurrent']);
    }

    public function test_tp_content_change_invalidates_and_preserves_the_description_text(): void
    {
        [$user, $student, $assignment, $score, $goal] = $this->validatedDescription();
        $goal->update(['tujuan' => 'Menyelesaikan soal cerita dengan strategi yang tepat']);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_kktp_change_invalidates_previous_validation(): void
    {
        [$user, $student, $assignment, $score, $goal] = $this->validatedDescription();
        $goal->update(['kktp' => 80]);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_assessment_category_change_invalidates_previous_validation(): void
    {
        [$user, $student, $assignment, $score] = $this->validatedDescription();
        $score->penilaian->update(['kategori_asesmen' => Penilaian::KATEGORI_PTS]);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_recap_method_change_invalidates_previous_validation(): void
    {
        [$user, $student, $assignment, $score, $goal] = $this->validatedDescription();
        $goal->update(['metode_rekap' => TujuanPembelajaran::METODE_NILAI_TERTINGGI]);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_other_student_score_does_not_invalidate_current_student(): void
    {
        [$user, $student, $assignment, $score] = $this->validatedDescription();
        $otherStudent = Siswa::factory()->for($student->kelas)->create();
        Nilai::factory()->create(['siswa_id' => $otherStudent->id, 'penilaian_id' => $score->penilaian_id, 'nilai' => 40]);

        $this->assertTrue(app(WaliKelasService::class)->subjectSummary($assignment, $student)['descriptionIsCurrent']);
    }

    public function test_formative_score_change_invalidates_description_when_it_changes_the_trend(): void
    {
        [$user, $student, $assignment, $score, $goal] = $this->validatedDescription();
        $formativeScores = [];
        foreach ([[2, '2026-10-02', 80], [3, '2026-10-03', 85], [4, '2026-10-04', 90]] as [$order, $date, $value]) {
            $formativeAssessment = Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $goal->id,
                'kategori_asesmen' => Penilaian::KATEGORI_FORMATIF,
                'urutan' => $order,
                'tanggal' => $date,
            ]);
            $formativeScores[] = Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $formativeAssessment->id,
                'nilai' => $value,
            ]);
        }
        $this->submitForReview($user, $assignment, $student, 'Deskripsi lama dipertahankan agar wali kelas dapat meninjaunya kembali.');
        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Deskripsi lama dipertahankan agar wali kelas dapat meninjaunya kembali.',
            'aksi' => 'validasi',
        ]);
        $assignment->refresh();
        $beforeChange = app(WaliKelasService::class)->subjectSummary($assignment, $student);
        $this->assertSame('recovering_after_decline', $beforeChange['trend']['status']);
        $this->assertTrue($beforeChange['descriptionIsCurrent']);

        $formativeScores[0]->update(['nilai' => 90]);
        $assignment->refresh();
        $afterChange = app(WaliKelasService::class)->subjectSummary($assignment, $student);

        $this->assertSame('volatile', $afterChange['trend']['status']);
        $this->assertFalse($afterChange['descriptionIsCurrent']);
        $this->assertStringContainsString('Nilai berubah naik dan turun', $afterChange['suggestion']);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_assessment_date_change_invalidates_previous_validation(): void
    {
        [$user, $student, $assignment, $score] = $this->validatedDescription();
        $score->penilaian->update(['tanggal' => '2026-10-02']);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_assessment_order_change_invalidates_previous_validation(): void
    {
        [$user, $student, $assignment, $score] = $this->validatedDescription();
        $score->penilaian->update(['urutan' => 2]);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_legacy_validated_description_without_fingerprint_is_blocked_from_print(): void
    {
        [$user, $student, $assignment, $score] = $this->validatedDescription();
        Deskripsi::query()
            ->where('siswa_id', $student->id)
            ->where('pengampu_id', $assignment->id)
            ->update(['validasi_fingerprint' => null, 'fingerprint_akademik' => null]);

        $this->assertPrintBlockedAndTextPreserved($user, $student, $assignment, $score);
    }

    public function test_wali_cannot_save_a_description_for_another_class(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $otherStudent = Siswa::factory()->create();
        $otherAssignment = Pengampu::factory()->create(['kelas_id' => $otherStudent->kelas_id]);
        $score = Nilai::factory()->create([
            'siswa_id' => $otherStudent->id,
            'penilaian_id' => Penilaian::factory()->for($otherAssignment)->create()->id,
        ]);

        $response = $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$otherAssignment, $otherStudent]), [
            'deskripsi_akhir' => 'Deskripsi ini tidak boleh disimpan oleh wali kelas lain.',
            'aksi' => 'validasi',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('deskripsi', ['nilai_id' => $score->id]);
    }

    public function test_incomplete_scores_cannot_be_validated_as_a_final_description(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $goal = $assignment->tujuanPembelajaran()->firstOrFail();
        Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'urutan' => 2,
        ]);
        $this->submitForReview($user, $assignment, $student, 'Deskripsi ini belum boleh divalidasi karena nilai belum lengkap.');

        $response = $this->actingAs($user)
            ->from(route('guru.wali.deskripsi.index'))
            ->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
                'deskripsi_akhir' => 'Deskripsi ini belum boleh divalidasi karena nilai belum lengkap.',
                'aksi' => 'validasi',
            ]);

        $response->assertSessionHasErrors('aksi');
        $this->assertDatabaseHas('deskripsi', ['siswa_id' => $student->id, 'pengampu_id' => $assignment->id, 'status' => 'menunggu_tinjauan']);
    }

    public function test_unmapped_legacy_assessment_blocks_final_validation_and_is_explained(): void
    {
        [$user, $student, $assignment] = $this->descriptionContext();
        $legacyAssessment = Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => null,
            'urutan' => 2,
        ]);
        $legacyScore = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $legacyAssessment->id,
            'nilai' => 90,
        ]);

        $index = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));
        $index->assertOk()->assertSee('belum terhubung dengan kompetensi atau kategori yang sesuai');
        $this->submitForReview($user, $assignment, $student, 'Capaian pembelajaran sudah baik dan konsisten sepanjang semester.');

        $response = $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Capaian pembelajaran sudah baik dan konsisten sepanjang semester.',
            'aksi' => 'validasi',
        ]);

        $response->assertSessionHasErrors('aksi');
        $this->assertDatabaseHas('deskripsi', ['siswa_id' => $student->id, 'pengampu_id' => $assignment->id, 'status' => 'menunggu_tinjauan']);
    }

    public function test_short_description_is_rejected_with_a_specific_message(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();

        $response = $this->actingAs($user)
            ->from(route('guru.wali.deskripsi.index'))
            ->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
                'deskripsi_akhir' => 'Terlalu singkat',
                'aksi' => 'simpan_draf',
            ]);

        $response->assertRedirect(route('guru.wali.deskripsi.index'))
            ->assertSessionHasErrors('deskripsi_akhir');
        $this->assertDatabaseMissing('deskripsi', ['nilai_id' => $score->id]);
    }

    public function test_description_and_status_are_required(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();

        $response = $this->actingAs($user)
            ->from(route('guru.wali.deskripsi.index'))
            ->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), []);

        $response->assertRedirect(route('guru.wali.deskripsi.index'))
            ->assertSessionHasErrors([
                'deskripsi_akhir',
                'aksi',
            ]);
        $this->assertDatabaseMissing('deskripsi', ['nilai_id' => $score->id]);
    }

    public function test_invalid_description_status_is_rejected(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();

        $response = $this->actingAs($user)
            ->from(route('guru.wali.deskripsi.index'))
            ->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
                'deskripsi_akhir' => 'Deskripsi ini cukup panjang tetapi statusnya tidak dikenali.',
                'aksi' => 'diterbitkan',
            ]);

        $response->assertRedirect(route('guru.wali.deskripsi.index'))
            ->assertSessionHasErrors('aksi');
        $this->assertDatabaseMissing('deskripsi', ['nilai_id' => $score->id]);
    }

    public function test_description_longer_than_two_thousand_characters_is_rejected(): void
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();

        $response = $this->actingAs($user)
            ->from(route('guru.wali.deskripsi.index'))
            ->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
                'deskripsi_akhir' => str_repeat('a', 2001),
                'aksi' => 'simpan_draf',
            ]);

        $response->assertRedirect(route('guru.wali.deskripsi.index'))
            ->assertSessionHasErrors('deskripsi_akhir');
        $this->assertDatabaseMissing('deskripsi', ['nilai_id' => $score->id]);
    }

    /** @return array{User, Siswa, Pengampu, Nilai} */
    private function descriptionContext(): array
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create();
        $subject = MataPelajaran::factory()->create(['kkm' => 75]);
        $assignment = Pengampu::factory()->create([
            'guru_id' => $guru->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => $subject->id,
        ]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create([
            'urutan' => 1,
            'tujuan' => 'Memahami konsep pecahan',
            'kktp' => 75,
            'metode_rekap' => TujuanPembelajaran::METODE_RATA_RATA,
        ]);
        $score = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $goal->id,
                'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
                'urutan' => 1,
                'tanggal' => '2026-10-01',
            ])->id,
            'nilai' => 84,
        ]);

        return [$user, $student, $assignment, $score];
    }

    /** @param array<int, int> $scores */
    private function assertSuggestionForScorePattern(array $scores, string $expectedText, array $additionalExpected = [], array $unexpected = []): void
    {
        [$user, $student, $assignment, $firstScore] = $this->descriptionContext();
        $firstScore->update(['nilai' => $scores[0]]);
        $firstAssessment = $firstScore->penilaian;
        $firstAssessment->update(['tanggal' => '2026-10-01']);

        foreach (array_slice($scores, 1) as $index => $value) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $firstAssessment->tujuan_pembelajaran_id,
                'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
                'urutan' => $index + 2,
                'tanggal' => '2026-10-'.str_pad((string) ($index + 2), 2, '0', STR_PAD_LEFT),
            ]);
            Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $assessment->id,
                'nilai' => $value,
            ]);
        }

        $response = $this->actingAs($user)->get(route('guru.wali.deskripsi.index', [
            'kelas_id' => $assignment->kelas_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
        ]));
        $response->assertOk()->assertSee($expectedText);

        foreach ($additionalExpected as $expected) {
            $response->assertSee($expected);
        }

        foreach ($unexpected as $text) {
            $response->assertDontSee($text);
        }
    }

    /** @return array{User, Siswa, Pengampu, Nilai, TujuanPembelajaran} */
    private function validatedDescription(): array
    {
        [$user, $student, $assignment, $score] = $this->descriptionContext();
        $this->submitForReview($user, $assignment, $student, 'Deskripsi lama dipertahankan agar wali kelas dapat meninjaunya kembali.');
        $this->actingAs($user)->put(route('guru.wali.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => 'Deskripsi lama dipertahankan agar wali kelas dapat meninjaunya kembali.',
            'aksi' => 'validasi',
        ])->assertSessionHas('success', 'Deskripsi rapor berhasil divalidasi.');

        return [$user, $student, $assignment, $score, $assignment->tujuanPembelajaran()->firstOrFail()];
    }

    private function submitForReview(User $user, Pengampu $assignment, Siswa $student, string $description): void
    {
        $this->actingAs($user)->put(route('guru.mapel.deskripsi.update', [$assignment, $student]), [
            'deskripsi_akhir' => $description,
            'aksi' => 'kirim',
        ])->assertSessionHas('success', 'Deskripsi berhasil dikirim kepada Wali Kelas.');
    }

    private function assertPrintBlockedAndTextPreserved(User $user, Siswa $student, Pengampu $assignment, Nilai $score): void
    {
        foreach (['lengkap', 'isi'] as $format) {
            $this->actingAs($user)->get(route('guru.wali.rapor.print', [
                'siswa' => $student,
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'format' => $format,
            ]))->assertRedirect()->assertSessionHas('error');
        }

        $this->assertDatabaseHas('deskripsi', [
            'siswa_id' => $student->id,
            'pengampu_id' => $assignment->id,
            'status' => 'tervalidasi',
            'deskripsi_akhir' => 'Deskripsi lama dipertahankan agar wali kelas dapat meninjaunya kembali.',
        ]);
    }
}
