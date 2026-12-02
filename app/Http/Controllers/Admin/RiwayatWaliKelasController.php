<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CloseRiwayatWaliKelasRequest;
use App\Http\Requests\CorrectRiwayatWaliKelasRequest;
use App\Http\Requests\StoreRiwayatWaliKelasRequest;
use App\Models\Kelas;
use App\Models\RiwayatWaliKelas;
use App\Services\RiwayatWaliKelasManager;
use Illuminate\Http\RedirectResponse;

class RiwayatWaliKelasController extends Controller
{
    public function store(
        StoreRiwayatWaliKelasRequest $request,
        Kelas $kelas,
        RiwayatWaliKelasManager $manager,
    ): RedirectResponse {
        $manager->assign(
            $request->user(),
            $kelas->id,
            $request->integer('guru_id'),
            $request->integer('tahun_ajaran_id'),
            $request->string('mulai_pada')->toString(),
            $request->string('alasan')->toString(),
            $request->string('referensi_bukti')->toString(),
        );

        return $this->redirect($kelas, 'Penugasan wali kelas berhasil dicatat.');
    }

    public function close(
        CloseRiwayatWaliKelasRequest $request,
        Kelas $kelas,
        RiwayatWaliKelas $riwayatWaliKelas,
        RiwayatWaliKelasManager $manager,
    ): RedirectResponse {
        abort_unless($riwayatWaliKelas->kelas_id === $kelas->id, 404);

        $manager->close(
            $request->user(),
            $riwayatWaliKelas->id,
            $request->string('berakhir_pada')->toString(),
            $request->string('alasan')->toString(),
            $request->string('referensi_bukti')->toString(),
        );

        return $this->redirect($kelas, 'Penugasan wali kelas berhasil ditutup.');
    }

    public function correct(
        CorrectRiwayatWaliKelasRequest $request,
        Kelas $kelas,
        RiwayatWaliKelas $riwayatWaliKelas,
        RiwayatWaliKelasManager $manager,
    ): RedirectResponse {
        abort_unless($riwayatWaliKelas->kelas_id === $kelas->id, 404);

        $manager->correct(
            $request->user(),
            $riwayatWaliKelas->id,
            $request->integer('guru_id'),
            $request->string('mulai_pada')->toString(),
            $request->input('berakhir_pada'),
            $request->string('alasan')->toString(),
            $request->string('referensi_bukti')->toString(),
        );

        return $this->redirect($kelas, 'Riwayat wali kelas berhasil dikoreksi.');
    }

    private function redirect(Kelas $kelas, string $message): RedirectResponse
    {
        return redirect()
            ->route('admin.kelas.edit', $kelas)
            ->with('success', $message);
    }
}
