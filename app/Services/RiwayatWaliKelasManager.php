<?php

namespace App\Services;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\RiwayatWaliKelas;
use App\Models\RiwayatWaliKelasAudit;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class RiwayatWaliKelasManager
{
    public function assign(
        User $actor,
        int $classId,
        int $teacherId,
        int $schoolYearId,
        string $startDate,
        string $reason,
        string $evidenceReference,
    ): RiwayatWaliKelas {
        $this->authorizeAdmin($actor);

        return DB::transaction(function () use (
            $actor,
            $classId,
            $teacherId,
            $schoolYearId,
            $startDate,
            $reason,
            $evidenceReference,
        ): RiwayatWaliKelas {
            $class = Kelas::query()->lockForUpdate()->findOrFail($classId);
            $year = $this->lockClassPeriods($class->id, $schoolYearId);
            $this->lockClassAssignments($class->id);

            $this->validatePeriodDate($year, $startDate);

            $overlapping = $this->overlappingAssignments(
                $class->id,
                $startDate,
                $year->berakhir_pada->toDateString(),
            );

            if ($overlapping->count() > 1) {
                $this->invalid(
                    'mulai_pada',
                    'Riwayat penugasan kelas pada tanggal tersebut bertabrakan. Periksa riwayat sebelum melanjutkan.'
                );
            }

            if ($overlapping->isNotEmpty()) {
                $previous = $overlapping->first();

                if (
                    (int) $previous->tahun_ajaran_id !== (int) $year->id
                    || $previous->berakhir_pada !== null
                    || $previous->mulai_pada->greaterThanOrEqualTo($startDate)
                ) {
                    $this->invalid(
                        'mulai_pada',
                        'Tanggal mulai penugasan baru bertabrakan dengan penugasan yang sudah tercatat.'
                    );
                }

                $previousEndDate = Carbon::parse($startDate)->subDay()->toDateString();

                if ($previousEndDate < $previous->mulai_pada->toDateString()) {
                    $this->invalid(
                        'mulai_pada',
                        'Tanggal mulai harus sesudah tanggal mulai penugasan sebelumnya.'
                    );
                }

                $before = $this->snapshot($previous);
                $previous->berakhir_pada = $previousEndDate;
                $previous->save();
                $this->writeAudit(
                    $previous,
                    $actor,
                    'pergantian',
                    $before,
                    $this->snapshot($previous),
                    $reason,
                    $evidenceReference
                );
            }

            $teacher = Guru::query()->lockForUpdate()->findOrFail($teacherId);

            $assignment = RiwayatWaliKelas::query()->create([
                'kelas_id' => $class->id,
                'guru_id' => $teacher->id,
                'tahun_ajaran_id' => $year->id,
                'mulai_pada' => $startDate,
                'berakhir_pada' => null,
                'dicatat_oleh' => $actor->id,
                'alasan' => $reason,
                'referensi_bukti' => $evidenceReference,
            ]);

            $this->writeAudit(
                $assignment,
                $actor,
                $overlapping->isEmpty() ? 'pencatatan' : 'pergantian',
                null,
                $this->snapshot($assignment),
                $reason,
                $evidenceReference
            );

            if ($year->aktif && $startDate <= today()->toDateString()) {
                $class->update(['wali_kelas_id' => $teacher->id]);
            }

            return $assignment;
        });
    }

    public function close(
        User $actor,
        int $assignmentId,
        string $endDate,
        string $reason,
        string $evidenceReference,
    ): RiwayatWaliKelas {
        $this->authorizeAdmin($actor);

        return DB::transaction(function () use (
            $actor,
            $assignmentId,
            $endDate,
            $reason,
            $evidenceReference,
        ): RiwayatWaliKelas {
            $assignmentReference = RiwayatWaliKelas::query()->findOrFail($assignmentId);
            $class = Kelas::query()->lockForUpdate()->findOrFail($assignmentReference->kelas_id);
            $year = $this->lockClassPeriods($class->id, $assignmentReference->tahun_ajaran_id);
            $assignment = $this->lockClassAssignments($class->id)
                ->firstWhere('id', $assignmentId);

            if ($assignment === null) {
                abort(404);
            }

            if ($assignment->berakhir_pada !== null) {
                $this->invalid(
                    'berakhir_pada',
                    'Penugasan sudah ditutup. Gunakan koreksi agar perubahan tercatat.'
                );
            }

            $this->validatePeriodDate($year, $assignment->mulai_pada->toDateString());
            $this->validateEndDate($assignment->mulai_pada->toDateString(), $endDate);
            $this->validatePeriodEndDate($year, $endDate);

            $overlapExists = $this->overlappingAssignments(
                $assignment->kelas_id,
                $assignment->mulai_pada->toDateString(),
                $endDate,
                $assignment->id,
            )->isNotEmpty();

            if ($overlapExists) {
                $this->invalid(
                    'berakhir_pada',
                    'Tanggal akhir bertabrakan dengan penugasan lain pada kelas dan periode ini.'
                );
            }

            $before = $this->snapshot($assignment);
            $assignment->berakhir_pada = $endDate;
            $assignment->save();

            $this->writeAudit(
                $assignment,
                $actor,
                'penutupan',
                $before,
                $this->snapshot($assignment),
                $reason,
                $evidenceReference
            );

            if (
                $year->aktif
                && Carbon::parse($endDate)->lessThan(today())
                && (int) $class->wali_kelas_id === (int) $assignment->guru_id
            ) {
                $class->update(['wali_kelas_id' => null]);
            }

            return $assignment;
        });
    }

    public function correct(
        User $actor,
        int $assignmentId,
        int $teacherId,
        string $startDate,
        ?string $endDate,
        string $reason,
        string $evidenceReference,
    ): RiwayatWaliKelas {
        $this->authorizeAdmin($actor);

        return DB::transaction(function () use (
            $actor,
            $assignmentId,
            $teacherId,
            $startDate,
            $endDate,
            $reason,
            $evidenceReference,
        ): RiwayatWaliKelas {
            $assignmentReference = RiwayatWaliKelas::query()->findOrFail($assignmentId);
            $class = Kelas::query()->lockForUpdate()->findOrFail($assignmentReference->kelas_id);
            $year = $this->lockClassPeriods($class->id, $assignmentReference->tahun_ajaran_id);
            $assignment = $this->lockClassAssignments($class->id)
                ->firstWhere('id', $assignmentId);

            if ($assignment === null) {
                abort(404);
            }
            $teacher = Guru::query()->lockForUpdate()->findOrFail($teacherId);

            $this->validatePeriodDate($year, $startDate);

            if ($endDate !== null) {
                $this->validateEndDate($startDate, $endDate);
                $this->validatePeriodEndDate($year, $endDate);
            }

            $overlapExists = $this->overlappingAssignments(
                $assignment->kelas_id,
                $startDate,
                $endDate ?? $year->berakhir_pada->toDateString(),
                $assignment->id,
            )->isNotEmpty();

            if ($overlapExists) {
                $this->invalid(
                    'mulai_pada',
                    'Koreksi menghasilkan rentang yang bertabrakan dengan penugasan lain.'
                );
            }

            $before = $this->snapshot($assignment);
            $assignment->fill([
                'guru_id' => $teacher->id,
                'mulai_pada' => $startDate,
                'berakhir_pada' => $endDate,
                'dicatat_oleh' => $actor->id,
                'alasan' => $reason,
                'referensi_bukti' => $evidenceReference,
            ]);
            $assignment->save();

            $this->writeAudit(
                $assignment,
                $actor,
                'koreksi',
                $before,
                $this->snapshot($assignment),
                $reason,
                $evidenceReference
            );

            if ($year->aktif) {
                $currentAssignment = RiwayatWaliKelas::query()
                    ->where('kelas_id', $class->id)
                    ->where('tahun_ajaran_id', $year->id)
                    ->orderByDesc('mulai_pada')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->get()
                    ->first(fn (RiwayatWaliKelas $candidate): bool => $candidate->covers(
                        today()->toDateString(),
                        $year->berakhir_pada?->toDateString(),
                    ));

                if ($currentAssignment !== null) {
                    $class->update(['wali_kelas_id' => $currentAssignment->guru_id]);
                } elseif ((int) $class->wali_kelas_id === (int) $before['guru_id']) {
                    $class->update(['wali_kelas_id' => null]);
                }
            }

            return $assignment;
        });
    }

    private function overlappingAssignments(
        int $classId,
        string $startDate,
        string $endDate,
        ?int $exceptAssignmentId = null,
    ): EloquentCollection {
        return RiwayatWaliKelas::query()
            ->where('kelas_id', $classId)
            ->when(
                $exceptAssignmentId !== null,
                fn ($query) => $query->whereKeyNot($exceptAssignmentId)
            )
            ->orderBy('id')
            ->with('tahunAjaran')
            ->lockForUpdate()
            ->get()
            ->filter(function (RiwayatWaliKelas $assignment) use ($startDate, $endDate): bool {
                $periodEnd = $assignment->tahunAjaran->berakhir_pada?->toDateString();
                $assignmentEnd = $assignment->berakhir_pada?->toDateString();
                $effectiveEnd = collect([$assignmentEnd, $periodEnd])
                    ->filter()
                    ->sort()
                    ->first();

                if ($assignmentEnd !== null && $periodEnd !== null) {
                    $effectiveEnd = min($assignmentEnd, $periodEnd);
                }

                return $assignment->mulai_pada->toDateString() <= $endDate
                    && ($effectiveEnd === null || $effectiveEnd >= $startDate);
            })
            ->values();
    }

    private function lockClassPeriods(int $classId, int $selectedPeriodId): TahunAjaran
    {
        $periodIds = RiwayatWaliKelas::query()
            ->where('kelas_id', $classId)
            ->distinct()
            ->pluck('tahun_ajaran_id')
            ->map(static fn (int|string $periodId): int => (int) $periodId)
            ->push($selectedPeriodId)
            ->unique()
            ->sort()
            ->values();
        $selectedPeriod = null;

        foreach ($periodIds as $periodId) {
            $period = TahunAjaran::query()->lockForUpdate()->findOrFail($periodId);

            if ($period->id === $selectedPeriodId) {
                $selectedPeriod = $period;
            }
        }

        return $selectedPeriod ?? throw new \LogicException('Periode akademik yang dipilih tidak ditemukan.');
    }

    /** @return EloquentCollection<int, RiwayatWaliKelas> */
    private function lockClassAssignments(int $classId): EloquentCollection
    {
        return RiwayatWaliKelas::query()
            ->where('kelas_id', $classId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function validatePeriodDate(TahunAjaran $year, string $startDate): void
    {
        if ($year->mulai_pada === null || $year->berakhir_pada === null) {
            $this->invalid(
                'tahun_ajaran_id',
                'Lengkapi tanggal awal dan akhir tahun ajaran sebelum mencatat penugasan wali kelas.'
            );
        }

        if (Carbon::parse($startDate)->lessThan($year->mulai_pada)) {
            $this->invalid('mulai_pada', 'Tanggal mulai penugasan mendahului tanggal awal periode.');
        }

        if (Carbon::parse($startDate)->greaterThan($year->berakhir_pada)) {
            $this->invalid('mulai_pada', 'Tanggal mulai penugasan melewati tanggal akhir periode.');
        }
    }

    private function validateEndDate(string $startDate, string $endDate): void
    {
        if (Carbon::parse($endDate)->lessThan($startDate)) {
            $this->invalid('berakhir_pada', 'Tanggal akhir penugasan tidak boleh mendahului tanggal mulai.');
        }
    }

    private function validatePeriodEndDate(TahunAjaran $year, string $endDate): void
    {
        if (
            Carbon::parse($endDate)->lessThan($year->mulai_pada)
        ) {
            $this->invalid('berakhir_pada', 'Tanggal akhir penugasan mendahului tanggal awal periode.');
        }

        if (
            Carbon::parse($endDate)->greaterThan($year->berakhir_pada)
        ) {
            $this->invalid('berakhir_pada', 'Tanggal akhir penugasan melewati tanggal akhir periode.');
        }
    }

    private function authorizeAdmin(User $actor): void
    {
        if ($actor->role !== 'admin') {
            throw new AccessDeniedHttpException('Hanya admin yang dapat mengelola riwayat wali kelas.');
        }
    }

    /** @return array<string, int|string|null> */
    private function snapshot(RiwayatWaliKelas $assignment): array
    {
        $assignment->loadMissing('tahunAjaran:id,tahun,semester');

        return [
            'id' => $assignment->id,
            'kelas_id' => $assignment->kelas_id,
            'guru_id' => $assignment->guru_id,
            'tahun_ajaran_id' => $assignment->tahun_ajaran_id,
            'tahun' => $assignment->tahunAjaran->tahun,
            'semester' => $assignment->tahunAjaran->semester,
            'mulai_pada' => $assignment->mulai_pada?->toDateString(),
            'berakhir_pada' => $assignment->berakhir_pada?->toDateString(),
            'dicatat_oleh' => $assignment->dicatat_oleh,
            'alasan' => $assignment->alasan,
            'referensi_bukti' => $assignment->referensi_bukti,
        ];
    }

    private function writeAudit(
        RiwayatWaliKelas $assignment,
        User $actor,
        string $action,
        ?array $before,
        ?array $after,
        string $reason,
        string $evidenceReference,
    ): void {
        RiwayatWaliKelasAudit::query()->create([
            'riwayat_wali_kelas_id' => $assignment->id,
            'user_id' => $actor->id,
            'aksi' => $action,
            'alasan' => $reason,
            'referensi_bukti' => $evidenceReference,
            'data_sebelum' => $before,
            'data_sesudah' => $after,
        ]);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([
            $field => $message,
        ]);
    }
}
