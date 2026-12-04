<?php

namespace Tests\Feature\Guru;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Nilai;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\TujuanPembelajaran;
use App\Models\User;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class AnalisisNilaiControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
    }

    public function test_class_analysis_uses_real_scores_without_classifying_the_subject_average_against_kkm(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $subject = MataPelajaran::factory()->create(['nama' => 'Matematika Analisis', 'kkm' => 75]);
        $assignment = Pengampu::factory()->for($guru)->create([
            'kelas_id' => $class->id,
            'mata_pelajaran_id' => $subject->id,
        ]);
        $students = Siswa::factory()->count(2)->for($class)->create();
        $firstAssessment = Penilaian::factory()->for($assignment)->create(['nama' => 'Penilaian Satu', 'urutan' => 1]);
        $secondAssessment = Penilaian::factory()->for($assignment)->create(['nama' => 'Penilaian Dua', 'urutan' => 2]);
        Nilai::factory()->create(['siswa_id' => $students[0]->id, 'penilaian_id' => $firstAssessment->id, 'nilai' => 80]);
        Nilai::factory()->create(['siswa_id' => $students[1]->id, 'penilaian_id' => $firstAssessment->id, 'nilai' => 60]);
        Nilai::factory()->create(['siswa_id' => $students[0]->id, 'penilaian_id' => $secondAssessment->id, 'nilai' => 100]);
        Nilai::factory()->create(['siswa_id' => $students[1]->id, 'penilaian_id' => $secondAssessment->id, 'nilai' => 80]);

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
        ]));

        $response->assertOk()
            ->assertSee('Periode Akademik')
            ->assertSee('Matematika Analisis')
            ->assertSee('Penilaian Satu')
            ->assertSee('Penilaian Dua')
            ->assertSee('2/2 siswa dinilai')
            ->assertSee('data-tooltip-value-label="Rata-rata Kelas"', false)
            ->assertSee('data-tooltip-subject="Matematika Analisis"', false)
            ->assertSee('data-tooltip-assessment="Penilaian Satu"', false)
            ->assertSee('data-chart-point data-tooltip-subject="Matematika Analisis"', false)
            ->assertSee('data-tooltip-score="70"', false)
            ->assertSee('data-tooltip-count="2"', false)
            ->assertSee('aria-label="Grafik rata-rata kelas per penilaian"', false)
            ->assertDontSee('<title>Grafik rata-rata kelas per penilaian</title>', false)
            ->assertSee(route('guru.nilai.index', [
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
                'kelas_id' => $assignment->kelas_id,
                'penilaian_id' => $firstAssessment->id,
                'return_to' => 'analysis',
            ]))
            ->assertSee('aria-label="Distribusi nilai kelas: 0–59: 0; 60–69: 1; 70–79: 0; 80–89: 2; 90–100: 1"', false)
            ->assertViewHas('distribution', fn ($distribution): bool => $distribution->pluck('value')->all() === [0, 1, 0, 2, 1])
            ->assertViewHas('classStats', fn (array $stats): bool => $stats['average'] === 80.0
                && $stats['highest'] === 100.0
                && $stats['lowest'] === 60.0
                && $stats['assessmentCount'] === 2
                && $stats['classifiedOutcomeCount'] === 0);

        $detailResponse = $this->actingAs($user)->get(route('guru.nilai.index', [
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
            'kelas_id' => $assignment->kelas_id,
            'penilaian_id' => $firstAssessment->id,
        ]));

        $detailResponse->assertOk()
            ->assertSee($students[0]->nama)
            ->assertSee($students[1]->nama)
            ->assertSee('80.00')
            ->assertSee('60.00')
            ->assertSee('Nilai tersimpan')
            ->assertDontSee('KKM');
    }

    public function test_analysis_filters_statistics_series_and_distribution_for_each_student_and_class_mode(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $subject = MataPelajaran::factory()->create(['nama' => 'Matematika Filter Analisis']);
        $assignment = Pengampu::factory()->for($guru)->create([
            'kelas_id' => $class->id,
            'mata_pelajaran_id' => $subject->id,
        ]);
        $students = collect([
            Siswa::factory()->for($class)->create(['nama' => 'V3F Siswa 1', 'nis' => 'V3F-NIS-1']),
            Siswa::factory()->for($class)->create(['nama' => 'V3F Siswa 2', 'nis' => 'V3F-NIS-2']),
            Siswa::factory()->for($class)->create(['nama' => 'V3F Siswa 3', 'nis' => 'V3F-NIS-3']),
        ]);
        $scoreMatrix = [
            [55, 60, 65, null],
            [72, 75, 78, 80],
            [92, 90, null, 100],
        ];
        $assessments = collect(range(1, 4))->map(fn (int $order): Penilaian => Penilaian::factory()->for($assignment)->create([
            'nama' => 'Asesmen Filter '.$order,
            'urutan' => $order,
            'tanggal' => '2026-10-'.str_pad((string) $order, 2, '0', STR_PAD_LEFT),
        ]));

        foreach ($scoreMatrix as $studentIndex => $scores) {
            foreach ($scores as $assessmentIndex => $score) {
                if ($score !== null) {
                    Nilai::factory()->create([
                        'siswa_id' => $students[$studentIndex]->id,
                        'penilaian_id' => $assessments[$assessmentIndex]->id,
                        'nilai' => $score,
                    ]);
                }
            }
        }

        $otherClass = Kelas::factory()->create();
        $otherStudent = Siswa::factory()->for($otherClass)->create();
        $otherAssignment = Pengampu::factory()->for($guru)->create([
            'kelas_id' => $otherClass->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create()->id,
            'tahun_ajaran_id' => TahunAjaran::factory()->create()->id,
        ]);
        $otherAssessment = Penilaian::factory()->for($otherAssignment)->create();
        Nilai::factory()->create(['siswa_id' => $otherStudent->id, 'penilaian_id' => $otherAssessment->id, 'nilai' => 10]);

        $classResponse = $this->actingAs($user)->get(route('guru.analisis.index', ['pengampu_id' => $assignment->id]));

        $classResponse->assertViewHas('analysisStats', fn (array $stats): bool => $stats['average'] === 76.7
            && $stats['highest'] === 100.0
            && $stats['lowest'] === 55.0
            && $stats['assessmentCount'] === 4)
            ->assertViewHas('analysisSeries', fn ($series): bool => $series->pluck('value')->all() === [73.0, 75.0, 71.5, 90.0]
                && $series->pluck('valueLabel')->every(fn (string $label): bool => $label === 'Rata-rata Kelas'))
            ->assertViewHas('distribution', fn ($distribution): bool => $distribution->pluck('value')->all() === [1, 2, 3, 1, 3])
            ->assertSee('Grafik rata-rata kelas per penilaian', false)
            ->assertSee('Distribusi nilai kelas', false);

        $expectedByStudent = [
            [60.0, 65.0, 55.0, 3, [55.0, 60.0, 65.0, null], [1, 2, 0, 0, 0]],
            [76.25, 80.0, 72.0, 4, [72.0, 75.0, 78.0, 80.0], [0, 0, 3, 1, 0]],
            [94.0, 100.0, 90.0, 3, [92.0, 90.0, null, 100.0], [0, 0, 0, 0, 3]],
        ];

        foreach ($students as $index => $student) {
            [$average, $highest, $lowest, $assessmentCount, $series, $distribution] = $expectedByStudent[$index];
            $response = $this->actingAs($user)->get(route('guru.analisis.index', [
                'pengampu_id' => $assignment->id,
                'siswa_id' => $student->id,
            ]));

            $response->assertViewHas('studentId', $student->id)
                ->assertViewHas('analysisStats', fn (array $stats): bool => $stats['average'] === $average
                    && $stats['highest'] === $highest
                    && $stats['lowest'] === $lowest
                    && $stats['assessmentCount'] === $assessmentCount)
                ->assertViewHas('analysisSeries', fn ($points): bool => $points->pluck('value')->all() === $series
                    && $points->pluck('valueLabel')->every(fn (string $label): bool => $label === 'Nilai Siswa'))
                ->assertViewHas('distribution', fn ($buckets): bool => $buckets->pluck('value')->all() === $distribution)
                ->assertSee('Grafik nilai siswa per penilaian', false)
                ->assertSee('Distribusi nilai siswa', false)
                ->assertSee($student->nis);
        }

        $this->actingAs($user)->get(route('guru.analisis.index', ['pengampu_id' => $assignment->id]))
            ->assertViewHas('studentId', 0)
            ->assertViewHas('analysisStats', fn (array $stats): bool => $stats['average'] === 76.7)
            ->assertViewHas('analysisSeries', fn ($series): bool => $series->pluck('value')->all() === [73.0, 75.0, 71.5, 90.0]);
    }

    public function test_analysis_return_focus_is_limited_to_the_selected_assignment_assessments(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $assessment = Penilaian::factory()->for($assignment)->create(['nama' => 'Penilaian terakhir dibuka']);
        $otherAssignment = Pengampu::factory()->for($guru)->create();
        $foreignAssessment = Penilaian::factory()->for($otherAssignment)->create(['nama' => 'Penilaian di luar konteks']);

        $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'analysis_penilaian_id' => $assessment->id,
        ]))
            ->assertOk()
            ->assertViewHas('focusedAssessment.id', $assessment->id)
            ->assertSee('Terakhir diperiksa: Penilaian terakhir dibuka');

        $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'analysis_penilaian_id' => $foreignAssessment->id,
        ]))
            ->assertOk()
            ->assertViewHas('focusedAssessment', null)
            ->assertDontSee('Penilaian di luar konteks');
    }

    public function test_analysis_and_recap_use_historical_roster_per_assessment_date(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $formerClass = Kelas::factory()->create();
        $currentClass = Kelas::factory()->create();
        $unrelatedClass = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $formerClass->id]);
        $student = Siswa::factory()->for($currentClass)->create(['nama' => 'Andi Pindahan']);
        $unverifiedStudent = Siswa::factory()->for($unrelatedClass)->create(['nama' => 'Siswa Tanpa Riwayat']);
        $conflictStudent = Siswa::factory()->for($unrelatedClass)->create(['nama' => 'Siswa Riwayat Konflik']);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create([
            'metode_rekap' => TujuanPembelajaran::METODE_RATA_RATA,
        ]);
        $beforeTransfer = Penilaian::factory()->for($assignment)->create([
            'nama' => 'Sebelum Pindah',
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'tanggal' => '2026-10-10',
            'urutan' => 1,
        ]);
        $afterTransfer = Penilaian::factory()->for($assignment)->create([
            'nama' => 'Sesudah Pindah',
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'tanggal' => '2026-10-11',
            'urutan' => 2,
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $formerClass->id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-10-10',
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $currentClass->id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'mulai_pada' => '2026-10-11',
            'berakhir_pada' => null,
        ]);
        RiwayatPenempatanSiswa::factory()->create([
            'siswa_id' => $unverifiedStudent->id,
            'kelas_id' => $formerClass->id,
            'tahun_ajaran_id' => TahunAjaran::factory()->create()->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-10-10',
        ]);
        foreach ([['2026-07-01', '2026-10-10'], ['2026-10-01', '2026-10-10']] as [$start, $end]) {
            RiwayatPenempatanSiswa::factory()->create([
                'siswa_id' => $conflictStudent->id,
                'kelas_id' => $formerClass->id,
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mulai_pada' => $start,
                'berakhir_pada' => $end,
            ]);
        }
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $beforeTransfer->id, 'nilai' => 80]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $afterTransfer->id, 'nilai' => 90]);
        Nilai::factory()->create(['siswa_id' => $unverifiedStudent->id, 'penilaian_id' => $beforeTransfer->id, 'nilai' => 40]);
        Nilai::factory()->create(['siswa_id' => $conflictStudent->id, 'penilaian_id' => $beforeTransfer->id, 'nilai' => 20]);

        $analysis = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $analysis->assertOk()
            ->assertSee('Andi Pindahan')
            ->assertDontSee('Siswa Tanpa Riwayat')
            ->assertDontSee('Siswa Riwayat Konflik')
            ->assertSee('3 nilai tersimpan tidak disertakan dalam analisis.')
            ->assertViewHas('classSeries', fn ($series): bool => $series->isEmpty())
            ->assertViewHas('analysisSeries', fn ($series): bool => $series->pluck('value')->all() === [80.0, null]
                && $series->pluck('valueLabel')->all() === ['Nilai Siswa', 'Nilai Siswa'])
            ->assertViewHas('studentAnalysis', fn (array $detail): bool => $detail['series']->pluck('value')->all() === [80.0, null]
                && $detail['missingCount'] === 0)
            ->assertViewHas('excludedScoreCount', 3);

        $recap = $this->actingAs($user)->get(route('guru.rekap-nilai.index', ['pengampu_id' => $assignment->id]));

        $recap->assertOk()
            ->assertViewHas('students', fn ($students): bool => $students->modelKeys() === [$student->id])
            ->assertViewHas('assessments', fn ($assessments): bool => $assessments->firstWhere('id', $beforeTransfer->id)->nilai->pluck('siswa_id')->all() === [$student->id]
                && $assessments->firstWhere('id', $afterTransfer->id)->nilai->isEmpty())
            ->assertViewHas('goalSummaries', fn ($summaries): bool => $summaries->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id)['totalCount'] === 1)
            ->assertViewHas('excludedScoreCount', 3);

        $this->actingAs($user)->put(route('guru.nilai.update', $beforeTransfer), ['nilai' => [$student->id => 70]])
            ->assertRedirect();

        $this->actingAs($user)->get(route('guru.analisis.index', ['pengampu_id' => $assignment->id]))
            ->assertViewHas('classSeries', fn ($series): bool => $series->first()['value'] === 70.0);
    }

    public function test_class_analysis_shows_unavailable_assessments_with_zero_marked_count_and_detail_link(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        Siswa::factory()->count(2)->for($class)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['nama' => 'Tugas Belum Dinilai']);

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
        ]));

        $response->assertOk()
            ->assertSee('Belum ada nilai tersimpan untuk penilaian pada kelas dan mata pelajaran ini.')
            ->assertSee('Tugas Belum Dinilai')
            ->assertSee('0/2 siswa dinilai')
            ->assertSee('Belum tersedia')
            ->assertSee(route('guru.nilai.index', [
                'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
                'mata_pelajaran_id' => $assignment->mata_pelajaran_id,
                'kelas_id' => $assignment->kelas_id,
                'penilaian_id' => $assessment->id,
                'return_to' => 'analysis',
            ]));
    }

    public function test_student_analysis_explains_an_increasing_trend(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $subject = MataPelajaran::factory()->create(['nama' => 'Matematika Individu']);
        $assignment = Pengampu::factory()->for($guru)->create([
            'kelas_id' => $class->id,
            'mata_pelajaran_id' => $subject->id,
        ]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Alya Meningkat']);
        $scores = [60, 65, 80, 85];

        foreach ($scores as $index => $score) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'nama' => 'Penilaian '.($index + 1),
                'urutan' => $index + 1,
                'tanggal' => now()->addDays($index),
            ]);
            Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $assessment->id,
                'nilai' => $score,
            ]);
        }

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertOk()
            ->assertSee('Alya Meningkat')
            ->assertSee('Tren Meningkat')
            ->assertSee('Berdasarkan perkembangan nilai')
            ->assertSee('4 skor valid dari 4 asesmen')
            ->assertSee('perubahan awal ke terbaru 25,00')
            ->assertSee('data-tooltip-subject="Matematika Individu"', false)
            ->assertSee('data-tooltip-value-label="Nilai Siswa"', false)
            ->assertViewHas('analysisSeries', fn ($series): bool => str_contains($series->first()['url'], 'return_to=analysis')
                && str_contains($series->first()['url'], 'analysis_siswa_id='.$student->id))
            ->assertDontSee('<title>Grafik perkembangan nilai Alya Meningkat</title>', false)
            ->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['trend']['label'] === 'Meningkat'
                && $analysis['trend']['difference'] === 25.0
                && $analysis['trend']['status'] === 'increasing');
    }

    public function test_student_analysis_reports_a_stable_trend_within_the_existing_threshold(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $student = Siswa::factory()->for($class)->create();

        foreach ([70, 71, 72, 70] as $index => $score) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'urutan' => $index + 1,
                'tanggal' => '2026-10-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
            ]);
            Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => $score]);
        }

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['trend']['label'] === 'Stabil'
            && $analysis['trend']['difference'] === 0.0);
    }

    public function test_student_analysis_reports_no_data_without_inventing_a_trend(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $student = Siswa::factory()->for($class)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-10-01', 'urutan' => 1]);
        $deletedScore = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 80,
        ]);
        $deletedScore->delete();

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertSee('Belum ada data yang dapat digambarkan.')
            ->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['average'] === null
            && $analysis['trend']['label'] === 'Belum ada data');
    }

    public function test_zero_is_valid_and_deleted_or_missing_scores_do_not_enter_the_trend(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $student = Siswa::factory()->for($class)->create();
        $assessments = collect([
            Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-10-01', 'urutan' => 1]),
            Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-10-02', 'urutan' => 2]),
            Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-10-03', 'urutan' => 3]),
        ]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessments[0]->id, 'nilai' => 0]);
        $deletedScore = Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessments[1]->id, 'nilai' => 90]);
        $deletedScore->delete();

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertSee('0,0')
            ->assertSee('—')
            ->assertDontSee('90,0')
            ->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['average'] === 0.0
            && $analysis['latest'] === 0.0
            && $analysis['missingCount'] === 2
            && $analysis['series']->pluck('value')->all() === [0.0, null, null]
            && $analysis['trend']['label'] === 'Belum cukup data');
    }

    public function test_student_analysis_reports_insufficient_data_for_one_score(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $student = Siswa::factory()->for($class)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['tanggal' => '2026-10-01', 'urutan' => 1]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 80]);

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['trend']['label'] === 'Belum cukup data');
    }

    public function test_student_analysis_does_not_classify_a_trend_from_three_scores(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $student = Siswa::factory()->for($class)->create();

        foreach ([90, 20, 70] as $index => $score) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'urutan' => $index + 1,
                'tanggal' => '2026-10-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
            ]);
            Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => $score]);
        }

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['trend']['label'] === 'Belum cukup data'
            && $analysis['trend']['difference'] === null);
    }

    public function test_student_analysis_orders_assessments_by_date_before_calculating_a_trend(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create();
        $assignment = Pengampu::factory()->for($guru)->create(['kelas_id' => $class->id]);
        $student = Siswa::factory()->for($class)->create();
        foreach ([
            ['tanggal' => '2026-10-04', 'urutan' => 1, 'nilai' => 85],
            ['tanggal' => '2026-10-03', 'urutan' => 2, 'nilai' => 80],
            ['tanggal' => '2026-10-02', 'urutan' => 3, 'nilai' => 65],
            ['tanggal' => '2026-10-01', 'urutan' => 4, 'nilai' => 60],
        ] as $scoreData) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tanggal' => $scoreData['tanggal'],
                'urutan' => $scoreData['urutan'],
            ]);
            Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $assessment->id,
                'nilai' => $scoreData['nilai'],
            ]);
        }

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['series']->pluck('value')->all() === [60.0, 65.0, 80.0, 85.0]
            && $analysis['trend']['label'] === 'Meningkat');
    }

    public function test_guru_cannot_analyze_another_gurus_assignment(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        Pengampu::factory()->for($guru)->create();
        $otherAssignment = Pengampu::factory()->create();

        $response = $this->actingAs($user)->get(route('guru.analisis.index', ['pengampu_id' => $otherAssignment->id]));

        $response->assertNotFound();
    }

    public function test_guru_cannot_analyze_a_student_outside_the_selected_class(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $assignment = Pengampu::factory()->for($guru)->create();
        $otherStudent = Siswa::factory()->create();

        $response = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $otherStudent->id,
        ]));

        $response->assertNotFound();
    }
}
