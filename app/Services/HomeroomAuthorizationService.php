<?php

namespace App\Services;

use App\Data\HomeroomAuthorizationDecision;
use App\Data\PlacementHistoryLookup;
use App\Enums\HomeroomAuthorizationStatus;
use App\Enums\PlacementHistoryStatus;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\RiwayatWaliKelas;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

class HomeroomAuthorizationService
{
    public function __construct(private PlacementHistoryReader $placementHistoryReader) {}

    /**
     * Resolve the current class workspace using the application's date.
     * No request supplied date can grant management rights.
     */
    public function forCurrentClass(User $actor, Kelas $class): HomeroomAuthorizationDecision
    {
        $teacher = $this->teacherFor($actor);

        if ($teacher === null) {
            return $this->decision(HomeroomAuthorizationStatus::None);
        }

        $activePeriods = TahunAjaran::query()->where('aktif', true)->orderBy('id')->get();

        return $this->resolveCurrentClass($teacher, $class, $activePeriods);
    }

    /**
     * @param  EloquentCollection<int, TahunAjaran>  $activePeriods
     * @param  EloquentCollection<int, RiwayatWaliKelas>|null  $knownHistory
     */
    private function resolveCurrentClass(
        Guru $teacher,
        Kelas $class,
        EloquentCollection $activePeriods,
        ?EloquentCollection $knownHistory = null,
    ): HomeroomAuthorizationDecision {

        if ($activePeriods->count() > 1) {
            return $this->decision(HomeroomAuthorizationStatus::Conflict, masterMismatch: true);
        }

        if ($activePeriods->isEmpty()) {
            $assignmentResolution = $this->assignmentOnDate($class, today(), $knownHistory);
            $assignment = $assignmentResolution['assignment'];

            if (
                $assignmentResolution['status'] === HomeroomAuthorizationStatus::Active
                && $assignment !== null
                && (int) $assignment->guru_id === (int) $teacher->id
            ) {
                return $this->decision(
                    HomeroomAuthorizationStatus::Historical,
                    canRead: true,
                    assignment: $assignment,
                    masterMismatch: (int) $class->wali_kelas_id !== (int) $teacher->id,
                );
            }

            return $this->decision(
                $assignmentResolution['status'] === HomeroomAuthorizationStatus::None
                    ? HomeroomAuthorizationStatus::None
                    : $assignmentResolution['status'],
                assignment: $assignment,
                masterMismatch: $class->wali_kelas_id !== null,
            );
        }

        $activePeriod = $activePeriods->first();
        $hasAnyHistory = $knownHistory?->isNotEmpty()
            ?? RiwayatWaliKelas::query()->where('kelas_id', $class->id)->exists();

        if ($activePeriod->mulai_pada === null || $activePeriod->berakhir_pada === null) {
            if (! $hasAnyHistory && (int) $class->wali_kelas_id === (int) $teacher->id) {
                return $this->decision(HomeroomAuthorizationStatus::Legacy, true, true);
            }

            return $this->decision(
                HomeroomAuthorizationStatus::Incomplete,
                masterMismatch: $class->wali_kelas_id !== null,
            );
        }

        $today = today();

        if (! $this->periodContains($activePeriod, $today)) {
            return $this->decision(
                HomeroomAuthorizationStatus::None,
                masterMismatch: $class->wali_kelas_id !== null,
            );
        }

        $assignmentResolution = $this->assignmentOnDate($class, $today, $knownHistory);

        if ($assignmentResolution['status'] !== HomeroomAuthorizationStatus::Active) {
            if (
                $assignmentResolution['status'] !== HomeroomAuthorizationStatus::None
                || $hasAnyHistory
                || (int) $class->wali_kelas_id !== (int) $teacher->id
            ) {
                return $this->decision(
                    $assignmentResolution['status'],
                    assignment: $assignmentResolution['assignment'],
                    masterMismatch: $class->wali_kelas_id !== null,
                );
            }

            return $this->decision(HomeroomAuthorizationStatus::Legacy, true, true);
        }

        $assignment = $assignmentResolution['assignment'];

        if ($assignment === null || (int) $assignment->guru_id !== (int) $teacher->id) {
            return $this->decision(
                HomeroomAuthorizationStatus::None,
                assignment: $assignment,
                masterMismatch: $class->wali_kelas_id !== null,
            );
        }

        if ((int) $assignment->tahun_ajaran_id !== (int) $activePeriod->id) {
            return $this->decision(
                HomeroomAuthorizationStatus::Historical,
                canRead: true,
                assignment: $assignment,
                masterMismatch: (int) $class->wali_kelas_id !== (int) $teacher->id,
            );
        }

        return $this->decision(
            HomeroomAuthorizationStatus::Active,
            canRead: true,
            canManage: true,
            assignment: $assignment,
            masterMismatch: (int) $class->wali_kelas_id !== (int) $teacher->id,
        );
    }

