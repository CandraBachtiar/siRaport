<?php

namespace App\Services;

use App\Models\Deskripsi;
use App\Models\DeskripsiStatusHistory;
use App\Models\Kelas;
use App\Models\Pengampu;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DeskripsiWorkflowService
{
    public function __construct(
        private WaliKelasService $waliKelasService,
        private HomeroomAuthorizationService $homeroomAuthorization,
        private AssessmentRosterService $assessmentRosterService,
    ) {}

    public function saveMapelDraft(User $actor, Pengampu $assignment, Siswa $student, string $content): Deskripsi
    {
        return $this->saveMapel($actor, $assignment, $student, $content, false, false);
    }

    public function submitFromMapel(User $actor, Pengampu $assignment, Siswa $student, string $content, bool $reviewedLegacy): Deskripsi
    {
        return $this->saveMapel($actor, $assignment, $student, $content, true, $reviewedLegacy);
    }

    public function reviewAsHomeroom(
        User $actor,
        Pengampu $assignment,
        Siswa $student,
        string $content,
        string $action,
        ?string $revisionNote = null,
    ): Deskripsi {
        return DB::transaction(function () use ($actor, $assignment, $student, $content, $action, $revisionNote): Deskripsi {
            $lockedAssignment = Pengampu::query()->lockForUpdate()->findOrFail($assignment->id);
            $lockedStudent = Siswa::query()->lockForUpdate()->findOrFail($student->id);
            $this->authorizeCurrentHomeroom($actor, $lockedAssignment, $lockedStudent);

            $description = Deskripsi::query()
                ->where('siswa_id', $lockedStudent->id)
                ->where('pengampu_id', $lockedAssignment->id)
                ->lockForUpdate()
                ->firstOrFail();
            $summary = $this->waliKelasService->subjectSummary($lockedAssignment, $lockedStudent);
            $previousStatus = $description->status;
            $description->fill([
                'deskripsi_akhir' => $content,
                'rekomendasi' => $summary['suggestion'],
                'ditinjau_oleh' => $actor->id,
                'ditinjau_pada' => now(),
            ]);

            if ($action === 'kembalikan') {
                if ($previousStatus !== Deskripsi::STATUS_MENUNGGU_TINJAUAN) {
                    throw ValidationException::withMessages(['aksi' => 'Hanya deskripsi yang menunggu tinjauan yang dapat dikembalikan.']);
                }

                $description->fill([
                    'status' => Deskripsi::STATUS_PERLU_REVISI,
                    'catatan_revisi' => $revisionNote,
                    'dikembalikan_oleh' => $actor->id,
                    'dikembalikan_pada' => now(),
                    'validasi_fingerprint' => null,
                ]);
            } elseif ($action === 'koreksi') {
                if ($previousStatus !== Deskripsi::STATUS_MENUNGGU_TINJAUAN) {
                    throw ValidationException::withMessages(['aksi' => 'Koreksi hanya dapat disimpan saat deskripsi menunggu tinjauan.']);
                }

                if (! $summary['descriptionSourceIsCurrent']) {
                    throw ValidationException::withMessages(['aksi' => 'Sumber akademik berubah. Guru Mapel perlu mengirim ulang deskripsi sebelum koreksi ditinjau.']);
                }
            } elseif ($action === 'validasi') {
                $isStaleValidatedDescription = $previousStatus === Deskripsi::STATUS_TERVALIDASI
                    && ! $summary['descriptionIsCurrent'];
                $isSubmittedDescription = $previousStatus === Deskripsi::STATUS_MENUNGGU_TINJAUAN
                    && $summary['descriptionSourceIsCurrent'];

                if (! $isStaleValidatedDescription && ! $isSubmittedDescription) {
                    throw ValidationException::withMessages(['aksi' => 'Deskripsi harus dikirim ulang oleh Guru Mapel sebelum dapat divalidasi.']);
                }

                if (! $summary['isComplete']) {
                    throw ValidationException::withMessages(['aksi' => 'Lengkapi seluruh nilai mata pelajaran sebelum memvalidasi deskripsi.']);
                }

                $description->fill([
                    'status' => Deskripsi::STATUS_TERVALIDASI,
                    'catatan_revisi' => null,
                    'divalidasi_oleh' => $actor->id,
                    'divalidasi_pada' => now(),
                    'validasi_fingerprint' => $summary['academicFingerprint'],
                    'fingerprint_akademik' => $summary['academicFingerprint'],
                ]);
            } else {
                throw ValidationException::withMessages(['aksi' => 'Tindakan tinjauan tidak valid.']);
            }

            $description->save();
            $this->recordHistory($description, $actor, $action, $previousStatus, $description->status, $revisionNote);

            return $description->refresh();
        });
    }

    private function saveMapel(
        User $actor,
        Pengampu $assignment,
        Siswa $student,
        string $content,
        bool $submit,
        bool $reviewedLegacy,
    ): Deskripsi {
        return DB::transaction(function () use ($actor, $assignment, $student, $content, $submit, $reviewedLegacy): Deskripsi {
            $lockedAssignment = Pengampu::query()->lockForUpdate()->findOrFail($assignment->id);
            $lockedStudent = Siswa::query()->lockForUpdate()->findOrFail($student->id);
            Gate::forUser($actor)->authorize('view', $lockedAssignment);

            $assessmentRows = $lockedAssignment->penilaian()->orderBy('id')->get();
            $roster = $this->assessmentRosterService->analysisRoster(
                $actor,
                $lockedAssignment,
                new EloquentCollection($assessmentRows->all()),
            );

            if (! $roster['students']->contains(fn (Siswa $eligibleStudent): bool => $eligibleStudent->is($lockedStudent))) {
                throw new AuthorizationException;
            }

            $summary = $this->waliKelasService->subjectSummary($lockedAssignment, $lockedStudent);
            $description = Deskripsi::query()
                ->where('siswa_id', $lockedStudent->id)
                ->where('pengampu_id', $lockedAssignment->id)
                ->lockForUpdate()
                ->first();
            $previousStatus = $description?->status;
            $canEdit = $description === null
                || in_array($description->status, [Deskripsi::STATUS_DRAF, Deskripsi::STATUS_PERLU_REVISI], true)
                || ($description->status === Deskripsi::STATUS_TERVALIDASI && ! $summary['descriptionIsCurrent']);

            if (! $canEdit) {
                throw ValidationException::withMessages(['deskripsi_akhir' => 'Deskripsi yang sudah dikirim atau tervalidasi belum dapat diedit. Tunggu permintaan revisi atau perubahan sumber akademik.']);
            }

            if ($submit && $summary['legacyDescriptions']->isNotEmpty() && ! $reviewedLegacy) {
                throw ValidationException::withMessages(['legacy_diperiksa' => 'Tinjau seluruh deskripsi lama yang ditampilkan sebelum mengirim deskripsi baru.']);
            }

            $legacyIds = $summary['legacyDescriptions']->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $description ??= new Deskripsi([
                'siswa_id' => $lockedStudent->id,
                'pengampu_id' => $lockedAssignment->id,
                'dibuat_oleh' => $actor->id,
            ]);
            $description->fill([
                'deskripsi_akhir' => $content,
                'rekomendasi' => $summary['suggestion'],
                'status' => $submit ? Deskripsi::STATUS_MENUNGGU_TINJAUAN : Deskripsi::STATUS_DRAF,
                'fingerprint_akademik' => $submit ? $summary['academicFingerprint'] : null,
                'validasi_fingerprint' => null,
                'legacy_source_ids' => $legacyIds === [] ? $description->legacy_source_ids : $legacyIds,
                'legacy_diperiksa_oleh' => $legacyIds !== [] && $reviewedLegacy ? $actor->id : $description->legacy_diperiksa_oleh,
                'legacy_diperiksa_pada' => $legacyIds !== [] && $reviewedLegacy ? now() : $description->legacy_diperiksa_pada,
                'dikirim_oleh' => $submit ? $actor->id : $description->dikirim_oleh,
                'dikirim_pada' => $submit ? now() : $description->dikirim_pada,
                'dikembalikan_oleh' => null,
                'dikembalikan_pada' => null,
                'catatan_revisi' => null,
                'divalidasi_oleh' => null,
                'divalidasi_pada' => null,
            ]);
            $description->save();
            $this->recordHistory($description, $actor, $submit ? 'dikirim' : 'simpan_draf', $previousStatus, $description->status);

            return $description->refresh();
        });
    }

    private function authorizeCurrentHomeroom(User $actor, Pengampu $assignment, Siswa $student): void
    {
        $class = Kelas::query()->lockForUpdate()->find($assignment->kelas_id);
        $activePeriods = TahunAjaran::query()->where('aktif', true)->lockForUpdate()->get();

        if (
            $class === null
            || (int) $student->kelas_id !== (int) $assignment->kelas_id
            || $activePeriods->count() !== 1
            || (int) $activePeriods->first()->id !== (int) $assignment->tahun_ajaran_id
            || ! $this->homeroomAuthorization->forCurrentPeriodReportStudentManagement($actor, $class, $student)->canManage
        ) {
            throw new AuthorizationException;
        }
    }

    private function recordHistory(
        Deskripsi $description,
        User $actor,
        string $action,
        ?string $previousStatus,
        string $nextStatus,
        ?string $note = null,
    ): void {
        DeskripsiStatusHistory::query()->create([
            'deskripsi_id' => $description->id,
            'aktor_id' => $actor->id,
            'aksi' => $action,
            'status_sebelum' => $previousStatus,
            'status_sesudah' => $nextStatus,
            'catatan' => $note,
        ]);
    }
}
