<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveDataRaporSiswaRequest;
use App\Models\DataRaporSiswa;
use App\Models\EkstrakurikulerSiswa;
use App\Models\Kelas;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\RiwayatWaliKelas;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Services\GuruDashboardService;
use App\Services\HomeroomAuthorizationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RaporSiswaController extends Controller
{
    public function __construct(
        private HomeroomAuthorizationService $homeroomAuthorization,
        private GuruDashboardService $dashboardService,
    ) {}

    public function edit(Request $request, Siswa $siswa): View
    {
        $years = TahunAjaran::query()
            ->whereHas(
                'pengampu',
                fn ($query) => $query->where('kelas_id', $siswa->kelas_id)
            )
            ->orderByDesc('id')
            ->get();

        $year = $years->firstWhere('id', $request->integer('tahun_ajaran_id'))
            ?? $years->firstWhere('aktif', true)
            ?? $years->first();

        abort_if($year === null, 404);
        $canManageReport = $this->canManageCurrentPeriodReport($request, $siswa, $year);
        $canManagePromotion = $this->canManagePromotionDecision($request, $siswa, $year);

        abort_unless($canManageReport || $canManagePromotion, 403);

        $promotionOnly = ! $canManageReport && $canManagePromotion;

        $record = DataRaporSiswa::query()
            ->where('siswa_id', $siswa->id)
            ->where('tahun_ajaran_id', $year->id)
            ->when($promotionOnly, fn ($query) => $query->select([
                'id', 'siswa_id', 'tahun_ajaran_id', 'keputusan_kenaikan', 'keputusan_oleh',
            ]))
            ->first();

        $teacher = $request->user()->guru()->firstOrFail();

        return view('guru.wali.rapor.data', [
            ...$this->dashboardService->capabilities($teacher),
            'guru' => $teacher,
            'user' => $request->user(),
            'student' => $siswa,
            'years' => $years,
            'year' => $year,
            'record' => $record,

            'activities' => $promotionOnly ? collect() : EkstrakurikulerSiswa::query()
                ->where('siswa_id', $siswa->id)
                ->where('tahun_ajaran_id', $year->id)
                ->get(),

            'promotionLocked' => $this->promotionLocked($siswa, $year),
            'promotionOnly' => $promotionOnly,
        ]);
    }

    public function update(
        SaveDataRaporSiswaRequest $request,
        Siswa $siswa
    ): RedirectResponse {
        $data = $request->validated();

        $year = TahunAjaran::query()
            ->findOrFail($data['tahun_ajaran_id']);

        $hasExtracurricularInput = array_key_exists(
            'ekstrakurikuler',
            $data
        );

        $activities = collect($data['ekstrakurikuler'] ?? [])
            ->map(fn (array $activity): array => [
                'nama_kegiatan' => trim(
                    (string) ($activity['nama_kegiatan'] ?? '')
                ),

                'keterangan' => filled($activity['keterangan'] ?? null)
                    ? trim($activity['keterangan'])
                    : null,
            ])
            ->filter(
                fn (array $activity): bool => $activity['nama_kegiatan'] !== ''
            )
            ->values();

        DB::transaction(function () use (
            $request,
            $data,
            $siswa,
            $year,
            $hasExtracurricularInput,
            $activities
        ): void {
            $student = Siswa::query()
                ->lockForUpdate()
                ->findOrFail($siswa->id);

            $lockedClass = Kelas::query()
                ->lockForUpdate()
                ->find($student->kelas_id);

            abort_unless($lockedClass !== null, 403);
            $student->setRelation('kelas', $lockedClass);

            RiwayatWaliKelas::query()
                ->where('kelas_id', $lockedClass->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $reportFields = [
                'sakit', 'izin', 'tanpa_keterangan', 'catatan_wali_kelas',
                'kokurikuler', 'ekstrakurikuler',
            ];
            $hasReportInput = array_intersect(array_keys($data), $reportFields) !== [];
            $hasPromotionInput = array_key_exists('keputusan_kenaikan', $data);

            if ($hasReportInput) {
                $this->authorizeCurrentPeriodStudent($request, $student, $year);
                abort_unless(
                    $year->pengampu()->where('kelas_id', $student->kelas_id)->exists(),
                    404
                );
            }

            if ($hasPromotionInput) {
                abort_unless($this->canManagePromotionDecision($request, $student, $year), 403);
            }

            abort_unless($hasReportInput || $hasPromotionInput, 403);

            $record = DataRaporSiswa::query()
                ->where('siswa_id', $student->id)
                ->where('tahun_ajaran_id', $year->id)
                ->lockForUpdate()
                ->first();

            $reportData = collect($data)->only([
                'sakit',
                'izin',
                'tanpa_keterangan',
                'catatan_wali_kelas',
                'kokurikuler',
            ])->all();

            if (array_key_exists('keputusan_kenaikan', $data)) {
                $decision = $data['keputusan_kenaikan'];

                if ($year->semester !== 'Genap') {
                    throw ValidationException::withMessages([
                        'keputusan_kenaikan' => 'Keputusan kenaikan kelas hanya dapat dicatat pada semester genap.',
                    ]);
                }

                if ($decision !== $record?->keputusan_kenaikan) {
                    if ($this->promotionLocked($student, $year)) {
                        throw ValidationException::withMessages([
                            'keputusan_kenaikan' => 'Keputusan kenaikan kelas tidak dapat diubah karena periode atau riwayat penempatan siswa tidak memenuhi ketentuan.',
                        ]);
                    }

                    $reportData['keputusan_kenaikan'] = $decision;

                    $reportData['keputusan_oleh'] = $decision !== null
                        ? $request->user()->id
                        : null;
                }
            }

            DataRaporSiswa::query()->updateOrCreate(
                [
                    'siswa_id' => $student->id,
                    'tahun_ajaran_id' => $year->id,
                ],
                $reportData
            );

            if (! $hasExtracurricularInput) {
                return;
            }

            EkstrakurikulerSiswa::query()
                ->where('siswa_id', $student->id)
                ->where('tahun_ajaran_id', $year->id)
                ->delete();

            foreach ($activities as $activity) {
                EkstrakurikulerSiswa::query()->create([
                    'siswa_id' => $student->id,
                    'tahun_ajaran_id' => $year->id,
                    ...$activity,
                ]);
            }
        });

        return redirect()->route('guru.wali.rapor.data.edit', [
            'siswa' => $siswa,
            'tahun_ajaran_id' => $year->id,
        ])->with('success', 'Data rapor berhasil disimpan.');
    }

    private function authorizeCurrentPeriodStudent(Request $request, Siswa $student, TahunAjaran $year): void
    {
        abort_unless($this->canManageCurrentPeriodReport($request, $student, $year), 403);
    }

    private function canManageCurrentPeriodReport(Request $request, Siswa $student, TahunAjaran $year): bool
    {
        $activePeriods = TahunAjaran::query()->where('aktif', true)->get();
        $class = $student->kelas;

        return $class !== null
            && $activePeriods->count() === 1
            && (int) $activePeriods->first()->id === (int) $year->id
            && $this->homeroomAuthorization
                ->forCurrentPeriodReportStudentManagement($request->user(), $class, $student)->canManage;
    }

    private function canManagePromotionDecision(Request $request, Siswa $student, TahunAjaran $year): bool
    {
        $activePeriods = TahunAjaran::query()->where('aktif', true)->get();
        $class = $student->kelas;

        return $class !== null
            && $year->semester === 'Genap'
            && $activePeriods->count() === 1
            && (int) $activePeriods->first()->id === (int) $year->id
            && $this->homeroomAuthorization
                ->forCurrentStudentManagement($request->user(), $class, $student)->canManage;
    }

    private function promotionLocked(
        Siswa $student,
        TahunAjaran $year
    ): bool {
        if ($year->semester !== 'Genap') {
            return true;
        }

        if (! $year->aktif) {
            return true;
        }

        if (
            ! preg_match('/^(\d{4})\/(\d{4})$/', $year->tahun, $matches)
            || (int) $matches[2] !== (int) $matches[1] + 1
        ) {
            return true;
        }

        $placements = RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $student->id)
            ->where('tahun_ajaran_id', $year->id)
            ->whereDate('mulai_pada', '<=', now()->toDateString())
            ->where(function ($query): void {
                $query->whereNull('berakhir_pada')
                    ->orWhereDate('berakhir_pada', '>=', now()->toDateString());
            })
            ->get();

        if (
            $placements->count() !== 1
            || (int) $placements->first()->kelas_id !== (int) $student->kelas_id
        ) {
            return true;
        }

        $nextYearName = $matches[2]
            .'/'
            .((int) $matches[2] + 1);

        return RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $student->id)
            ->whereHas(
                'tahunAjaran',
                fn ($query) => $query->where('tahun', $nextYearName)
            )
            ->exists();
    }
}
