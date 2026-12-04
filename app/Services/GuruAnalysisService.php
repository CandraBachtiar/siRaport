<?php

namespace App\Services;

use App\Models\Guru;
use App\Models\Nilai;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class GuruAnalysisService
{
    public function __construct(
        private ScoreTrendService $trendService,
        private TujuanPembelajaranScoreService $outcomeService,
        private AssessmentRosterService $rosterService,
    ) {}

    /**
     * @return array{
     *     classSeries: Collection<int, array<string, mixed>>,
     *     distribution: Collection<int, array<string, mixed>>,
     *     classStats: array<string, int|float|null>,
     *     studentAnalysis: array<string, mixed>|null,
     *     students: EloquentCollection<int, Siswa>,
     *     assessments: EloquentCollection<int, Penilaian>,
     *     excludedScoreCount: int
     * }
     */
    public function analyze(User $actor, Pengampu $assignment, ?int $studentId = null): array
    {
        $assignment->loadMissing([
            'kelas:id,nama,tingkat',
            'mataPelajaran:id,kode,nama',
            'tahunAjaran:id,tahun,semester,aktif',
            'tujuanPembelajaran:id,pengampu_id,urutan,tujuan,kktp,metode_rekap',
        ]);
        $assessments = Penilaian::query()
            ->where('pengampu_id', $assignment->id)
            ->orderBy('tanggal')
            ->orderBy('urutan')
            ->orderBy('id')
            ->get();
        $roster = $this->rosterService->analysisRoster($actor, $assignment, $assessments);
        $students = $roster['students'];
        $selectedStudent = $studentId === null ? null : $students->firstWhere('id', $studentId);

        if ($studentId !== null && $selectedStudent === null) {
            abort(404);
        }

        $analysisStudents = $selectedStudent === null
            ? $students
            : $students->filter(fn (Siswa $student): bool => $student->is($selectedStudent))->values();
        $studentIdsByAssessment = $roster['studentIdsByAssessment']->map(
            fn (Collection $studentIds): Collection => $selectedStudent === null
                ? $studentIds
                : $studentIds->filter(fn (int $eligibleStudentId): bool => $eligibleStudentId === $selectedStudent->id)->values(),
        );
        $scoreQuery = Nilai::query()->whereIn('penilaian_id', $assessments->modelKeys());

        if ($selectedStudent !== null) {
            $scoreQuery->where('siswa_id', $selectedStudent->id);
        } else {
            $scoreQuery->whereIn('siswa_id', $students->modelKeys());
        }

        $scoreRows = $scoreQuery
            ->get(['id', 'siswa_id', 'penilaian_id', 'nilai'])
            ->groupBy('penilaian_id');

        foreach ($assessments as $assessment) {
            $eligibleStudentIds = $studentIdsByAssessment->get($assessment->id, collect());
            $assessment->setRelation('nilai', $scoreRows
                ->get($assessment->id, collect())
                ->filter(fn (Nilai $score): bool => $eligibleStudentIds->contains((int) $score->siswa_id))
                ->values());
        }
        $allScores = $assessments
            ->flatMap(fn (Penilaian $assessment): Collection => $assessment->nilai->pluck('nilai')->map(fn ($score): float => (float) $score));
        $goalSummaries = $this->outcomeService->summarize(
            $assignment->tujuanPembelajaran,
            $analysisStudents,
            $assessments,
            $studentIdsByAssessment,
        );

        $classSeries = $selectedStudent === null ? $assessments->map(function (Penilaian $assessment) use ($assignment, $roster): array {
            $scores = $assessment->nilai->pluck('nilai')->map(fn ($score): float => (float) $score);

            return [
                'assessmentId' => $assessment->id,
                'label' => $assessment->nama,
                'subjectName' => $assignment->mataPelajaran->nama,
                'assessmentName' => $assessment->nama,
                'shortLabel' => 'P'.$assessment->urutan,
                'dateLabel' => $assessment->tanggal?->format('d/m') ?? 'Tanggal tidak tersedia',
                'detailDateLabel' => $assessment->tanggal?->locale('id')->translatedFormat('j F Y') ?? 'Tanggal tidak tersedia',
                'value' => $scores->isEmpty() ? null : round((float) $scores->average(), 2),
                'filledCount' => $scores->count(),
                'eligibleStudentCount' => $roster['studentIdsByAssessment']->get($assessment->id, collect())->count(),
            ];
        }) : collect();
        $distribution = $this->scoreDistribution($allScores);

        $studentAnalysis = $selectedStudent === null
            ? null
            : $this->studentAnalysis($selectedStudent, $assignment->mataPelajaran->nama, $assessments, $goalSummaries, $studentIdsByAssessment);
        $analysisScores = $selectedStudent === null
            ? $allScores
            : $studentAnalysis['series']->pluck('value')->filter(fn (?float $score): bool => $score !== null)->values();
        $distribution = $selectedStudent === null ? $distribution : $this->scoreDistribution($analysisScores);
        $analysisStats = [
            'average' => $analysisScores->isEmpty() ? null : round((float) $analysisScores->average(), 2),
            'highest' => $analysisScores->isEmpty() ? null : (float) $analysisScores->max(),
            'lowest' => $analysisScores->isEmpty() ? null : (float) $analysisScores->min(),
            'assessmentCount' => $selectedStudent === null
                ? $assessments->filter(fn (Penilaian $assessment): bool => $assessment->nilai->isNotEmpty())->count()
                : $analysisScores->count(),
            'classifiedOutcomeCount' => $goalSummaries->sum(fn (array $goal): int => $goal['categories']->filter(fn (array $category): bool => ! $category['isFormative'])->count()),
        ];

        return [
            'classSeries' => $classSeries,
            'analysisSeries' => $selectedStudent === null ? $classSeries : $studentAnalysis['series'],
            'distribution' => $distribution,
            'classStats' => [...$analysisStats, 'studentCount' => $students->count()],
            'analysisStats' => $analysisStats,
            'studentAnalysis' => $studentAnalysis,
            'goalSummaries' => $goalSummaries,
            'students' => $students,
            'assessments' => $assessments,
            'excludedScoreCount' => $roster['excludedScoreCount'],
        ];
    }

    /** @param Collection<int, float> $scores
     * @return Collection<int, array{label: string, value: int}>
     */
    private function scoreDistribution(Collection $scores): Collection
    {
        return collect([
            ['label' => '0–59', 'minimum' => 0, 'maximum' => 59.99],
            ['label' => '60–69', 'minimum' => 60, 'maximum' => 69.99],
            ['label' => '70–79', 'minimum' => 70, 'maximum' => 79.99],
            ['label' => '80–89', 'minimum' => 80, 'maximum' => 89.99],
            ['label' => '90–100', 'minimum' => 90, 'maximum' => 100],
        ])->map(fn (array $bucket): array => [
            'label' => $bucket['label'],
            'value' => $scores
                ->filter(fn (float $score): bool => $score >= $bucket['minimum'] && $score <= $bucket['maximum'])
                ->count(),
        ]);
    }

    /**
     * @return array{
     *     assignments: EloquentCollection<int, Pengampu>,
     *     rows: Collection<int, array<string, mixed>>,
     *     summary: array{
     *         studentCount: int,
     *         belowKktpCount: int,
     *         belowTpStudentCount: int,
     *         belowCategoryCount: int,
     *         incompleteTpStudentCount: int,
     *         decliningCount: int,
     *         incompleteCount: int,
     *         assignmentCount: int,
     *         assessmentCount: int,
     *         rosterCount: int,
     *         insufficientTrendCount: int,
     *         trendCount: int
     *         excludedScoreCount: int
     *     }
     * }
     */
    public function attention(Guru $guru, ?int $assignmentId = null, ?int $schoolYearId = null): array
    {
        $assignments = Pengampu::query()
            ->where('guru_id', $guru->id)
            ->when($assignmentId !== null, fn ($query) => $query->whereKey($assignmentId))
            ->when($schoolYearId !== null, fn ($query) => $query->where('tahun_ajaran_id', $schoolYearId))
            ->with([
                'kelas:id,nama,tingkat',
                'mataPelajaran:id,kode,nama',
                'tahunAjaran:id,tahun,semester,aktif',
                'tujuanPembelajaran:id,pengampu_id,urutan,tujuan,kktp,metode_rekap',
                'penilaian' => fn ($query) => $query
                    ->with('nilai:id,siswa_id,penilaian_id,nilai')
                    ->orderBy('tanggal')
                    ->orderBy('urutan')
                    ->orderBy('id'),
            ])
            ->orderByDesc('tahun_ajaran_id')
            ->orderBy('kelas_id')
            ->orderBy('mata_pelajaran_id')
            ->get();

        $actor = $guru->user()->firstOrFail();
        $rosters = $assignments->mapWithKeys(function (Pengampu $assignment) use ($actor): array {
            return [$assignment->id => $this->rosterService->analysisRoster($actor, $assignment, $assignment->penilaian)];
        });

        foreach ($assignments as $assignment) {
            $studentIdsByAssessment = $rosters->get($assignment->id)['studentIdsByAssessment'];

            foreach ($assignment->penilaian as $assessment) {
                $eligibleStudentIds = $studentIdsByAssessment->get($assessment->id, collect());
                $assessment->setRelation('nilai', $assessment->nilai
                    ->filter(fn (Nilai $score): bool => $eligibleStudentIds->contains((int) $score->siswa_id))
                    ->values());
            }
        }

        $rows = $assignments->flatMap(function (Pengampu $assignment) use ($rosters): Collection {
            $roster = $rosters->get($assignment->id);
            $students = $roster['students'];
            $studentIdsByAssessment = $roster['studentIdsByAssessment'];
            $outcomes = $this->outcomeService->summarize(
                $assignment->tujuanPembelajaran,
                $students,
                $assignment->penilaian,
                $studentIdsByAssessment,
            );

            return $students->map(function (Siswa $student) use ($assignment, $studentIdsByAssessment, $outcomes): ?array {
                $participatingAssessmentCount = $assignment->penilaian
                    ->filter(fn (Penilaian $assessment): bool => $studentIdsByAssessment->get($assessment->id, collect())->contains($student->id))
                    ->count();
                $scores = $assignment->penilaian
                    ->filter(fn (Penilaian $assessment): bool => $studentIdsByAssessment->get($assessment->id, collect())->contains($student->id))
                    ->map(function (Penilaian $assessment) use ($student, $assignment): array {
                        $score = $assessment->nilai->firstWhere('siswa_id', $student->id)?->nilai;

                        return [
                            'assessmentId' => $assessment->id,
                            'date' => $assessment->tanggal,
                            'order' => $assessment->urutan,
                            'scope' => $assignment->id,
                            'score' => $score,
                        ];
                    });
                $filledScores = $scores->pluck('score')->filter(fn ($score): bool => $score !== null)->map(fn ($score): float => (float) $score);
                $average = $filledScores->isEmpty() ? null : round((float) $filledScores->average(), 2);
                $missingCount = max($participatingAssessmentCount - $filledScores->count(), 0);
                $trend = $this->trendService->summarize($scores);
                $reasons = collect();
                $studentOutcomes = $outcomes->map(function (array $goal) use ($student, $studentIdsByAssessment): array {
                    return [
                        ...$goal,
                        'unclassifiedAssessments' => $goal['unclassifiedAssessments']
                            ->filter(fn (Penilaian $assessment): bool => $studentIdsByAssessment->get($assessment->id, collect())->contains($student->id))
                            ->values(),
                        'categories' => $goal['categories']->map(fn (array $category): array => [
                            ...$category,
                            'result' => $category['rows']->get($student->id),
                        ]),
                    ];
                });
                $incompleteCategoryCount = $studentOutcomes->sum(fn (array $goal): int => $goal['categories']
                    ->filter(fn (array $category): bool => ! $category['isFormative'] && in_array(
                        $category['result']['status'],
                        ['Nilai belum lengkap', 'Metode rekap TP belum dipilih'],
                        true,
                    ))
                    ->count());
                $incompleteOutcomeCount = $studentOutcomes
                    ->filter(fn (array $goal): bool => $goal['categories']->contains(fn (array $category): bool => ! $category['isFormative'] && in_array(
                        $category['result']['status'],
                        ['Nilai belum lengkap', 'Metode rekap TP belum dipilih'],
                        true,
                    )))
                    ->count();
                $belowCategoryCount = $studentOutcomes->sum(fn (array $goal): int => $goal['categories']
                    ->filter(fn (array $category): bool => ! $category['isFormative'] && $category['result']['attainment'] === false)
                    ->count());
                $belowThresholdCount = $studentOutcomes
                    ->filter(fn (array $goal): bool => $goal['categories']->contains(fn (array $category): bool => ! $category['isFormative'] && $category['result']['attainment'] === false))
                    ->count();
                $unclassifiedCount = $studentOutcomes->sum(fn (array $goal): int => $goal['unclassifiedAssessments']->count());

                if ($incompleteOutcomeCount > 0) {
                    $reasons->push([
                        'label' => $incompleteOutcomeCount.' hasil TP belum lengkap ('.$incompleteCategoryCount.' kategori).',
                        'guidance' => 'Periksa nilai sumatif yang belum diisi atau metode rekap TP yang belum ditentukan.',
                    ]);
                }

                if ($belowThresholdCount > 0) {
                    $reasons->push([
                        'label' => $belowThresholdCount.' hasil TP di bawah KKTP ('.$belowCategoryCount.' kategori).',
                        'guidance' => 'Tinjau capaian TP dan tentukan tindak lanjut pembelajaran.',
                    ]);
                }

                if ($unclassifiedCount > 0) {
                    $reasons->push([
                        'label' => $unclassifiedCount.' penilaian belum memiliki kategori asesmen.',
                        'guidance' => 'Periksa kategori asesmen pada penilaian terkait.',
                    ]);
                }

                if (in_array($trend['status'], ['decreasing', 'declining_after_increase'], true)) {
                    $reasons->push([
                        'label' => 'Tren nilai menurun.',
                        'guidance' => 'Periksa perkembangan nilai pada beberapa penilaian.',
                    ]);
                }

                if ($missingCount > 0) {
                    $reasons->push([
                        'label' => $missingCount.' nilai tugas belum diisi.',
                        'guidance' => 'Periksa dan lengkapi nilai pada penilaian terkait.',
                    ]);
                }

                if ($reasons->isNotEmpty() && in_array($trend['status'], ['insufficient_data', 'not_comparable'], true)) {
                    $reasons->push([
                        'label' => 'Data belum cukup untuk melihat tren.',
                        'guidance' => 'Analisis tren memerlukan sedikitnya empat nilai.',
                    ]);
                }

                if ($reasons->isEmpty()) {
                    return null;
                }

                return [
                    'student' => $student,
                    'assignment' => $assignment,
                    'average' => $average,
                    'trend' => $trend,
                    'missingCount' => $missingCount,
                    'incompleteOutcomeCount' => $incompleteOutcomeCount,
                    'incompleteCategoryCount' => $incompleteCategoryCount,
                    'belowThresholdCount' => $belowThresholdCount,
                    'belowCategoryCount' => $belowCategoryCount,
                    'goalSummaries' => $studentOutcomes,
                    'reasons' => $reasons,
                    'status' => $belowThresholdCount > 0 || $incompleteOutcomeCount > 0
                        ? 'Perlu Tindak Lanjut'
                        : (in_array($trend['status'], ['decreasing', 'declining_after_increase'], true) ? 'Pantau Perkembangan' : 'Periksa Data'),
                    'severity' => ($belowThresholdCount > 0 || $incompleteOutcomeCount > 0 ? 2 : 0)
                        + (in_array($trend['status'], ['decreasing', 'declining_after_increase'], true) ? 1 : 0),
                ];
            })->filter();
        })->sortBy([
            ['severity', 'desc'],
            ['belowThresholdCount', 'desc'],
        ])->values();

        $studentTrendAnalyses = $assignments->flatMap(function (Pengampu $assignment) use ($rosters): Collection {
            $students = $rosters->get($assignment->id)['students'];

            return $students->map(function (Siswa $student) use ($assignment, $rosters): array {
                $studentIdsByAssessment = $rosters->get($assignment->id)['studentIdsByAssessment'];
                $scores = $assignment->penilaian
                    ->filter(fn (Penilaian $assessment): bool => $studentIdsByAssessment->get($assessment->id, collect())->contains($student->id))
                    ->map(function (Penilaian $assessment) use ($student, $assignment): array {
                        $score = $assessment->nilai->firstWhere('siswa_id', $student->id)?->nilai;

                        return [
                            'assessmentId' => $assessment->id,
                            'date' => $assessment->tanggal,
                            'order' => $assessment->urutan,
                            'scope' => $assignment->id,
                            'score' => $score,
                        ];
                    });

                return $this->trendService->summarize($scores);
            });
        });

        return [
            'assignments' => $assignments,
            'rows' => $rows,
            'summary' => [
                'studentCount' => $rows->pluck('student.id')->unique()->count(),
                'belowKktpCount' => $rows
                    ->filter(fn (array $row): bool => $row['belowThresholdCount'] > 0)
                    ->pluck('student.id')
                    ->unique()
                    ->count(),
                'belowTpStudentCount' => $rows->sum('belowThresholdCount'),
                'belowCategoryCount' => $rows->sum('belowCategoryCount'),
                'incompleteTpStudentCount' => $rows->sum('incompleteOutcomeCount'),
                'decliningCount' => $rows
                    ->filter(fn (array $row): bool => in_array($row['trend']['status'], ['decreasing', 'declining_after_increase'], true))
                    ->pluck('student.id')
                    ->unique()
                    ->count(),
                'incompleteCount' => $rows
                    ->filter(fn (array $row): bool => $row['missingCount'] > 0)
                    ->pluck('student.id')
                    ->unique()
                    ->count(),
                'assignmentCount' => $assignments->count(),
                'assessmentCount' => $assignments->sum(fn (Pengampu $assignment): int => $assignment->penilaian->count()),
                'rosterCount' => $rosters->flatMap(fn (array $roster): Collection => $roster['studentIds'])
                    ->unique()
                    ->count(),
                'excludedScoreCount' => $rosters->sum('excludedScoreCount'),
                'insufficientTrendCount' => $studentTrendAnalyses
                    ->filter(fn (array $trend): bool => in_array($trend['status'], ['insufficient_data', 'not_comparable'], true))
                    ->count(),
                'trendCount' => $studentTrendAnalyses->count(),
            ],
        ];
    }

    /**
     * @param  EloquentCollection<int, Penilaian>  $assessments
     * @return array<string, mixed>
     */
    private function studentAnalysis(
        Siswa $student,
        string $subjectName,
        EloquentCollection $assessments,
        Collection $goalSummaries,
        Collection $studentIdsByAssessment,
    ): array {
        $series = $assessments->map(function (Penilaian $assessment) use ($student, $subjectName, $studentIdsByAssessment): array {
            $isInRoster = $studentIdsByAssessment->get($assessment->id, collect())->contains($student->id);
            $score = $isInRoster ? $assessment->nilai->firstWhere('siswa_id', $student->id) : null;

            return [
                'assessmentId' => $assessment->id,
                'date' => $assessment->tanggal,
                'order' => $assessment->urutan,
                'scope' => $assessment->pengampu_id,
                'label' => $assessment->nama,
                'subjectName' => $subjectName,
                'assessmentName' => $assessment->nama,
                'shortLabel' => 'P'.$assessment->urutan,
                'dateLabel' => $assessment->tanggal?->format('d/m') ?? 'Tanggal tidak tersedia',
                'detailDateLabel' => $assessment->tanggal?->locale('id')->translatedFormat('j F Y') ?? 'Tanggal tidak tersedia',
                'valueLabel' => 'Nilai Siswa',
                'value' => $score === null ? null : (float) $score->nilai,
                'inRoster' => $isInRoster,
            ];
        });
        $scores = $series->pluck('value')->filter(fn (?float $score): bool => $score !== null)->values();
        $average = $scores->isEmpty() ? null : round((float) $scores->average(), 2);
        $trend = $this->trendService->summarize($series
            ->filter(fn (array $point): bool => $point['inRoster'])
            ->map(fn (array $point): array => [
                'assessmentId' => $point['assessmentId'],
                'date' => $point['date'],
                'order' => $point['order'],
                'scope' => $point['scope'],
                'score' => $point['value'],
            ]));

        return [
            'student' => $student,
            'series' => $series,
            'average' => $average,
            'latest' => $scores->isEmpty() ? null : (float) $scores->last(),
            'highest' => $scores->isEmpty() ? null : (float) $scores->max(),
            'lowest' => $scores->isEmpty() ? null : (float) $scores->min(),
            'missingCount' => max($series->where('inRoster', true)->count() - $scores->count(), 0),
            'goalSummaries' => $goalSummaries->map(function (array $goal) use ($student): array {
                return [
                    ...$goal,
                    'categories' => $goal['categories']->map(function (array $category) use ($student): array {
                        return [
                            ...$category,
                            'rows' => collect([$student->id => $category['rows']->get($student->id)]),
                        ];
                    }),
                ];
            }),
            'trend' => $trend,
        ];
    }
}
