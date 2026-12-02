<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Models\DataRaporSiswa;
use App\Models\EkstrakurikulerSiswa;
use App\Models\IdentitasSekolah;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Services\GuruDashboardService;
use App\Services\HomeroomAuthorizationService;
use App\Services\WaliKelasService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

class WaliKelasController extends Controller
{
    public function __construct(
        private WaliKelasService $waliKelasService,
        private GuruDashboardService $dashboardService,
        private HomeroomAuthorizationService $homeroomAuthorization,
    ) {}

    public function students(Request $request): View
    {
        $data = $this->viewData($request);
        $search = Str::lower($request->string('q')->trim()->toString());
        $rows = $data['studentDirectoryRows']
            ->when($search !== '', fn ($items) => $items->filter(function (array $row) use ($search): bool {
                $student = $row['student'];

                return Str::contains(Str::lower($student->nama.' '.$student->nis.' '.$student->nisn), $search);
            }))
            ->values();

        return view('guru.wali.siswa.index', [
            ...$data,
            'rows' => $rows,
            'search' => $request->string('q')->trim()->toString(),
        ]);
    }

    public function student(Request $request, Siswa $siswa): View
    {
        $data = $this->viewData($request, $siswa->kelas_id);
        $studentRow = $data['studentRows']->firstWhere('student.id', $siswa->id);

        if ($studentRow === null) {
            abort(404);
        }

        return view('guru.wali.siswa.show', [...$data, 'studentRow' => $studentRow]);
    }

    public function progress(Request $request): View
    {
        $data = $this->viewData($request);
        $studentId = $request->integer('siswa_id');
        $studentRow = $studentId > 0
            ? $data['studentRows']->firstWhere('student.id', $studentId)
            : $data['studentRows']->first();

        if ($studentId > 0 && $studentRow === null) {
            abort(404);
        }

        return view('guru.wali.perkembangan.index', [...$data, 'studentRow' => $studentRow]);
    }

    public function attention(Request $request): View
    {
        return view('guru.wali.perhatian.index', $this->viewData($request));
    }

    public function reports(Request $request): View
    {
        return view('guru.wali.rapor.index', $this->viewData($request));
    }

    public function report(Request $request, Siswa $siswa): View
    {
        $this->authorizeCurrentStudent($request, $siswa);
        $data = $this->viewData($request, $siswa->kelas_id);
        $studentRow = $data['studentRows']->firstWhere('student.id', $siswa->id);

        if ($studentRow === null || ! $data['selectedSchoolYear']?->aktif) {
            abort(404);
        }

        return view('guru.wali.rapor.show', [...$data, 'studentRow' => $studentRow, ...$this->reportDetails($siswa, $data['selectedSchoolYear'])]);
    }

    public function print(Request $request, Siswa $siswa): View|RedirectResponse
    {
        $printOptions = $request->validate([
            'format' => ['sometimes', 'string', 'in:lengkap,isi'],
        ]);
        $this->authorizeCurrentStudent($request, $siswa);
        $data = $this->viewData($request, $siswa->kelas_id);
        $studentRow = $data['studentRows']->firstWhere('student.id', $siswa->id);

        if ($studentRow === null || ! $data['selectedSchoolYear']?->aktif) {
            abort(404);
        }

        if (! $studentRow['readyToPrint']) {
            $incompleteRequirements = collect([
                ! $studentRow['allScoresComplete'] ? 'nilai belum lengkap' : null,
                ! $studentRow['allDescriptionsValidated'] ? 'deskripsi belum divalidasi' : null,
            ])->filter();

            return redirect()->route('guru.wali.rapor.show', [
                'siswa' => $siswa,
                'tahun_ajaran_id' => $data['selectedSchoolYear']?->id,
            ])->with('error', 'Rapor belum dapat dicetak: '.$incompleteRequirements->implode(' dan ').'.');
        }

        return view('guru.wali.rapor.print', [
            ...$data,
            'studentRow' => $studentRow,
            'printMode' => $printOptions['format'] ?? 'lengkap',
            ...$this->reportDetails($siswa, $data['selectedSchoolYear']),
        ]);
    }

    public function profile(Request $request): View
    {
        return view('guru.wali.profil.show', $this->viewData($request));
    }

    private function authorizeCurrentStudent(Request $request, Siswa $student): void
    {
        $class = $student->kelas;

        abort_unless(
            $class !== null && $this->homeroomAuthorization
                ->forCurrentPeriodReportStudentManagement($request->user(), $class, $student)->canManage,
            404,
        );
    }

    /** @return array<string, mixed> */
    private function viewData(Request $request, ?int $forcedClassId = null): array
    {
        $user = $request->user();
        $guru = $user->guru()->firstOrFail();

        return [
            'user' => $user,
            'guru' => $guru,
            'workspace' => 'wali',
            ...$this->waliKelasService->currentWorkspace(
                $guru,
                $user,
                $forcedClassId ?? ($request->integer('kelas_id') ?: null),
                $request->integer('tahun_ajaran_id') ?: null,
            ),
            ...$this->dashboardService->capabilities($guru),
        ];
    }

    /** @return array{school: ?IdentitasSekolah, reportRecord: ?DataRaporSiswa, extracurricular: Collection<int, EkstrakurikulerSiswa>} */
    private function reportDetails(Siswa $student, ?TahunAjaran $year): array
    {
        return [
            'school' => IdentitasSekolah::query()->first(),
            'reportRecord' => $year === null ? null : DataRaporSiswa::query()->where('siswa_id', $student->id)->where('tahun_ajaran_id', $year->id)->first(),
            'extracurricular' => $year === null ? collect() : EkstrakurikulerSiswa::query()->where('siswa_id', $student->id)->where('tahun_ajaran_id', $year->id)->orderBy('nama_kegiatan')->get(),
        ];
    }
}
