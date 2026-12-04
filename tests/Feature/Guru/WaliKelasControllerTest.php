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
use App\Services\WaliKelasService;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class WaliKelasControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
        $this->travelTo('2026-10-15 12:00:00');
    }

    public function test_students_page_displays_only_students_from_the_wali_class(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $ownClass = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $otherClass = Kelas::factory()->create();
        $student = Siswa::factory()->for($ownClass)->create(['nama' => 'Siswa Kelas Wali']);
        Siswa::factory()->for($otherClass)->create(['nama' => 'Siswa Kelas Lain']);
        $this->authorizeClass($guru, $ownClass, $this->activePeriod(), [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.siswa.index'));

        $response->assertOk()
            ->assertSee('Siswa Kelas Wali')
            ->assertDontSee('Siswa Kelas Lain');
    }

    public function test_wali_cannot_open_a_student_from_another_class(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $ownClass = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $this->authorizeClass($guru, $ownClass, $this->activePeriod());
        $otherStudent = Siswa::factory()->create();

        $response = $this->actingAs($user)->get(route('guru.wali.siswa.show', $otherStudent));

        $response->assertNotFound();
    }

    public function test_class_filter_cannot_select_a_class_outside_current_authority(): void
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $ownedClass = Kelas::factory()->create();
        $otherClass = Kelas::factory()->create();
        $this->authorizeClass($teacher, $ownedClass, $this->activePeriod());

        $this->actingAs($user)->get(route('guru.wali.siswa.index', ['kelas_id' => $otherClass->id]))
            ->assertNotFound();
    }

    public function test_current_legacy_roster_shows_identity_without_unverified_semester_data(): void
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Siswa Legacy Aktif']);
        $period = $this->activePeriod();
        $this->authorizeClass($teacher, $class, $period);

        $response = $this->actingAs($user)->get(route('guru.wali.siswa.index'));

        $response->assertOk()
            ->assertSee('Siswa Legacy Aktif')
            ->assertSee('Riwayat periode belum terverifikasi')
            ->assertDontSee(route('guru.wali.siswa.show', $student), false);

        $this->actingAs($user)->get(route('guru.wali.siswa.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertNotFound();
    }

    public function test_conflicting_current_placements_are_excluded_from_the_roster(): void
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Siswa Placement Konflik']);
        $period = $this->activePeriod();
        $this->authorizeClass($teacher, $class, $period, [$student]);
        RiwayatPenempatanSiswa::query()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-10-01',
        ]);

        $this->actingAs($user)->get(route('guru.wali.siswa.index'))
            ->assertOk()
            ->assertDontSee('Siswa Placement Konflik')
            ->assertDontSee('Conflict');
    }

    public function test_student_who_joins_mid_period_gets_identity_but_no_whole_period_summary(): void
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Siswa Masuk Tengah Periode']);
        $period = $this->activePeriod();
        $this->authorizeClass($teacher, $class, $period);
        RiwayatPenempatanSiswa::query()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => '2026-10-01',
        ]);

        $this->actingAs($user)->get(route('guru.wali.siswa.index'))
            ->assertOk()
            ->assertSee('Siswa Masuk Tengah Periode')
            ->assertSee('Riwayat periode belum terverifikasi');
        $this->actingAs($user)->get(route('guru.wali.siswa.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $period->id,
        ]))->assertNotFound();
    }

    public function test_period_parameter_cannot_expand_progress_authority(): void
    {
        $user = User::factory()->guru()->create();
        $teacher = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $student = Siswa::factory()->for($class)->create();
        $currentPeriod = $this->activePeriod();
        $otherPeriod = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Genap',
            'aktif' => false,
            'mulai_pada' => '2026-01-01',
            'berakhir_pada' => '2026-06-30',
        ]);
        $this->authorizeClass($teacher, $class, $currentPeriod, [$student]);
        Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $currentPeriod->id]);
        Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $otherPeriod->id]);

        $this->actingAs($user)->get(route('guru.wali.perkembangan.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $otherPeriod->id,
            'siswa_id' => $student->id,
        ]))->assertNotFound();
    }

    public function test_moved_student_keeps_old_score_but_disappears_from_old_period_views(): void
    {
        $admin = User::factory()->admin()->create();
        $waliUser = User::factory()->guru()->create();
        $wali = Guru::factory()->for($waliUser)->create();
        $subjectTeacher = Guru::factory()->create();
        $oldClass = Kelas::factory()->create(['wali_kelas_id' => $wali->id]);
        $newClass = Kelas::factory()->create();
        $schoolYear = TahunAjaran::factory()->create(['tahun' => '2025/2026', 'semester' => 'Ganjil']);
        $student = Siswa::factory()->for($oldClass)->create(['nama' => 'Siswa Pindah Histori']);
        $subject = MataPelajaran::factory()->create(['nama' => 'Matematika Riwayat']);
        $assignment = Pengampu::factory()->create([
            'guru_id' => $subjectTeacher->id,
            'mata_pelajaran_id' => $subject->id,
            'kelas_id' => $oldClass->id,
            'tahun_ajaran_id' => $schoolYear->id,
        ]);
        $assessment = Penilaian::factory()->for($assignment)->create(['nama' => 'Penilaian Riwayat']);
        $score = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 88,
        ]);
        $payload = [
            'kelas_id' => $newClass->id,
            'nis' => $student->nis,
            'nisn' => $student->nisn,
            'nama' => $student->nama,
            'jenis_kelamin' => $student->jenis_kelamin,
            'tanggal_lahir' => $student->tanggal_lahir?->toDateString(),
            'tempat_lahir' => $student->tempat_lahir,
            'alamat' => $student->alamat,
        ];

        $this->actingAs($admin)->put(route('admin.siswa.update', $student), $payload)
            ->assertRedirectToRoute('admin.siswa.index');

        $this->assertDatabaseHas('nilai', [
            'id' => $score->id,
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 88,
        ]);

        $this->actingAs($subjectTeacher->user)->get(route('guru.rekap-nilai.index', ['pengampu_id' => $assignment->id]))
            ->assertOk()
            ->assertDontSee('Siswa Pindah Histori');
        $this->actingAs($subjectTeacher->user)->get(route('guru.analisis.index', ['pengampu_id' => $assignment->id]))
            ->assertOk()
            ->assertDontSee('Siswa Pindah Histori');
        $this->actingAs($waliUser)->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $schoolYear->id,
        ]))->assertForbidden();
    }

    public function test_progress_combines_real_scores_from_all_subjects(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Alya Lintas Mapel']);
        $math = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['nama' => 'Matematika', 'kkm' => 75])->id,
        ]);
        $science = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['nama' => 'IPA', 'kkm' => 75])->id,
        ]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => Penilaian::factory()->for($math)->create()->id, 'nilai' => 80]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => Penilaian::factory()->for($science)->create()->id, 'nilai' => 60]);
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perkembangan.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertOk()
            ->assertSee('Alya Lintas Mapel')
            ->assertSee('Matematika')
            ->assertSee('IPA')
            ->assertViewHas('studentRow', fn (array $row): bool => $row['overallAverage'] === 70.0 && $row['belowKktpCount'] === 0);
    }

    public function test_attention_page_aggregates_indicators_across_subjects(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Bima Perlu Dukungan']);
        $assignment = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['kkm' => 75])->id,
        ]);
        $firstAssessment = Penilaian::factory()->for($assignment)->create(['urutan' => 1]);
        Penilaian::factory()->for($assignment)->create(['urutan' => 2]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $firstAssessment->id, 'nilai' => 60]);
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perhatian.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Bima Perlu Dukungan')
            ->assertSee('1 nilai tugas belum diisi')
            ->assertSee('1 mata pelajaran belum cukup data untuk menentukan tren');
    }

    public function test_wali_attention_counts_a_tp_once_and_shows_category_findings_separately(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Alya Wali Satu TP']);
        $assignment = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create([
            'kktp' => 75,
            'metode_rekap' => TujuanPembelajaran::METODE_RATA_RATA,
        ]);
        $assessments = collect([
            [Penilaian::KATEGORI_LINGKUP_MATERI, 'Lingkup Materi Wali'],
            [Penilaian::KATEGORI_PTS, 'PTS Wali'],
            [Penilaian::KATEGORI_AKHIR_SEMESTER, 'AAS Wali'],
        ])->map(fn (array $assessment): Penilaian => Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goal->id,
            'kategori_asesmen' => $assessment[0],
            'nama' => $assessment[1],
        ]));
        foreach ([60, 70, 90] as $index => $score) {
            Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $assessments[$index]->id,
                'nilai' => $score,
            ]);
        }
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perhatian.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('1 TP memiliki hasil kategori sumatif di bawah KKTP (2 temuan kategori)')
            ->assertSee('Jumlah hasil TP siswa di bawah KKTP')
            ->assertSee('Temuan kategori di bawah KKTP')
            ->assertViewHas('attentionRows', fn ($rows): bool => $rows->firstWhere('student.id', $student->id)['belowKktpCount'] === 1
                && $rows->firstWhere('student.id', $student->id)['belowKktpCategoryCount'] === 2);
    }

    public function test_wali_attention_explains_when_the_selected_class_has_no_assignment(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $this->activePeriod();

        $response = $this->actingAs($user)->get(route('guru.wali.perhatian.index', ['kelas_id' => $class->id]));

        $response->assertOk()
            ->assertSee('Belum ada penugasan mata pelajaran');
    }

    public function test_wali_attention_explains_when_the_selected_assignment_has_no_assessments(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $year->id]);
        $this->authorizeClass($guru, $class, $year);

        $response = $this->actingAs($user)->get(route('guru.wali.perhatian.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Belum ada data penilaian');
    }

    public function test_wali_attention_explains_when_the_selected_class_has_no_students(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $assignment = Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $year->id]);
        Penilaian::factory()->for($assignment)->create();
        $this->authorizeClass($guru, $class, $year);

        $response = $this->actingAs($user)->get(route('guru.wali.perhatian.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Belum ada siswa pada kelas ini');
    }

    public function test_wali_attention_does_not_claim_no_indicators_when_trend_data_is_insufficient(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create();
        $assignment = Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $year->id]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['tujuan_pembelajaran_id' => $goal->id]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => 90]);
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perhatian.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Data belum cukup untuk dianalisis')
            ->assertDontSee('Semua siswa dalam kondisi akademik yang baik.');
    }

    public function test_wali_attention_reports_no_indicators_when_trends_are_analyzable(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create();
        $assignment = Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $year->id]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create([
            'metode_rekap' => TujuanPembelajaran::METODE_RATA_RATA,
        ]);

        foreach ([90, 90, 90, 90] as $index => $score) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tujuan_pembelajaran_id' => $goal->id,
                'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
                'urutan' => $index + 1,
            ]);
            Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id, 'nilai' => $score]);
        }
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perhatian.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Tidak ditemukan indikator perhatian dari nilai yang tersedia')
            ->assertDontSee('Semua siswa dalam kondisi akademik yang baik.');
    }

    public function test_report_navigation_labels_and_anchor_match_their_destinations(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $this->activePeriod();

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.index', ['kelas_id' => $class->id]));

        $response->assertOk()
            ->assertSee('Data Rapor', false)
            ->assertSee('Rapor Siap Dicetak', false)
            ->assertSee('data-report-data-nav', false)
            ->assertSee('data-report-ready-nav', false)
            ->assertSee(route('guru.wali.rapor.index').'#siap-cetak', false);
    }

    public function test_teacher_and_wali_show_the_same_trend_for_the_same_assessment_scores(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $subject = MataPelajaran::factory()->create(['nama' => 'Matematika Konsistensi']);
        $assignment = Pengampu::factory()->for($guru)->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => $subject->id,
        ]);
        $student = Siswa::factory()->for($class)->create();
        $createdOutOfOrder = [
            ['tanggal' => '2026-10-05', 'urutan' => 1, 'nilai' => 90],
            ['tanggal' => '2026-10-04', 'urutan' => 2, 'nilai' => 70],
            ['tanggal' => '2026-10-03', 'urutan' => 3, 'nilai' => 100],
            ['tanggal' => '2026-10-02', 'urutan' => 4, 'nilai' => 100],
            ['tanggal' => '2026-10-01', 'urutan' => 5, 'nilai' => 0],
        ];

        foreach ($createdOutOfOrder as $scoreData) {
            $assessment = Penilaian::factory()->for($assignment)->create([
                'tanggal' => $scoreData['tanggal'],
                'urutan' => $scoreData['urutan'],
                'nama' => 'Penilaian '.$scoreData['urutan'],
            ]);
            Nilai::factory()->create([
                'siswa_id' => $student->id,
                'penilaian_id' => $assessment->id,
                'nilai' => $scoreData['nilai'],
            ]);
        }
        $this->authorizeClass($guru, $class, $year, [$student]);

        $teacherResponse = $this->actingAs($user)->get(route('guru.analisis.index', [
            'pengampu_id' => $assignment->id,
            'siswa_id' => $student->id,
        ]));
        $waliResponse = $this->actingAs($user)->get(route('guru.wali.perkembangan.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'siswa_id' => $student->id,
        ]));

        $teacherResponse->assertOk()
            ->assertSee('Penilaian 5')
            ->assertViewHas('studentAnalysis', fn (array $analysis): bool => $analysis['series']->pluck('value')->all() === [0.0, 100.0, 100.0, 70.0, 90.0]
                && $analysis['trend']['label'] === 'Fluktuatif'
                && $analysis['trend']['difference'] === 90.0);
        $waliResponse->assertOk()
            ->assertSee('Periode analisis: '.$year->tahun)
            ->assertViewHas('studentRow', function (array $row): bool {
                $this->assertSame([0.0, 100.0, 100.0, 70.0, 90.0], $row['progressSeries']->pluck('value')->all());
                $this->assertSame('Fluktuatif', $row['subjects']->first()['trend']['label']);
                $this->assertSame(90.0, $row['subjects']->first()['trend']['difference']);

                return true;
            });
    }

    public function test_wali_progress_chart_exposes_each_zero_score_with_its_assessment_context(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $subject = MataPelajaran::factory()->create(['nama' => 'Bahasa Indonesia Tooltip']);
        $assignment = Pengampu::factory()->for($guru)->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => $subject->id,
        ]);
        $student = Siswa::factory()->for($class)->create();
        $assessment = Penilaian::factory()->for($assignment)->create([
            'nama' => 'Menulis',
            'tanggal' => '2026-10-29',
            'urutan' => 1,
        ]);
        Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 0,
        ]);
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perkembangan.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertOk()
            ->assertSee('Detail Penilaian')
            ->assertSee('data-tooltip-subject="Bahasa Indonesia Tooltip"', false)
            ->assertSee('data-tooltip-assessment="Menulis"', false)
            ->assertSee('data-tooltip-date="29 Oktober 2026"', false)
            ->assertSee('data-tooltip-score="0"', false)
            ->assertSee('data-tooltip-value-label="Nilai Siswa"', false)
            ->assertDontSee('/guru/input-nilai', false)
            ->assertSee('Nilai Siswa: 0,00', false)
            ->assertSee('aria-label="Perkembangan nilai siswa lintas mata pelajaran"', false)
            ->assertDontSee('<title>Perkembangan nilai siswa lintas mata pelajaran</title>', false)
            ->assertViewHas('studentRow', function (array $row): bool {
                $point = $row['progressSeries']->first();

                $this->assertSame('Bahasa Indonesia Tooltip', $point['subjectName']);
                $this->assertSame('Menulis', $point['assessmentName']);
                $this->assertSame('29 Oktober 2026', $point['detailDateLabel']);
                $this->assertSame(0.0, $point['value']);

                return true;
            });
    }

    public function test_wali_progress_chart_keeps_empty_scores_without_inventing_tooltip_data(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $assignment = Pengampu::factory()->for($guru)->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
        ]);
        $student = Siswa::factory()->for($class)->create();
        Penilaian::factory()->for($assignment)->create(['nama' => 'Tugas Belum Dinilai']);
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perkembangan.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertOk()
            ->assertSee('Belum ada data yang dapat digambarkan.')
            ->assertDontSee('data-chart-tooltip', false)
            ->assertViewHas('studentRow', fn (array $row): bool => $row['progressSeries']->first()['value'] === null);
    }

    public function test_subject_average_chart_keeps_valid_zero_and_missing_data_distinct(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create();
        $mathAssignment = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['nama' => 'Matematika Nol'])->id,
        ]);
        $scienceAssignment = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['nama' => 'IPA Kosong'])->id,
        ]);
        $mathAssessment = Penilaian::factory()->for($mathAssignment)->create();
        Penilaian::factory()->for($scienceAssignment)->create();
        Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $mathAssessment->id,
            'nilai' => 0,
        ]);
        $this->authorizeClass($guru, $class, $year, [$student]);

        $response = $this->actingAs($user)->get(route('guru.wali.perkembangan.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'siswa_id' => $student->id,
        ]));

        $response->assertOk()
            ->assertSee('Matematika Nol')
            ->assertSee('IPA Kosong')
            ->assertViewHas('studentRow', function (array $row): bool {
                $valuesBySubject = $row['subjectSeries']->keyBy('label')->map(fn (array $item): ?float => $item['value']);

                $this->assertSame(0.0, $valuesBySubject->get('Matematika Nol'));
                $this->assertNull($valuesBySubject->get('IPA Kosong'));

                return true;
            });
    }

    public function test_print_is_blocked_with_an_accurate_reason_when_description_is_not_validated(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create();
        $assignment = Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $year->id]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['tujuan_pembelajaran_id' => $goal->id]);
        Nilai::factory()->create(['siswa_id' => $student->id, 'penilaian_id' => $assessment->id]);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertRedirectToRoute('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $year->id,
        ])->assertSessionHas('error', 'Rapor belum dapat dicetak: deskripsi belum divalidasi.');
    }

    public function test_ready_report_can_be_opened_in_the_print_view(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create(['nama' => 'Ibu Wali']);
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Citra Siap Cetak']);
        $assignment = Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $year->id]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create();
        $assessment = Penilaian::factory()->for($assignment)->create(['tujuan_pembelajaran_id' => $goal->id]);
        $score = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 88,
        ]);
        $description = Deskripsi::factory()->for($score)->create([
            'deskripsi_akhir' => 'Menunjukkan capaian yang konsisten dan sangat baik.',
            'status' => 'tervalidasi',
        ]);
        $description->update([
            'validasi_fingerprint' => app(WaliKelasService::class)
                ->subjectSummary($assignment, $student)['academicFingerprint'],
        ]);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Citra Siap Cetak')
            ->assertSee('Menunjukkan capaian yang konsisten dan sangat baik.')
            ->assertSee('Ibu Wali');

        $this->assertStringContainsString('Belum diisi.', $response->getContent());
    }

    public function test_report_preview_displays_identity_subject_and_completion_status(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id, 'tingkat' => 'VIII', 'nama' => 'C']);
        $year = TahunAjaran::factory()->create(['aktif' => true]);
        $student = Siswa::factory()->for($class)->create(['nama' => 'Dina Preview']);
        $assignment = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['nama' => 'Bahasa Indonesia'])->id,
        ]);
        Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => Penilaian::factory()->for($assignment)->create()->id,
            'nilai' => 82,
        ]);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Dina Preview')
            ->assertSee('Bahasa Indonesia')
            ->assertSee('Rapor belum siap dicetak.')
            ->assertSee('Deskripsi rapor belum divalidasi')
            ->assertDontSee('0 nilai belum lengkap.');
        $this->assertMatchesRegularExpression('/<dd[^>]*>\s*VIII\s+C\s*<\/dd>/s', $response->getContent());
        $this->assertMatchesRegularExpression('/Deskripsi rapor belum divalidasi untuk\s+seluruh mata pelajaran\./s', $response->getContent());
    }

    public function test_report_preview_preserves_paragraph_breaks_in_the_saved_description(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = $this->activePeriod();
        $student = Siswa::factory()->for($class)->create();
        $assignment = Pengampu::factory()->create([
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $year->id,
            'mata_pelajaran_id' => MataPelajaran::factory()->create(['nama' => 'Matematika'])->id,
        ]);
        $goal = TujuanPembelajaran::factory()->for($assignment)->create();
        $assessment = Penilaian::factory()->for($assignment)->create([
            'tujuan_pembelajaran_id' => $goal->id,
        ]);
        $score = Nilai::factory()->create([
            'siswa_id' => $student->id,
            'penilaian_id' => $assessment->id,
            'nilai' => 88,
        ]);
        $descriptionText = "Paragraf pertama merangkum bukti yang tersedia.\n\nParagraf kedua memberi catatan tindak lanjut.";
        $description = Deskripsi::factory()->for($score)->create([
            'deskripsi_akhir' => $descriptionText,
            'status' => 'tervalidasi',
        ]);
        $description->update([
            'validasi_fingerprint' => app(WaliKelasService::class)
                ->subjectSummary($assignment, $student)['academicFingerprint'],
        ]);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $year->id,
        ]));

        $response->assertOk()
            ->assertSee('Paragraf pertama merangkum bukti yang tersedia.')
            ->assertSee('Paragraf kedua memberi catatan tindak lanjut.')
            ->assertSee('whitespace-pre-line break-words', false);
    }

    public function test_profile_displays_the_authenticated_wali_identity(): void
    {
        $user = User::factory()->guru()->create(['email' => 'wali@example.test']);
        $guru = Guru::factory()->for($user)->create(['nama' => 'Bapak Wali Profil', 'nip' => '198765']);
        Kelas::factory()->create(['wali_kelas_id' => $guru->id, 'tingkat' => 'IX', 'nama' => 'B']);
        $this->activePeriod();

        $response = $this->actingAs($user)->get(route('guru.wali.profil.show'));

        $response->assertOk()
            ->assertSee('Bapak Wali Profil')
            ->assertSee('198765')
            ->assertSee('wali@example.test')
            ->assertSee('IX B');
    }

    public function test_filter_rejects_a_school_year_without_an_assignment_in_the_wali_class(): void
    {
        $user = User::factory()->guru()->create();
        $guru = Guru::factory()->for($user)->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $ownYear = TahunAjaran::factory()->create(['aktif' => true]);
        $otherYear = TahunAjaran::factory()->create();
        Pengampu::factory()->create(['kelas_id' => $class->id, 'tahun_ajaran_id' => $ownYear->id]);

        $response = $this->actingAs($user)->get(route('guru.wali.rapor.index', [
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $otherYear->id,
        ]));

        $response->assertNotFound();
    }

    private function activePeriod(): TahunAjaran
    {
        return TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Ganjil',
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2027-06-30',
        ]);
    }

    /** @param iterable<int, Siswa> $students */
    private function authorizeClass(Guru $teacher, Kelas $class, TahunAjaran $period, iterable $students = []): void
    {
        $period->update([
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
            'referensi_bukti' => 'SK-CONTROLLER-001',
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