    /**
     * Return all classes where the teacher can manage the current workspace.
     * The master is only a candidate for a class with no assignment history.
     *
     * @return EloquentCollection<int, Kelas>
     */
    public function classesForCurrentManagement(User $actor): EloquentCollection
    {
        $teacher = $this->teacherFor($actor);

        if ($teacher === null) {
            return new EloquentCollection;
        }

        $classes = Kelas::query()
            ->where(function ($query) use ($teacher): void {
                $query->where('wali_kelas_id', $teacher->id)
                    ->orWhereHas('riwayatWaliKelas', fn ($historyQuery) => $historyQuery->where('guru_id', $teacher->id));
            })
            ->orderBy('tingkat')
            ->orderBy('nama')
            ->orderBy('id')
            ->get();

        if ($classes->isEmpty()) {
            return $classes;
        }

        $activePeriods = TahunAjaran::query()->where('aktif', true)->orderBy('id')->get();
        $historiesByClass = RiwayatWaliKelas::query()
            ->whereIn('kelas_id', $classes->modelKeys())
            ->with('tahunAjaran')
            ->orderBy('kelas_id')
            ->orderBy('id')
            ->get()
            ->groupBy('kelas_id');

        return $classes
            ->filter(fn (Kelas $class): bool => $this->resolveCurrentClass(
                $teacher,
                $class,
                $activePeriods,
                $historiesByClass->get($class->id, new EloquentCollection),
            )->canManage)
            ->values();
    }

    /**
     * Authorize management of one student in today's roster. A student with
     * no placement record at all for the active period may use a limited
     * current-class legacy fallback; historical reads never use that fallback.
     */
    public function forCurrentStudentManagement(
        User $actor,
        Kelas $class,
        Siswa $student,
    ): HomeroomAuthorizationDecision {
        if ((int) $student->kelas_id !== (int) $class->id) {
            return $this->decision(HomeroomAuthorizationStatus::StudentNotPlaced);
        }

        $classDecision = $this->forCurrentClass($actor, $class);

        if (! $classDecision->canManage) {
            return $classDecision;
        }

        $activePeriod = TahunAjaran::query()
            ->where('aktif', true)
            ->orderBy('id')
            ->first();

        if ($activePeriod === null) {
            return $this->decision(HomeroomAuthorizationStatus::Incomplete);
        }

        $placement = $this->placementHistoryReader->forDate(
            (int) $student->id,
            (int) $class->id,
            (int) $activePeriod->id,
            today()->toDateString(),
        );

        if ($placement->status === PlacementHistoryStatus::Verified) {
            return new HomeroomAuthorizationDecision(
                $classDecision->status,
                true,
                true,
                $classDecision->assignment,
                $placement,
                $classDecision->masterMismatch,
            );
        }

        if ($placement->status !== PlacementHistoryStatus::Unknown) {
            return $this->decisionForPlacement($placement);
        }

        $hasPeriodHistory = RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $student->id)
            ->where('tahun_ajaran_id', $activePeriod->id)
            ->exists();

        if (! $hasPeriodHistory) {
            return new HomeroomAuthorizationDecision(
                HomeroomAuthorizationStatus::Legacy,
                true,
                true,
                $classDecision->assignment,
                $placement,
                $classDecision->masterMismatch,
            );
        }

