<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTahunAjaranRequest;
use App\Http\Requests\UpdateTahunAjaranRequest;
use App\Models\Kelas;
use App\Models\RiwayatWaliKelas;
use App\Models\TahunAjaran;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TahunAjaranController extends Controller
{
    public function index(Request $request): View
    {
        $tahunAjaran = TahunAjaran::query()
            ->orderByDesc('aktif')
            ->orderByDesc('tahun')
            ->orderBy('semester')
            ->orderBy('id')
            ->paginate(10);

        return view('admin.tahun-ajaran.index', [
            'admin' => $request->user(),
            'tahunAjaran' => $tahunAjaran,
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.tahun-ajaran.create', ['admin' => $request->user()]);
    }

    public function store(StoreTahunAjaranRequest $request): RedirectResponse
    {
        $data = [...$request->validated(), 'aktif' => $request->boolean('aktif')];

        DB::transaction(function () use ($data): void {
            if ($data['aktif'] ?? false) {
                $classes = $this->lockAllClasses();
                $years = $this->lockTahunAjaranRows();
                $assignments = $this->lockAllHomeroomAssignments();
                $previousActivePeriodIds = $years->where('aktif', true)->modelKeys();
                TahunAjaran::query()->where('aktif', true)->update(['aktif' => false]);

                $newPeriod = TahunAjaran::query()->create($data);
                $this->synchronizeClassHomeroomTeachers(
                    $classes,
                    $assignments,
                    $previousActivePeriodIds,
                    $newPeriod->id,
                );

                return;
            }

            TahunAjaran::create($data);
        });

        return redirect()->route('admin.tahun-ajaran.index')->with('success', 'Data tahun ajaran berhasil ditambahkan.');
    }

    public function edit(Request $request, TahunAjaran $tahunAjaran): View
    {
        return view('admin.tahun-ajaran.edit', [
            'admin' => $request->user(),
            'tahunAjaran' => $tahunAjaran,
        ]);
    }

    public function update(UpdateTahunAjaranRequest $request, TahunAjaran $tahunAjaran): RedirectResponse
    {
        $data = [...$request->validated(), 'aktif' => $request->boolean('aktif')];

        DB::transaction(function () use ($data, $tahunAjaran): void {
            $classes = $this->lockAllClasses();
            $years = $this->lockTahunAjaranRows();
            $previousActivePeriodIds = $years->where('aktif', true)->modelKeys();

            $lockedTahunAjaran = $years->firstWhere('id', $tahunAjaran->getKey());

            if ($lockedTahunAjaran === null) {
                abort(404);
            }

            $synchronizeMaster = $lockedTahunAjaran->aktif || ($data['aktif'] ?? false);
            $assignments = $synchronizeMaster ? $this->lockAllHomeroomAssignments() : null;

            if (
                array_key_exists('mulai_pada', $data)
                && array_key_exists('berakhir_pada', $data)
                && $data['mulai_pada'] !== null
                && $data['berakhir_pada'] !== null
            ) {
                $this->ensurePeriodContainsExistingHistory(
                    $lockedTahunAjaran,
                    $data['mulai_pada'],
                    $data['berakhir_pada'],
                );
            }

            if ($data['aktif'] ?? false) {
                TahunAjaran::query()
                    ->where('aktif', true)
                    ->whereKeyNot($lockedTahunAjaran->getKey())
                    ->update(['aktif' => false]);
            }

            $lockedTahunAjaran->update($data);

            if ($synchronizeMaster) {
                $activePeriodId = TahunAjaran::query()
                    ->where('aktif', true)
                    ->orderBy('id')
                    ->value('id');

                $this->synchronizeClassHomeroomTeachers(
                    $classes,
                    $assignments ?? new EloquentCollection,
                    $previousActivePeriodIds,
                    $activePeriodId === null ? null : (int) $activePeriodId,
                );
            }
        });

        return redirect()->route('admin.tahun-ajaran.index')->with('success', 'Data tahun ajaran berhasil diperbarui.');
    }

    /** @return EloquentCollection<int, Kelas> */
    private function lockAllClasses(): EloquentCollection
    {
        return Kelas::query()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @return EloquentCollection<int, TahunAjaran> */
    private function lockTahunAjaranRows(): EloquentCollection
    {
        return TahunAjaran::query()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @return EloquentCollection<int, RiwayatWaliKelas> */
    private function lockAllHomeroomAssignments(): EloquentCollection
    {
        return RiwayatWaliKelas::query()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  EloquentCollection<int, Kelas>  $classes
     * @param  EloquentCollection<int, RiwayatWaliKelas>  $assignments
     * @param  array<int, int>  $previousPeriodIds
     */
    private function synchronizeClassHomeroomTeachers(
        EloquentCollection $classes,
        EloquentCollection $assignments,
        array $previousPeriodIds,
        ?int $activePeriodId,
    ): void {
        $assignments->load('tahunAjaran');
        $previousTeacherIds = [];

        foreach ($assignments as $assignment) {
            if (in_array((int) $assignment->tahun_ajaran_id, $previousPeriodIds, true)) {
                $previousTeacherIds[$assignment->kelas_id][] = (int) $assignment->guru_id;
            }
        }

        $activeTeacherIds = $activePeriodId === null
            ? []
            : $this->currentTeacherIdsForPeriods($assignments, [$activePeriodId]);

        foreach ($classes as $class) {
            $currentTeacherId = $activeTeacherIds[$class->id] ?? null;

            if ($currentTeacherId !== null) {
                if ((int) $class->wali_kelas_id !== $currentTeacherId) {
                    $class->update(['wali_kelas_id' => $currentTeacherId]);
                }

                continue;
            }

            $previousTeacherIdsForClass = $previousTeacherIds[$class->id] ?? [];

            if (in_array((int) $class->wali_kelas_id, $previousTeacherIdsForClass, true)) {
                $class->update(['wali_kelas_id' => null]);
            }
        }
    }

    /**
     * @param  EloquentCollection<int, RiwayatWaliKelas>  $assignments
     * @param  array<int, int>  $periodIds
     * @return array<int, int>
     */
    private function currentTeacherIdsForPeriods(EloquentCollection $assignments, array $periodIds): array
    {
        $currentAssignments = $assignments
            ->filter(fn (RiwayatWaliKelas $assignment): bool => in_array((int) $assignment->tahun_ajaran_id, $periodIds, true)
                && $assignment->covers(
                    today()->toDateString(),
                    $assignment->tahunAjaran->berakhir_pada?->toDateString(),
                )
            )
            ->sort(fn (RiwayatWaliKelas $first, RiwayatWaliKelas $second): int => $second->mulai_pada->getTimestamp() <=> $first->mulai_pada->getTimestamp()
                ?: $second->id <=> $first->id
            );
        $teacherIds = [];

        foreach ($currentAssignments as $assignment) {
            $teacherIds[$assignment->kelas_id] ??= (int) $assignment->guru_id;
        }

        return $teacherIds;
    }

    private function ensurePeriodContainsExistingHistory(
        TahunAjaran $tahunAjaran,
        string $startDate,
        string $endDate,
    ): void {
        $assignments = $tahunAjaran->riwayatWaliKelas()->lockForUpdate()->get();

        foreach ($assignments as $assignment) {
            if (
                $assignment->mulai_pada->toDateString() < $startDate
                || $assignment->mulai_pada->toDateString() > $endDate
                || ($assignment->berakhir_pada !== null && $assignment->berakhir_pada->toDateString() > $endDate)
            ) {
                throw ValidationException::withMessages([
                    'mulai_pada' => 'Tanggal periode baru akan mengeluarkan riwayat wali kelas yang sudah tercatat. Sesuaikan tanggal berdasarkan bukti resmi atau koreksi riwayat secara terpisah.',
                ]);
            }
        }

        $placements = $tahunAjaran->riwayatPenempatanSiswa()->lockForUpdate()->get();

        foreach ($placements as $placement) {
            if (
                $placement->mulai_pada->toDateString() < $startDate
                || $placement->mulai_pada->toDateString() > $endDate
                || ($placement->berakhir_pada !== null && $placement->berakhir_pada->toDateString() > $endDate)
            ) {
                throw ValidationException::withMessages([
                    'mulai_pada' => 'Tanggal periode baru akan mengeluarkan riwayat penempatan siswa yang sudah tercatat. Sesuaikan tanggal berdasarkan bukti resmi.',
                ]);
            }
        }
    }

    public function destroy(TahunAjaran $tahunAjaran): RedirectResponse
    {
        $result = DB::transaction(function () use ($tahunAjaran): string {
            $lockedTahunAjaran = TahunAjaran::query()->lockForUpdate()->findOrFail($tahunAjaran->getKey());

            if ($lockedTahunAjaran->aktif) {
                return 'aktif';
            }

            $isInUse = DB::table('pengampu')->where('tahun_ajaran_id', $lockedTahunAjaran->getKey())->exists();

            if ($isInUse) {
                return 'digunakan';
            }

            if (DB::table('riwayat_penempatan_siswa')->where('tahun_ajaran_id', $lockedTahunAjaran->getKey())->exists()) {
                return 'riwayat';
            }

            if (DB::table('riwayat_wali_kelas')->where('tahun_ajaran_id', $lockedTahunAjaran->getKey())->exists()) {
                return 'riwayat_wali';
            }

            $lockedTahunAjaran->delete();

            return 'deleted';
        });

        if ($result === 'aktif') {
            return redirect()->route('admin.tahun-ajaran.index')->with('error', 'Tahun ajaran aktif tidak dapat dihapus.');
        }

        if ($result === 'digunakan') {
            return redirect()->route('admin.tahun-ajaran.index')->with('error', 'Tahun ajaran tidak dapat dihapus karena masih digunakan pada data lain.');
        }

        if ($result === 'riwayat') {
            return redirect()->route('admin.tahun-ajaran.index')->with('error', 'Tahun ajaran tidak dapat dihapus karena tercatat dalam riwayat penempatan siswa.');
        }

        if ($result === 'riwayat_wali') {
            return redirect()->route('admin.tahun-ajaran.index')->with('error', 'Tahun ajaran tidak dapat dihapus karena tercatat dalam riwayat wali kelas.');
        }

        return redirect()->route('admin.tahun-ajaran.index')->with('success', 'Data tahun ajaran berhasil dihapus.');
    }
}
