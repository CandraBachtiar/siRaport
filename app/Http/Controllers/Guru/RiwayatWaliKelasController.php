<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Models\DataRaporSiswa;
use App\Models\EkstrakurikulerSiswa;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Penilaian;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\RiwayatWaliKelas;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Services\HomeroomAuthorizationService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class RiwayatWaliKelasController extends Controller
{
    public function __construct(private HomeroomAuthorizationService $authorization) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'tahun_ajaran_id' => ['nullable', 'integer', 'min:1'],
            'kelas_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:semua,aktif,historis,mendatang,tidak_terverifikasi'],
        ]);
        $teacher = $request->user()->guru()->firstOrFail();
        $assignments = RiwayatWaliKelas::query()
            ->where('guru_id', $teacher->id)
            ->with(['kelas:id,nama,tingkat', 'tahunAjaran:id,tahun,semester,aktif,mulai_pada,berakhir_pada'])
            ->orderByDesc('mulai_pada')
            ->orderByDesc('id')
            ->get();
        abort_unless($assignments->isNotEmpty(), 403);

        $relatedAssignments = $this->relatedAssignments($assignments);
        $rows = $assignments->map(fn (RiwayatWaliKelas $assignment): array => [
            'assignment' => $assignment,
            'status' => $this->status($request, $assignment, $relatedAssignments),
            'effectiveEnd' => $assignment->tahunAjaran?->berakhir_pada === null
                ? $assignment->berakhir_pada
                : Carbon::parse(min(
                    $assignment->berakhir_pada?->toDateString() ?? $assignment->tahunAjaran->berakhir_pada->toDateString(),
                    $assignment->tahunAjaran->berakhir_pada->toDateString(),
                )),
        ]);

        if (! empty($filters['tahun_ajaran_id'])) {
            $rows = $rows->where('assignment.tahun_ajaran_id', (int) $filters['tahun_ajaran_id']);
        }

        if (! empty($filters['kelas_id'])) {
            $rows = $rows->where('assignment.kelas_id', (int) $filters['kelas_id']);
        }

        if (($filters['status'] ?? 'semua') !== 'semua') {
            $rows = $rows->where('status.key', $filters['status']);
        }

        return view('guru.wali.riwayat.index', [
            ...$this->workspaceData($teacher, $request),
            'rows' => $rows->values(),
            'classes' => $assignments->pluck('kelas')->filter()->unique('id')->sortBy('nama')->values(),
            'periods' => $assignments->pluck('tahunAjaran')->filter()->unique('id')->sortByDesc('id')->values(),
            'filters' => [
                'kelas_id' => (int) ($filters['kelas_id'] ?? 0),
                'tahun_ajaran_id' => (int) ($filters['tahun_ajaran_id'] ?? 0),
                'status' => $filters['status'] ?? 'semua',
            ],
        ]);
    }

    public function show(Request $request, RiwayatWaliKelas $riwayatWaliKelas): View
    {
        [$teacher, $class, $period] = $this->ownedContext($request, $riwayatWaliKelas);
        $status = $this->status($request, $riwayatWaliKelas, $this->relatedAssignments(collect([$riwayatWaliKelas])));

        return view('guru.wali.riwayat.show', [
            ...$this->workspaceData($teacher, $request),
            'assignment' => $riwayatWaliKelas,
            'class' => $class,
            'period' => $period,
            'status' => $status,
            'students' => $this->authorizedStudents($request, $riwayatWaliKelas, $class, $period),
            'accessUnavailable' => $status['key'] === 'tidak_terverifikasi'
                || $period->mulai_pada === null
                || $period->berakhir_pada === null,
        ]);
    }

    public function student(Request $request, RiwayatWaliKelas $riwayatWaliKelas, Siswa $siswa): View
    {
        [$teacher, $class, $period] = $this->ownedContext($request, $riwayatWaliKelas);
        abort_unless($this->authorizedPlacement($request, $riwayatWaliKelas, $class, $period, $siswa) !== null, 404);

        $aggregateDecision = $this->authorization->forStudentForWholePeriod($request->user(), $class, $siswa, $period);

        return view('guru.wali.riwayat.student', [
            ...$this->workspaceData($teacher, $request),
            'assignment' => $riwayatWaliKelas,
            'class' => $class,
            'period' => $period,
            'student' => $siswa,
            'assessments' => $this->authorizedAssessments($request, $riwayatWaliKelas, $class, $period, $siswa),
            'canPreview' => $aggregateDecision->canRead,
        ]);
    }

    public function preview(Request $request, RiwayatWaliKelas $riwayatWaliKelas, Siswa $siswa): View
    {
        [$teacher, $class, $period] = $this->ownedContext($request, $riwayatWaliKelas);
        abort_unless($this->authorizedPlacement($request, $riwayatWaliKelas, $class, $period, $siswa) !== null, 404);

        abort_unless(
            $this->authorization->forStudentForWholePeriod($request->user(), $class, $siswa, $period)->canRead,
            404,
        );

        return view('guru.wali.riwayat.preview', [
            ...$this->workspaceData($teacher, $request),
            'assignment' => $riwayatWaliKelas,
            'class' => $class,
            'period' => $period,
            'student' => $siswa,
            'record' => DataRaporSiswa::query()
                ->where('siswa_id', $siswa->id)
                ->where('tahun_ajaran_id', $period->id)
                ->first(),
            'activities' => EkstrakurikulerSiswa::query()
                ->where('siswa_id', $siswa->id)
                ->where('tahun_ajaran_id', $period->id)
                ->orderBy('nama_kegiatan')
                ->get(),
            'assessments' => $this->authorizedAssessments($request, $riwayatWaliKelas, $class, $period, $siswa),
        ]);
    }

    /** @return array<string, mixed> */
    private function workspaceData(Guru $teacher, Request $request): array
    {
        $currentClasses = $this->authorization->classesForCurrentManagement($request->user());

        return [
            'guru' => $teacher,
            'user' => $request->user(),
            'workspace' => 'wali',
            'canAccessMapel' => $teacher->pengampu()->exists(),
            'canAccessWaliKelas' => $currentClasses->isNotEmpty(),
            'canAccessWaliReportRoutes' => $currentClasses->isNotEmpty(),
            'canAccessWaliHistory' => true,
        ];
    }

    /** @return array{0: Guru, 1: Kelas, 2: TahunAjaran} */
    private function ownedContext(Request $request, RiwayatWaliKelas $assignment): array
    {
        $teacher = $request->user()->guru()->firstOrFail();
        abort_unless((int) $assignment->guru_id === (int) $teacher->id, 404);

        $assignment->loadMissing(['kelas', 'tahunAjaran']);
        abort_if($assignment->kelas === null || $assignment->tahunAjaran === null, 404);

        return [$teacher, $assignment->kelas, $assignment->tahunAjaran];
    }

    /** @param iterable<int, RiwayatWaliKelas> $assignments
     * @return EloquentCollection<int, RiwayatWaliKelas>
     */
    private function relatedAssignments(iterable $assignments): EloquentCollection
    {
        $assignments = collect($assignments);

        if ($assignments->isEmpty()) {
            return new EloquentCollection;
        }

        return RiwayatWaliKelas::query()
            ->whereIn('kelas_id', $assignments->pluck('kelas_id')->unique())
            ->whereIn('tahun_ajaran_id', $assignments->pluck('tahun_ajaran_id')->unique())
            ->with(['kelas:id,nama,tingkat', 'tahunAjaran:id,tahun,semester,aktif,mulai_pada,berakhir_pada'])
            ->orderBy('kelas_id')
            ->orderBy('tahun_ajaran_id')
            ->orderBy('id')
            ->get();
    }

    /** @param EloquentCollection<int, RiwayatWaliKelas> $relatedAssignments
     * @return array{key: string, label: string}
     */
    private function status(Request $request, RiwayatWaliKelas $assignment, EloquentCollection $relatedAssignments): array
    {
        $period = $assignment->tahunAjaran;

        if ($period === null || $period->mulai_pada === null || $period->berakhir_pada === null
            || $period->berakhir_pada->lessThan($period->mulai_pada)) {
            return ['key' => 'tidak_terverifikasi', 'label' => 'Tidak dapat diverifikasi'];
        }

        $start = max($assignment->mulai_pada->toDateString(), $period->mulai_pada->toDateString());
        $end = min(
            $assignment->berakhir_pada?->toDateString() ?? $period->berakhir_pada->toDateString(),
            $period->berakhir_pada->toDateString(),
        );

        if ($start > $end || $this->hasAssignmentConflict($assignment, $relatedAssignments, $start, $end)) {
            return ['key' => 'tidak_terverifikasi', 'label' => 'Tidak dapat diverifikasi'];
        }

        if ($start > today()->toDateString()) {
            return ['key' => 'mendatang', 'label' => 'Belum berlaku'];
        }

        if ($start <= today()->toDateString() && $end >= today()->toDateString() && $period->aktif) {
            $current = $this->authorization->forCurrentClass($request->user(), $assignment->kelas);

            if ($current->canManage && (int) $current->assignment?->id === (int) $assignment->id) {
                return ['key' => 'aktif', 'label' => 'Aktif'];
            }
        }

        return ['key' => 'historis', 'label' => 'Historis'];
    }

    /** @param EloquentCollection<int, RiwayatWaliKelas> $assignments */
    private function hasAssignmentConflict(
        RiwayatWaliKelas $assignment,
        EloquentCollection $assignments,
        string $start,
        string $end,
    ): bool {
        return $assignments->contains(function (RiwayatWaliKelas $other) use ($assignment, $start, $end): bool {
            if (
                (int) $other->id === (int) $assignment->id
                || (int) $other->kelas_id !== (int) $assignment->kelas_id
                || (int) $other->tahun_ajaran_id !== (int) $assignment->tahun_ajaran_id
                || $other->tahunAjaran?->mulai_pada === null
                || $other->tahunAjaran?->berakhir_pada === null
            ) {
                return false;
            }

            $otherStart = max($other->mulai_pada->toDateString(), $other->tahunAjaran->mulai_pada->toDateString());
            $otherEnd = min(
                $other->berakhir_pada?->toDateString() ?? $other->tahunAjaran->berakhir_pada->toDateString(),
                $other->tahunAjaran->berakhir_pada->toDateString(),
            );

            return $otherStart <= $end && $otherEnd >= $start;
        });
    }

    /** @return EloquentCollection<int, Siswa> */
    private function authorizedStudents(
        Request $request,
        RiwayatWaliKelas $assignment,
        Kelas $class,
        TahunAjaran $period,
    ): EloquentCollection {
        $range = $this->effectiveRange($assignment, $period);

        if ($range === null || $range['start'] > today()->toDateString()) {
            return new EloquentCollection;
        }

        $end = min($range['end'], today()->toDateString());
        $placements = RiwayatPenempatanSiswa::query()
            ->where('kelas_id', $class->id)
            ->where('tahun_ajaran_id', $period->id)
            ->whereDate('mulai_pada', '<=', $end)
            ->where(fn ($query) => $query->whereNull('berakhir_pada')->orWhereDate('berakhir_pada', '>=', $range['start']))
            ->with('siswa:id,nama,nis,nisn,kelas_id')
            ->orderBy('siswa_id')
            ->orderBy('mulai_pada')
            ->orderBy('id')
            ->get();
        $students = new EloquentCollection;

        foreach ($placements as $placement) {
            $start = max($range['start'], $placement->mulai_pada->toDateString());
            $endDate = min($end, $placement->berakhir_pada?->toDateString() ?? $end);

            if ($start > $endDate || $placement->siswa === null || $students->contains('id', $placement->siswa_id)) {
                continue;
            }

            $decision = $this->authorization->forStudentOnDate(
                $request->user(),
                $class,
                $placement->siswa,
                $period,
                Carbon::parse($start),
            );

            if ($decision->canRead) {
                $students->push($placement->siswa);
            }
        }

        return $students->sortBy('nama')->values();
    }

    private function authorizedPlacement(
        Request $request,
        RiwayatWaliKelas $assignment,
        Kelas $class,
        TahunAjaran $period,
        Siswa $student,
    ): ?RiwayatPenempatanSiswa {
        $range = $this->effectiveRange($assignment, $period);

        if ($range === null || $range['start'] > today()->toDateString()) {
            return null;
        }

        $placements = RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $student->id)
            ->where('kelas_id', $class->id)
            ->where('tahun_ajaran_id', $period->id)
            ->whereDate('mulai_pada', '<=', min($range['end'], today()->toDateString()))
            ->where(fn ($query) => $query->whereNull('berakhir_pada')->orWhereDate('berakhir_pada', '>=', $range['start']))
            ->orderBy('mulai_pada')
            ->orderBy('id')
            ->get();

        foreach ($placements as $placement) {
            $start = max($range['start'], $placement->mulai_pada->toDateString());
            $end = min($range['end'], $placement->berakhir_pada?->toDateString() ?? $range['end']);

            if ($start > $end || $start > today()->toDateString()) {
                continue;
            }

            $decision = $this->authorization->forStudentOnDate(
                $request->user(),
                $class,
                $student,
                $period,
                Carbon::parse($start),
            );

            if ($decision->canRead) {
                return $placement;
            }
        }

        return null;
    }

    /** @return Collection<int, Penilaian> */
    private function authorizedAssessments(
        Request $request,
        RiwayatWaliKelas $assignment,
        Kelas $class,
        TahunAjaran $period,
        Siswa $student,
    ): Collection {
        $range = $this->effectiveRange($assignment, $period);

        if ($range === null || $range['start'] > today()->toDateString()) {
            return collect();
        }

        $assessments = Penilaian::query()
            ->whereHas('pengampu', fn ($query) => $query
                ->where('kelas_id', $class->id)
                ->where('tahun_ajaran_id', $period->id))
            ->whereDate('tanggal', '>=', $range['start'])
            ->whereDate('tanggal', '<=', $range['end'])
            ->with([
                'pengampu.mataPelajaran:id,nama',
                'nilai' => fn ($query) => $query->where('siswa_id', $student->id)->with('deskripsi'),
            ])
            ->orderBy('tanggal')
            ->orderBy('urutan')
            ->orderBy('id')
            ->get();

        return $assessments->filter(fn (Penilaian $assessment): bool => $this->authorization
            ->forStudentOnDate($request->user(), $class, $student, $period, $assessment->tanggal)
            ->canRead)->values();
    }

    /** @return array{start: string, end: string}|null */
    private function effectiveRange(RiwayatWaliKelas $assignment, TahunAjaran $period): ?array
    {
        if ($period->mulai_pada === null || $period->berakhir_pada === null
            || $period->berakhir_pada->lessThan($period->mulai_pada)) {
            return null;
        }

        $start = max($assignment->mulai_pada->toDateString(), $period->mulai_pada->toDateString());
        $end = min(
            $assignment->berakhir_pada?->toDateString() ?? $period->berakhir_pada->toDateString(),
            $period->berakhir_pada->toDateString(),
        );

        return $start <= $end ? ['start' => $start, 'end' => $end] : null;
    }
}
