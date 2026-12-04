<?php

namespace Database\Seeders;

use App\Models\Kelas;
use App\Models\MataPelajaran;
use App\Models\Nilai;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\PlacementHistoryManager;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class RaporkuDropdownAnalysisSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $database = DB::connection();

        if (! app()->environment(['local', 'testing']) || $database->getDatabaseName() !== 'raporku_v3_browser') {
            throw new RuntimeException('Seeder dibatasi untuk APP_ENV local/testing dan database raporku_v3_browser. Tidak ada data yang diubah.');
        }

        if ($database->getDriverName() !== 'mysql'
            || config('database.connections.mysql.host') !== '127.0.0.1'
            || (int) $database->selectOne('SELECT @@port AS port')->port !== 3306) {
            throw new RuntimeException('Seeder hanya dapat berjalan pada MySQL lokal 127.0.0.1:3306. Tidak ada data yang diubah.');
        }

        $summary = [
            'subjects' => 0,
            'classes' => 0,
            'students' => 0,
            'placements' => 0,
            'assignments' => 0,
            'assessments' => 0,
            'scores' => 0,
        ];

        DB::transaction(function () use (&$summary): void {
            $teacherUser = User::query()->where('email', 'v3f-mapel@raporku.test')->firstOrFail();
            $adminUser = User::query()->where('email', 'v3f-admin@raporku.test')->firstOrFail();

            if ($teacherUser->role !== 'guru' || $adminUser->role !== 'admin') {
                throw new RuntimeException('Akun fixture V3F tidak memiliki peran yang diharapkan.');
            }

            $teacher = $teacherUser->guru()->firstOrFail();
            $periods = TahunAjaran::query()
                ->where('tahun', '2026/2027')
                ->whereIn('semester', ['Ganjil', 'Genap'])
                ->get()
                ->keyBy('semester');
            $oddPeriod = $periods->get('Ganjil');
            $evenPeriod = $periods->get('Genap');

            foreach ([$oddPeriod, $evenPeriod] as $period) {
                if ($period === null || $period->mulai_pada === null || $period->berakhir_pada === null) {
                    throw new RuntimeException('Periode Ganjil dan Genap harus sudah memiliki tanggal kalender akademik. Seeder tidak membuat tanggal asumsi.');
                }
            }

            $mathSubject = MataPelajaran::query()->where('kode', 'V3F-MAT')->firstOrFail();
            $scienceSubject = MataPelajaran::query()->firstOrCreate(
                ['kode' => 'V3F-IPA'],
                ['nama' => 'IPA V3F TEST', 'kkm' => 75],
            );
            $summary['subjects'] += (int) $scienceSubject->wasRecentlyCreated;

            if ($scienceSubject->nama !== 'IPA V3F TEST') {
                throw new RuntimeException('Kode V3F-IPA sudah digunakan oleh mata pelajaran lain. Seeder dihentikan tanpa menimpa data.');
            }

            $classA = Kelas::query()
                ->where('tingkat', 'VII')
                ->where('nama', 'V3F-A')
                ->firstOrFail();
            $testClasses = collect([
                'ganjil_b' => ['tingkat' => 'VII', 'nama' => 'V3F-TEST-GANJIL-B'],
                'genap_a' => ['tingkat' => 'VII', 'nama' => 'V3F-TEST-GENAP-A'],
                'genap_b' => ['tingkat' => 'VII', 'nama' => 'V3F-TEST-GENAP-B'],
            ])->mapWithKeys(function (array $attributes, string $key) use (&$summary): array {
                $class = Kelas::query()->firstOrCreate(
                    ['tingkat' => $attributes['tingkat'], 'nama' => $attributes['nama']],
                    ['wali_kelas_id' => null],
                );
                $summary['classes'] += (int) $class->wasRecentlyCreated;

                if ($class->wali_kelas_id !== null || $class->riwayatWaliKelas()->exists()) {
                    throw new RuntimeException('Kelas fixture sudah memiliki relasi wali kelas. Seeder tidak mengubah relasi wali atau riwayatnya.');
                }

                return [$key => $class];
            });

            $studentsByClassAndPeriod = collect();
            $studentsByClassAndPeriod->put('ganjil|'.$classA->id, collect(range(1, 3))->map(function (int $number) use ($classA): Siswa {
                $student = Siswa::query()->where('nis', 'V3F-NIS-'.$number)->firstOrFail();

                if ((int) $student->kelas_id !== (int) $classA->id || $student->nama !== 'V3F Siswa '.$number) {
                    throw new RuntimeException('Roster awal V3F tidak sesuai baseline; siswa existing tidak disentuh.');
                }

                return $student;
            }));

            foreach ([
                'ganjil|'.$testClasses->get('ganjil_b')->id => 'V3F-TEST-G1B',
                'genap|'.$testClasses->get('genap_a')->id => 'V3F-TEST-G2A',
                'genap|'.$testClasses->get('genap_b')->id => 'V3F-TEST-G2B',
            ] as $context => $nisPrefix) {
                $classId = (int) explode('|', $context)[1];
                $class = Kelas::query()->findOrFail($classId);
                $students = collect(range(1, 3))->map(function (int $number) use ($class, $nisPrefix, &$summary): Siswa {
                    $nis = $nisPrefix.'-'.$number;
                    $student = Siswa::query()->firstOrCreate(
                        ['nis' => $nis],
                        [
                            'kelas_id' => $class->id,
                            'nama' => $nisPrefix.' Siswa '.$number,
                            'jenis_kelamin' => $number % 2 === 0 ? 'P' : 'L',
                        ],
                    );
                    $summary['students'] += (int) $student->wasRecentlyCreated;

                    if ((int) $student->kelas_id !== (int) $class->id || $student->nama !== $nisPrefix.' Siswa '.$number) {
                        throw new RuntimeException('NIS fixture sudah terpakai oleh siswa lain. Seeder tidak menimpa data.');
                    }

                    return $student;
                });
                $studentsByClassAndPeriod->put($context, $students);
            }

            $historyManager = app(PlacementHistoryManager::class);
            $placementContexts = [
                ['period' => $oddPeriod, 'class' => $classA, 'students' => $studentsByClassAndPeriod->get('ganjil|'.$classA->id)],
                ['period' => $oddPeriod, 'class' => $testClasses->get('ganjil_b'), 'students' => $studentsByClassAndPeriod->get('ganjil|'.$testClasses->get('ganjil_b')->id)],
                ['period' => $evenPeriod, 'class' => $testClasses->get('genap_a'), 'students' => $studentsByClassAndPeriod->get('genap|'.$testClasses->get('genap_a')->id)],
                ['period' => $evenPeriod, 'class' => $testClasses->get('genap_b'), 'students' => $studentsByClassAndPeriod->get('genap|'.$testClasses->get('genap_b')->id)],
            ];

            foreach ($placementContexts as $context) {
                foreach ($context['students'] as $student) {
                    $placements = RiwayatPenempatanSiswa::query()
                        ->where('siswa_id', $student->id)
                        ->where('tahun_ajaran_id', $context['period']->id)
                        ->get();

                    if ($placements->count() > 1) {
                        throw new RuntimeException('Riwayat penempatan fixture berkonflik; riwayat tidak diubah.');
                    }

                    $placement = $placements->first();

                    if ($placement !== null) {
                        if ((int) $placement->kelas_id !== (int) $context['class']->id
                            || $placement->mulai_pada->toDateString() !== $context['period']->mulai_pada->toDateString()) {
                            throw new RuntimeException('Riwayat penempatan existing berbeda dari fixture; riwayat tidak diubah.');
                        }

                        continue;
                    }

                    $placement = $historyManager->record(
                        $adminUser,
                        (int) $student->id,
                        (int) $context['class']->id,
                        (int) $context['period']->id,
                        $context['period']->mulai_pada->toDateString(),
                        null,
                        'Data sintetis untuk pengujian dropdown; bukan riwayat faktual siswa.',
                        'Seeder RaporkuDropdownAnalysisSeeder pada database uji lokal.',
                    );
                    $summary['placements']++;
                }
            }

            $subjects = [$mathSubject, $scienceSubject];
            $assignmentContexts = [
                ['period' => $oddPeriod, 'class' => $classA],
                ['period' => $oddPeriod, 'class' => $testClasses->get('ganjil_b')],
                ['period' => $evenPeriod, 'class' => $testClasses->get('genap_a')],
                ['period' => $evenPeriod, 'class' => $testClasses->get('genap_b')],
            ];
            $scorePatterns = [
                [55, 65, 75],
                [85, 95, null],
                [75, null, 55],
            ];

            foreach ($assignmentContexts as $context) {
                $students = $studentsByClassAndPeriod->get(($context['period']->semester === 'Ganjil' ? 'ganjil' : 'genap').'|'.$context['class']->id);

                foreach ($subjects as $subject) {
                    $assignmentAttributes = [
                        'guru_id' => $teacher->id,
                        'mata_pelajaran_id' => $subject->id,
                        'kelas_id' => $context['class']->id,
                        'tahun_ajaran_id' => $context['period']->id,
                    ];
                    $assignment = Pengampu::query()->firstOrCreate($assignmentAttributes);
                    $summary['assignments'] += (int) $assignment->wasRecentlyCreated;
                    Gate::forUser($teacherUser)->authorize('view', $assignment);

                    if ((int) $assignment->guru_id !== (int) $teacher->id) {
                        throw new RuntimeException('Assignment fixture tidak dimiliki akun Guru Mapel target.');
                    }

                    $subjectCode = $subject->kode === 'V3F-MAT' ? 'MAT' : 'IPA';
                    $classCode = str_replace('V3F-', '', $context['class']->nama);
                    $isExistingBaseline = (int) $context['period']->id === (int) $oddPeriod->id
                        && (int) $context['class']->id === (int) $classA->id
                        && (int) $subject->id === (int) $mathSubject->id;

                    if ($isExistingBaseline) {
                        continue;
                    }

                    foreach ([30, 90, 150] as $index => $dayOffset) {
                        $order = $index + 1;
                        $assessmentName = 'V3F Dropdown '.$context['period']->semester.' '.$subjectCode.' '.$classCode.' '.$order;
                        $assessmentDate = $context['period']->mulai_pada->copy()->addDays($dayOffset);

                        if ($assessmentDate->greaterThan($context['period']->berakhir_pada)) {
                            throw new RuntimeException('Tanggal penilaian fixture berada di luar rentang periode akademik.');
                        }

                        $assessment = Penilaian::query()->firstOrCreate(
                            ['pengampu_id' => $assignment->id, 'nama' => $assessmentName],
                            [
                                'jenis' => 'tugas',
                                'kategori_asesmen' => Penilaian::KATEGORI_LINGKUP_MATERI,
                                'tanggal' => $assessmentDate->toDateString(),
                                'urutan' => $order,
                                'bobot' => null,
                            ],
                        );
                        $summary['assessments'] += (int) $assessment->wasRecentlyCreated;
                        Gate::forUser($teacherUser)->authorize('view', $assessment);

                        if ((int) $assessment->urutan !== $order || $assessment->tanggal->toDateString() !== $assessmentDate->toDateString()) {
                            throw new RuntimeException('Penilaian fixture existing tidak cocok; data tidak ditimpa.');
                        }

                        foreach ($students as $studentIndex => $student) {
                            $score = $scorePatterns[$index][$studentIndex];

                            if ($score === null) {
                                continue;
                            }

                            $storedScore = Nilai::query()
                                ->where('siswa_id', $student->id)
                                ->where('penilaian_id', $assessment->id)
                                ->first();

                            if ($storedScore === null) {
                                Nilai::query()->create([
                                    'siswa_id' => $student->id,
                                    'penilaian_id' => $assessment->id,
                                    'nilai' => $score,
                                ]);
                                $summary['scores']++;

                                continue;
                            }

                            if ((float) $storedScore->nilai !== (float) $score) {
                                throw new RuntimeException('Nilai existing berbeda dari fixture. Seeder tidak menimpa nilai tersimpan.');
                            }
                        }
                    }
                }
            }
        });

        $this->command?->info('Seeder dropdown V3F selesai pada database raporku_v3_browser.');
        $this->command?->table(['Jenis data', 'Baru ditambahkan'], collect($summary)
            ->map(fn (int $count, string $type): array => [str_replace('_', ' ', ucfirst($type)), $count])
            ->values()
            ->all());
    }
}
