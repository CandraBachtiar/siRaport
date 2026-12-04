<?php

namespace Tests\Feature\Integration;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\TujuanPembelajaran;
use App\Models\User;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class RaporDigitalFlowTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
        $this->travelTo('2025-10-15 12:00:00');
    }

    public function test_complete_admin_to_printed_report_flow_uses_consistent_academic_data(): void
    {
        $context = $this->createAcademicContext();
        $student = $context['students'][0];
        $firstAssessment = $this->createAssessment($context['assignment'], 1, 'Tugas Pecahan');
        $secondAssessment = $this->createAssessment($context['assignment'], 2, 'Ulangan Pecahan');

        $this->saveScore($context['teacherUser'], $firstAssessment, $student, 60);
        $this->saveScore($context['teacherUser'], $secondAssessment, $student, 80);

        $recap = $this->actingAs($context['teacherUser'])
            ->get(route('guru.rekap-nilai.index', ['pengampu_id' => $context['assignment']->id]));
        $recap->assertOk()
            ->assertSee('Tugas Pecahan')
            ->assertSee('Ulangan Pecahan')
            ->assertSee('Siswa Lengkap')
            ->assertSee('70,00')
            ->assertSee('Belum mencapai KKTP')
            ->assertViewHas('goalSummaries', function ($goals) use ($student): bool {
                $result = $goals->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id);

                return $result !== null && $result['score'] === 70.0 && $result['isComplete'];
            });

        $analysis = $this->actingAs($context['teacherUser'])->get(route('guru.analisis.index', [
            'pengampu_id' => $context['assignment']->id,
            'siswa_id' => $student->id,
        ]));
        $analysis->assertOk()
            ->assertViewHas('studentAnalysis', fn (?array $studentAnalysis): bool => $studentAnalysis !== null
                && $studentAnalysis['average'] === 70.0
                && $studentAnalysis['student']->id === $student->id);

        $attention = $this->actingAs($context['teacherUser'])->get(route('guru.perhatian.index', [
            'tahun_ajaran_id' => $context['schoolYear']->id,
        ]));
        $attention->assertOk()
            ->assertSee($student->nama)
            ->assertSee('Perlu Tindak Lanjut');

        $description = 'Menunjukkan pemahaman yang berkembang dan dapat menerapkan konsep pecahan dengan baik.';
        $this->actingAs($context['teacherUser'])
            ->put(route('guru.mapel.deskripsi.update', [$context['assignment'], $student]), [
                'deskripsi_akhir' => $description,
                'aksi' => 'kirim',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Deskripsi berhasil dikirim kepada Wali Kelas.');

        $this->actingAs($context['teacherUser'])
            ->put(route('guru.wali.deskripsi.update', [$context['assignment'], $student]), [
                'deskripsi_akhir' => $description,
                'aksi' => 'validasi',
            ])
            ->assertSessionHas('success', 'Deskripsi rapor berhasil divalidasi.');

        $report = $this->actingAs($context['teacherUser'])->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $context['schoolYear']->id,
        ]));
        $report->assertOk()
            ->assertSee($student->nama)
            ->assertSee($student->nis)
            ->assertSee('2025/2026')
            ->assertSee('Semester Ganjil')
            ->assertSee('Guru Kelas Integrasi')
            ->assertSee($description)
            ->assertSee('Cetak Lengkap')
            ->assertSee('Cetak Isi')
            ->assertSee('Nilai akhir mata pelajaran belum ditetapkan')
            ->assertViewHas('studentRow', fn (array $row): bool => $row['readyToPrint']
                && $row['subjects']->first()['average'] === 70.0);
        $this->assertMatchesRegularExpression('/<dd[^>]*>\s*V\s+A\s*<\/dd>/s', $report->getContent());

        $print = $this->actingAs($context['teacherUser'])->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $context['schoolYear']->id,
        ]));
        $print->assertOk()
            ->assertSee('Rapor Hasil Belajar')
            ->assertSee('data-report-cover')
            ->assertSee('Nilai Akhir')
            ->assertSee('Belum ditetapkan')
            ->assertSee('2025/2026')
            ->assertSee('Semester Ganjil')
            ->assertSee($student->nama)
            ->assertDontSee('70,00')
            ->assertSee($description);
        $this->assertMatchesRegularExpression('/<dd[^>]*>\s*V\s+A\s*<\/dd>/s', $print->getContent());
    }

    public function test_incomplete_scores_remain_empty_and_block_report_validation_and_printing(): void
    {
        $context = $this->createAcademicContext(studentCount: 2);
        [$student, $otherStudent] = $context['students'];
        $firstAssessment = $this->createAssessment($context['assignment'], 1, 'Tugas Belum Lengkap');
        $secondAssessment = $this->createAssessment($context['assignment'], 2, 'Ulangan Belum Lengkap');
        $this->saveScore($context['teacherUser'], $firstAssessment, $student, 76);

        $recap = $this->actingAs($context['teacherUser'])
            ->get(route('guru.rekap-nilai.index', ['pengampu_id' => $context['assignment']->id]));
        $recap->assertOk()
            ->assertSee('Nilai belum lengkap')
            ->assertSee('Hasil sementara: 76,00')
            ->assertSee('1/2')
            ->assertSee('asesmen terisi')
            ->assertViewHas('goalSummaries', function ($goals) use ($student, $secondAssessment): bool {
                $result = $goals->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id);

                return $result !== null
                    && $result['score'] === 76.0
                    && $result['filledCount'] === 1
                    && $result['totalCount'] === 2
                    && $result['scores']->get($secondAssessment->id) === null
                    && ! $result['isComplete'];
            });
        $this->assertMatchesRegularExpression('/1\/2\s+asesmen terisi/s', $recap->getContent());

        $analysis = $this->actingAs($context['teacherUser'])->get(route('guru.analisis.index', [
            'pengampu_id' => $context['assignment']->id,
            'siswa_id' => $student->id,
        ]));
        $analysis->assertOk()
            ->assertSee('Hasil sementara: 76,00')
            ->assertSee('1/2')
            ->assertSee('asesmen terisi')
            ->assertSee('Nilai belum lengkap')
            ->assertViewHas('studentAnalysis', fn (?array $studentAnalysis): bool => $studentAnalysis !== null
                && $studentAnalysis['average'] === 76.0
                && $studentAnalysis['missingCount'] === 1
                && $studentAnalysis['trend']['label'] === 'Belum cukup data');
        $this->assertMatchesRegularExpression('/1\/2\s+asesmen terisi/s', $analysis->getContent());

        $this->actingAs($context['teacherUser'])
            ->put(route('guru.mapel.deskripsi.update', [$context['assignment'], $student]), [
                'deskripsi_akhir' => 'Deskripsi tidak boleh tervalidasi sebelum semua nilai terisi.',
                'aksi' => 'kirim',
            ])
            ->assertSessionHas('success', 'Deskripsi berhasil dikirim kepada Wali Kelas.');

        $this->actingAs($context['teacherUser'])
            ->put(route('guru.wali.deskripsi.update', [$context['assignment'], $student]), [
                'deskripsi_akhir' => 'Deskripsi tidak boleh tervalidasi sebelum semua nilai terisi.',
                'aksi' => 'validasi',
            ])
            ->assertSessionHasErrors('aksi');

        $report = $this->actingAs($context['teacherUser'])->get(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $context['schoolYear']->id,
        ]));
        $report->assertOk()
            ->assertSee('Rapor belum siap dicetak.')
            ->assertSee('Hasil sementara: 76,00')
            ->assertSee('1/2')
            ->assertSee('asesmen terisi')
            ->assertSee('Nilai belum lengkap')
            ->assertSee('Deskripsi rapor belum divalidasi')
            ->assertSee('Cetak Lengkap Belum Tersedia')
            ->assertSee('Cetak Isi Belum Tersedia');
        $this->assertMatchesRegularExpression('/1\s+nilai\s+tugas belum diisi/s', $report->getContent());
        $this->assertMatchesRegularExpression('/1\/2\s+asesmen terisi/s', $report->getContent());
        $this->assertMatchesRegularExpression('/Deskripsi rapor belum divalidasi untuk\s+seluruh mata pelajaran\./s', $report->getContent());

        $this->actingAs($context['teacherUser'])->get(route('guru.wali.rapor.print', [
            'siswa' => $student,
            'tahun_ajaran_id' => $context['schoolYear']->id,
        ]))->assertRedirect(route('guru.wali.rapor.show', [
            'siswa' => $student,
            'tahun_ajaran_id' => $context['schoolYear']->id,
        ]))->assertSessionHas('error', 'Rapor belum dapat dicetak: nilai belum lengkap dan deskripsi belum divalidasi.');

        $this->assertDatabaseHas('deskripsi', [
            'siswa_id' => $student->id,
            'pengampu_id' => $context['assignment']->id,
            'deskripsi_akhir' => 'Deskripsi tidak boleh tervalidasi sebelum semua nilai terisi.',
            'status' => 'menunggu_tinjauan',
        ]);
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $otherStudent->id, 'penilaian_id' => $firstAssessment->id]);
    }

    public function test_updated_zero_and_cleared_scores_are_reflected_in_recap_and_analysis(): void
    {
        $context = $this->createAcademicContext();
        $student = $context['students'][0];
        $firstAssessment = $this->createAssessment($context['assignment'], 1, 'Tugas Perubahan');
        $secondAssessment = $this->createAssessment($context['assignment'], 2, 'Ulangan Perubahan');
        $this->saveScore($context['teacherUser'], $firstAssessment, $student, 60);
        $this->saveScore($context['teacherUser'], $secondAssessment, $student, 100);

        $this->saveScore($context['teacherUser'], $firstAssessment, $student, 0);
        $this->saveScore($context['teacherUser'], $secondAssessment, $student, 80);

        $updatedRecap = $this->actingAs($context['teacherUser'])
            ->get(route('guru.rekap-nilai.index', ['pengampu_id' => $context['assignment']->id]));
        $updatedRecap->assertOk()
            ->assertViewHas('goalSummaries', fn ($goals): bool => $goals->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id)['score'] === 40.0
                && $goals->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id)['scores']->get($firstAssessment->id) === 0.0);

        $this->saveScore($context['teacherUser'], $secondAssessment, $student, '');

        $recap = $this->actingAs($context['teacherUser'])
            ->get(route('guru.rekap-nilai.index', ['pengampu_id' => $context['assignment']->id]));
        $recap->assertOk()
            ->assertSee('0,00')
            ->assertSee('Nilai belum lengkap')
            ->assertViewHas('goalSummaries', fn ($goals): bool => $goals->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id)['score'] === 0.0
                && $goals->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id)['scores']->get($secondAssessment->id) === null
                && ! $goals->first()['categories'][Penilaian::KATEGORI_LINGKUP_MATERI]['rows']->get($student->id)['isComplete']);

        $this->assertDatabaseHas('nilai', [
            'siswa_id' => $student->id,
            'penilaian_id' => $firstAssessment->id,
            'nilai' => 0,
        ]);
        $this->assertDatabaseMissing('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $secondAssessment->id]);

        $analysis = $this->actingAs($context['teacherUser'])->get(route('guru.analisis.index', [
            'pengampu_id' => $context['assignment']->id,
            'siswa_id' => $student->id,
        ]));
        $analysis->assertOk()
            ->assertViewHas('studentAnalysis', fn (?array $studentAnalysis): bool => $studentAnalysis !== null
                && $studentAnalysis['average'] === 0.0
                && $studentAnalysis['latest'] === 0.0
                && $studentAnalysis['missingCount'] === 1);
    }

    public function test_admin_and_unassigned_teacher_cannot_write_teacher_or_wali_data(): void
    {
        $context = $this->createAcademicContext();
        $student = $context['students'][0];
        $assessment = $this->createAssessment($context['assignment'], 1, 'Penilaian Hak Akses');
        $otherTeacher = Guru::factory()->create();

        $this->actingAs($context['admin'])->put(route('guru.nilai.update', $assessment), [
            'nilai' => [$student->id => 90],
        ])->assertForbidden();

        $this->actingAs($otherTeacher->user)->put(route('guru.nilai.update', $assessment), [
            'nilai' => [$student->id => 90],
        ])->assertForbidden();

        $this->actingAs($otherTeacher->user)->put(route('guru.wali.deskripsi.update', [$context['assignment'], $student]), [
            'deskripsi_akhir' => 'Pengguna ini tidak memiliki penugasan wali untuk kelas siswa.',
            'aksi' => 'validasi',
        ])->assertForbidden();

        $this->assertDatabaseMissing('nilai', ['siswa_id' => $student->id, 'penilaian_id' => $assessment->id]);
        $this->assertDatabaseMissing('deskripsi', ['deskripsi_akhir' => 'Pengguna ini tidak memiliki penugasan wali untuk kelas siswa.']);
    }

    /**
     * @return array{
     *     admin: User,
     *     teacherUser: User,
     *     teacher: Guru,
     *     class: Kelas,
     *     subject: MataPelajaran,
     *     schoolYear: TahunAjaran,
     *     assignment: Pengampu,
     *     students: array<int, Siswa>
     * }
     */
    private function createAcademicContext(int $studentCount = 1): array
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.guru.store'), [
            'name' => 'Guru Kelas Integrasi',
            'nip' => 'NIP-INTEGRASI-001',
            'email' => 'guru-integrasi@example.test',
            'password' => 'Password123!',
        ])->assertRedirectToRoute('admin.guru.index');
        $teacher = Guru::query()->where('nip', 'NIP-INTEGRASI-001')->firstOrFail();
        $teacherUser = $teacher->user;

        $this->actingAs($admin)->post(route('admin.kelas.store'), [
            'tingkat' => 'V',
            'nama' => 'A',
        ])->assertRedirectToRoute('admin.kelas.index');
        $class = Kelas::query()->where('nama', 'A')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.mata-pelajaran.store'), [
            'kode' => 'MAT-INTEGRASI',
            'nama' => 'Matematika Integrasi',
            'kkm' => 75,
        ])->assertRedirectToRoute('admin.mata-pelajaran.index');
        $subject = MataPelajaran::query()->where('kode', 'MAT-INTEGRASI')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.tahun-ajaran.store'), [
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'aktif' => '1',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ])->assertRedirectToRoute('admin.tahun-ajaran.index');
        $schoolYear = TahunAjaran::query()->where('tahun', '2025/2026')->where('semester', 'Ganjil')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $class), [
            'guru_id' => $teacher->id,
            'tahun_ajaran_id' => $schoolYear->id,
            'mulai_pada' => '2025-07-01',
            'alasan' => 'Penugasan wali untuk alur integrasi.',
            'referensi_bukti' => 'TEST-INTEGRASI-001',
        ])->assertRedirect(route('admin.kelas.edit', $class));

        $students = [];

        for ($index = 1; $index <= $studentCount; $index++) {
            $this->actingAs($admin)->post(route('admin.siswa.store'), [
                'kelas_id' => $class->id,
                'nis' => 'NIS-INTEGRASI-'.$index,
                'nisn' => 'NISN-INTEGRASI-'.$index,
                'nama' => $index === 1 ? 'Siswa Lengkap' : 'Siswa Belum Lengkap',
                'jenis_kelamin' => 'P',
                'tanggal_lahir' => '2015-04-20',
                'tempat_lahir' => 'Makassar',
                'alamat' => 'Alamat fiktif untuk pengujian',
            ])->assertRedirectToRoute('admin.siswa.index');

            $students[] = Siswa::query()->where('nis', 'NIS-INTEGRASI-'.$index)->firstOrFail();
        }

        $this->actingAs($admin)->post(route('admin.pengampu.store'), [
            'guru_id' => $teacher->id,
            'mata_pelajaran_id' => $subject->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $schoolYear->id,
        ])->assertRedirectToRoute('admin.pengampu.index');
        $assignment = Pengampu::query()
            ->where('guru_id', $teacher->id)
            ->where('kelas_id', $class->id)
            ->where('mata_pelajaran_id', $subject->id)
            ->where('tahun_ajaran_id', $schoolYear->id)
            ->firstOrFail();

        $this->actingAs($teacherUser)->post(route('guru.tujuan-pembelajaran.store', $assignment), [
            'urutan' => 1,
            'tujuan' => 'Murid menerapkan konsep pembelajaran pada pemecahan masalah.',
            'kktp' => 75,
            'metode_rekap' => TujuanPembelajaran::METODE_RATA_RATA,
        ])->assertRedirectToRoute('guru.tujuan-pembelajaran.index', $assignment);

        return compact('admin', 'teacherUser', 'teacher', 'class', 'subject', 'schoolYear', 'assignment', 'students');
    }

    private function createAssessment(Pengampu $assignment, int $order, string $name): Penilaian
    {
        $user = $assignment->guru->user;
        $tujuanPembelajaran = TujuanPembelajaran::query()
            ->where('pengampu_id', $assignment->id)
            ->firstOrFail();

        $this->actingAs($user)->post(route('guru.penilaian.store'), [
            'pengampu_id' => $assignment->id,
            'tujuan_pembelajaran_id' => $tujuanPembelajaran->id,
            'nama' => $name,
            'jenis' => 'tugas',
            'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
            'tanggal' => '2025-09-'.str_pad((string) $order, 2, '0', STR_PAD_LEFT),
            'bobot' => null,
            'urutan' => $order,
        ])->assertRedirectToRoute('guru.penilaian.index', ['pengampu_id' => $assignment->id]);

        return Penilaian::query()->where('pengampu_id', $assignment->id)->where('urutan', $order)->firstOrFail();
    }

    private function saveScore(User $teacherUser, Penilaian $assessment, Siswa $student, int|string $value): void
    {
        $this->actingAs($teacherUser)->put(route('guru.nilai.update', $assessment), [
            'nilai' => [$student->id => $value],
        ])->assertRedirect();
    }
}
