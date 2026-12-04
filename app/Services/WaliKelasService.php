<?php

namespace App\Services;

use App\Models\Deskripsi;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Pengampu;
use App\Models\Penilaian;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class WaliKelasService
{
    public function __construct(
        private ScoreTrendService $trendService,
        private TujuanPembelajaranScoreService $outcomeService,
        private HomeroomAuthorizationService $homeroomAuthorization,
    ) {}

    /** @return array<string, mixed> */
    public function currentWorkspace(
        Guru $guru,
        User $actor,
        ?int $classId = null,
        ?int $schoolYearId = null,
    ): array {
        $classes = $this->homeroomAuthorization->classesForCurrentManagement($actor);

        return $this->buildWorkspace($classes, $classId, $schoolYearId, $actor);
    }

    /** @param EloquentCollection<int, Kelas> $classes */
    private function buildWorkspace(
        EloquentCollection $classes,
        ?int $classId,
        ?int $schoolYearId,
        User $actor,
    ): array {
        $selectedClass = $classId === null || $classId === 0
            ? $classes->first()
            : $classes->firstWhere('id', $classId);

        if ($classId !== null && $classId > 0 && $selectedClass === null) {
            abort(404);
        }

        $schoolYears = $selectedClass === null
            ? new EloquentCollection
            : TahunAjaran::query()
                ->whereHas('pengampu', fn ($query) => $query->where('kelas_id', $selectedClass->id))
                ->orderByDesc('aktif')
                ->orderByDesc('id')
                ->get();
        $selectedSchoolYear = $schoolYearId === null || $schoolYearId === 0
            ? $schoolYears->firstWhere('aktif', true) ?? $schoolYears->first()
            : $schoolYears->firstWhere('id', $schoolYearId);

        if ($schoolYearId !== null && $schoolYearId > 0 && $selectedSchoolYear === null) {
            abort(404);
        }

        $students = $selectedClass === null
            ? new EloquentCollection
            : $this->homeroomAuthorization->currentStudentsForManagement($actor, $selectedClass);
        $analysisStudents = $selectedClass !== null && $selectedSchoolYear !== null
            ? ($selectedSchoolYear->aktif
                ? $this->homeroomAuthorization->studentsForCurrentPeriodRead(
                    $actor,
                    $selectedClass,
                    $selectedSchoolYear,
                    $students->modelKeys(),
                )
                : $this->homeroomAuthorization->studentsForWholePeriodRead(
                    $actor,
                    $selectedClass,
                    $selectedSchoolYear,
                    $students->modelKeys(),
                ))
            : new EloquentCollection;
        $assignments = $this->assignments($selectedClass, $selectedSchoolYear, $analysisStudents->pluck('id'));
        $studentRows = $analysisStudents->map(fn (Siswa $student): array => $this->studentRow($student, $assignments));
        $rowsByStudentId = $studentRows->keyBy(fn (array $row): int => (int) $row['student']->id);
        $studentDirectoryRows = $students->map(function (Siswa $student) use ($rowsByStudentId): array {
            return $rowsByStudentId->get((int) $student->id) ?? [
                'student' => $student,
                'overallAverage' => null,
                'missingScoreCount' => null,
                'reportStatus' => 'Riwayat periode belum terverifikasi',
                'readyToPrint' => false,
                'allScoresComplete' => false,
                'aggregateAuthorized' => false,
            ];
        });
        $attentionRows = $studentRows
            ->filter(fn (array $row): bool => $row['attentionReasons']->isNotEmpty())
            ->sortBy([
                ['belowKktpCount', 'desc'],
                ['missingScoreCount', 'desc'],
                ['overallAverage', 'asc'],
            ])
            ->values();
        $insufficientTrendCount = $studentRows->sum(fn (array $row): int => $row['subjects']
            ->filter(fn (array $subject): bool => in_array($subject['trend']['status'], ['insufficient_data', 'not_comparable'], true))
            ->count());
        $trendCount = $studentRows->sum(fn (array $row): int => $row['subjects']->count());
        $studentAverages = $studentRows->pluck('overallAverage')->filter(fn (?float $average): bool => $average !== null);
        $subjectSeries = $assignments->map(function (Pengampu $assignment) use ($studentRows): array {
            $averages = $studentRows
                ->map(fn (array $row): ?float => $row['subjects']->firstWhere('assignment.id', $assignment->id)['average'] ?? null)
                ->filter(fn (?float $average): bool => $average !== null);

            return [
                'label' => $assignment->mataPelajaran->nama,
                'value' => $averages->isEmpty() ? null : round((float) $averages->average(), 2),
            ];
        })->values();
        $readyReportCount = $studentRows->where('readyToPrint', true)->count();

        return [
            'classes' => $classes,
            'schoolYears' => $schoolYears,
            'selectedClass' => $selectedClass,
            'selectedSchoolYear' => $selectedSchoolYear,
            'students' => $students,
            'studentDirectoryRows' => $studentDirectoryRows,
            'assignments' => $assignments,
            'studentRows' => $studentRows,
            'attentionRows' => $attentionRows,
            'attentionData' => [
                'assignmentCount' => $assignments->count(),
                'assessmentCount' => $assignments->sum(fn (Pengampu $assignment): int => $assignment->penilaian->count()),
                'studentCount' => $students->count(),
                'insufficientTrendCount' => $insufficientTrendCount,
                'trendCount' => $trendCount,
            ],
            'subjectSeries' => $subjectSeries,
            'metrics' => [
                'classCount' => $classes->count(),
                'studentCount' => $students->count(),
                'teacherAssignmentCount' => $assignments->count(),
                'subjectCount' => $assignments->pluck('mata_pelajaran_id')->unique()->count(),
                'classAverage' => $studentAverages->isEmpty() ? null : round((float) $studentAverages->average(), 2),
                'completedStudentCount' => $studentRows->where('allScoresComplete', true)->count(),
                'masteredStudentCount' => $studentRows->filter(fn (array $row): bool => $row['subjects']->isNotEmpty()
                    && $row['subjects']->every(fn (array $subject): bool => $subject['hasSumativeOutcomes']
                        && $subject['belowKktpCount'] === 0
                        && $subject['incompleteOutcomeCount'] === 0))->count(),
                'attentionCount' => $attentionRows->count(),
                'validatedDescriptionCount' => $studentRows->where('allDescriptionsValidated', true)->count(),
                'readyReportCount' => $readyReportCount,
                'reportCompletionPercentage' => $students->isEmpty() ? 0 : (int) round(($readyReportCount / $students->count()) * 100),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function subjectSummary(Pengampu $assignment, Siswa $student): array
    {
        $assignment->load([
            'mataPelajaran:id,kode,nama',
            'tahunAjaran:id,tahun,semester,aktif',
            'tujuanPembelajaran:id,pengampu_id,urutan,tujuan,kktp,metode_rekap',
            'deskripsiRapor' => fn ($query) => $query->where('siswa_id', $student->id),
            'penilaian' => fn ($query) => $query
                ->with(['nilai' => fn ($scoreQuery) => $scoreQuery
                    ->where('siswa_id', $student->id)
                    ->with('deskripsi')])
                ->orderBy('tanggal')
                ->orderBy('urutan')
                ->orderBy('id'),
        ]);

        return $this->subjectRow($assignment, $student);
    }

    /** @param Collection<int, int> $studentIds */
    private function assignments(?Kelas $class, ?TahunAjaran $schoolYear, Collection $studentIds): EloquentCollection
    {
        if ($class === null || $schoolYear === null) {
            return new EloquentCollection;
        }

        return Pengampu::query()
            ->where('kelas_id', $class->id)
            ->where('tahun_ajaran_id', $schoolYear->id)
            ->with([
                'guru:id,nama',
                'mataPelajaran:id,kode,nama',
                'tahunAjaran:id,tahun,semester,aktif',
                'tujuanPembelajaran:id,pengampu_id,urutan,tujuan,kktp,metode_rekap',
                'penilaian' => fn ($query) => $query
                    ->with(['nilai' => fn ($scoreQuery) => $scoreQuery
                        ->whereIn('siswa_id', $studentIds)
                        ->with('deskripsi')])
                    ->orderBy('tanggal')
                    ->orderBy('urutan')
                    ->orderBy('id'),
                'deskripsiRapor' => fn ($query) => $query
                    ->whereIn('siswa_id', $studentIds)
                    ->orderBy('siswa_id'),
            ])
            ->orderBy('mata_pelajaran_id')
            ->get()
            ->sortBy('mataPelajaran.nama')
            ->values();
    }

    /** @param EloquentCollection<int, Pengampu> $assignments */
    private function studentRow(Siswa $student, EloquentCollection $assignments): array
    {
        $subjects = $assignments->map(fn (Pengampu $assignment): array => $this->subjectRow($assignment, $student));
        $averages = $subjects->pluck('average')->filter(fn (?float $average): bool => $average !== null);
        $belowKktpCount = $subjects->sum('belowKktpCount');
        $belowKktpCategoryCount = $subjects->sum('belowKktpCategoryCount');
        $missingScoreCount = $subjects->sum('missingCount');
        $unclassifiedAssessmentCount = $subjects->where('hasUnclassifiedAssessments', true)->count();
        $decliningSubjectCount = $subjects
            ->filter(fn (array $subject): bool => in_array($subject['trend']['status'], ['decreasing', 'declining_after_increase'], true))
            ->count();
        $attentionReasons = collect();

        if ($belowKktpCount > 0) {
            $attentionReasons->push($belowKktpCount.' TP memiliki hasil kategori sumatif di bawah KKTP ('.$belowKktpCategoryCount.' temuan kategori)');
        }

        $incompleteOutcomeCount = $subjects->sum('incompleteOutcomeCount');
        $incompleteCategoryCount = $subjects->sum('incompleteCategoryCount');

        if ($incompleteOutcomeCount > 0) {
            $attentionReasons->push($incompleteOutcomeCount.' TP memiliki kategori sumatif yang belum lengkap atau metodenya belum dipilih ('.$incompleteCategoryCount.' temuan kategori); periksa kemungkinan susulan');
        }

        if ($unclassifiedAssessmentCount > 0) {
            $attentionReasons->push($unclassifiedAssessmentCount.' mata pelajaran memiliki penilaian yang belum diklasifikasikan');
        }

        if ($decliningSubjectCount > 0) {
            $attentionReasons->push($decliningSubjectCount.' mata pelajaran dengan tren menurun');
        }

        if ($missingScoreCount > 0) {
            $attentionReasons->push($missingScoreCount.' nilai tugas belum diisi');
        }

        $insufficientTrendSubjectCount = $subjects
            ->filter(fn (array $subject): bool => in_array($subject['trend']['status'], ['insufficient_data', 'not_comparable'], true))
            ->count();

        if ($attentionReasons->isNotEmpty() && $insufficientTrendSubjectCount > 0) {
            $attentionReasons->push($insufficientTrendSubjectCount.' mata pelajaran belum cukup data untuk menentukan tren');
        }

        $allScoresComplete = $subjects->isNotEmpty() && $subjects->every(fn (array $subject): bool => $subject['isComplete']);
        $allDescriptionsValidated = $subjects->isNotEmpty()
            && $subjects->every(fn (array $subject): bool => $subject['descriptionIsCurrent']);
        $readyToPrint = $allScoresComplete && $allDescriptionsValidated;

        return [
            'student' => $student,
            'subjects' => $subjects,
            'subjectSeries' => $subjects->map(fn (array $subject): array => [
                'label' => $subject['assignment']->mataPelajaran->nama,
                'value' => $subject['average'],
            ]),
            'progressSeries' => $this->progressSeries($subjects),
            'overallAverage' => $averages->isEmpty() ? null : round((float) $averages->average(), 2),
            'belowKktpCount' => $belowKktpCount,
            'belowKktpCategoryCount' => $belowKktpCategoryCount,
            'incompleteOutcomeCount' => $incompleteOutcomeCount,
            'incompleteCategoryCount' => $incompleteCategoryCount,
            'unclassifiedAssessmentCount' => $unclassifiedAssessmentCount,
            'missingScoreCount' => $missingScoreCount,
            'decliningSubjectCount' => $decliningSubjectCount,
            'attentionReasons' => $attentionReasons,
            'allScoresComplete' => $allScoresComplete,
            'allDescriptionsValidated' => $allDescriptionsValidated,
            'readyToPrint' => $readyToPrint,
            'reportStatus' => $readyToPrint ? 'Siap Dicetak' : ($allScoresComplete ? 'Perlu Ditinjau' : 'Belum Lengkap'),
            'aggregateAuthorized' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function subjectRow(Pengampu $assignment, Siswa $student): array
    {
        $scoreEntries = $assignment->penilaian->map(function (Penilaian $assessment) use ($student): array {
            $score = $assessment->nilai->firstWhere('siswa_id', $student->id);

            return [
                'assessment' => $assessment,
                'score' => $score,
                'value' => $score === null ? null : (float) $score->nilai,
            ];
        });
        $filledScores = $scoreEntries->whereNotNull('value');
        $values = $filledScores->pluck('value');
        $average = $this->average($filledScores);
        $legacyDescriptions = $filledScores
            ->pluck('score.deskripsi')
            ->filter()
            ->filter(fn (Deskripsi $description): bool => $description->siswa_id === null || $description->pengampu_id === null)
            ->sortBy('id')
            ->values();
        $description = $assignment->deskripsiRapor->firstWhere('siswa_id', $student->id);
        $referenceScore = $filledScores->last()['score'] ?? null;
        $trendPoints = $scoreEntries->map(fn (array $entry): array => [
            'assessmentId' => $entry['assessment']->id,
            'date' => $entry['assessment']->tanggal,
            'order' => $entry['assessment']->urutan,
            'scope' => $assignment->id,
            'score' => $entry['value'],
        ]);
        $trend = $this->trendService->summarize($trendPoints);
        $missingCount = max($assignment->penilaian->count() - $filledScores->count(), 0);
        $goalSummaries = $this->outcomeService->summarize($assignment->tujuanPembelajaran, collect([$student]), $assignment->penilaian);
        $sumativeCategories = $goalSummaries->flatMap(fn (array $goal): Collection => $goal['categories']->filter(fn (array $category): bool => ! $category['isFormative']));
        $belowKktpCategoryCount = $sumativeCategories->filter(fn (array $category): bool => $category['rows']->get($student->id)['attainment'] === false)->count();
        $belowKktpCount = $goalSummaries
            ->filter(fn (array $goal): bool => $goal['categories']->contains(fn (array $category): bool => ! $category['isFormative'] && $category['rows']->get($student->id)['attainment'] === false))
            ->count();
        $incompleteCategoryCount = $sumativeCategories->filter(fn (array $category): bool => in_array(
            $category['rows']->get($student->id)['status'],
            ['Nilai belum lengkap', 'Metode rekap TP belum dipilih'],
            true,
        ))->count();
        $incompleteOutcomeCount = $goalSummaries
            ->filter(fn (array $goal): bool => $goal['categories']->contains(fn (array $category): bool => ! $category['isFormative'] && in_array(
                $category['rows']->get($student->id)['status'],
                ['Nilai belum lengkap', 'Metode rekap TP belum dipilih'],
                true,
            )))
            ->count();
        $hasSumativeOutcomes = $sumativeCategories->isNotEmpty();
        $academicSnapshot = [
            'goals' => $assignment->tujuanPembelajaran
                ->filter(fn ($goal): bool => $assignment->penilaian->contains(fn (Penilaian $assessment): bool => $assessment->tujuan_pembelajaran_id === $goal->id && $assessment->kategori_asesmen !== Penilaian::KATEGORI_FORMATIF))
                ->map(fn ($goal): array => [
                    'id' => $goal->id,
                    'tujuan' => $goal->tujuan,
                    'kktp' => (string) $goal->kktp,
                    'metode_rekap' => $goal->metode_rekap,
                ])->all(),
            'assessments' => $assignment->penilaian
                ->map(fn (Penilaian $assessment): array => [
                    'id' => $assessment->id,
                    'tp_id' => $assessment->tujuan_pembelajaran_id,
                    'kategori' => $assessment->kategori_asesmen,
                    'tanggal' => $assessment->tanggal?->toDateString(),
                    'urutan' => (int) $assessment->urutan,
                    'nilai' => $assessment->nilai->firstWhere('siswa_id', $student->id)?->nilai === null
                        ? null
                        : (string) $assessment->nilai->firstWhere('siswa_id', $student->id)->nilai,
                ])->all(),
        ];
        $academicFingerprint = hash('sha256', json_encode($academicSnapshot, JSON_THROW_ON_ERROR));
        $descriptionFingerprint = $description?->fingerprint_akademik ?? $description?->validasi_fingerprint;
        $descriptionIsCurrent = $description?->status === 'tervalidasi'
            && $description->validasi_fingerprint !== null
            && hash_equals($description->validasi_fingerprint, $academicFingerprint)
            && $descriptionFingerprint !== null
            && hash_equals($descriptionFingerprint, $academicFingerprint);
        $descriptionSourceIsCurrent = $descriptionFingerprint !== null
            && hash_equals($descriptionFingerprint, $academicFingerprint);
        $hasUnclassifiedAssessments = $assignment->penilaian->contains(fn (Penilaian $assessment): bool => $assessment->tujuan_pembelajaran_id === null)
            || $goalSummaries->contains(fn (array $goal): bool => $goal['unclassifiedAssessments']->isNotEmpty());
        $isComplete = $hasSumativeOutcomes
            && $incompleteOutcomeCount === 0
            && ! $hasUnclassifiedAssessments
            && $sumativeCategories->every(fn (array $category): bool => $category['rows']->get($student->id)['isComplete']);
        $summary = [
            'assignment' => $assignment,
            'scores' => $scoreEntries,
            'average' => $average,
            'missingCount' => $missingCount,
            'isComplete' => $isComplete,
            'hasSumativeOutcomes' => $hasSumativeOutcomes,
            'hasUnclassifiedAssessments' => $hasUnclassifiedAssessments,
            'belowKktpCount' => $belowKktpCount,
            'belowKktpCategoryCount' => $belowKktpCategoryCount,
            'incompleteOutcomeCount' => $incompleteOutcomeCount,
            'incompleteCategoryCount' => $incompleteCategoryCount,
            'goalSummaries' => $goalSummaries,
            'trend' => $trend,
            'description' => $description,
            'descriptionIsCurrent' => $descriptionIsCurrent,
            'descriptionSourceIsCurrent' => $descriptionSourceIsCurrent,
            'legacyDescriptions' => $legacyDescriptions,
            'academicFingerprint' => $academicFingerprint,
            'referenceScore' => $referenceScore,
            'calculationMode' => 'Ringkasan nilai tugas terisi; bukan nilai akhir',
        ];

        return [
            ...$summary,
            'suggestion' => $this->suggestion($student, $summary),
        ];
    }

    /** @param Collection<int, array<string, mixed>> $subjects */
    private function progressSeries(Collection $subjects): Collection
    {
        return $subjects
            ->flatMap(fn (array $subject): Collection => $subject['scores']->map(function (array $entry) use ($subject): array {
                return [
                    'label' => $subject['assignment']->mataPelajaran->nama.' · '.$entry['assessment']->nama,
                    'subjectName' => $subject['assignment']->mataPelajaran->nama,
                    'assessmentName' => $entry['assessment']->nama,
                    'shortLabel' => $subject['assignment']->mataPelajaran->kode.' P'.$entry['assessment']->urutan,
                    'date' => $entry['assessment']->tanggal,
                    'dateLabel' => $entry['assessment']->tanggal->format('d/m'),
                    'detailDateLabel' => $entry['assessment']->tanggal->locale('id')->translatedFormat('j F Y'),
                    'order' => $entry['assessment']->urutan,
                    'assessmentId' => $entry['assessment']->id,
                    'value' => $entry['value'],
                ];
            }))
            ->sortBy([['date', 'asc'], ['order', 'asc'], ['assessmentId', 'asc']])
            ->values();
    }

    /** @param Collection<int, array<string, mixed>> $filledScores */
    private function average(Collection $filledScores): ?float
    {
        if ($filledScores->isEmpty()) {
            return null;
        }

        return round((float) $filledScores->average('value'), 2);
    }

    /** @param array<string, mixed> $summary */
    private function suggestion(Siswa $student, array $summary): string
    {
        $achievedCompetencies = [];
        $competenciesToStrengthen = [];
        $mixedCompetencies = [];
        $partiallyObservedCompetencies = [];
        $incompleteCompetencies = [];

        foreach ($summary['goalSummaries'] as $goalSummary) {
            $sumativeCategories = $goalSummary['categories']->filter(fn (array $category): bool => ! $category['isFormative']);

            if ($sumativeCategories->isEmpty()) {
                continue;
            }

            $results = $sumativeCategories
                ->map(fn (array $category): array => $category['rows']->get($student->id))
                ->values();
            $achievedCount = $results->filter(fn (array $result): bool => $result['attainment'] === true)->count();
            $belowCount = $results->filter(fn (array $result): bool => $result['attainment'] === false)->count();
            $uncertainCount = $results->count() - $achievedCount - $belowCount;
            $competency = trim((string) $goalSummary['goal']->tujuan);

            if ($competency === '') {
                $competency = 'kompetensi terkait';
            }

            if ($belowCount > 0 && $achievedCount > 0) {
                $mixedCompetencies[] = $competency;
            } elseif ($belowCount > 0) {
                $competenciesToStrengthen[] = $competency;
            } elseif ($uncertainCount === 0 && $achievedCount > 0) {
                $achievedCompetencies[] = $competency;
            } elseif ($achievedCount > 0 && $uncertainCount > 0) {
                $partiallyObservedCompetencies[] = $competency;
            }

            if ($uncertainCount > 0 && ! ($belowCount === 0 && $achievedCount > 0)) {
                $incompleteCompetencies[] = $competency;
            }
        }

        $parts = [];

        if (! $summary['hasSumativeOutcomes']) {
            $parts[] = 'Belum tersedia hasil penilaian kompetensi yang cukup untuk merangkum capaian.';
        } elseif ($achievedCompetencies !== []) {
            $parts[] = 'Ananda telah memenuhi kriteria yang ditetapkan pada kompetensi: '.$this->formatCompetencyList($achievedCompetencies).'.';
        }

        if ($competenciesToStrengthen !== []) {
            $parts[] = 'Kompetensi yang masih perlu diperkuat berdasarkan hasil penilaian: '.$this->formatCompetencyList($competenciesToStrengthen).'.';
        }

        if ($mixedCompetencies !== []) {
            $parts[] = 'Pada kompetensi '.$this->formatCompetencyList($mixedCompetencies).', sebagian hasil penilaian telah memenuhi kriteria dan sebagian lainnya masih perlu diperkuat.';
        }

        if ($partiallyObservedCompetencies !== []) {
            $parts[] = 'Pada kompetensi '.$this->formatCompetencyList($partiallyObservedCompetencies).', sebagian hasil penilaian telah memenuhi kriteria, tetapi hasil lainnya belum lengkap sehingga capaian keseluruhan belum dapat disimpulkan.';
        }

        if ($incompleteCompetencies !== []) {
            $parts[] = 'Hasil penilaian pada kompetensi '.$this->formatCompetencyList($incompleteCompetencies).' belum lengkap atau kriterianya belum dapat ditentukan; ketercapaiannya belum dapat disimpulkan.';
        }

        $parts[] = $this->trendDescription($summary['trend']);

        if ($summary['hasUnclassifiedAssessments']) {
            $parts[] = 'Sebagian hasil penilaian belum terhubung dengan kompetensi atau kategori yang sesuai, sehingga tidak digunakan untuk merangkum capaian.';
        }

        if ($summary['missingCount'] > 0) {
            $parts[] = 'Nilai dari '.$summary['missingCount'].' penilaian belum tersedia; tinjau kelengkapannya.';
        }

        return implode(' ', array_filter($parts));
    }

    /** @param array<string, mixed> $trend */
    private function trendDescription(array $trend): string
    {
        return match ($trend['status']) {
            'increasing' => 'Nilai pada penilaian yang tersedia menunjukkan peningkatan.',
            'decreasing' => 'Nilai pada penilaian terbaru cenderung lebih rendah dibandingkan nilai awal.',
            'stable' => 'Nilai pada penilaian yang tersedia relatif konsisten.',
            'volatile' => 'Nilai berubah naik dan turun pada beberapa penilaian, sehingga belum menunjukkan arah yang konsisten.',
            'recovering_after_decline' => 'Setelah sempat menurun, nilai pada penilaian berikutnya kembali meningkat.',
            'declining_after_increase' => 'Setelah meningkat, nilai pada penilaian berikutnya menurun dan perlu dipantau.',
            'insufficient_data' => $trend['scoreCount'] === 0
                ? 'Belum tersedia nilai valid untuk menggambarkan perkembangan belajar.'
                : 'Jumlah nilai valid belum cukup untuk menyimpulkan perkembangan belajar.',
            'not_comparable' => 'Perkembangan belajar belum dapat disimpulkan karena tanggal atau cakupan data tidak dapat dibandingkan secara konsisten.',
            default => 'Perkembangan belajar belum dapat disimpulkan dari data yang tersedia.',
        };
    }

    /** @param array<int, string> $competencies */
    private function formatCompetencyList(array $competencies): string
    {
        return implode(', ', array_map(fn (string $competency): string => '“'.$competency.'”', array_values(array_unique($competencies))));
    }
}