        return $this->decision(
            HomeroomAuthorizationStatus::Unknown,
            assignment: $classDecision->assignment,
            placement: $placement,
            masterMismatch: $classDecision->masterMismatch,
        );
    }

    /**
     * Authorize current-period report operations only for students whose
     * period data is safe to use (verified full placement or bounded legacy).
     */
    public function forCurrentPeriodReportStudentManagement(
        User $actor,
        Kelas $class,
        Siswa $student,
    ): HomeroomAuthorizationDecision {
        $decision = $this->forCurrentStudentManagement($actor, $class, $student);

        if (! $decision->canManage) {
            return $decision;
        }

        $activePeriods = TahunAjaran::query()->where('aktif', true)->get();

        if ($activePeriods->count() !== 1) {
            return $this->decision(HomeroomAuthorizationStatus::Conflict);
        }

        $period = $activePeriods->first();
        $authorizedStudents = $this->studentsForCurrentPeriodRead($actor, $class, $period, [$student->id]);

        if (! $authorizedStudents->contains('id', $student->id)) {
            return $this->decision(
                HomeroomAuthorizationStatus::StudentNotPlaced,
                assignment: $decision->assignment,
                placement: $decision->placement,
                masterMismatch: $decision->masterMismatch,
            );
        }

        return $decision;
    }

    /**
     * Resolve the current authorized roster with batched placement reads.
     *
     * @return EloquentCollection<int, Siswa>
     */
    public function currentStudentsForManagement(User $actor, Kelas $class): EloquentCollection
    {
        if (! $this->forCurrentClass($actor, $class)->canManage) {
            return new EloquentCollection;
        }

        $students = Siswa::query()->where('kelas_id', $class->id)->orderBy('nama')->orderBy('id')->get();

        if ($students->isEmpty()) {
            return $students;
        }

        $activePeriod = TahunAjaran::query()->where('aktif', true)->orderBy('id')->first();

        if ($activePeriod === null) {
            return new EloquentCollection;
        }

        $studentIds = $students->modelKeys();
        $placements = $this->placementHistoryReader->forStudents(
            $studentIds,
            (int) $class->id,
            (int) $activePeriod->id,
            today()->toDateString(),
        );
        $studentsWithPeriodHistory = RiwayatPenempatanSiswa::query()
            ->whereIn('siswa_id', $studentIds)
            ->where('tahun_ajaran_id', $activePeriod->id)
            ->distinct()
            ->pluck('siswa_id')
            ->map(fn ($id): int => (int) $id);

        return $students
            ->filter(function (Siswa $student) use ($placements, $studentsWithPeriodHistory): bool {
                $placement = $placements->get((int) $student->id);

                return $placement?->status === PlacementHistoryStatus::Verified
                    || ($placement?->status === PlacementHistoryStatus::Unknown
                        && ! $studentsWithPeriodHistory->contains((int) $student->id));
            })
            ->values();
    }

    /**
     * Resolve which current-roster students are safe to include in a whole-period aggregate.
     *
     * @param  iterable<int, int>  $studentIds
     * @return EloquentCollection<int, Siswa>
     */
    public function studentsForWholePeriodRead(
        User $actor,
        Kelas $class,
        TahunAjaran $period,
        iterable $studentIds,
    ): EloquentCollection {
        $period = TahunAjaran::query()->find($period->id);

        if ($period === null || $period->mulai_pada === null || $period->berakhir_pada === null
            || $period->berakhir_pada->lessThan($period->mulai_pada)) {
            return new EloquentCollection;
        }

        $startDate = $period->mulai_pada->toDateString();
        $endDate = $period->berakhir_pada->toDateString();
        $assignmentResolution = $this->assignmentForWholePeriod($class, $period, $startDate, $endDate);

        if ($assignmentResolution['status'] !== HomeroomAuthorizationStatus::Active) {
            return new EloquentCollection;
        }

        $teacher = $this->teacherFor($actor);
        $assignment = $assignmentResolution['assignment'];
        $isAssignmentOwner = $teacher !== null
            && $assignment !== null
            && (int) $assignment->guru_id === (int) $teacher->id;

        if (! $isAssignmentOwner) {
            $currentDecision = $this->forCurrentClass($actor, $class);

            if (! $currentDecision->canManage || $currentDecision->status !== HomeroomAuthorizationStatus::Active) {
                return new EloquentCollection;
            }
        }

        $studentIds = collect($studentIds)->map(fn ($id): int => (int) $id)->filter(fn (int $id): bool => $id > 0)->unique()->values();

        if ($studentIds->isEmpty()) {
            return new EloquentCollection;
        }

        $startPlacements = $this->placementHistoryReader->forStudents(
            $studentIds,
            (int) $class->id,
            (int) $period->id,
            $startDate,
        );
        $endPlacements = $this->placementHistoryReader->forStudents(
            $studentIds,
            (int) $class->id,
            (int) $period->id,
            $endDate,
        );
        $placementRecords = RiwayatPenempatanSiswa::query()
            ->whereIn('siswa_id', $studentIds)
            ->where('tahun_ajaran_id', $period->id)
            ->whereDate('mulai_pada', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('berakhir_pada')->orWhereDate('berakhir_pada', '>=', $startDate))
            ->orderBy('siswa_id')
            ->orderBy('mulai_pada')
            ->orderBy('id')
            ->get()
            ->groupBy('siswa_id');

        $authorizedIds = $studentIds->filter(function (int $studentId) use ($startPlacements, $endPlacements, $placementRecords, $class, $startDate, $endDate): bool {
            $records = $placementRecords->get($studentId, new EloquentCollection);
            $placement = $records->first();

            return $startPlacements->get($studentId)?->status === PlacementHistoryStatus::Verified
                && $endPlacements->get($studentId)?->status === PlacementHistoryStatus::Verified
                && $records->count() === 1
                && $placement !== null
                && (int) $placement->kelas_id === (int) $class->id
                && $placement->mulai_pada->toDateString() <= $startDate
                && ($placement->berakhir_pada === null || $placement->berakhir_pada->toDateString() >= $endDate);
        });

        return Siswa::query()
            ->where('kelas_id', $class->id)
            ->whereIn('id', $authorizedIds)
            ->orderBy('nama')
            ->orderBy('id')
            ->get();
    }

    /**
     * Resolve report students for the active operator of the active period.
     * A successor assignment may start mid-period, while student placement
     * must still cover the whole period. A no-placement fallback is limited
     * to current-roster students with no placement history for this period.
     *
     * @param  iterable<int, int>  $studentIds
     * @return EloquentCollection<int, Siswa>
     */
    public function studentsForCurrentPeriodRead(
        User $actor,
        Kelas $class,
        TahunAjaran $period,
        iterable $studentIds,
    ): EloquentCollection {
        $classDecision = $this->forCurrentClass($actor, $class);
        $activePeriods = TahunAjaran::query()->where('aktif', true)->get();
        $period = TahunAjaran::query()->find($period->id);

        if (! $classDecision->canManage || $activePeriods->count() !== 1
            || $period === null || (int) $activePeriods->first()->id !== (int) $period->id) {
            return new EloquentCollection;
        }

        if ($period->mulai_pada === null || $period->berakhir_pada === null) {
            if ($classDecision->status !== HomeroomAuthorizationStatus::Legacy) {
                return new EloquentCollection;
            }
        } elseif (! $this->periodContains($period, today())
            || $period->berakhir_pada->lessThan($period->mulai_pada)) {
            return new EloquentCollection;
        }

        $currentRosterIds = $this->currentStudentsForManagement($actor, $class)
            ->modelKeys();
        $currentRosterIds = array_map('intval', $currentRosterIds);
        $requestedIds = collect($studentIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0 && in_array($id, $currentRosterIds, true))
            ->unique()
            ->values();

        if ($requestedIds->isEmpty()) {
            return new EloquentCollection;
        }

        $startDate = $period->mulai_pada?->toDateString();
        $endDate = $period->berakhir_pada?->toDateString();
        $placements = RiwayatPenempatanSiswa::query()
            ->whereIn('siswa_id', $requestedIds)
            ->where('tahun_ajaran_id', $period->id)
            ->orderBy('siswa_id')->orderBy('mulai_pada')->orderBy('id')->get()->groupBy('siswa_id');
        $authorizedIds = $requestedIds->filter(function (int $studentId) use ($placements, $class, $startDate, $endDate): bool {
            $records = $placements->get($studentId, new EloquentCollection);

            if ($records->isEmpty()) {
                return true;
            }

            if ($records->count() !== 1 || $startDate === null || $endDate === null) {
                return false;
            }

            $placement = $records->first();

            return (int) $placement->kelas_id === (int) $class->id
                && $placement->mulai_pada->toDateString() <= $startDate
                && ($placement->berakhir_pada === null || $placement->berakhir_pada->toDateString() >= $endDate);
        });

        return Siswa::query()->where('kelas_id', $class->id)->whereIn('id', $authorizedIds)
            ->orderBy('nama')->orderBy('id')->get();
    }

    /**
     * Authorize read-only access to one dated student record. The supplied date
     * must come from the protected academic record, never request input.
     */
    public function forStudentOnDate(
        User $actor,
        Kelas $class,
        Siswa $student,
        TahunAjaran $period,
        CarbonInterface $referenceDate,
    ): HomeroomAuthorizationDecision {
        $teacher = $this->teacherFor($actor);

        if ($teacher === null) {
            return $this->decision(HomeroomAuthorizationStatus::None);
        }

        $period = TahunAjaran::query()->find($period->id);
        $date = Carbon::instance($referenceDate)->startOfDay();

        if ($period === null || ! $this->periodContains($period, $date)) {
            return $this->decision(HomeroomAuthorizationStatus::Incomplete);
        }

        $assignmentResolution = $this->assignmentOnDate($class, $date);

        if (in_array($assignmentResolution['status'], [
            HomeroomAuthorizationStatus::Conflict,
            HomeroomAuthorizationStatus::Incomplete,
        ], true)) {
            return $this->decision(
                $assignmentResolution['status'],
                assignment: $assignmentResolution['assignment'],
            );
        }

        $assignment = $assignmentResolution['assignment'];

        $isHistoricalAssignmentOwner = $assignmentResolution['status'] === HomeroomAuthorizationStatus::Active
            && $assignment !== null
            && (int) $assignment->tahun_ajaran_id === (int) $period->id
            && (int) $assignment->guru_id === (int) $teacher->id;
        $currentClassDecision = null;

        if (! $isHistoricalAssignmentOwner) {
            $currentClassDecision = $this->forCurrentClass($actor, $class);
        }

        $isActiveSuccessor = $currentClassDecision?->canManage
            && $currentClassDecision->status === HomeroomAuthorizationStatus::Active;

        if (! $isHistoricalAssignmentOwner && ! $isActiveSuccessor) {
            return $this->decision(HomeroomAuthorizationStatus::None, assignment: $assignment);
        }

        $placement = $this->placementHistoryReader->forDate(
            (int) $student->id,
            (int) $class->id,
            (int) $period->id,
            $date->toDateString(),
        );

        if ($placement->status !== PlacementHistoryStatus::Verified) {
            return $this->decisionForPlacement($placement);
        }

        if ($isHistoricalAssignmentOwner) {
            return $this->decision(
                HomeroomAuthorizationStatus::Historical,
                canRead: true,
                assignment: $assignment,
                placement: $placement,
            );
        }

        if ($isActiveSuccessor && $currentClassDecision !== null) {
            return $this->decision(
                HomeroomAuthorizationStatus::SuccessorReadOnly,
                canRead: true,
                assignment: $currentClassDecision->assignment,
                placement: $placement,
                masterMismatch: $currentClassDecision->masterMismatch,
            );
        }

        return $this->decision(
            HomeroomAuthorizationStatus::None,
            assignment: $assignment,
            placement: $placement,
        );
    }

    /**
     * Authorize read-only access to an aggregate covering the entire academic
     * period. Partial assignment or placement coverage is insufficient.
     */
    public function forStudentForWholePeriod(
        User $actor,
        Kelas $class,
        Siswa $student,
        TahunAjaran $period,
    ): HomeroomAuthorizationDecision {
        $teacher = $this->teacherFor($actor);

        if ($teacher === null) {
            return $this->decision(HomeroomAuthorizationStatus::None);
        }

        $period = TahunAjaran::query()->find($period->id);

        if ($period === null || $period->mulai_pada === null || $period->berakhir_pada === null
            || $period->berakhir_pada->lessThan($period->mulai_pada)) {
            return $this->decision(HomeroomAuthorizationStatus::Incomplete);
        }

        $startDate = $period->mulai_pada->toDateString();
        $endDate = $period->berakhir_pada->toDateString();
        $assignmentResolution = $this->assignmentForWholePeriod($class, $period, $startDate, $endDate);

        if ($assignmentResolution['status'] !== HomeroomAuthorizationStatus::Active) {
            return $this->decision(
                $assignmentResolution['status'],
                assignment: $assignmentResolution['assignment'],
            );
        }

        $assignment = $assignmentResolution['assignment'];
        $isHistoricalAssignmentOwner = $assignment !== null && (int) $assignment->guru_id === (int) $teacher->id;
        $currentClassDecision = null;

        if (! $isHistoricalAssignmentOwner) {
            $currentClassDecision = $this->forCurrentClass($actor, $class);

            if (
                ! $currentClassDecision->canManage
                || $currentClassDecision->status !== HomeroomAuthorizationStatus::Active
            ) {
                return $this->decision(
                    HomeroomAuthorizationStatus::None,
                    assignment: $assignment,
                );
            }
        }

        $startPlacement = $this->placementHistoryReader->forDate(
            (int) $student->id,
            (int) $class->id,
            (int) $period->id,
            $startDate,
        );
        $endPlacement = $this->placementHistoryReader->forDate(
            (int) $student->id,
            (int) $class->id,
            (int) $period->id,
            $endDate,
        );

        if (
            $startPlacement->status === PlacementHistoryStatus::Conflict
            || $endPlacement->status === PlacementHistoryStatus::Conflict
        ) {
            return $this->decision(HomeroomAuthorizationStatus::Conflict, placement: $startPlacement);
        }

        if (
            $startPlacement->status !== PlacementHistoryStatus::Verified
            || $endPlacement->status !== PlacementHistoryStatus::Verified
        ) {
            return $this->decisionForPlacement(
                $startPlacement->status !== PlacementHistoryStatus::Verified
                    ? $startPlacement
                    : $endPlacement
            );
        }

        $placementRecords = RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $student->id)
            ->where('tahun_ajaran_id', $period->id)
            ->whereDate('mulai_pada', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('berakhir_pada')->orWhereDate('berakhir_pada', '>=', $startDate))
            ->orderBy('mulai_pada')
            ->orderBy('id')
            ->get();
        $placementResolution = $this->placementForWholePeriod($placementRecords, $class, $startDate, $endDate);

        if ($placementResolution->status !== PlacementHistoryStatus::Verified) {
            return $this->decisionForPlacement($placementResolution);
        }

        return $this->decision(
            $isHistoricalAssignmentOwner
                ? HomeroomAuthorizationStatus::Historical
                : HomeroomAuthorizationStatus::SuccessorReadOnly,
            canRead: true,
            assignment: $isHistoricalAssignmentOwner ? $assignment : $currentClassDecision?->assignment,
            placement: $placementResolution,
            masterMismatch: $currentClassDecision?->masterMismatch ?? false,
        );
    }

    private function teacherFor(User $actor): ?Guru
    {
        if ($actor->role !== 'guru') {
            return null;
        }

        return $actor->guru()->first();
    }

    /**
     * @return array{status: HomeroomAuthorizationStatus, assignment: ?RiwayatWaliKelas}
     */
    private function assignmentOnDate(
        Kelas $class,
        CarbonInterface $date,
        ?EloquentCollection $knownHistory = null,
    ): array {
        $assignments = $knownHistory ?? RiwayatWaliKelas::query()
            ->where('kelas_id', $class->id)
            ->with('tahunAjaran')
            ->orderBy('mulai_pada')
            ->orderBy('id')
            ->get();
        $matches = [];
        $hasIncompleteCandidate = false;
        $hasInvalidCandidate = false;

        foreach ($assignments as $assignment) {
            $assignmentStart = $assignment->mulai_pada->toDateString();
            $assignmentEnd = $assignment->berakhir_pada?->toDateString();
            $reference = $date->toDateString();

            if ($assignmentStart > $reference || ($assignmentEnd !== null && $assignmentEnd < $reference)) {
                continue;
            }

            $period = $assignment->tahunAjaran;

            if ($period === null || $period->mulai_pada === null || $period->berakhir_pada === null) {
                $hasIncompleteCandidate = true;

                continue;
            }

            $periodStart = $period->mulai_pada->toDateString();
            $periodEnd = $period->berakhir_pada->toDateString();
            $invalidRange = $periodEnd < $periodStart
                || $assignmentStart < $periodStart
                || $assignmentStart > $periodEnd
                || ($assignmentEnd !== null && ($assignmentEnd < $assignmentStart || $assignmentEnd > $periodEnd));

            if ($invalidRange) {
                $hasInvalidCandidate = true;

                continue;
            }

            if ($reference < $periodStart || $reference > $periodEnd) {
                continue;
            }

            $matches[] = $assignment;
        }

        if (count($matches) > 1 || ($hasInvalidCandidate && $matches !== [])) {
            return ['status' => HomeroomAuthorizationStatus::Conflict, 'assignment' => null];
        }

        if ($hasIncompleteCandidate) {
            return ['status' => HomeroomAuthorizationStatus::Incomplete, 'assignment' => null];
        }

        if ($hasInvalidCandidate) {
            return ['status' => HomeroomAuthorizationStatus::Conflict, 'assignment' => null];
        }

        if ($matches === []) {
            return ['status' => HomeroomAuthorizationStatus::None, 'assignment' => null];
        }

        return ['status' => HomeroomAuthorizationStatus::Active, 'assignment' => $matches[0]];
    }

    /**
     * @param  EloquentCollection<int, RiwayatPenempatanSiswa>  $placements
     */
    private function placementForWholePeriod(
        EloquentCollection $placements,
        Kelas $class,
        string $startDate,
        string $endDate,
    ): PlacementHistoryLookup {
        if ($placements->count() > 1) {
            $hasOverlap = false;

            for ($index = 0; $index < $placements->count(); $index++) {
                $first = $placements[$index];
                $firstEnd = $first->berakhir_pada?->toDateString() ?? $endDate;

                for ($nextIndex = $index + 1; $nextIndex < $placements->count(); $nextIndex++) {
                    $second = $placements[$nextIndex];
                    $secondEnd = $second->berakhir_pada?->toDateString() ?? $endDate;

                    if (
                        $first->mulai_pada->toDateString() <= $secondEnd
                        && $second->mulai_pada->toDateString() <= $firstEnd
                    ) {
                        $hasOverlap = true;
                    }
                }
            }

            return new PlacementHistoryLookup(
                $hasOverlap ? PlacementHistoryStatus::Conflict : PlacementHistoryStatus::Unknown,
                $placements,
            );
        }

        if ($placements->isEmpty()) {
            return new PlacementHistoryLookup(PlacementHistoryStatus::Unknown, new EloquentCollection);
        }

        $placement = $placements->first();
        $coversPeriod = $placement->mulai_pada->toDateString() <= $startDate
            && ($placement->berakhir_pada === null || $placement->berakhir_pada->toDateString() >= $endDate);
        $status = ! $coversPeriod
            ? PlacementHistoryStatus::Unknown
            : ($placement->kelas_id === $class->id
                ? PlacementHistoryStatus::Verified
                : PlacementHistoryStatus::DifferentClass);

        return new PlacementHistoryLookup($status, $placements);
    }

    /**
     * @return array{status: HomeroomAuthorizationStatus, assignment: ?RiwayatWaliKelas}
     */
    private function assignmentForWholePeriod(
        Kelas $class,
        TahunAjaran $period,
        string $startDate,
        string $endDate,
    ): array {
        $assignments = RiwayatWaliKelas::query()
            ->where('kelas_id', $class->id)
            ->with('tahunAjaran')
            ->orderBy('mulai_pada')
            ->orderBy('id')
            ->get();
        $coveringAssignments = [];
        $partialAssignments = [];
        $hasIncompleteCandidate = false;

        foreach ($assignments as $assignment) {
            $historyPeriod = $assignment->tahunAjaran;
            $assignmentStart = $assignment->mulai_pada->toDateString();
            $assignmentEnd = $assignment->berakhir_pada?->toDateString();
            $rawEnd = $assignmentEnd ?? $endDate;

            if ($assignmentStart > $endDate || $rawEnd < $startDate) {
                continue;
            }

            if ($historyPeriod === null || $historyPeriod->mulai_pada === null || $historyPeriod->berakhir_pada === null) {
                $hasIncompleteCandidate = true;

                continue;
            }

            $historyPeriodStart = $historyPeriod->mulai_pada->toDateString();
            $historyPeriodEnd = $historyPeriod->berakhir_pada->toDateString();
            $invalidRange = $historyPeriodEnd < $historyPeriodStart
                || $assignmentStart < $historyPeriodStart
                || $assignmentStart > $historyPeriodEnd
                || ($assignmentEnd !== null && ($assignmentEnd < $assignmentStart || $assignmentEnd > $historyPeriodEnd));

            if ($invalidRange) {
                return ['status' => HomeroomAuthorizationStatus::Conflict, 'assignment' => null];
            }

            $effectiveStart = max($assignmentStart, $historyPeriodStart);
            $effectiveEnd = min($assignmentEnd ?? $historyPeriodEnd, $historyPeriodEnd);

            if ($effectiveStart > $endDate || $effectiveEnd < $startDate) {
                continue;
            }

            if (
                (int) $historyPeriod->id === (int) $period->id
                && $effectiveStart <= $startDate
                && $effectiveEnd >= $endDate
            ) {
                $coveringAssignments[] = $assignment;
            } else {
                $partialAssignments[] = [
                    'assignment' => $assignment,
                    'start' => max($effectiveStart, $startDate),
                    'end' => min($effectiveEnd, $endDate),
                ];
            }
        }

        if ($hasIncompleteCandidate) {
            return ['status' => HomeroomAuthorizationStatus::Incomplete, 'assignment' => null];
        }

        if (count($coveringAssignments) === 1 && $partialAssignments === []) {
            return ['status' => HomeroomAuthorizationStatus::Active, 'assignment' => $coveringAssignments[0]];
        }

        if (count($coveringAssignments) > 1) {
            return ['status' => HomeroomAuthorizationStatus::Conflict, 'assignment' => null];
        }

        if ($coveringAssignments !== [] || $partialAssignments !== []) {
            return ['status' => HomeroomAuthorizationStatus::PartialCoverage, 'assignment' => null];
        }

        return ['status' => HomeroomAuthorizationStatus::None, 'assignment' => null];
    }

    private function periodContains(TahunAjaran $period, CarbonInterface $date): bool
    {
        return $period->mulai_pada !== null
            && $period->berakhir_pada !== null
            && ! $period->berakhir_pada->lessThan($period->mulai_pada)
            && $period->mulai_pada->lessThanOrEqualTo($date)
            && $period->berakhir_pada->greaterThanOrEqualTo($date);
    }

    private function decisionForPlacement(PlacementHistoryLookup $placement): HomeroomAuthorizationDecision
    {
        $status = match ($placement->status) {
            PlacementHistoryStatus::Verified => HomeroomAuthorizationStatus::Historical,
            PlacementHistoryStatus::DifferentClass => HomeroomAuthorizationStatus::StudentNotPlaced,
            PlacementHistoryStatus::Unknown => HomeroomAuthorizationStatus::Unknown,
            PlacementHistoryStatus::Conflict => HomeroomAuthorizationStatus::Conflict,
        };

        return $this->decision($status, placement: $placement);
    }

    private function decision(
        HomeroomAuthorizationStatus $status,
        bool $canRead = false,
        bool $canManage = false,
        ?RiwayatWaliKelas $assignment = null,
        ?PlacementHistoryLookup $placement = null,
        bool $masterMismatch = false,
    ): HomeroomAuthorizationDecision {
        return new HomeroomAuthorizationDecision(
            $status,
            $canRead,
            $canManage,
            $assignment,
            $placement,
            $masterMismatch,
        );
    }
}
