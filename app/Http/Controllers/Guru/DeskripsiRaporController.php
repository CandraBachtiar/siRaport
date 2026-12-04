<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewDeskripsiRequest;
use App\Models\Deskripsi;
use App\Models\Pengampu;
use App\Models\Siswa;
use App\Services\DeskripsiWorkflowService;
use App\Services\GuruDashboardService;
use App\Services\WaliKelasService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DeskripsiRaporController extends Controller
{
    public function __construct(
        private WaliKelasService $waliKelasService,
        private GuruDashboardService $dashboardService,
        private DeskripsiWorkflowService $workflowService,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $guru = $user->guru()->firstOrFail();
        $data = $this->waliKelasService->currentWorkspace(
            $guru,
            $user,
            $request->integer('kelas_id') ?: null,
            $request->integer('tahun_ajaran_id') ?: null,
        );
        $studentId = $request->integer('siswa_id');
        $assignmentId = $request->integer('pengampu_id');
        $studentRow = $studentId > 0
            ? $data['studentRows']->firstWhere('student.id', $studentId)
            : $data['studentRows']->first();

        if ($studentId > 0 && $studentRow === null) {
            abort(404);
        }

        $subject = $studentRow === null
            ? null
            : ($assignmentId > 0
                ? $studentRow['subjects']->firstWhere('assignment.id', $assignmentId)
                : $studentRow['subjects']->first());

        if ($assignmentId > 0 && $subject === null) {
            abort(404);
        }

        return view('guru.wali.deskripsi.index', [
            'user' => $user,
            'guru' => $guru,
            'workspace' => 'wali',
            ...$data,
            ...$this->dashboardService->capabilities($guru),
            'studentRow' => $studentRow,
            'subject' => $subject,
        ]);
    }

    public function update(ReviewDeskripsiRequest $request, Pengampu $pengampu, Siswa $siswa): RedirectResponse
    {
        $validated = $request->validated();
        $description = $this->workflowService->reviewAsHomeroom(
            $request->user(),
            $pengampu,
            $siswa,
            trim($validated['deskripsi_akhir']),
            $validated['aksi'],
            $validated['catatan_revisi'] ?? null,
        );

        return redirect()->route('guru.wali.deskripsi.index', [
            'kelas_id' => $pengampu->kelas_id,
            'tahun_ajaran_id' => $pengampu->tahun_ajaran_id,
            'siswa_id' => $siswa->id,
            'pengampu_id' => $pengampu->id,
        ])->with('success', match ($description->status) {
            Deskripsi::STATUS_TERVALIDASI => 'Deskripsi rapor berhasil divalidasi.',
            Deskripsi::STATUS_PERLU_REVISI => 'Deskripsi berhasil dikembalikan kepada Guru Mapel.',
            default => 'Koreksi deskripsi berhasil disimpan.',
        });
    }
}
