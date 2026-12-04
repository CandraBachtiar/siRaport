<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveMapelDeskripsiRequest;
use App\Models\Pengampu;
use App\Models\Siswa;
use App\Services\AssessmentRosterService;
use App\Services\DeskripsiWorkflowService;
use App\Services\GuruDashboardService;
use App\Services\WaliKelasService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DeskripsiMapelController extends Controller
{
    public function __construct(
        private AssessmentRosterService $assessmentRosterService,
        private DeskripsiWorkflowService $workflowService,
        private GuruDashboardService $dashboardService,
        private WaliKelasService $waliKelasService,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $guru = $user->guru()->firstOrFail();
        $assignments = $guru->pengampu()
            ->with([
                'kelas:id,nama,tingkat',
                'mataPelajaran:id,kode,nama',
                'tahunAjaran:id,tahun,semester,aktif',
                'penilaian' => fn ($query) => $query->orderBy('tanggal')->orderBy('urutan')->orderBy('id'),
            ])
            ->orderByDesc('tahun_ajaran_id')
            ->orderBy('kelas_id')
            ->orderBy('mata_pelajaran_id')
            ->get();
        $assignmentId = $request->integer('pengampu_id') ?: null;
        $assignment = $assignmentId === null ? $assignments->first() : $assignments->firstWhere('id', $assignmentId);

        if ($assignmentId !== null && $assignment === null) {
            abort(404);
        }

        $studentRows = collect();
        $selectedStudent = null;
        $subject = null;

        if ($assignment !== null) {
            Gate::authorize('view', $assignment);
            $roster = $this->assessmentRosterService->analysisRoster($user, $assignment, $assignment->penilaian);
            $studentRows = $roster['students']->map(fn (Siswa $student): array => [
                'student' => $student,
                'description' => $assignment->deskripsiRapor()->where('siswa_id', $student->id)->first(),
            ]);
            $studentId = $request->integer('siswa_id') ?: null;
            $selectedStudent = $studentId === null
                ? $roster['students']->first()
                : $roster['students']->firstWhere('id', $studentId);

            if ($studentId !== null && $selectedStudent === null) {
                abort(404);
            }

            if ($selectedStudent !== null) {
                $subject = $this->waliKelasService->subjectSummary($assignment, $selectedStudent);
            }
        }

        return view('guru.mapel.deskripsi.index', [
            'user' => $user,
            'guru' => $guru,
            'workspace' => 'mapel',
            'assignments' => $assignments,
            'assignment' => $assignment,
            'studentRows' => $studentRows,
            'selectedStudent' => $selectedStudent,
            'subject' => $subject,
            ...$this->dashboardService->capabilities($guru),
        ]);
    }

    public function update(SaveMapelDeskripsiRequest $request, Pengampu $pengampu, Siswa $siswa): RedirectResponse
    {
        Gate::authorize('view', $pengampu);
        $validated = $request->validated();

        if ($validated['aksi'] === 'kirim') {
            $this->workflowService->submitFromMapel(
                $request->user(),
                $pengampu,
                $siswa,
                trim($validated['deskripsi_akhir']),
                isset($validated['legacy_diperiksa']),
            );
        } else {
            $this->workflowService->saveMapelDraft(
                $request->user(),
                $pengampu,
                $siswa,
                trim($validated['deskripsi_akhir']),
            );
        }

        return redirect()->route('guru.mapel.deskripsi.index', [
            'pengampu_id' => $pengampu->id,
            'siswa_id' => $siswa->id,
        ])->with('success', $validated['aksi'] === 'kirim'
            ? 'Deskripsi berhasil dikirim kepada Wali Kelas.'
            : 'Draf deskripsi berhasil disimpan.');
    }
}
